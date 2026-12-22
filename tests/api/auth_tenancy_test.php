<?php
declare(strict_types=1);

/**
 * EnterpriseHub — authentication & multi-tenancy integration tests (real HTTP
 * requests and sessions against the MongoDB-backed application).
 * Authentication, registration, tenant isolation, RBAC, CSRF, brute-force
 * protection, password reset, suspension, XSS escaping, session security,
 * NoSQL operator injection.
 *
 *   php tests/api/auth_tenancy_test.php [base-url]
 * Set-up/clean-up steps use the application's own Database class (MongoDB).
 *
 * Test companies are removed at the end.
 */

require __DIR__ . '/HttpClient.php';
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\Database;

$base = $argv[1] ?? 'http://localhost/enterprisehub';
$db = Database::instance();
$mailDir = dirname(__DIR__, 2) . '/storage/mail';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void
{
    global $results;
    $results[] = [$ok ? 'PASS' : 'FAIL', $name, $detail];
}
function status(array $r): string { return $r['status'] . ' ' . ($r['json']['message'] ?? ''); }

$run = substr(bin2hex(random_bytes(3)), 0, 6);
$A = ['company_name' => "Alpha Traders $run", 'company_code' => "alpha-$run", 'company_email' => "info@alpha$run.test",
      'country' => 'Pakistan', 'plan' => 'standard', 'owner_name' => 'Ayesha Alpha', 'owner_email' => "ayesha@alpha$run.test",
      'password' => 'Alpha12345', 'password_confirmation' => 'Alpha12345'];
$B = ['company_name' => "<script>alert(1)</script> Beta $run", 'company_code' => "beta-$run", 'company_email' => "info@beta$run.test",
      'country' => 'UAE', 'plan' => 'free', 'owner_name' => 'Bilal Beta', 'owner_email' => "bilal@beta$run.test",
      'password' => 'Beta123456', 'password_confirmation' => 'Beta123456'];

$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);

// ============================================================ registration
$guest = new HttpClient($base);
$r = $guest->get('/api/plans');
check('Public plans endpoint', $r['status'] === 200 && count($r['json']['data']) >= 4, status($r));

$r = $guest->request('POST', '/api/auth/register', $A, false);
check('Register WITHOUT CSRF token is rejected (403)', $r['status'] === 403 && str_contains($r['json']['message'] ?? '', 'security token'), status($r));

$guest->page('/register');
$r = $guest->post('/api/auth/register', []);
check('Register with empty form → 422 with field errors', $r['status'] === 422 && isset($r['json']['errors']['company_name'], $r['json']['errors']['password']), status($r));

$r = $guest->post('/api/auth/register', ['password' => 'short', 'password_confirmation' => 'short'] + $A);
check('Weak password rejected', $r['status'] === 422 && isset($r['json']['errors']['password']), status($r));

$r = $guest->post('/api/auth/register', ['company_code' => 'Bad Code!'] + $A);
check('Invalid company code format rejected', $r['status'] === 422 && isset($r['json']['errors']['company_code']), status($r));

$r = $guest->post('/api/auth/register', $A);
check('Register company A (one multi-document transaction)', $r['status'] === 201, status($r));
$tidA = (string)($r['json']['data']['tenant_id'] ?? '');
$oidA = Database::id($tidA);

$r = $guest->post('/api/auth/register', $B);
check('Register company B', $r['status'] === 201, status($r));
$tidB = (string)($r['json']['data']['tenant_id'] ?? '');
$oidB = Database::id($tidB);

$r = $guest->post('/api/auth/register', ['company_name' => 'Copy'] + $A);
check('Duplicate company code rejected', $r['status'] === 422 && isset($r['json']['errors']['company_code']), status($r));

$prov = ['roles' => $db->count('roles', ['tenantId' => $oidA]), 'accts' => $db->count('accounts', ['tenantId' => $oidA]),
         'st' => $db->findOne('tenants', ['_id' => $oidA])['status'] ?? null, 'owner' => $db->findOne('users', ['tenantId' => $oidA])['isOwner'] ?? null,
         'tenantsWithCode' => $db->count('tenants', ['slug' => $A['company_code']])];
check('Provisioning: 7 roles, 29 accounts, status pending, owner flag', $prov['roles'] === 7 && $prov['accts'] === 29 && $prov['st'] === 'pending' && $prov['owner'] === true,
    json_encode($prov));
check('Rejected duplicate registration left no second company behind', $prov['tenantsWithCode'] === 1, json_encode($prov));

// ============================================================ login before approval
$a = new HttpClient($base);
$a->page('/login');
$r = $a->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => $A['owner_email'], 'password' => $A['password']]);
check('Login before approval → 403 awaiting approval', $r['status'] === 403 && str_contains($r['json']['message'], 'awaiting approval'), status($r));

$db->updateMany('tenants', ['_id' => ['$in' => [$oidA, $oidB]]], ['$set' => ['status' => 'active', 'approvedAt' => Database::now()]]);   // approval via the UI is covered by platform_test.php

// ============================================================ login
$r = $a->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => $A['owner_email'], 'password' => 'WrongPass1']);
check('Wrong password → 401 generic message', $r['status'] === 401 && $r['json']['message'] === 'Invalid company code, e-mail or password.', status($r));

$r = $a->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => "x' OR '1'='1", 'password' => 'x']);
check('SQL injection in e-mail → rejected by validation (422)', $r['status'] === 422, status($r));

$r = $a->post('/api/auth/login', ['company_code' => "' OR 1=1 -- ", 'email' => $A['owner_email'], 'password' => "' OR '1'='1"]);
check('Injection-style strings in company code/password → 401 (values are data, never query syntax)', $r['status'] === 401, status($r));

$r = $a->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => ['$ne' => null], 'password' => ['$ne' => null]]);
check('NoSQL operator injection ({"$ne": null} as e-mail/password) → 422', $r['status'] === 422, status($r));
$r = $a->post('/api/auth/login', ['company_code' => ['$gt' => ''], 'email' => $A['owner_email'], 'password' => $A['password']]);
check('NoSQL operator injection in company code → 422', $r['status'] === 422, status($r));

$r = $a->post('/api/auth/login', ['company_code' => $B['company_code'], 'email' => $A['owner_email'], 'password' => $A['password']]);
check('Valid user of A with company code of B → 401', $r['status'] === 401, status($r));

$sidBefore = $a->sessionId();
$r = $a->post('/api/auth/login', ['company_code' => strtoupper($A['company_code']), 'email' => strtoupper($A['owner_email']), 'password' => $A['password']]);
check('Login company A (code/e-mail case-insensitive)', $r['status'] === 200 && str_ends_with($r['json']['data']['redirect'], '/dashboard'), status($r));
$setCookie = implode(' ', $r['headers']['set-cookie'] ?? []);
check('Session id regenerated on login (fixation protection)', $sidBefore !== null && $a->sessionId() !== $sidBefore, '');
check('Session cookie is HttpOnly + SameSite=Strict', stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Strict') !== false, $setCookie);

$me = $a->get('/api/auth/me');
$permsA = $me['json']['data']['permissions'] ?? [];
check('A: /api/auth/me returns company A and Company Admin role',
    ($me['json']['data']['company']['code'] ?? '') === $A['company_code'] && in_array('Company Admin', $me['json']['data']['roles'] ?? [], true), status($me));
check('A: Company Admin holds all 35 permissions', count($permsA) === 35, (string)count($permsA));

$dash = $a->request('GET', '/dashboard', null, false, ['Accept: text/html']);
check('A: dashboard shows own company', $dash['status'] === 200 && str_contains($dash['body'], "Alpha Traders $run"), (string)$dash['status']);
check('A: dashboard never shows company B', !str_contains($dash['body'], "Beta $run"), '');
$hdr = $dash['headers'];
check('Security headers (CSP, X-Frame-Options, nosniff)', isset($hdr['content-security-policy'], $hdr['x-frame-options'], $hdr['x-content-type-options']), '');

// ============================================================ tenant isolation
$b = new HttpClient($base);
$b->page('/login');
$r = $b->post('/api/auth/login', ['company_code' => $B['company_code'], 'email' => $B['owner_email'], 'password' => $B['password']]);
check('Login company B (separate session)', $r['status'] === 200, status($r));

$r = $b->request('GET', "/api/auth/me?tenant_id=$tidA&tenantId=$tidA", null, true, ['X-Tenant-Id: ' . $tidA]);
check('B: forged tenantId in query/header is ignored (still company B)', ($r['json']['data']['company']['id'] ?? '') === $tidB, json_encode($r['json']['data']['company'] ?? null));

$me = $a->get('/api/auth/me');
check('A: still company A while B is signed in elsewhere', ($me['json']['data']['company']['id'] ?? '') === $tidA, '');

// ============================================================ RBAC / area separation
$r = $a->get('/api/platform/auth/me');
check('Tenant admin cannot use platform API (403)', $r['status'] === 403, status($r));
$r = $a->request('GET', '/platform', null, false, ['Accept: text/html']);
check('Tenant admin cannot open platform pages (403)', $r['status'] === 403, (string)$r['status']);

// a user holding only the Employee role
$employeeRole = $db->findOne('roles', ['tenantId' => $oidA, 'name' => 'Employee']);
$eveId = $db->insertOne('users', ['tenantId' => $oidA, 'name' => 'Eve Employee', 'email' => "eve@alpha$run.test",
    'passwordHash' => password_hash('Eve1234567', PASSWORD_DEFAULT), 'phone' => null, 'isOwner' => false, 'status' => 'active',
    'roleIds' => [$employeeRole['_id']], 'employeeId' => null, 'createdAt' => Database::now()]);
$e = new HttpClient($base);
$e->page('/login');
$e->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => "eve@alpha$run.test", 'password' => 'Eve1234567']);
$me = $e->get('/api/auth/me');
check('Employee role has only self-service permissions', ($me['json']['data']['permissions'] ?? null) === ['procurement.request'], json_encode($me['json']['data']['permissions'] ?? null));

// revoke immediately takes effect (permissions reloaded per request)
$db->updateOne('users', ['_id' => $eveId, 'tenantId' => $oidA], ['$set' => ['roleIds' => []]]);
$me = $e->get('/api/auth/me');
check('Role removal takes effect on the next request', ($me['json']['data']['permissions'] ?? ['x']) === [], json_encode($me['json']['data']['permissions'] ?? null));

// ============================================================ CSRF on authenticated calls
$r = $a->request('POST', '/api/auth/logout', [], false);
check('Logout without CSRF token → 403', $r['status'] === 403 && str_contains($r['json']['message'] ?? '', 'security token'), status($r));
$r = $a->request('POST', '/api/auth/logout', [], false, ['X-CSRF-Token: ' . str_repeat('0', 64)]);
check('Logout with forged CSRF token → 403', $r['status'] === 403 && str_contains($r['json']['message'] ?? '', 'security token'), status($r));
$r = $a->request('POST', '/api/auth/logout', [], false, ['X-CSRF-Token: ' . $b->csrf]);
check('CSRF token of another session is rejected', $r['status'] === 403 && str_contains($r['json']['message'] ?? '', 'security token'), status($r));

// ============================================================ platform admin
$p = new HttpClient($base);
$p->page('/platform/login');
$r = $p->post('/api/platform/auth/login', ['email' => 'admin@enterprisehub.local', 'password' => 'wrong-password']);
check('Platform login wrong password → 401', $r['status'] === 401, status($r));
$r = $p->post('/api/platform/auth/login', ['email' => 'admin@enterprisehub.local', 'password' => 'Admin@12345']);
check('Platform login (super administrator)', $r['status'] === 200, status($r));
$r = $p->get("/api/platform/companies?search=$run");
$codes = array_column($r['json']['data'] ?? [], 'slug');
check('Platform company list shows both companies', $r['status'] === 200 && in_array("alpha-$run", $codes, true) && in_array("beta-$run", $codes, true), status($r));
$pp = $p->request('GET', "/platform/companies/$tidB", null, false, ['Accept: text/html']);
check('XSS: company name with <script> is escaped on output', $pp['status'] === 200 && !str_contains($pp['body'], '<script>alert(1)</script>') && str_contains($pp['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'), (string)$pp['status']);
$r = $p->get('/api/auth/me');
check('Platform admin is not a tenant user (/api/auth/me → 401)', $r['status'] === 401, status($r));

// ============================================================ brute force
$t = new HttpClient($base);
$t->page('/login');
for ($i = 0; $i < 5; $i++) {
    $t->post('/api/auth/login', ['company_code' => $B['company_code'], 'email' => $B['owner_email'], 'password' => "Wrong$i"]);
}
$r = $t->post('/api/auth/login', ['company_code' => $B['company_code'], 'email' => $B['owner_email'], 'password' => $B['password']]);
check('Account locked after 5 failures (even correct password → 429)', $r['status'] === 429, status($r));

// ============================================================ password reset
$mailsBefore = glob("$mailDir/*.eml") ?: [];
$f = new HttpClient($base);
$f->page('/forgot-password');
$r1 = $f->post('/api/auth/forgot-password', ['company_code' => $A['company_code'], 'email' => 'nobody@nowhere.test']);
$mailsMid = glob("$mailDir/*.eml") ?: [];
$r2 = $f->post('/api/auth/forgot-password', ['company_code' => $A['company_code'], 'email' => $A['owner_email']]);
$mailsAfter = glob("$mailDir/*.eml") ?: [];
check('Forgot password: same response for unknown and known accounts', $r1['status'] === 200 && $r1['json']['message'] === $r2['json']['message'], '');
check('Forgot password: no e-mail for unknown account, one for known', count($mailsMid) === count($mailsBefore) && count($mailsAfter) === count($mailsBefore) + 1, '');
$newMail = array_values(array_diff($mailsAfter, $mailsBefore))[0] ?? '';
preg_match('/reset-password\?token=([a-f0-9]{64})/', (string)@file_get_contents($newMail), $m);
$token = $m[1] ?? '';
$stored = $db->findOne('passwordResets', ['tenantId' => $oidA], ['sort' => ['createdAt' => -1]])['tokenHash'] ?? null;
check('Reset token stored only as SHA-256 hash', $token !== '' && $stored === hash('sha256', $token) && $stored !== $token, '');

$r = $f->post('/api/auth/reset-password', ['token' => str_repeat('a', 64), 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123']);
check('Reset with invalid token → 400', $r['status'] === 400, status($r));
$r = $f->post('/api/auth/reset-password', ['token' => $token, 'password' => 'NewPass123', 'password_confirmation' => 'Mismatch123']);
check('Reset with mismatched confirmation → 422', $r['status'] === 422, status($r));
$r = $f->post('/api/auth/reset-password', ['token' => $token, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123']);
check('Reset with valid token → 200', $r['status'] === 200, status($r));
$r = $f->post('/api/auth/reset-password', ['token' => $token, 'password' => 'Other12345', 'password_confirmation' => 'Other12345']);
check('Reset token cannot be reused', $r['status'] === 400, status($r));

$n = new HttpClient($base);
$n->page('/login');
$r = $n->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => $A['owner_email'], 'password' => $A['password']]);
check('Old password no longer works', $r['status'] === 401, status($r));
$r = $n->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => $A['owner_email'], 'password' => 'NewPass123']);
check('New password works', $r['status'] === 200, status($r));

// ============================================================ suspension takes effect immediately
$db->updateOne('tenants', ['_id' => $oidA], ['$set' => ['status' => 'suspended', 'statusReason' => 'Test suspension']]);
$r = $n->get('/api/auth/me');
check('Suspending a company ends its open sessions (401)', $r['status'] === 401, status($r));
$n->page('/login');
$r = $n->post('/api/auth/login', ['company_code' => $A['company_code'], 'email' => $A['owner_email'], 'password' => 'NewPass123']);
check('Suspended company cannot sign in (403 with reason)', $r['status'] === 403 && str_contains($r['json']['message'], 'Test suspension'), status($r));
$db->updateOne('tenants', ['_id' => $oidA], ['$set' => ['status' => 'active', 'statusReason' => null]]);

// ============================================================ logout
$r = $b->post('/api/auth/logout');
check('Logout', $r['status'] === 200, status($r));
$r = $b->get('/api/auth/me');
check('After logout the session is gone (401)', $r['status'] === 401, status($r));

// ============================================================ activity log
$acts = array_column($db->aggregate('activityLogs', [['$match' => ['tenantId' => $oidA]], ['$group' => ['_id' => '$action', 'n' => ['$sum' => 1]]]]), 'n', '_id');
check('Activity log records registration, logins, failures, reset', isset($acts['tenant.registered'], $acts['auth.login'], $acts['auth.failed'], $acts['auth.password_reset']), json_encode($acts));

// ============================================================ clean-up
$ids = array_values(array_filter([$oidA, $oidB]));
foreach ($db->collectionNames() as $coll) {
    $db->deleteMany($coll, ['tenantId' => ['$in' => $ids]]);
}
$db->deleteMany('tenants', ['_id' => ['$in' => $ids]]);
foreach ($ids as $id) {
    $db->deleteMany('counters', ['_id' => new MongoDB\BSON\Regex('^' . $id . ':')]);
}
$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);
foreach (array_diff($mailsAfter, $mailsBefore) as $mf) { @unlink($mf); }

// ============================================================ report
$w = max(array_map(fn($r) => mb_strlen($r[1]), $results));
$fails = 0;
foreach ($results as $i => [$st, $name, $detail]) {
    if ($st === 'FAIL') { $fails++; }
    printf("%2d. [%s] %s  %s\n", $i + 1, $st, str_pad($name, $w), $st === 'FAIL' ? $detail : '');
}
printf("\n%d passed, %d failed, %d total\n", count($results) - $fails, $fails, count($results));
exit($fails ? 1 : 0);
