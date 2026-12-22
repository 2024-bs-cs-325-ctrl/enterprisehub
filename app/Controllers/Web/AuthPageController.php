<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\PlanCatalog;

/** Public pages: landing, registration, sign-in, password recovery. */
final class AuthPageController
{
    public function landing(Request $req): Response
    {
        $plans = PlanCatalog::active();
        return View::page('public/landing', ['title' => 'Multi-tenant ERP for growing companies', 'plans' => $plans], 'public');
    }

    public function register(Request $req): Response
    {
        $plans = PlanCatalog::active();
        $selected = (string)$req->query('plan', $plans[0]['code'] ?? '');
        return View::page('auth/register', ['title' => 'Register your company', 'plans' => $plans, 'selected' => $selected], 'auth');
    }

    public function login(Request $req): Response
    {
        $notice = match (true) {
            $req->query('registered') !== null => 'Registration received. You can sign in once the platform administrator approves your company.',
            $req->query('reset') !== null      => 'Your password has been changed. Please sign in.',
            $req->query('expired') !== null    => 'Your session expired. Please sign in again.',
            default => null,
        };
        return View::page('auth/login', ['title' => 'Sign in', 'notice' => $notice], 'auth');
    }

    public function forgot(Request $req): Response
    {
        return View::page('auth/forgot', ['title' => 'Forgot password'], 'auth');
    }

    public function reset(Request $req): Response
    {
        $token = (string)$req->query('token', '');
        return View::page('auth/reset', ['title' => 'Choose a new password', 'token' => $token], 'auth');
    }

    public function platformLogin(Request $req): Response
    {
        return View::page('auth/platform-login', ['title' => 'Platform administration'], 'auth');
    }
}
