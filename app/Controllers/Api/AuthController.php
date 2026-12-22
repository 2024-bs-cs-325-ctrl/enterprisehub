<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\Validator;
use App\Services\AuthService;
use App\Services\PasswordResetService;
use App\Services\PlanCatalog;
use App\Services\RegistrationService;

/** Public authentication endpoints (all CSRF-protected, including login). */
final class AuthController
{
    /** POST /api/auth/register */
    public function register(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'company_name'  => 'required|string|max:150',
            'company_code'  => 'required|slug|unique:tenants,slug',
            'company_email' => 'required|email|max:150',
            'phone'         => 'nullable|string|max:30',
            'country'       => 'nullable|string|max:80',
            'plan'          => 'required|string|exists:plans,code',
            'owner_name'    => 'required|string|max:120',
            'owner_email'   => 'required|email|max:150',
            'password'      => 'required|password|confirmed|max:255',
        ], ['company_code' => 'company code', 'owner_email' => 'administrator e-mail', 'owner_name' => 'administrator name']);

        $ids = (new RegistrationService())->register($d);
        return Response::json(['tenant_id' => $ids['tenant_id'], 'redirect' => url('/login?registered=1')],
            'Registration received. You can sign in as soon as the platform administrator approves your company.', 201);
    }

    /** POST /api/auth/login */
    public function login(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'company_code' => 'required|string|max:60',
            'email'        => 'required|email|max:150',
            'password'     => 'required|string|max:255',
        ], ['company_code' => 'company code']);

        $redirect = (new AuthService())->login($d['company_code'], $d['email'], $req->body()['password'], $req);
        return Response::json(['redirect' => url($redirect), 'csrf_token' => csrf_token()], 'Signed in successfully.');
    }

    /** POST /api/auth/logout */
    public function logout(Request $req): Response
    {
        (new AuthService())->logout();
        return Response::json(['redirect' => url('/login')], 'You have been signed out.');
    }

    /** GET /api/auth/me — current user, company and permissions */
    public function me(Request $req): Response
    {
        $t = TenantContext::tenant();
        return Response::json([
            'user'        => array_intersect_key(TenantContext::user(), array_flip(['id', 'name', 'email', 'phone', 'isOwner', 'employeeId', 'lastLoginAt'])),
            'company'     => [
                'id' => $t['id'], 'name' => $t['name'], 'code' => $t['slug'], 'status' => $t['status'],
                'currency' => $t['settings']['currency'] ?? null,
                'plan' => $t['plan']['name'] ?? null,
            ],
            'roles'       => array_column(TenantContext::roles(), 'name'),
            'permissions' => TenantContext::permissions(),
        ]);
    }

    /** POST /api/auth/forgot-password */
    public function forgot(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'company_code' => 'required|string|max:60',
            'email'        => 'required|email|max:150',
        ], ['company_code' => 'company code']);
        (new PasswordResetService())->request($d['company_code'], $d['email']);
        return Response::json(null, 'If an active account matches those details, a password reset link has been sent to its e-mail address.');
    }

    /** POST /api/auth/reset-password */
    public function reset(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'token'    => 'required|string|max:64',
            'password' => 'required|password|confirmed|max:255',
        ]);
        (new PasswordResetService())->reset($d['token'], $d['password']);
        return Response::json(['redirect' => url('/login?reset=1')], 'Your password has been changed. Please sign in.');
    }

    /** GET /api/plans — active subscription plans (public, for registration) */
    public function plans(Request $req): Response
    {
        return Response::json(PlanCatalog::active());
    }
}
