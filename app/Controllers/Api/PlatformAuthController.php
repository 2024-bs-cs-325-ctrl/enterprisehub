<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\Validator;
use App\Services\AuthService;

/** Super-administrator sign-in / sign-out. */
final class PlatformAuthController
{
    /** POST /api/platform/auth/login */
    public function login(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'email'    => 'required|email|max:150',
            'password' => 'required|string|max:255',
        ]);
        $redirect = (new AuthService())->loginPlatform($d['email'], $req->body()['password'], $req);
        return Response::json(['redirect' => url($redirect), 'csrf_token' => csrf_token()], 'Signed in successfully.');
    }

    /** POST /api/platform/auth/logout */
    public function logout(Request $req): Response
    {
        (new AuthService())->logout();
        return Response::json(['redirect' => url('/platform/login')], 'You have been signed out.');
    }

    /** GET /api/platform/auth/me */
    public function me(Request $req): Response
    {
        return Response::json(['admin' => TenantContext::admin()]);
    }
}
