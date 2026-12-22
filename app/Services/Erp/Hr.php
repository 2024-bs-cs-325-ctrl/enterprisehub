<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\ActivityLogger;
use DateTimeImmutable;
use DateTimeZone;
use MongoDB\BSON\ObjectId;

/**
 * HR rules shared by the HR screens and employee self-service.
 *
 * Working week: Monday–Saturday (the default 26 working days a month);
 * Sundays are not counted as leave days.
 */
final class Hr
{
    public static function db(): Database
    {
        return Database::instance();
    }

    /** Working days (Mon–Sat) between two Y-m-d dates, inclusive. */
    public static function workingDays(string $from, string $to): int
    {
        $d = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $end = new DateTimeImmutable($to, new DateTimeZone('UTC'));
        $n = 0;
        for (; $d <= $end; $d = $d->modify('+1 day')) {
            $n += $d->format('N') !== '7' ? 1 : 0;
        }
        return $n;
    }

    public static function leaveType(string|ObjectId $id): array
    {
        foreach (TenantContext::tenant()['settings']['leaveTypes'] ?? [] as $lt) {
            if ($lt['id'] === (string)$id) {
                return $lt;
            }
        }
        throw ValidationException::field('leave_type_id', 'The selected leave type is invalid.');
    }

    /**
     * Balance per leave type for one employee and year:
     * allocated (employee allocation or the type's yearly default), used
     * (approved), pending, available = allocated − used − pending.
     */
    public static function balances(array $employee, int $year): array
    {
        $tid = TenantContext::requireTenantId();
        $from = Database::day("$year-01-01");
        $to = Database::day("$year-12-31");
        $agg = self::db()->aggregate('leaveRequests', [
            ['$match' => ['tenantId' => $tid, 'employeeId' => $employee['_id'], 'status' => ['$in' => ['approved', 'pending']],
                          'startDate' => ['$gte' => $from, '$lte' => $to]]],
            ['$group' => ['_id' => ['t' => '$leaveTypeId', 's' => '$status'], 'days' => ['$sum' => '$days']]],
        ]);
        $used = [];
        foreach ($agg as $g) {
            $used[(string)$g['_id']['t']][$g['_id']['s']] = (float)(string)$g['days'];
        }
        $alloc = [];
        foreach ($employee['leaveAllocations'] ?? [] as $a) {
            if ((int)$a['year'] === $year) {
                $alloc[(string)$a['leaveTypeId']] = (float)(string)$a['days'];
            }
        }
        $out = [];
        foreach (TenantContext::tenant()['settings']['leaveTypes'] ?? [] as $lt) {
            $allocated = $alloc[$lt['id']] ?? (float)$lt['daysPerYear'];
            $u = $used[$lt['id']]['approved'] ?? 0;
            $p = $used[$lt['id']]['pending'] ?? 0;
            $out[] = ['leaveTypeId' => $lt['id'], 'name' => $lt['name'], 'isPaid' => $lt['isPaid'], 'allocated' => $allocated,
                      'used' => $u, 'pending' => $p, 'available' => $lt['isPaid'] ? max(0, $allocated - $u - $p) : null];
        }
        return $out;
    }

    /** Create a leave request (self-service or by HR on behalf of an employee). */
    public static function applyLeave(array $employee, array $d): ObjectId
    {
        $lt = self::leaveType($d['leave_type_id']);
        if ($employee['status'] === 'terminated') {
            throw HttpException::conflict('Terminated employees cannot request leave.');
        }
        $days = self::workingDays($d['start_date'], $d['end_date']);
        if ($days < 1) {
            throw ValidationException::field('end_date', 'The period contains no working days.');
        }
        if (substr($d['start_date'], 0, 4) !== substr($d['end_date'], 0, 4)) {
            throw ValidationException::field('end_date', 'A request cannot span two calendar years; split it in two.');
        }
        $tid = TenantContext::requireTenantId();
        return self::db()->transaction(function (Database $db) use ($employee, $d, $lt, $days, $tid) {
            $overlap = $db->exists('leaveRequests', ['tenantId' => $tid, 'employeeId' => $employee['_id'], 'status' => ['$in' => ['pending', 'approved']],
                'startDate' => ['$lte' => Database::day($d['end_date'])], 'endDate' => ['$gte' => Database::day($d['start_date'])]]);
            if ($overlap) {
                throw ValidationException::field('start_date', 'This period overlaps another pending or approved leave request.');
            }
            if ($lt['isPaid']) {
                $bal = array_values(array_filter(self::balances($employee, (int)substr($d['start_date'], 0, 4)), fn($b) => $b['leaveTypeId'] === $lt['id']))[0];
                if ($days > $bal['available']) {
                    throw ValidationException::field('end_date', "Only {$bal['available']} day(s) of {$lt['name']} are available; this request needs $days.");
                }
            }
            $name = $employee['firstName'] . ' ' . $employee['lastName'];
            $id = $db->insertOne('leaveRequests', [
                'tenantId' => $tid, 'employeeId' => $employee['_id'], 'employeeName' => $name,
                'leaveTypeId' => new ObjectId($lt['id']), 'leaveTypeName' => $lt['name'],
                'startDate' => Database::day($d['start_date']), 'endDate' => Database::day($d['end_date']), 'days' => $days,
                'reason' => $d['reason'] ?? null, 'status' => 'pending', 'review' => null, 'createdAt' => Database::now(),
            ]);
            ActivityLogger::log('leave.requested', "$name requested $days day(s) of {$lt['name']} ({$d['start_date']} – {$d['end_date']})", 'leave', $id);
            Notifier::toPermission('hr.leave.approve', 'leave_request', "Leave request: $name",
                "$days day(s) of {$lt['name']} from {$d['start_date']} to {$d['end_date']}.", '/hr/leave', TenantContext::userId());
            return $id;
        });
    }

    /** approve | reject a pending request (conditional update: decided once). */
    public static function decideLeave(ObjectId $id, string $decision, ?string $comment): void
    {
        $tid = TenantContext::requireTenantId();
        $db = self::db();
        $lr = $db->findOne('leaveRequests', ['_id' => $id, 'tenantId' => $tid]) ?? throw HttpException::notFound('Leave request');
        $me = TenantContext::user()['employeeId'] ?? null;
        if ($me !== null && $me === (string)$lr['employeeId']) {
            throw HttpException::forbidden('You cannot decide on your own leave request.');
        }
        $status = $decision === 'approve' ? 'approved' : 'rejected';
        $db->transaction(function (Database $db) use ($lr, $status, $comment, $tid) {
            $r = $db->updateOne('leaveRequests', ['_id' => $lr['_id'], 'tenantId' => $tid, 'status' => 'pending'], ['$set' => [
                'status' => $status, 'review' => ['by' => TenantContext::userId(), 'byName' => TenantContext::user()['name'] ?? null, 'at' => Database::now(), 'comment' => $comment],
                'updatedAt' => Database::now()]]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('This request has already been decided or cancelled.');
            }
            ActivityLogger::log("leave.$status", "Leave of {$lr['employeeName']} ({$lr['days']} day(s) {$lr['leaveTypeName']}) $status", 'leave', $lr['_id']);
            Notifier::toEmployee($lr['employeeId'], 'leave_' . $status, 'Leave request ' . $status,
                "Your {$lr['leaveTypeName']} request starting " . $lr['startDate']->toDateTime()->format('d M Y') . " was $status" . ($comment ? ": $comment" : '.'), '/me/leave');
        });
    }

    // ================================================================ payroll

    /** Build a draft payroll run for a month from current salaries and approved unpaid leave. */
    public static function generatePayroll(int $year, int $month): ObjectId
    {
        $tid = TenantContext::requireTenantId();
        $db = self::db();
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
        if ($first > date('Y-m-d')) {
            throw ValidationException::field('month', 'Payroll cannot be run for a future month.');
        }
        $workingDays = (int)TenantContext::setting('workingDaysPerMonth', 26);
        $taxRate = (float)TenantContext::setting('payrollTaxRate', 0);

        $employees = $db->aggregate('employees', [
            ['$match' => ['tenantId' => $tid, 'hireDate' => ['$lte' => Database::day($last)],
                          '$or' => [['status' => ['$ne' => 'terminated']], ['terminationDate' => ['$gte' => Database::day($first)]]]]],
            ['$lookup' => ['from' => 'departments', 'localField' => 'departmentId', 'foreignField' => '_id', 'as' => 'd', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$sort' => ['code' => 1]],
        ]);
        if (!$employees) {
            throw ValidationException::field('month', 'There are no employees to pay for this month.');
        }

        // approved leave of UNPAID types overlapping the month, per employee (working days inside the month)
        $unpaidTypes = array_values(array_map(fn($l) => new ObjectId($l['id']), array_filter(TenantContext::tenant()['settings']['leaveTypes'], fn($l) => !$l['isPaid'])));
        $unpaid = [];
        if ($unpaidTypes) {
            foreach ($db->find('leaveRequests', ['tenantId' => $tid, 'status' => 'approved', 'leaveTypeId' => ['$in' => $unpaidTypes],
                'startDate' => ['$lte' => Database::day($last)], 'endDate' => ['$gte' => Database::day($first)]]) as $lr) {
                $s = max($first, $lr['startDate']->toDateTime()->format('Y-m-d'));
                $e = min($last, $lr['endDate']->toDateTime()->format('Y-m-d'));
                $unpaid[(string)$lr['employeeId']] = ($unpaid[(string)$lr['employeeId']] ?? 0) + self::workingDays($s, $e);
            }
        }

        $slips = [];
        $tg = $tded = $tnet = 0;
        foreach ($employees as $e) {
            $basic = Database::cents($e['salary']['basic']);
            $allow = Database::cents($e['salary']['allowances']);
            $other = Database::cents($e['salary']['deductions']);
            $days = min($workingDays, $unpaid[(string)$e['_id']] ?? 0);
            $gross = $basic + $allow;
            $leaveDed = (int)round($basic / $workingDays * $days);
            $tax = (int)round($gross * $taxRate / 100);
            $net = $gross - $other - $leaveDed - $tax;
            if ($net < 0) {                                            // deductions can never exceed pay
                $leaveDed = max(0, $leaveDed + $net);
                $net = $gross - $other - $leaveDed - $tax;
            }
            if ($net < 0) {
                throw ValidationException::field('month', "Deductions exceed the pay of {$e['code']}; correct the salary first.");
            }
            $tg += $gross;
            $tded += $other + $leaveDed + $tax;
            $tnet += $net;
            $slips[] = ['employeeId' => $e['_id'], 'employeeCode' => $e['code'], 'employeeName' => $e['firstName'] . ' ' . $e['lastName'],
                'department' => $e['d'][0]['name'] ?? null, 'designation' => $e['designation'] ?? null,
                'basic' => Database::money($basic), 'allowances' => Database::money($allow), 'deductions' => Database::money($other),
                'workingDays' => $workingDays, 'paidDays' => $workingDays - $days, 'unpaidLeaveDays' => $days,
                'leaveDeduction' => Database::money($leaveDed), 'tax' => Database::money($tax), 'gross' => Database::money($gross), 'net' => Database::money($net)];
        }
        try {
            $id = $db->insertOne('payrollRuns', ['tenantId' => $tid, 'period' => ['year' => $year, 'month' => $month], 'status' => 'draft',
                'totals' => ['gross' => Database::money($tg), 'deductions' => Database::money($tded), 'net' => Database::money($tnet)],
                'payslips' => $slips, 'journalEntryId' => null, 'paymentJournalEntryId' => null, 'processedBy' => TenantContext::userId(),
                'approvedBy' => null, 'approvedAt' => null, 'paidAt' => null, 'createdAt' => Database::now()]);
        } catch (\App\Core\DbException $ex) {
            if ($ex->isDuplicate()) {
                throw ValidationException::field('month', 'A payroll run for this month already exists.');
            }
            throw $ex;
        }
        ActivityLogger::log('payroll.generated', sprintf('Payroll %04d-%02d calculated for %d employees (net %s)', $year, $month, count($slips), number_format($tnet / 100, 2)), 'payroll', $id);
        return $id;
    }

    /** draft → approved: accrual journal (expense vs payables). */
    public static function approvePayroll(array $run): void
    {
        $db = self::db();
        $db->transaction(function (Database $db) use ($run) {
            $gross = $leave = $tax = $other = $net = 0;
            foreach ($run['payslips'] as $s) {
                $gross += Database::cents($s['gross']);
                $leave += Database::cents($s['leaveDeduction']);
                $tax += Database::cents($s['tax']);
                $other += Database::cents($s['deductions']);
                $net += Database::cents($s['net']);
            }
            $period = sprintf('%04d-%02d', $run['period']['year'], $run['period']['month']);
            $last = (new DateTimeImmutable("$period-01"))->modify('last day of this month')->format('Y-m-d');
            $je = Ledger::post(Database::date(min($last, date('Y-m-d')) . ' 12:00:00'), "Payroll $period", 'payroll', [
                ['SALARY_EXPENSE', $gross - $leave, 0], ['SALARY_PAYABLE', 0, $net], ['PAYROLL_TAX', 0, $tax], ['PAYROLL_DEDUCTIONS', 0, $other],
            ], ['id' => $run['_id'], 'number' => "PAYROLL-$period"]);
            $r = $db->updateOne('payrollRuns', ['_id' => $run['_id'], 'tenantId' => $run['tenantId'], 'status' => 'draft'], ['$set' => [
                'status' => 'approved', 'journalEntryId' => $je, 'approvedBy' => TenantContext::userId(), 'approvedAt' => Database::now(), 'updatedAt' => Database::now()]]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('This payroll run is no longer a draft.');
            }
            ActivityLogger::log('payroll.approved', "Payroll $period approved and posted (net " . number_format($net / 100, 2) . ')', 'payroll', $run['_id']);
        });
    }

    /** approved → paid: salaries paid from the bank; employees are notified. */
    public static function payPayroll(array $run, string $date): void
    {
        $db = self::db();
        $net = Database::cents($run['totals']['net']);
        $period = sprintf('%04d-%02d', $run['period']['year'], $run['period']['month']);
        $db->transaction(function (Database $db) use ($run, $net, $period, $date) {
            $je = Ledger::post(Database::date("$date 12:00:00"), "Salaries paid $period", 'payroll_payment',
                [['SALARY_PAYABLE', $net, 0], ['BANK', 0, $net]], ['id' => $run['_id'], 'number' => "PAYROLL-$period"]);
            $r = $db->updateOne('payrollRuns', ['_id' => $run['_id'], 'tenantId' => $run['tenantId'], 'status' => 'approved'], ['$set' => [
                'status' => 'paid', 'paymentJournalEntryId' => $je, 'paidAt' => Database::date("$date 12:00:00"), 'updatedAt' => Database::now()]]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('Only an approved payroll run can be paid.');
            }
            ActivityLogger::log('payroll.paid', "Salaries for $period paid (" . number_format($net / 100, 2) . ')', 'payroll', $run['_id']);
            foreach ($run['payslips'] as $s) {
                Notifier::toEmployee($s['employeeId'], 'payslip', "Payslip $period", 'Your salary of ' . number_format(Database::cents($s['net']) / 100, 2) . " for $period has been paid.", '/me/payslips');
            }
        });
    }
}
