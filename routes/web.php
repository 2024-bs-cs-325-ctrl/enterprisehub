<?php
declare(strict_types=1);

use App\Controllers\Web\AuthPageController;
use App\Controllers\Web\DashboardController;
use App\Controllers\Web\ErpPageController;
use App\Controllers\Web\PlatformController;
use App\Core\Router;

/** Page routes (server-rendered shells; data is loaded through /api). */
return static function (Router $r): void {
    // public
    $r->get('/', [AuthPageController::class, 'landing']);
    $r->get('/reset-password', [AuthPageController::class, 'reset']);

    $r->group(['middleware' => ['guest']], function (Router $r) {
        $r->get('/register', [AuthPageController::class, 'register']);
        $r->get('/login', [AuthPageController::class, 'login']);
        $r->get('/forgot-password', [AuthPageController::class, 'forgot']);
        $r->get('/platform/login', [AuthPageController::class, 'platformLogin']);
    });

    // company workspace (tenant users)
    $r->group(['middleware' => ['auth']], function (Router $r) {
        $r->get('/dashboard', [DashboardController::class, 'index']);
        ErpPageController::register($r);          // Phases 6–11: module pages + printable documents
    });

    // platform administration (super administrators)
    $r->group(['middleware' => ['platform']], function (Router $r) {
        $r->get('/platform', [PlatformController::class, 'index']);
        $r->get('/platform/companies', [PlatformController::class, 'companies']);
        $r->get('/platform/companies/{id}', [PlatformController::class, 'company']);
        $r->get('/platform/plans', [PlatformController::class, 'plans']);
        $r->get('/platform/users', [PlatformController::class, 'users']);
        $r->get('/platform/activity', [PlatformController::class, 'activity']);
        $r->get('/platform/backups', [PlatformController::class, 'backups']);
        $r->get('/platform/backups/{id}/download', [PlatformController::class, 'downloadBackup']);
    });
};
