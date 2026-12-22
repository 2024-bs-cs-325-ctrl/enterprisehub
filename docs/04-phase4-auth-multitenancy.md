# EnterpriseHub — Phase 4: Core Framework, Authentication & Multi-Tenancy

URL: **http://localhost/enterprisehub/** (Apache document root junction `C:\xamppp\htdocs\enterprisehub → adbms\public`)

## Files

| Area | Files |
|---|---|
| Bootstrap & config | `app/bootstrap.php`, `app/Config/config.php`, `app/Config/navigation.php`, `app/Helpers/functions.php` |
| Core | `app/Core/` — `Database` (PDO, strict mode, savepoint transactions, `call()` for procedures, error classification), `Router`, `Request`, `Response`, `Session`, `Csrf`, `Validator`, `View`, `TenantContext`, `Mailer`, `Logger`, `ErrorHandler`, `HttpException`, `ValidationException` |
| Middleware | `app/Middleware/` — `Authenticate`, `AuthenticatePlatform`, `RedirectIfAuthenticated`, `VerifyCsrf`, `RequirePermission`, `Registry` |
| Data access | `app/Models/TenantScopedRepository.php` (automatic tenant filter, pagination, search, sort whitelists) |
| Services | `AuthService`, `RegistrationService`, `PasswordResetService`, `ActivityLogger` |
| Controllers | `Api/AuthController`, `Api/PlatformAuthController`, `Web/AuthPageController`, `Web/DashboardController`, `Web/PlatformController` |
| Routes | `routes/web.php`, `routes/api.php` |
| Views | layouts `public`, `auth`, `app`, `error`; pages landing, login, register, forgot, reset, platform-login, dashboard, platform overview, errors 403/404/500 |
| Front end | `public/index.php`, `public/.htaccess`, `public/assets/css/app.css`, `public/assets/js/app.js`, `public/assets/js/pages/auth.js`, local Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Chart.js 4.4.4 |
| Database | `database/procedures.sql` (`sp_provision_tenant`, `sp_register_tenant`), `database/seed.sql` (plans, 35 permissions, super admin) |
| Tests | `tests/api/HttpClient.php`, `tests/api/auth_tenancy_test.php` |

## Features
- Front controller + router with route groups and middleware pipeline; only `public/` is web-reachable.
- **Company registration** → `sp_register_tenant` (one transaction): tenant (pending), subscription, provisioning (settings, 7 roles, 76 role-permission grants, 29-account chart of accounts, 4 leave types, default department and warehouse), owner user with Company Admin role.
- **Sign-in** with company code + e-mail + password; super-administrator sign-in on a separate identity store.
- **Forgot / reset password**: hashed single-use tokens, 30-minute expiry, no account enumeration, e-mails written to `storage/mail/*.eml`.
- **RBAC**: permissions reloaded on every request; `perm:` route middleware; sidebar filtered by permission.
- **Tenant context** only from the session; company status checked on every request (suspension is immediate).
- **Security**: CSRF on every state-changing call (including login), bcrypt hashing with rehash, brute-force lockout (5 per account / 30 per IP per 15 min), session fixation protection, HttpOnly + SameSite=Strict cookies, idle/absolute timeouts, CSP and security headers, output escaping, generic error messages with server-side logs.

## Default credentials
| Who | Where | Credentials |
|---|---|---|
| Super administrator | /platform/login | `admin@enterprisehub.local` / `Admin@12345` (change after first sign-in) |

## Tests
`tests/api/auth_tenancy_test.php` — **52 / 52 passed** (through Apache with independent cookie sessions; test companies are deleted afterwards).
`tests/sql/schema_constraints_test.php` — **43 / 43 passed**.

Covered: registration validation and provisioning, login before approval, wrong password, SQL-injection payloads, cross-company code/e-mail, case-insensitive login, session regeneration, cookie flags, security headers, own-company-only dashboard, forged `tenant_id` ignored, platform/tenant area separation, Employee role permissions, immediate role revocation, CSRF missing/forged/foreign token, super-admin sign-in, XSS escaping, brute-force lockout, password-reset flow (enumeration, hashing, invalid/mismatched/reused token), suspension ending sessions, logout, activity log.

## Lessons recorded for the report
- A procedure that runs `START TRANSACTION` implicitly **commits** any transaction already open in the caller. Verified: wrapping `CALL sp_register_tenant` in `START TRANSACTION … ROLLBACK` did *not* roll back. Hence the convention: unit-of-work procedures own their transaction and are never called inside another; helper procedures never start one.
- XAMPP's MariaDB runs with a non-strict global `sql_mode`; the application sets strict mode per connection.
- Apache turns the non-standard status 419 into 500, so CSRF failures use 403.
