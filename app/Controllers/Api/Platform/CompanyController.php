<?php
declare(strict_types=1);

namespace App\Controllers\Api\Platform;

use App\Core\Database;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\Platform\CompanyService;

/** /api/platform/companies — company lifecycle (super administrators only). */
final class CompanyController
{
    public function index(Request $req): Response
    {
        $q = new ListQuery($req->query(), [
            'name' => 'name', 'code' => 'slug', 'status' => 'status', 'plan' => 'subscription.planName', 'created' => 'createdAt',
        ], 'created');
        $match = [];
        if ($q->search !== '') {
            $rx = Database::contains($q->search);
            $match['$or'] = [['name' => $rx], ['slug' => $rx], ['email' => $rx]];
        }
        if (($s = $q->filter('status')) && in_array($s, ['pending', 'active', 'suspended', 'rejected'], true)) {
            $match['status'] = $s;
        }
        if ($p = $q->filter('plan')) {
            $match['subscription.planCode'] = $p;
        }
        $r = $q->aggregate('tenants', $match, [
            ['$project' => ['name' => 1, 'slug' => 1, 'email' => 1, 'status' => 1, 'statusReason' => 1, 'createdAt' => 1,
                            'country' => '$address.country', 'plan' => '$subscription.planName', 'planCode' => '$subscription.planCode']],
        ]);
        return Response::json($r['data'], null, 200, $r['meta']);
    }

    public function show(Request $req): Response
    {
        return Response::json((new CompanyService())->detail((string)$req->param('id')));
    }

    /** POST /companies/{id}/approve|reject|suspend|reactivate */
    public function transition(Request $req): Response
    {
        $action = (string)$req->param('action');
        $d = Validator::make($req->body(), ['reason' => 'nullable|string|max:255']);
        $t = (new CompanyService())->transition((string)$req->param('id'), $action, $d['reason'] ?? null);
        return Response::json($t, match ($action) {
            'approve' => 'Company approved. The owner has been notified by e-mail.',
            'reject' => 'Registration rejected. The owner has been notified.',
            'suspend' => 'Company suspended. Its users were signed out.',
            default => 'Company reactivated.',
        });
    }

    public function changePlan(Request $req): Response
    {
        $d = Validator::make($req->body(), ['plan' => 'required|string|max:30']);
        return Response::json((new CompanyService())->changePlan((string)$req->param('id'), $d['plan']), 'Plan changed.');
    }

    public function destroy(Request $req): Response
    {
        (new CompanyService())->delete((string)$req->param('id'));
        return Response::json(null, 'Company deleted.');
    }
}
