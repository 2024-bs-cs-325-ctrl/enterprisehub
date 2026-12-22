<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\View;
use App\Services\Platform\BackupService;
use App\Services\Platform\CompanyService;
use App\Services\PlanCatalog;

/**
 * Super-administrator pages. Pages are server-rendered shells; their data is
 * loaded from /api/platform/* by the page scripts (assets/js/platform/*).
 */
final class PlatformController
{
    public function index(Request $req): Response
    {
        return View::page('platform/index', ['title' => 'Platform overview', 'admin' => TenantContext::admin(),
            'scripts' => ['table.js', 'platform/overview.js'], 'charts' => true]);
    }

    public function companies(Request $req): Response
    {
        return View::page('platform/companies', ['title' => 'Companies', 'plans' => PlanCatalog::active(),
            'status' => (string)$req->query('status', ''), 'scripts' => ['table.js', 'platform/companies.js']]);
    }

    public function company(Request $req): Response
    {
        $detail = (new CompanyService())->detail((string)$req->param('id'));      // 404 for unknown ids
        return View::page('platform/company', ['title' => $detail['company']['name'], 'd' => $detail, 'plans' => PlanCatalog::active(),
            'scripts' => ['platform/company.js']]);
    }

    public function plans(Request $req): Response
    {
        return View::page('platform/plans', ['title' => 'Subscription plans', 'scripts' => ['table.js', 'platform/plans.js']]);
    }

    public function users(Request $req): Response
    {
        return View::page('platform/users', ['title' => 'Users', 'companies' => $this->companyOptions(),
            'company' => (string)$req->query('company', ''), 'scripts' => ['table.js', 'platform/users.js']]);
    }

    public function activity(Request $req): Response
    {
        return View::page('platform/activity', ['title' => 'Activity log', 'companies' => $this->companyOptions(),
            'scripts' => ['table.js', 'platform/activity.js']]);
    }

    public function backups(Request $req): Response
    {
        return View::page('platform/backups', ['title' => 'Backups', 'companies' => $this->companyOptions(),
            'scripts' => ['table.js', 'platform/backups.js']]);
    }

    /** GET /platform/backups/{id}/download — authenticated download from storage/backups. */
    public function downloadBackup(Request $req): Response
    {
        $f = (new BackupService())->file((string)$req->param('id'));
        $type = str_ends_with($f['name'], '.jsonl.gz') ? 'application/gzip' : 'application/octet-stream';
        return Response::file((string)file_get_contents($f['path']), $type, $f['name']);
    }

    private function companyOptions(): array
    {
        return Database::plain(Database::instance()->find('tenants', [], ['sort' => ['name' => 1], 'projection' => ['name' => 1, 'slug' => 1]]));
    }
}
