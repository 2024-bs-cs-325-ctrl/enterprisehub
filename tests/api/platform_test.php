<?php
declare(strict_types=1);

/**
 * EnterpriseHub — Phase 5 (super administrator) integration tests, over real
 * HTTP against the MongoDB-backed application.
 * Company lifecycle (approve / reject / suspend / reactivate / delete), plan
 * changes against usage limits, plans CRUD, users across companies, activity
 * log filters, backups (full + one company, authenticated download), access
 * control, CSRF, NoSQL operator injection in list parameters.
 *
 *   php tests/api/platform_test.php [base-url]
 *
 * Test companies, plans, users and backups are removed at the end.
 */

require __DIR__ . '/HttpClient.php';
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\Database;

$base = $argv[1] ?? 'http://localhost/enterprisehub';
$db = Database::instance();
$mailDir = dirname(__DIR__, 2) . '/storage/mail';
$mailsBefore = glob("$mailDir/*.eml") ?: [];

$results = [];
function check(string $name, bool $ok, string $detail = ''): void
{
    global $results;
    $results[] = [$ok ? 'PASS' : 'FAIL', $name, $detail];
}
function status(array $r): string { return $r['status'] . ' ' . ($r['json']['message'] ?? '') . (isset($r['json']['errors']) ? ' ' . json_encode($r['json']['errors']) : ''); }

$run = substr(bin2hex(random_bytes(3)), 0, 6);
$company = fn(string $k, string $plan) => [
    'company_name' => ucfirst($k) . " Co $run", 'company_code' => "$k-$run", 'company_email' => "info@$k$run.test",
    'country' => 'Pakistan', 'plan' => $plan, 'owner_name' => ucfirst($k) . ' Owner', 'owner_email' => "owner@$k$run.test",
    'password' => 'Owner12345', 'password_confirmation' => 'Owner12345'];
$C = $company('gamma', 'standard');
$D = $company('delta', 'free');
$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);

// ------------------------------------------------------------ set-up: two registrations
$g = new HttpClient($base);
$g->page('/register');
$r = $g->post('/api/auth/register', $C);
$tidC = (string)($r['json']['data']['tenant_id'] ?? '');
$r2 = $g->post('/api/auth/register', $D);
$tidD = (string)($r2['json']['data']['tenant_id'] ?? '');
check('Set-up: two companies registered (pending)', $r['status'] === 201 && $r2['status'] === 201, status($r) . ' / ' . status($r2));
$oidC = Database::id($tidC); $oidD = Database::id($tidD);

$login = function (array $X): HttpClient {
    global $base;
    $c = new HttpClient($base);
    $c->page('/login');
    $c->last = $c->post('/api/auth/login', ['company_code' => $X['company_code'], 'email' => $X['owner_email'], 'password' => $X['password']]);
    return $c;
};

// ------------------------------------------------------------ access control
$anon = new HttpClient($base);
$r = $anon->get('/api/platform/companies');
check('Anonymous → /api/platform/companies 401', $r['status'] === 401, status($r));
$r = $anon->request('GET', '/platform/companies', null, false, ['Accept: text/html']);
check('Anonymous → platform page redirects to platform login', $r['status'] === 302 && str_contains(implode('', $r['headers']['location'] ?? []), '/platform/login'), (string)$r['status']);

$t = new HttpClient($base);
$t->page('/login');
$t->post('/api/auth/login', ['company_code' => 'nimbus', 'email' => 'admin@nimbus.test', 'password' => 'Demo@12345']);
foreach (['/api/platform/companies', '/api/platform/stats', '/api/platform/users', '/api/platform/backups'] as $u) {
    $r = $t->get($u);
    check("Company admin → $u 403", $r['status'] === 403, status($r));
}
$r = $t->post("/api/platform/companies/$tidC/approve");
check('Company admin cannot approve companies (403)', $r['status'] === 403, status($r));

$p = new HttpClient($base);
$p->page('/platform/login');
$r = $p->post('/api/platform/auth/login', ['email' => 'admin@enterprisehub.local', 'password' => 'Admin@12345']);
check('Platform admin signs in', $r['status'] === 200, status($r));

$r = $p->request('POST', "/api/platform/companies/$tidC/approve", [], false);
check('Approve WITHOUT CSRF token → 403', $r['status'] === 403, status($r));

// ------------------------------------------------------------ pages render
foreach (['/platform', '/platform/companies', "/platform/companies/$tidC", '/platform/plans', '/platform/users', '/platform/activity', '/platform/backups'] as $u) {
    $r = $p->request('GET', $u, null, false, ['Accept: text/html']);
    check("Page $u renders (200, no PHP notice)", $r['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:/', $r['body']), (string)$r['status']);
}
$r = $p->request('GET', '/platform/companies/000000000000000000000000', null, false, ['Accept: text/html']);
check('Unknown company page → 404', $r['status'] === 404, (string)$r['status']);

// ------------------------------------------------------------ statistics
$r = $p->get('/api/platform/stats');
$s = $r['json']['data'] ?? [];
$truth = $db->count('tenants', ['status' => 'pending']);
check('Stats: counts match the database', $r['status'] === 200 && $s['counts']['pending'] === $truth && $s['counts']['total'] === $db->count('tenants'), json_encode($s['counts'] ?? null));
check('Stats: 12 months of registrations, 30 days of sign-ins', count($s['registrations']['labels'] ?? []) === 12 && count($s['logins']['values'] ?? []) === 30, '');
$mrr = array_sum(array_map(fn($x) => Database::cents($x['subscription']['priceMonthly']), $db->find('tenants', ['status' => 'active'], ['projection' => ['subscription.priceMonthly' => 1]])));
check('Stats: MRR = sum of active subscriptions (Decimal128)', $s['mrr'] === number_format($mrr / 100, 2, '.', ''), ($s['mrr'] ?? '') . ' vs ' . $mrr);

// ------------------------------------------------------------ company list
$r = $p->get("/api/platform/companies?search=$run&filter[status]=pending");
$codes = array_column($r['json']['data'] ?? [], 'slug');
check('List: search + status filter finds both pending test companies', $r['status'] === 200 && in_array($C['company_code'], $codes, true) && in_array($D['company_code'], $codes, true) && $r['json']['meta']['total'] === 2, json_encode($codes));
$r = $p->get('/api/platform/companies?per_page=1&page=2&sort=name&dir=asc');
check('List: pagination meta', $r['status'] === 200 && count($r['json']['data']) === 1 && $r['json']['meta']['page'] === 2 && $r['json']['meta']['per_page'] === 1, json_encode($r['json']['meta'] ?? null));
$r = $p->get('/api/platform/companies?filter[status][$ne]=x&search[$gt]=&sort[$where]=1');
check('Injection: operator objects in filter/search/sort are ignored', $r['status'] === 200 && $r['json']['meta']['total'] === $db->count('tenants'), status($r));
$r = $p->get('/api/platform/companies?sort=password&dir=sideways');
check('Unknown sort key falls back to the default', $r['status'] === 200 && $r['json']['meta']['sort'] === 'created' && $r['json']['meta']['dir'] === 'desc', json_encode($r['json']['meta'] ?? null));

$r = $p->get("/api/platform/companies/$tidC");
check('Detail: usage, owner and allowed actions', $r['status'] === 200 && $r['json']['data']['owner']['email'] === $C['owner_email']
    && $r['json']['data']['usage']['users'] === 1 && $r['json']['data']['actions'] === ['approve', 'reject', 'delete'], json_encode($r['json']['data']['actions'] ?? null));
$r = $p->get('/api/platform/companies/not-an-id');
check('Detail: malformed id → 404', $r['status'] === 404, status($r));

// ------------------------------------------------------------ approve
$c = $login($C);
check('Pending company cannot sign in', $c->last['status'] === 403, status($c->last));
$r = $p->post("/api/platform/companies/$tidC/approve");
$doc = $db->findById('tenants', $oidC);
check('Approve → active, approvedAt/approvedBy recorded', $r['status'] === 200 && $doc['status'] === 'active' && $doc['approvedBy'] !== null, status($r));
$r = $p->post("/api/platform/companies/$tidC/approve");
check('Approving twice → 409 (conditional update)', $r['status'] === 409, status($r));
$c = $login($C);
check('Approved company can sign in', $c->last['status'] === 200, status($c->last));
$mails = array_diff(glob("$mailDir/*.eml") ?: [], $mailsBefore);
check('Owner was e-mailed about the approval', (bool)array_filter($mails, fn($f) => str_contains((string)file_get_contents($f), 'approved') && str_contains((string)file_get_contents($f), $C['owner_email'])), count($mails) . ' mails');
$r = $p->post("/api/platform/companies/$tidC/frobnicate");
check('Unknown lifecycle action → 404', $r['status'] === 404, status($r));

// ------------------------------------------------------------ suspend / reactivate
$r = $p->post("/api/platform/companies/$tidC/suspend", []);
check('Suspend without a reason → 422', $r['status'] === 422 && isset($r['json']['errors']['reason']), status($r));
$r = $p->post("/api/platform/companies/$tidC/suspend", ['reason' => 'Unpaid invoice']);
check('Suspend with a reason', $r['status'] === 200 && $db->findById('tenants', $oidC)['statusReason'] === 'Unpaid invoice', status($r));
$r = $c->get('/api/auth/me');
check('Suspension ends the company\'s open session (401)', $r['status'] === 401, status($r));
$c2 = $login($C);
check('Suspended company sign-in shows the reason', $c2->last['status'] === 403 && str_contains($c2->last['json']['message'] ?? '', 'Unpaid invoice'), status($c2->last));
$r = $p->post("/api/platform/companies/$tidC/reactivate");
$c = $login($C);
check('Reactivate → company can sign in again, reason cleared', $r['status'] === 200 && $c->last['status'] === 200 && $db->findById('tenants', $oidC)['statusReason'] === null, status($r));

// ------------------------------------------------------------ reject / delete
$r = $p->delete("/api/platform/companies/$tidC");
check('Deleting an ACTIVE company is refused (409)', $r['status'] === 409, status($r));
$r = $p->post("/api/platform/companies/$tidD/reject", ['reason' => 'Incomplete details']);
check('Reject pending company with reason', $r['status'] === 200 && $db->findById('tenants', $oidD)['status'] === 'rejected', status($r));
$d = $login($D);
check('Rejected company cannot sign in', $d->last['status'] === 403, status($d->last));
$before = ['roles' => $db->count('roles', ['tenantId' => $oidD]), 'accounts' => $db->count('accounts', ['tenantId' => $oidD])];
$r = $p->delete("/api/platform/companies/$tidD");
$left = 0;
foreach ($db->collectionNames() as $coll) {
    if ($coll !== 'activityLogs') { $left += $db->count($coll, ['tenantId' => $oidD]); }
}
check('Delete rejected company removes tenant + all its documents (one transaction)', $r['status'] === 200 && $before['roles'] === 7 && $left === 0 && !$db->findById('tenants', $oidD), json_encode($before) . " left=$left");
check('Audit trail of the deleted company is kept', $db->count('activityLogs', ['tenantId' => $oidD, 'action' => 'tenant.reject']) === 1, '');
$r = $p->delete("/api/platform/companies/$tidD");
check('Deleting it again → 404', $r['status'] === 404, status($r));

// ------------------------------------------------------------ plans CRUD
$plan = ['code' => "t$run", 'name' => "Tiny $run", 'description' => 'Test plan', 'price_monthly' => '9.99', 'max_users' => 1, 'max_employees' => 5, 'max_warehouses' => 1, 'is_active' => true];
$r = $p->post('/api/platform/plans', ['price_monthly' => '-1', 'max_users' => 0] + $plan);
check('Plan validation: negative price / zero users → 422', $r['status'] === 422 && isset($r['json']['errors']['price_monthly'], $r['json']['errors']['max_users']), status($r));
$r = $p->post('/api/platform/plans', ['code' => 'Bad Code'] + $plan);
check('Plan validation: code format', $r['status'] === 422 && isset($r['json']['errors']['code']), status($r));
$r = $p->post('/api/platform/plans', $plan);
$planId = (string)($r['json']['data']['id'] ?? '');
$pdoc = $planId ? $db->findById('plans', Database::id($planId)) : null;
check('Create plan; price stored as Decimal128', $r['status'] === 201 && $pdoc && $pdoc['priceMonthly'] instanceof MongoDB\BSON\Decimal128 && (string)$pdoc['priceMonthly'] === '9.99', status($r));
$r = $p->post('/api/platform/plans', $plan);
check('Duplicate plan code → 422 (unique index)', $r['status'] === 422 && isset($r['json']['errors']['code']), status($r));
$r = $p->request('PUT', "/api/platform/plans/$planId", ['name' => "Tiny $run", 'price_monthly' => '12.50', 'max_users' => 1, 'max_employees' => 5, 'max_warehouses' => 1, 'is_active' => true]);
check('Update plan', $r['status'] === 200 && (string)$db->findById('plans', Database::id($planId))['priceMonthly'] === '12.50', status($r));
$r = $p->get('/api/platform/plans');
$row = array_values(array_filter($r['json']['data'] ?? [], fn($x) => $x['id'] === $planId))[0] ?? null;
check('Plan list includes company counts', $r['status'] === 200 && $row && $row['companies'] === 0, json_encode($row));

// ------------------------------------------------------------ change plan vs usage
$db->insertOne('users', ['tenantId' => $oidC, 'name' => 'Extra User', 'email' => "extra@gamma$run.test", 'passwordHash' => password_hash('x', PASSWORD_DEFAULT),
    'status' => 'active', 'isOwner' => false, 'roleIds' => [], 'createdAt' => Database::now()]);
$r = $p->post("/api/platform/companies/$tidC/plan", ['plan' => "t$run"]);
check('Downgrade refused when usage exceeds the new limits (2 users > 1)', $r['status'] === 422 && str_contains($r['json']['errors']['plan'][0] ?? '', '2 active users'), status($r));
$r = $p->post("/api/platform/companies/$tidC/plan", ['plan' => 'standard']);
check('Changing to the current plan → 422', $r['status'] === 422, status($r));
$r = $p->post("/api/platform/companies/$tidC/plan", ['plan' => 'premium']);
$doc = $db->findById('tenants', $oidC);
$hist = $doc['subscriptionHistory'];
check('Upgrade: snapshot replaced, old history entry closed, new one open', $r['status'] === 200 && $doc['subscription']['planCode'] === 'premium'
    && count($hist) === 2 && $hist[0]['status'] === 'expired' && $hist[0]['endDate'] !== null && $hist[1]['planCode'] === 'premium' && $hist[1]['endDate'] === null, json_encode(Database::plain($hist)));
$r = $p->post("/api/platform/companies/$tidC/plan", ['plan' => 'no-such-plan']);
check('Unknown plan → 422', $r['status'] === 422, status($r));
$r = $p->delete('/api/platform/plans/' . (string)$db->findOne('plans', ['code' => 'premium'])['_id']);
check('Deleting a plan in use → 409', $r['status'] === 409, status($r));
$r = $p->delete("/api/platform/plans/$planId");
check('Deleting an unused plan', $r['status'] === 200 && !$db->findById('plans', Database::id($planId)), status($r));

// ------------------------------------------------------------ users across companies
$r = $p->get("/api/platform/users?filter[company]=$tidC&sort=name&dir=asc");
$rows = $r['json']['data'] ?? [];
check('Users: filtered by company, with company name and roles', $r['status'] === 200 && count($rows) === 2 && $rows[1]['company'] === $C['company_name'] && in_array('Company Admin', $rows[1]['roles'], true), json_encode(array_map(fn($x) => [$x['name'], $x['roles']], $rows)));
check('Users: password hashes are never returned', !str_contains($r['body'], 'passwordHash') && !str_contains($r['body'], '$2y$'), '');
$ownerId = $db->findOne('users', ['tenantId' => $oidC, 'isOwner' => true])['_id'];
$r = $p->post("/api/platform/users/$ownerId/status", ['status' => 'inactive']);
$c3 = $login($C);
check('Deactivated user cannot sign in', $r['status'] === 200 && $c3->last['status'] !== 200, status($c3->last));
$r = $p->post("/api/platform/users/$ownerId/status", ['status' => 'banana']);
check('User status must be active|inactive (422)', $r['status'] === 422, status($r));
$p->post("/api/platform/users/$ownerId/status", ['status' => 'active']);
$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);
$c3 = $login($C);
check('Reactivated user signs in again', $c3->last['status'] === 200, status($c3->last));

// ------------------------------------------------------------ activity log
$r = $p->get("/api/platform/activity?filter[company]=$tidC&filter[actor]=platform_admin&per_page=50");
$acts = array_column($r['json']['data'] ?? [], 'action');
check('Activity: company + actor filter shows the admin\'s actions', $r['status'] === 200 && !array_diff(['tenant.approve', 'tenant.suspend', 'tenant.reactivate', 'tenant.plan_changed', 'user.deactivated'], $acts), json_encode($acts));
$r = $p->get("/api/platform/activity?filter[company]=platform&filter[action]=plan.&search=$run");
check('Activity: platform-level plan events (prefix filter + search)', $r['status'] === 200 && $r['json']['meta']['total'] === 3, json_encode(array_column($r['json']['data'] ?? [], 'action')));
$r = $p->get('/api/platform/activity?from=' . date('Y-m-d', strtotime('+1 day')));
check('Activity: date range in the future → empty', $r['status'] === 200 && $r['json']['meta']['total'] === 0, status($r));

// ------------------------------------------------------------ backups
$r = $p->post('/api/platform/backups', ['scope' => 'tenant']);
check('Company backup without a company → 422', $r['status'] === 422 && isset($r['json']['errors']['tenant_id']), status($r));
$r = $p->post('/api/platform/backups', ['scope' => 'tenant', 'tenant_id' => $tidC]);
$bt = (string)($r['json']['data']['id'] ?? '');
check('Company export created', $r['status'] === 201 && $bt !== '', status($r));
$dl = $p->request('GET', "/platform/backups/$bt/download", null, false, ['Accept: */*']);
$lines = array_filter(explode("\n", (string)@gzdecode($dl['body'])));
$colls = array_unique(array_map(fn($l) => json_decode($l, true)['collection'] ?? '?', $lines));
$foreign = array_filter($lines, fn($l) => str_contains($l, '"tenantId"') && !str_contains($l, $tidC));
check('Download: gzip of Extended JSON lines, only this company\'s data', $dl['status'] === 200 && in_array('tenants', $colls, true) && in_array('accounts', $colls, true) && !$foreign
    && str_contains($lines[array_key_first($lines)] ?? '', '"$oid"'), $dl['status'] . ' ' . count($lines) . ' lines');
check('Download sent as an attachment', str_contains(implode('', $dl['headers']['content-disposition'] ?? []), 'attachment'), '');
$r = $t->request('GET', "/platform/backups/$bt/download", null, false, ['Accept: */*']);
check('Company admin cannot download backups (403)', $r['status'] === 403, (string)$r['status']);
$r = $p->request('GET', '/platform/backups/..%2F..%2Fapp%2FConfig/download', null, false, ['Accept: */*']);
check('Path traversal in backup id → 404', $r['status'] === 404, (string)$r['status']);

$t0 = microtime(true);
$r = $p->post('/api/platform/backups', ['scope' => 'full']);
$bf = (string)($r['json']['data']['id'] ?? '');
$size = (int)($r['json']['data']['sizeBytes'] ?? 0);
check('Full backup (mongodump --archive --gzip)', $r['status'] === 201 && $size > 100000, status($r) . sprintf(' %d bytes in %.1f s', $size, microtime(true) - $t0));
$r = $p->get('/api/platform/backups');
$ids = array_column($r['json']['data'] ?? [], 'id');
check('Backup list shows both, without server paths', in_array($bt, $ids, true) && in_array($bf, $ids, true) && !str_contains($r['body'], 'storage'), '');
$files = array_map(fn($id) => $db->findById('backups', Database::id($id))['file'] ?? '', [$bt, $bf]);
foreach ([$bt, $bf] as $id) { $p->delete("/api/platform/backups/$id"); }
check('Delete backups removes record and file', $db->count('backups', ['_id' => ['$in' => [Database::id($bt), Database::id($bf)]]]) === 0
    && !array_filter($files, fn($f) => is_file(STORAGE_PATH . '/backups/' . $f)), '');

// ------------------------------------------------------------ clean-up
foreach ($db->collectionNames() as $coll) {
    $db->deleteMany($coll, ['tenantId' => ['$in' => [$oidC, $oidD]]]);
}
$db->deleteMany('tenants', ['_id' => ['$in' => [$oidC, $oidD]]]);
foreach ([$oidC, $oidD] as $id) { $db->deleteMany('counters', ['_id' => new MongoDB\BSON\Regex('^' . $id . ':')]); }
$db->deleteMany('activityLogs', ['tenantId' => null, 'description' => new MongoDB\BSON\Regex(preg_quote($run))]);
$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);
foreach (array_diff(glob("$mailDir/*.eml") ?: [], $mailsBefore) as $mf) { @unlink($mf); }

// ------------------------------------------------------------ report
$w = max(array_map(fn($r) => mb_strlen($r[1]), $results));
$fails = 0;
foreach ($results as $i => [$st, $name, $detail]) {
    if ($st === 'FAIL') { $fails++; }
    printf("%2d. [%s] %s  %s\n", $i + 1, $st, str_pad($name, $w), $detail);
}
printf("\n%d passed, %d failed, %d total\n", count($results) - $fails, $fails, count($results));
exit($fails ? 1 : 0);
