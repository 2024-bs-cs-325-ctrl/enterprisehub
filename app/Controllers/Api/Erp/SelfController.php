<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Erp\Hr;

/**
 * Employee self-service (/api/me/*): every signed-in user whose account is
 * linked to an employee record. The employee is always the session's own —
 * never an id from the request — so nobody can read a colleague's payslip.
 */
final class SelfController
{
    use Concerns;

    private function me(): array
    {
        $eid = Database::id(TenantContext::user()['employeeId'] ?? null)
            ?? throw HttpException::conflict('Your user account is not linked to an employee record. Ask HR to link it.');
        return $this->db()->findOne('employees', ['_id' => $eid, 'tenantId' => $this->tid()]) ?? throw HttpException::notFound('Employee record');
    }

    public function summary(Request $req): Response
    {
        $e = $this->me();
        $today = $this->db()->findOne('attendance', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'date' => Database::day(date('Y-m-d'))]);
        return Response::json(self::plain([
            'employee' => ['code' => $e['code'], 'name' => $e['firstName'] . ' ' . $e['lastName'], 'designation' => $e['designation'] ?? null, 'hireDate' => $e['hireDate']],
            'today' => $today, 'leave' => Hr::balances($e, (int)date('Y')),
            'pendingLeave' => $this->db()->count('leaveRequests', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'status' => 'pending']),
        ]));
    }

    // ============================================================== attendance
    public function attendance(Request $req): Response
    {
        $e = $this->me();
        return $this->paged($req, 'attendance', ['date' => 'date'], 'date', 'desc', ['employeeId' => $e['_id']],
            [['$project' => ['date' => 1, 'status' => 1, 'checkIn' => 1, 'checkOut' => 1, 'workedMinutes' => 1, 'remarks' => 1]]]);
    }

    /** Check in now (late after 09:15). The unique index (employee, day) makes a double check-in impossible. */
    public function checkIn(Request $req): Response
    {
        $e = $this->me();
        $now = date('H:i');
        $status = $now > '09:15' ? 'late' : 'present';
        try {
            $this->db()->insertOne('attendance', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'date' => Database::day(date('Y-m-d')),
                'status' => $status, 'checkIn' => $now, 'checkOut' => null, 'workedMinutes' => null, 'remarks' => 'Self check-in',
                'recordedBy' => TenantContext::userId(), 'createdAt' => Database::now()]);
        } catch (\App\Core\DbException $ex) {
            if ($ex->isDuplicate()) {
                throw HttpException::conflict('You have already checked in today.');
            }
            throw $ex;
        }
        ActivityLogger::log('attendance.check_in', "{$e['code']} checked in at $now");
        return Response::json(['checkIn' => $now, 'status' => $status], "Checked in at $now" . ($status === 'late' ? ' (late).' : '.'));
    }

    public function checkOut(Request $req): Response
    {
        $e = $this->me();
        $rec = $this->db()->findOne('attendance', ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'date' => Database::day(date('Y-m-d'))]);
        if (!$rec || !$rec['checkIn']) {
            throw HttpException::conflict('Check in first.');
        }
        if ($rec['checkOut']) {
            throw HttpException::conflict('You have already checked out today.');
        }
        $now = date('H:i');
        if ($now <= $rec['checkIn']) {
            throw HttpException::conflict('Check-out must be after check-in.');
        }
        $mins = ((int)substr($now, 0, 2) * 60 + (int)substr($now, 3)) - ((int)substr($rec['checkIn'], 0, 2) * 60 + (int)substr($rec['checkIn'], 3));
        $this->db()->updateOne('attendance', ['_id' => $rec['_id'], 'tenantId' => $this->tid(), 'checkOut' => null],
            ['$set' => ['checkOut' => $now, 'workedMinutes' => $mins, 'status' => $mins < 240 && $rec['status'] === 'present' ? 'half_day' : $rec['status'], 'updatedAt' => Database::now()]]);
        return Response::json(['checkOut' => $now], "Checked out at $now.");
    }

    // =================================================================== leave
    public function leave(Request $req): Response
    {
        $e = $this->me();
        return $this->paged($req, 'leaveRequests', ['start' => 'startDate'], 'start', 'desc', ['employeeId' => $e['_id']]);
    }

    public function applyLeave(Request $req): Response
    {
        $d = Validator::make($req->body(), ['leave_type_id' => 'required|string|max:24', 'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date', 'reason' => 'required|string|max:500'], ['leave_type_id' => 'leave type']);
        if ($d['start_date'] < date('Y-m-d', strtotime('-30 days'))) {
            throw ValidationException::field('start_date', 'Leave more than 30 days in the past must be recorded by HR.');
        }
        $id = Hr::applyLeave($this->me(), $d);
        return Response::json(['id' => (string)$id], 'Leave request sent for approval.', 201);
    }

    public function cancelLeave(Request $req): Response
    {
        $e = $this->me();
        $id = Database::id($req->param('id')) ?? throw HttpException::notFound('Leave request');
        $r = $this->db()->updateOne('leaveRequests', ['_id' => $id, 'tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'status' => 'pending'],
            ['$set' => ['status' => 'cancelled', 'updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::conflict('Only your own pending requests can be cancelled.');
        }
        ActivityLogger::log('leave.cancelled', "{$e['code']} cancelled a leave request", 'leave', $id);
        return Response::json(null, 'Leave request cancelled.');
    }

    // ================================================================ payslips
    /** Own payslips: $unwind the embedded payslips and keep only this employee's (multikey index payslips.employeeId). */
    public function payslips(Request $req): Response
    {
        $e = $this->me();
        $rows = $this->db()->aggregate('payrollRuns', [
            ['$match' => ['tenantId' => $this->tid(), 'payslips.employeeId' => $e['_id'], 'status' => ['$in' => ['approved', 'paid']]]],
            ['$unwind' => '$payslips'], ['$match' => ['payslips.employeeId' => $e['_id']]],
            ['$sort' => ['period.year' => -1, 'period.month' => -1]],
            ['$project' => ['period' => 1, 'status' => 1, 'paidAt' => 1, 'slip' => '$payslips']],
        ]);
        return Response::json(self::plain($rows));
    }

    // ================================================================= reviews
    public function reviews(Request $req): Response
    {
        $e = $this->me();
        $rows = $this->db()->aggregate('performanceReviews', [
            ['$match' => ['tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'status' => ['$in' => ['submitted', 'acknowledged']]]],
            ['$sort' => ['period.end' => -1]],
            ['$lookup' => ['from' => 'users', 'localField' => 'reviewerId', 'foreignField' => '_id', 'as' => 'r', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$set' => ['reviewer' => ['$first' => '$r.name']]], ['$project' => ['r' => 0]],
        ]);
        return Response::json(self::plain($rows));
    }

    public function acknowledgeReview(Request $req): Response
    {
        $e = $this->me();
        $id = Database::id($req->param('id')) ?? throw HttpException::notFound('Review');
        $r = $this->db()->updateOne('performanceReviews', ['_id' => $id, 'tenantId' => $this->tid(), 'employeeId' => $e['_id'], 'status' => 'submitted'],
            ['$set' => ['status' => 'acknowledged', 'updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::conflict('This review is not waiting for your acknowledgement.');
        }
        return Response::json(null, 'Review acknowledged.');
    }
}
