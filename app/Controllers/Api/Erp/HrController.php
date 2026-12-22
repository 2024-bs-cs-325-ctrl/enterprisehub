<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\Unique;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Erp\Audit;
use App\Services\Erp\Hr;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

/** Human resources (Phase 7): departments, employees, attendance, leave, payroll, performance reviews. */
final class HrController
{
    use Concerns;

    // ============================================================= departments
    public function departments(Request $req): Response
    {
        $rows = $this->db()->aggregate('departments', [
            ['$match' => ['tenantId' => $this->tid()]], ['$sort' => ['name' => 1]],
            ['$lookup' => ['from' => 'employees', 'let' => ['d' => '$_id'], 'as' => 'staff', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$departmentId', '$$d']], ['$ne' => ['$status', 'terminated']]]]]],
                ['$count' => 'n']]]],
            ['$lookup' => ['from' => 'employees', 'localField' => 'managerId', 'foreignField' => '_id', 'as' => 'm',
                           'pipeline' => [['$project' => ['name' => ['$concat' => ['$firstName', ' ', '$lastName']]]]]]],
            ['$project' => ['code' => 1, 'name' => 1, 'description' => 1, 'isActive' => 1, 'managerId' => 1,
                            'employees' => ['$ifNull' => [['$first' => '$staff.n'], 0]], 'manager' => ['$first' => '$m.name']]],
        ]);
        return Response::json(self::plain($rows));
    }

    public function saveDepartment(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('departments', $id, 'Department') : null;
        $d = Validator::make($req->body(), [
            'code' => ['required', 'regex:/^[A-Z0-9_-]{1,20}$/'], 'name' => 'required|string|max:100', 'description' => 'nullable|string|max:255',
            'manager_id' => 'nullable|exists:employees', 'is_active' => 'boolean',
        ], ['manager_id' => 'manager']);
        if ($old && empty($d['is_active']) && $old['isActive']
            && $this->db()->exists('employees', ['tenantId' => $this->tid(), 'departmentId' => $old['_id'], 'status' => ['$ne' => 'terminated']])) {
            throw ValidationException::field('is_active', 'Move the employees of this department before deactivating it.');
        }
        $doc = ['code' => $d['code'], 'name' => $d['name'], 'description' => $d['description'] ?? null,
                'managerId' => Database::id($d['manager_id'] ?? null), 'isActive' => (bool)($d['is_active'] ?? !$old)];
        $map = ['uq_tenant_code' => ['code', 'This department code is already used.'], 'uq_tenant_name' => ['name', 'A department with this name exists.']];
        if ($old) {
            Unique::guard(fn() => $this->db()->updateOne('departments', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), $map);
            ActivityLogger::log('department.updated', "Department {$d['name']} updated", 'department', $old['_id']);
            return Response::json(null, 'Department saved.');
        }
        $nid = Unique::guard(fn() => $this->db()->insertOne('departments', $doc + ['tenantId' => $this->tid(), 'createdAt' => Database::now()]), $map);
        ActivityLogger::log('department.created', "Department {$d['name']} created", 'department', $nid);
        return Response::json(['id' => (string)$nid], 'Department created.', 201);
    }

    public function deleteDepartment(Request $req): Response
    {
        $d = $this->doc('departments', $req->param('id'), 'Department');
        if ($this->db()->exists('employees', ['tenantId' => $this->tid(), 'departmentId' => $d['_id']])) {
            throw HttpException::conflict('Employees belong to this department. Deactivate it instead.');
        }
        $this->db()->deleteOne('departments', ['_id' => $d['_id'], 'tenantId' => $this->tid()]);
        ActivityLogger::log('department.deleted', "Department {$d['name']} deleted", 'department', $d['_id']);
        return Response::json(null, 'Department deleted.');
    }

    // =============================================================== employees
    public function employees(Request $req): Response
    {
        $m = [];
        if ($dep = Database::id($this->filter($req, 'department'))) {
            $m['departmentId'] = $dep;
        }
        if (($s = $this->filter($req, 'status')) && in_array($s, ['active', 'on_leave', 'terminated'], true)) {
            $m['status'] = $s;
        }
        if (($t = $this->filter($req, 'type')) && in_array($t, ['full_time', 'part_time', 'contract', 'intern'], true)) {
            $m['employmentType'] = $t;
        }
        return $this->search('firstName', 'lastName', 'code', 'email', 'designation')->paged($req, 'employees',
            ['code' => 'code', 'name' => 'firstName', 'hired' => 'hireDate', 'status' => 'status', 'salary' => 'salary.basic'], 'code', 'asc', $m, [
                ['$lookup' => ['from' => 'departments', 'localField' => 'departmentId', 'foreignField' => '_id', 'as' => 'd', 'pipeline' => [['$project' => ['name' => 1]]]]],
                ['$project' => ['code' => 1, 'firstName' => 1, 'lastName' => 1, 'email' => 1, 'phone' => 1, 'designation' => 1, 'status' => 1, 'employmentType' => 1,
                                'hireDate' => 1, 'department' => ['$first' => '$d.name'],
                                'monthlyGross' => ['$add' => ['$salary.basic', '$salary.allowances']]]],
            ]);
    }

    public function employee(Request $req): Response
    {
        $e = $this->doc('employees', $req->param('id'), 'Employee');
        $db = $this->db();
        $dep = $e['departmentId'] ? $db->findById('departments', $e['departmentId'], [], ['projection' => ['name' => 1]]) : null;
        $mgr = $e['managerId'] ? $db->findById('employees', $e['managerId'], [], ['projection' => ['firstName' => 1, 'lastName' => 1, 'code' => 1]]) : null;
        $user = $db->findOne('users', ['tenantId' => $this->tid(), 'employeeId' => $e['_id']], ['projection' => ['email' => 1, 'status' => 1]]);
        $reports = $db->find('employees', ['tenantId' => $this->tid(), 'managerId' => $e['_id'], 'status' => ['$ne' => 'terminated']],
            ['projection' => ['code' => 1, 'firstName' => 1, 'lastName' => 1, 'designation' => 1], 'sort' => ['code' => 1]]);
        $since = Database::day(date('Y-m-d', strtotime('-30 days')));
        $att = $db->aggregate('attendance', [
            ['$match' => ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'date' => ['$gte' => $since]]],
            ['$group' => ['_id' => '$status', 'n' => ['$sum' => 1]]],
        ]);
        $canPay = TenantContext::can('hr.payroll.view') || TenantContext::can('hr.employees.manage');
        if (!$canPay) {
            unset($e['salary'], $e['salaryHistory'], $e['bankAccount']);
        }
        return Response::json(self::plain([
            'employee' => $e, 'department' => $dep['name'] ?? null, 'manager' => $mgr, 'user' => $user, 'directReports' => $reports,
            'attendance30d' => array_column($att, 'n', '_id'), 'leave' => Hr::balances($e, (int)date('Y')),
            'leaveHistory' => $db->find('leaveRequests', ['tenantId' => $this->tid(), 'employeeId' => $e['_id']], ['sort' => ['startDate' => -1], 'limit' => 10]),
        ]));
    }

    private function employeeRules(bool $create): array
    {
        return [
            'code' => ['nullable', 'regex:/^[A-Z0-9_-]{1,20}$/'], 'first_name' => 'required|string|max:60', 'last_name' => 'required|string|max:60',
            'email' => 'required|email|max:150', 'phone' => 'nullable|string|max:30', 'national_id' => 'nullable|string|max:30',
            'date_of_birth' => 'required|date', 'gender' => 'required|in:male,female,other', 'hire_date' => 'required|date',
            'department_id' => 'nullable|exists:departments', 'designation' => 'nullable|string|max:100', 'manager_id' => 'nullable|exists:employees',
            'employment_type' => 'required|in:full_time,part_time,contract,intern', 'bank_account' => 'nullable|string|max:40',
            'address_line' => 'nullable|string|max:255', 'city' => 'nullable|string|max:80', 'country' => 'nullable|string|max:80',
        ] + ($create ? ['basic' => 'required|decimal|min:0|max:100000000', 'allowances' => 'nullable|decimal|min:0|max:100000000', 'deductions' => 'nullable|decimal|min:0|max:100000000'] : []);
    }

    private function employeeDoc(array $d): array
    {
        if ($d['date_of_birth'] >= $d['hire_date']) {
            throw ValidationException::field('date_of_birth', 'The date of birth must be before the hire date.');
        }
        if ((int)substr($d['hire_date'], 0, 4) - (int)substr($d['date_of_birth'], 0, 4) < 14) {
            throw ValidationException::field('date_of_birth', 'Employees must be at least 14 years old at hiring.');
        }
        if ($d['hire_date'] > date('Y-m-d', strtotime('+1 year'))) {
            throw ValidationException::field('hire_date', 'The hire date is too far in the future.');
        }
        return [
            'firstName' => $d['first_name'], 'lastName' => $d['last_name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null,
            'nationalId' => ($d['national_id'] ?? null) ?: null, 'dateOfBirth' => Database::day($d['date_of_birth']), 'gender' => $d['gender'],
            'hireDate' => Database::day($d['hire_date']), 'departmentId' => Database::id($d['department_id'] ?? null),
            'designation' => $d['designation'] ?? null, 'managerId' => Database::id($d['manager_id'] ?? null),
            'employmentType' => $d['employment_type'], 'bankAccount' => $d['bank_account'] ?? null,
            'address' => ['line' => $d['address_line'] ?? null, 'city' => $d['city'] ?? null, 'country' => $d['country'] ?? null],
        ];
    }

    private const EMP_UNIQUE = [
        'uq_tenant_code' => ['code', 'This employee code is already used.'],
        'uq_tenant_email' => ['email', 'Another employee has this e-mail address.'],
        'uq_tenant_nid' => ['national_id', 'Another employee has this national ID.'],
    ];

    public function createEmployee(Request $req): Response
    {
        $d = Validator::make($req->body(), $this->employeeRules(true), ['first_name' => 'first name', 'last_name' => 'last name', 'basic' => 'basic salary']);
        $doc = $this->employeeDoc($d);
        $tid = $this->tid();
        $salary = ['basic' => self::money($d['basic']), 'allowances' => self::money($d['allowances'] ?? 0), 'deductions' => self::money($d['deductions'] ?? 0)];
        $id = $this->db()->transaction(function (Database $db) use ($doc, $d, $tid, $salary) {
            if ($db->count('employees', ['tenantId' => $tid, 'status' => ['$ne' => 'terminated']]) >= $this->limit('employees')) {
                throw HttpException::conflict("Your plan allows {$this->limit('employees')} employees. Ask the platform administrator for an upgrade.");
            }
            $code = ($d['code'] ?? null) ?: $this->nextCode('employees', 'EMP', 4);
            $full = $doc + ['tenantId' => $tid, 'code' => $code, 'status' => 'active', 'terminationDate' => null, 'salary' => $salary,
                'salaryHistory' => [$salary + ['effectiveFrom' => $doc['hireDate'], 'reason' => 'Joining salary', 'changedBy' => TenantContext::userId()]],
                'leaveAllocations' => [], 'createdAt' => Database::now()];
            $id = Unique::guard(fn() => $db->insertOne('employees', $full), self::EMP_UNIQUE);
            ActivityLogger::log('employee.created', "Employee $code {$d['first_name']} {$d['last_name']} hired", 'employee', $id);
            return $id;
        });
        return Response::json(['id' => (string)$id], 'Employee added.', 201);
    }

    public function updateEmployee(Request $req): Response
    {
        $e = $this->doc('employees', $req->param('id'), 'Employee');
        $d = Validator::make($req->body(), $this->employeeRules(false), ['first_name' => 'first name', 'last_name' => 'last name']);
        $doc = $this->employeeDoc($d);
        if ((string)$doc['managerId'] === (string)$e['_id']) {
            throw ValidationException::field('manager_id', 'An employee cannot be their own manager.');
        }
        if ($doc['managerId'] && $this->reportsTo($doc['managerId'], $e['_id'])) {
            throw ValidationException::field('manager_id', 'This would create a reporting loop (the manager reports to this employee).');
        }
        if (!empty($d['code'])) {
            $doc['code'] = $d['code'];
        }
        Unique::guard(fn() => $this->db()->updateOne('employees', ['_id' => $e['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), self::EMP_UNIQUE);
        Audit::record('employees', $e['_id'], 'update', array_diff_key($e, ['salaryHistory' => 1, 'leaveAllocations' => 1]), $doc + $e);
        ActivityLogger::log('employee.updated', "Employee {$e['code']} updated", 'employee', $e['_id']);
        return Response::json(null, 'Employee saved.');
    }

    /** $graphLookup up the management chain: does $managerId (transitively) report to $employeeId? */
    private function reportsTo(ObjectId $managerId, ObjectId $employeeId): bool
    {
        $r = $this->db()->aggregate('employees', [
            ['$match' => ['_id' => $managerId, 'tenantId' => $this->tid()]],
            ['$graphLookup' => ['from' => 'employees', 'startWith' => '$managerId', 'connectFromField' => 'managerId', 'connectToField' => '_id',
                                'as' => 'chain', 'maxDepth' => 50, 'restrictSearchWithMatch' => ['tenantId' => $this->tid()]]],
            ['$project' => ['ids' => '$chain._id']],
        ]);
        return in_array((string)$employeeId, array_map('strval', $r[0]['ids'] ?? []), true);
    }

    public function changeSalary(Request $req): Response
    {
        $e = $this->doc('employees', $req->param('id'), 'Employee');
        $d = Validator::make($req->body(), [
            'basic' => 'required|decimal|min:0|max:100000000', 'allowances' => 'required|decimal|min:0|max:100000000',
            'deductions' => 'required|decimal|min:0|max:100000000', 'effective_from' => 'required|date', 'reason' => 'required|string|max:255',
        ], ['basic' => 'basic salary', 'effective_from' => 'effective date']);
        $salary = ['basic' => self::money($d['basic']), 'allowances' => self::money($d['allowances']), 'deductions' => self::money($d['deductions'])];
        $this->db()->updateOne('employees', ['_id' => $e['_id'], 'tenantId' => $this->tid()], [
            '$set' => ['salary' => $salary, 'updatedAt' => Database::now()],
            '$push' => ['salaryHistory' => $salary + ['effectiveFrom' => Database::day($d['effective_from']), 'reason' => $d['reason'], 'changedBy' => TenantContext::userId()]],
        ]);
        Audit::record('employees', $e['_id'], 'update', ['salary' => $e['salary']], ['salary' => $salary]);
        ActivityLogger::log('employee.salary_changed', "Salary of {$e['code']} changed: {$d['reason']}", 'employee', $e['_id']);
        return Response::json(null, 'Salary updated; the change is kept in the salary history.');
    }

    public function terminate(Request $req): Response
    {
        $e = $this->doc('employees', $req->param('id'), 'Employee');
        $d = Validator::make($req->body(), ['termination_date' => 'required|date', 'reason' => 'required|string|max:255'], ['termination_date' => 'last working day']);
        if ($d['termination_date'] < $e['hireDate']->toDateTime()->format('Y-m-d')) {
            throw ValidationException::field('termination_date', 'The last working day cannot be before the hire date.');
        }
        $this->db()->transaction(function (Database $db) use ($e, $d) {
            $r = $db->updateOne('employees', ['_id' => $e['_id'], 'tenantId' => $this->tid(), 'status' => ['$ne' => 'terminated']],
                ['$set' => ['status' => 'terminated', 'terminationDate' => Database::day($d['termination_date']), 'updatedAt' => Database::now()]]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('This employee is already terminated.');
            }
            // the employee's sign-in stops with the employment (unless it is the owner)
            $db->updateOne('users', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'isOwner' => false], ['$set' => ['status' => 'inactive', 'updatedAt' => Database::now()]]);
            $db->updateMany('leaveRequests', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'status' => 'pending'], ['$set' => ['status' => 'cancelled']]);
            ActivityLogger::log('employee.terminated', "Employee {$e['code']} terminated ({$d['termination_date']}): {$d['reason']}", 'employee', $e['_id']);
        });
        return Response::json(null, 'Employment ended. The linked user account was deactivated.');
    }

    /** Next code like EMP-0061: highest existing numeric suffix + 1. */
    private function nextCode(string $coll, string $prefix, int $pad): string
    {
        $r = $this->db()->aggregate($coll, [
            ['$match' => ['tenantId' => $this->tid(), 'code' => new Regex('^' . $prefix . '-\d+$')]],
            ['$group' => ['_id' => null, 'n' => ['$max' => ['$toInt' => ['$substrCP' => ['$code', strlen($prefix) + 1, 10]]]]]],
        ]);
        return $prefix . '-' . str_pad((string)(($r[0]['n'] ?? 0) + 1), $pad, '0', STR_PAD_LEFT);
    }

    // ============================================================== attendance
    public function attendance(Request $req): Response
    {
        $m = [];
        $q = new ListQuery($req->query(), ['d' => 'date'], 'd');
        if ($range = $q->range(true)) {
            $m['date'] = $range;
        }
        if ($emp = Database::id($this->filter($req, 'employee'))) {
            $m['employeeId'] = $emp;
        }
        if (($s = $this->filter($req, 'status')) && in_array($s, ['present', 'absent', 'late', 'half_day', 'on_leave'], true)) {
            $m['status'] = $s;
        }
        return $this->paged($req, 'attendance', ['date' => 'date', 'status' => 'status'], 'date', 'desc', $m, [
            ['$lookup' => ['from' => 'employees', 'localField' => 'employeeId', 'foreignField' => '_id', 'as' => 'e',
                           'pipeline' => [['$project' => ['code' => 1, 'name' => ['$concat' => ['$firstName', ' ', '$lastName']]]]]]],
            ['$set' => ['employee' => ['$first' => '$e']]], ['$project' => ['e' => 0]],
        ]);
    }

    /** All current employees with their record (if any) for one day — the daily register. */
    public function attendanceDay(Request $req): Response
    {
        $d = Validator::make($req->query(), ['date' => 'required|date']);
        $day = Database::day($d['date']);
        $rows = $this->db()->aggregate('employees', [
            ['$match' => ['tenantId' => $this->tid(), 'status' => ['$ne' => 'terminated'], 'hireDate' => ['$lte' => $day]]],
            ['$sort' => ['code' => 1]],
            ['$lookup' => ['from' => 'attendance', 'let' => ['e' => '$_id'], 'as' => 'a', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$employeeId', '$$e']], ['$eq' => ['$date', $day]]]]]]]]],
            ['$lookup' => ['from' => 'leaveRequests', 'let' => ['e' => '$_id'], 'as' => 'l', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$employeeId', '$$e']], ['$eq' => ['$status', 'approved']],
                                                     ['$lte' => ['$startDate', $day]], ['$gte' => ['$endDate', $day]]]]]], ['$project' => ['leaveTypeName' => 1]]]]],
            ['$project' => ['code' => 1, 'name' => ['$concat' => ['$firstName', ' ', '$lastName']], 'record' => ['$first' => '$a'], 'leave' => ['$first' => '$l.leaveTypeName']]],
        ]);
        return Response::json(self::plain($rows));
    }

    /** Save the register of one day: one upsert per employee (unique index employee+day prevents duplicates). */
    public function saveAttendance(Request $req): Response
    {
        $d = Validator::make($req->body(), ['date' => 'required|date']);
        if ($d['date'] > date('Y-m-d')) {
            throw ValidationException::field('date', 'Attendance cannot be recorded for a future date.');
        }
        $rows = Validator::rows($req->input('records'), 'records', [
            'employee_id' => 'required|string|max:24', 'status' => 'required|in:present,absent,late,half_day,on_leave',
            'check_in' => 'nullable|time', 'check_out' => 'nullable|time', 'remarks' => 'nullable|string|max:255',
        ], 1, 5000);
        $ids = array_map(fn($r) => Database::id($r['employee_id']), $rows);
        if (in_array(null, $ids, true) || $this->db()->count('employees', ['tenantId' => $this->tid(), '_id' => ['$in' => $ids]]) !== count(array_unique(array_map('strval', $ids)))) {
            throw ValidationException::field('records', 'The register contains an unknown employee.');
        }
        $day = Database::day($d['date']);
        $n = 0;
        foreach ($rows as $i => $r) {
            $in = in_array($r['status'], ['absent', 'on_leave'], true) ? null : (($r['check_in'] ?? null) ? substr($r['check_in'], 0, 5) : null);
            $out = $in ? (($r['check_out'] ?? null) ? substr($r['check_out'], 0, 5) : null) : null;
            if ($in && $out && $out <= $in) {
                throw ValidationException::field("records.$i.check_out", 'Line ' . ($i + 1) . ': check-out must be after check-in.');
            }
            $worked = $in && $out ? ((int)substr($out, 0, 2) * 60 + (int)substr($out, 3)) - ((int)substr($in, 0, 2) * 60 + (int)substr($in, 3)) : null;
            $this->db()->updateOne('attendance', ['tenantId' => $this->tid(), 'employeeId' => $ids[$i], 'date' => $day], [
                '$set' => ['status' => $r['status'], 'checkIn' => $in, 'checkOut' => $out, 'workedMinutes' => $worked,
                           'remarks' => $r['remarks'] ?? null, 'recordedBy' => TenantContext::userId(), 'updatedAt' => Database::now()],
                '$setOnInsert' => ['createdAt' => Database::now()],
            ], ['upsert' => true]);
            $n++;
        }
        ActivityLogger::log('attendance.recorded', "Attendance of {$d['date']} recorded for $n employees");
        return Response::json(['saved' => $n], "Attendance saved for $n employees.");
    }

    /** Monthly attendance summary per employee ($group + $cond counters). */
    public function attendanceSummary(Request $req): Response
    {
        $d = Validator::make($req->query(), ['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $from = Database::day($d['month'] . '-01');
        $to = Database::day((new \DateTimeImmutable($d['month'] . '-01'))->modify('last day of this month')->format('Y-m-d'));
        $c = fn($s) => ['$sum' => ['$cond' => [['$eq' => ['$status', $s]], 1, 0]]];
        $rows = $this->db()->aggregate('attendance', [
            ['$match' => ['tenantId' => $this->tid(), 'date' => ['$gte' => $from, '$lte' => $to]]],
            ['$group' => ['_id' => '$employeeId', 'present' => $c('present'), 'late' => $c('late'), 'absent' => $c('absent'), 'halfDay' => $c('half_day'),
                          'onLeave' => $c('on_leave'), 'minutes' => ['$sum' => ['$ifNull' => ['$workedMinutes', 0]]], 'days' => ['$sum' => 1]]],
            ['$lookup' => ['from' => 'employees', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'e',
                           'pipeline' => [['$project' => ['code' => 1, 'name' => ['$concat' => ['$firstName', ' ', '$lastName']]]]]]],
            ['$set' => ['employee' => ['$first' => '$e'], 'hours' => ['$round' => [['$divide' => ['$minutes', 60]], 1]],
                        'attendanceRate' => ['$round' => [['$multiply' => [['$divide' => [['$add' => ['$present', '$late', ['$multiply' => ['$halfDay', 0.5]]]], '$days']], 100]], 1]]]],
            ['$project' => ['e' => 0]], ['$sort' => ['employee.code' => 1]],
        ]);
        return Response::json(self::plain($rows));
    }

    // =================================================================== leave
    public function leave(Request $req): Response
    {
        $m = [];
        if (($s = $this->filter($req, 'status')) && in_array($s, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $m['status'] = $s;
        }
        if ($emp = Database::id($this->filter($req, 'employee'))) {
            $m['employeeId'] = $emp;
        }
        if ($lt = Database::id($this->filter($req, 'type'))) {
            $m['leaveTypeId'] = $lt;
        }
        return $this->search('employeeName', 'reason')->paged($req, 'leaveRequests', ['start' => 'startDate', 'status' => 'status', 'created' => 'createdAt'], 'start', 'desc', $m);
    }

    public function createLeave(Request $req): Response
    {
        $d = Validator::make($req->body(), ['employee_id' => 'required|exists:employees', 'leave_type_id' => 'required|string|max:24',
            'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date', 'reason' => 'nullable|string|max:500']);
        $e = $this->doc('employees', $d['employee_id'], 'Employee');
        $id = Hr::applyLeave($e, $d);
        return Response::json(['id' => (string)$id], 'Leave request recorded (pending approval).', 201);
    }

    public function decideLeave(Request $req): Response
    {
        $action = (string)$req->param('action');
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw HttpException::notFound('Action');
        }
        $d = Validator::make($req->body(), ['comment' => ($action === 'reject' ? 'required' : 'nullable') . '|string|max:255']);
        Hr::decideLeave(Database::id($req->param('id')) ?? throw HttpException::notFound('Leave request'), $action, $d['comment'] ?? null);
        return Response::json(null, $action === 'approve' ? 'Leave approved. The employee was notified.' : 'Leave rejected. The employee was notified.');
    }

    public function balances(Request $req): Response
    {
        $e = $this->doc('employees', $req->param('id'), 'Employee');
        $year = (int)($req->query('year') ?: date('Y'));
        return Response::json(Hr::balances($e, max(2000, min(2100, $year))));
    }

    // ================================================================= payroll
    public function payrollRuns(Request $req): Response
    {
        return $this->paged($req, 'payrollRuns', ['period' => 'period.year', 'status' => 'status'], 'period', 'desc', [], [
            ['$sort' => ['period.year' => -1, 'period.month' => -1]],
            ['$project' => ['period' => 1, 'status' => 1, 'totals' => 1, 'approvedAt' => 1, 'paidAt' => 1, 'createdAt' => 1, 'employees' => ['$size' => '$payslips']]],
        ]);
    }

    public function payrollRun(Request $req): Response
    {
        $run = $this->doc('payrollRuns', $req->param('id'), 'Payroll run');
        return Response::json(self::plain($run));
    }

    public function generatePayroll(Request $req): Response
    {
        $d = Validator::make($req->body(), ['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $id = Hr::generatePayroll((int)substr($d['month'], 0, 4), (int)substr($d['month'], 5, 2));
        return Response::json(['id' => (string)$id], 'Payroll calculated. Review the payslips, then approve.', 201);
    }

    public function payrollAction(Request $req): Response
    {
        $run = $this->doc('payrollRuns', $req->param('id'), 'Payroll run');
        $action = (string)$req->param('action');
        if ($action === 'approve') {
            Hr::approvePayroll($run);
            return Response::json(null, 'Payroll approved and posted to the ledger.');
        }
        if ($action === 'pay') {
            $d = Validator::make($req->body(), ['date' => 'required|date']);
            if ($d['date'] > date('Y-m-d')) {
                throw ValidationException::field('date', 'The payment date cannot be in the future.');
            }
            Hr::payPayroll($run, $d['date']);
            return Response::json(null, 'Salaries paid. Employees were notified.');
        }
        throw HttpException::notFound('Action');
    }

    public function deletePayroll(Request $req): Response
    {
        $run = $this->doc('payrollRuns', $req->param('id'), 'Payroll run');
        if ($this->db()->deleteOne('payrollRuns', ['_id' => $run['_id'], 'tenantId' => $this->tid(), 'status' => 'draft']) === 0) {
            throw HttpException::conflict('Only a draft payroll run can be deleted.');
        }
        ActivityLogger::log('payroll.deleted', sprintf('Draft payroll %04d-%02d deleted', $run['period']['year'], $run['period']['month']), 'payroll', $run['_id']);
        return Response::json(null, 'Draft deleted.');
    }

    // ================================================================= reviews
    public function reviews(Request $req): Response
    {
        $m = [];
        if ($emp = Database::id($this->filter($req, 'employee'))) {
            $m['employeeId'] = $emp;
        }
        if (($s = $this->filter($req, 'status')) && in_array($s, ['draft', 'submitted', 'acknowledged'], true)) {
            $m['status'] = $s;
        }
        return $this->paged($req, 'performanceReviews', ['end' => 'period.end', 'rating' => 'rating'], 'end', 'desc', $m, [
            ['$lookup' => ['from' => 'employees', 'localField' => 'employeeId', 'foreignField' => '_id', 'as' => 'e',
                           'pipeline' => [['$project' => ['code' => 1, 'name' => ['$concat' => ['$firstName', ' ', '$lastName']]]]]]],
            ['$lookup' => ['from' => 'users', 'localField' => 'reviewerId', 'foreignField' => '_id', 'as' => 'r', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$set' => ['employee' => ['$first' => '$e'], 'reviewer' => ['$first' => '$r.name']]], ['$project' => ['e' => 0, 'r' => 0]],
        ]);
    }

    public function saveReview(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('performanceReviews', $id, 'Review') : null;
        if ($old && $old['status'] !== 'draft') {
            throw HttpException::conflict('A submitted review cannot be changed.');
        }
        $d = Validator::make($req->body(), [
            'employee_id' => 'required|exists:employees', 'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start',
            'rating' => 'required|integer|between:1,5', 'goals' => 'nullable|string|max:4000', 'strengths' => 'nullable|string|max:4000',
            'improvements' => 'nullable|string|max:4000', 'comments' => 'nullable|string|max:4000', 'submit' => 'boolean',
        ]);
        $me = TenantContext::user()['employeeId'] ?? null;
        if ($me && $me === $d['employee_id']) {
            throw ValidationException::field('employee_id', 'You cannot review yourself.');
        }
        $doc = ['employeeId' => new ObjectId($d['employee_id']), 'reviewerId' => TenantContext::userId(),
                'period' => ['start' => Database::day($d['period_start']), 'end' => Database::day($d['period_end'])], 'rating' => $d['rating'],
                'goals' => $d['goals'] ?? null, 'strengths' => $d['strengths'] ?? null, 'improvements' => $d['improvements'] ?? null,
                'comments' => $d['comments'] ?? null, 'status' => !empty($d['submit']) ? 'submitted' : 'draft'];
        if ($old) {
            $this->db()->updateOne('performanceReviews', ['_id' => $old['_id'], 'tenantId' => $this->tid(), 'status' => 'draft'], ['$set' => $doc + ['updatedAt' => Database::now()]]);
            $rid = $old['_id'];
        } else {
            $rid = $this->db()->insertOne('performanceReviews', $doc + ['tenantId' => $this->tid(), 'createdAt' => Database::now()]);
        }
        if ($doc['status'] === 'submitted') {
            \App\Services\Erp\Notifier::toEmployee($doc['employeeId'], 'review', 'Performance review', 'A performance review was submitted for you. Please read and acknowledge it.', '/me/reviews');
        }
        ActivityLogger::log('review.' . $doc['status'], 'Performance review ' . $doc['status'], 'review', $rid);
        return Response::json(['id' => (string)$rid], $doc['status'] === 'submitted' ? 'Review submitted to the employee.' : 'Draft saved.', $old ? 200 : 201);
    }
}
