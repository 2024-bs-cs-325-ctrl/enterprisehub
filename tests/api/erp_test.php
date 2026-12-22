<?php
declare(strict_types=1);

/**
 * EnterpriseHub — Phases 6–11 integration tests (company administration, HR,
 * inventory, sales, procurement, finance, reports, notifications), over real
 * HTTP against the MongoDB-backed application.
 *
 * A fresh company is registered and approved for the run, so every posting
 * (journals, stock, payroll) happens in an isolated tenant; at the end that
 * tenant and everything it owns is deleted. The ledger invariants are checked
 * after the workflows: the trial balance balances, the balance sheet balances,
 * and the Inventory account equals Σ qty × average cost of the products.
 *
 *   php tests/api/erp_test.php [base-url]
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
function err(array $r, string $field): bool { return $r['status'] === 422 && isset($r['json']['errors'][$field]); }
$find = fn(string $c, $id) => ($o = Database::id((string)$id)) ? Database::instance()->findById($c, $o) : null;
function cents($v): int { return (int)round(((float)(string)$v) * 100); }

$run = substr(bin2hex(random_bytes(3)), 0, 6);
$today = date('Y-m-d');
$db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);

// ====================================================================== set-up
$X = ['company_name' => "Erp Test $run", 'company_code' => "erp-$run", 'company_email' => "info@erp$run.test", 'country' => 'Pakistan',
      'plan' => 'premium', 'owner_name' => 'Erp Owner', 'owner_email' => "owner@erp$run.test", 'password' => 'Owner12345', 'password_confirmation' => 'Owner12345'];
$g = new HttpClient($base);
$g->page('/register');
$r = $g->post('/api/auth/register', $X);
$tid = (string)($r['json']['data']['tenant_id'] ?? '');
$oid = Database::id($tid);
/** Clean-up and report run at shutdown, so a crash midway still removes the test company. */
register_shutdown_function(function () use ($db, &$oid, &$tid, &$run, $mailDir, $mailsBefore) {
    global $results;
    if ($e = error_get_last()) { if ($e["type"] === E_ERROR) { check("Run aborted: " . $e["message"], false); } }
    if ($oid) {
    // ==================================================================== clean-up
    foreach ($db->collectionNames() as $coll) {
        if (!str_starts_with($coll, 'vw_')) { $db->deleteMany($coll, ['tenantId' => $oid]); }
    }
    $db->deleteMany('tenants', ['_id' => $oid]);
    $db->deleteMany('counters', ['_id' => new MongoDB\BSON\Regex('^' . $tid . ':')]);
    $db->deleteMany('activityLogs', ['tenantId' => null, 'description' => new MongoDB\BSON\Regex(preg_quote($run))]);
    $db->deleteMany('loginAttempts', ['ip' => ['$in' => ['127.0.0.1', '::1']]]);
    foreach (array_diff(glob("$mailDir/*.eml") ?: [], $mailsBefore) as $mf) { @unlink($mf); }
    $left = 0;
    foreach ($db->collectionNames() as $coll) { if (!str_starts_with($coll, 'vw_')) { $left += $db->count($coll, ['tenantId' => $oid]); } }
    check('Clean-up: no documents of the test company remain', $left === 0, "$left left");
    
    // ====================================================================== report
    $w = max(array_map(fn($r) => mb_strlen($r[1]), $results));
    $fails = 0;
    foreach ($results as $i => [$st, $name, $detail]) {
        if ($st === 'FAIL') { $fails++; }
        printf("%2d. [%s] %s  %s\n", $i + 1, $st, str_pad($name, $w), $detail);
    }
    printf("\n%d passed, %d failed, %d total\n", count($results) - $fails, $fails, count($results));
    if ($fails) { exit(1); }
    }
});

$p = new HttpClient($base);
$p->page('/platform/login');
$p->post('/api/platform/auth/login', ['email' => 'admin@enterprisehub.local', 'password' => 'Admin@12345']);
$r2 = $p->post("/api/platform/companies/$tid/approve");
check('Set-up: test company registered and approved', $r['status'] === 201 && $r2['status'] === 200, status($r) . ' / ' . status($r2));

$login = function (string $email, string $password) use ($base, $X): HttpClient {
    $c = new HttpClient($base);
    $c->page('/login');
    $c->last = $c->post('/api/auth/login', ['company_code' => $X['company_code'], 'email' => $email, 'password' => $password]);
    return $c;
};
$a = $login($X['owner_email'], $X['password']);
check('Owner logs in', $a->last['status'] === 200, status($a->last));
$acct = [];
foreach ($db->find('accounts', ['tenantId' => $oid]) as $ac) { $acct[$ac['systemKey'] ?? $ac['code']] = $ac; }
$mainWh = $db->findOne('warehouses', ['tenantId' => $oid, 'code' => 'MAIN']);

// ===================================================== Phase 6 — company admin
$r = $a->get('/api/settings');
$leaveTypes = $r['json']['data']['settings']['leaveTypes'] ?? [];
check('Settings readable; provisioning created leave types', $r['status'] === 200 && count($leaveTypes) >= 2, status($r));
$settings = ['name' => $X['company_name'], 'email' => $X['company_email'], 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
             'sales_tax_rate' => 17, 'payroll_tax_rate' => 5, 'working_days_per_month' => 26, 'low_stock_alerts' => true];
$r = $a->request('PUT', '/api/settings', ['timezone' => 'Mars/Olympus'] + $settings);
check('Settings: unknown time zone rejected', err($r, 'timezone'), status($r));
$r = $a->request('PUT', '/api/settings', $settings);
$t = $db->findById('tenants', $oid);
check('Settings saved (sales tax 17 %, payroll tax 5 %)', $r['status'] === 200 && $t['settings']['salesTaxRate'] == 17 && $t['settings']['payrollTaxRate'] == 5, status($r));

$r = $a->post('/api/roles', ['name' => "Auditor $run", 'description' => 'read only', 'permissions' => ['finance.view', 'no.such.permission']]);
check('Role with an unknown permission rejected', err($r, 'permissions'), status($r));
$r = $a->post('/api/roles', ['name' => "Auditor $run", 'description' => 'read only', 'permissions' => ['finance.view', 'reports.view']]);
$roleId = (string)($r['json']['data']['id'] ?? '');
check('Custom role created', $r['status'] === 201 && $roleId !== '', status($r));
$r = $a->post('/api/roles', ['name' => "Auditor $run", 'permissions' => []]);
check('Duplicate role name rejected', err($r, 'name'), status($r));
$roles = array_column($a->get('/api/roles')['json']['data'] ?? [], 'id', 'name');
$empRole = $roles['Employee'] ?? '';

// ============================================================ Phase 7 — HR
$r = $a->post('/api/hr/departments', ['code' => 'OPS', 'name' => 'Operations']);
$deptId = (string)($r['json']['data']['id'] ?? '');
check('Department created', $r['status'] === 201 && $deptId !== '', status($r));
$r = $a->post('/api/hr/departments', ['code' => 'OPS', 'name' => 'Operations again']);
check('Duplicate department code rejected', err($r, 'code'), status($r));

$emp = fn(string $first, string $email, array $x = []) => $x + ['first_name' => $first, 'last_name' => 'Tester', 'email' => $email, 'date_of_birth' => '1990-05-10',
    'gender' => 'female', 'hire_date' => '2025-01-01', 'department_id' => $deptId, 'designation' => 'Officer', 'employment_type' => 'full_time',
    'basic' => '100000.00', 'allowances' => '20000.00', 'deductions' => '0'];
$r = $a->post('/api/hr/employees', $emp('Ayesha', "ayesha@erp$run.test", ['date_of_birth' => '2026-01-01']));
check('Employee born after hire date rejected', err($r, 'date_of_birth'), status($r));
$r = $a->post('/api/hr/employees', $emp('Ayesha', "ayesha@erp$run.test"));
$e1 = (string)($r['json']['data']['id'] ?? '');
check('Employee created with generated code EMP-0001', $r['status'] === 201 && ($find('employees', $e1)['code'] ?? '') === 'EMP-0001', status($r));
$r = $a->post('/api/hr/employees', $emp('Bilal', "ayesha@erp$run.test"));
check('Duplicate employee e-mail rejected', err($r, 'email'), status($r));
$r = $a->post('/api/hr/employees', $emp('Bilal', "bilal@erp$run.test", ['manager_id' => $e1, 'gender' => 'male']));
$e2 = (string)($r['json']['data']['id'] ?? '');
check('Second employee created, reporting to the first', $r['status'] === 201 && $e2 !== '', status($r));
$r = $a->request('PUT', "/api/hr/employees/$e1", $emp('Ayesha', "ayesha@erp$run.test", ['manager_id' => $e2]));
check('Reporting loop (A→B→A) rejected ($graphLookup)', err($r, 'manager_id'), status($r));
$r = $a->post("/api/hr/employees/$e1/salary", ['basic' => '110000', 'allowances' => '20000', 'deductions' => '0', 'effective_from' => $today, 'reason' => 'Annual raise']);
$e1doc = $find('employees', $e1);
check('Salary change recorded in salary history', $r['status'] === 200 && cents($e1doc['salary']['basic']) === 11000000 && count($e1doc['salaryHistory'] ?? []) >= 2, status($r));

$r = $a->post('/api/hr/attendance', ['date' => $today, 'records' => [['employee_id' => $e1, 'status' => 'present', 'check_in' => '09:00', 'check_out' => '08:00']]]);
check('Attendance with check-out before check-in rejected', $r['status'] === 422, status($r));
$r = $a->post('/api/hr/attendance', ['date' => $today, 'records' => [['employee_id' => $e1, 'status' => 'present', 'check_in' => '09:00', 'check_out' => '17:30']]]);
$r2 = $a->post('/api/hr/attendance', ['date' => $today, 'records' => [['employee_id' => $e1, 'status' => 'late', 'check_in' => '09:40', 'check_out' => '17:30']]]);
check('Attendance saved, re-save upserts (one record per employee per day)', $r['status'] === 200 && $r2['status'] === 200
    && $db->count('attendance', ['tenantId' => $oid, 'employeeId' => Database::id($e1)]) === 1, status($r) . ' / ' . status($r2));
$r = $a->get('/api/hr/attendance/summary?month=' . date('Y-m'));
check('Monthly attendance summary', $r['status'] === 200 && count($r['json']['data'] ?? []) >= 1, status($r));

// user account for employee 2 (Employee role = self-service)
$r = $a->post('/api/users', ['name' => 'Bilal Tester', 'email' => "bilal@erp$run.test", 'password' => 'Bilal12345', 'role_ids' => [$empRole], 'employee_id' => $e2]);
check('User created and linked to employee', $r['status'] === 201, status($r));
$r = $a->post('/api/users', ['name' => 'Again', 'email' => "bilal@erp$run.test", 'password' => 'Bilal12345', 'role_ids' => [$empRole]]);
check('Duplicate user e-mail rejected', err($r, 'email'), status($r));
$ownerId = (string)$db->findOne('users', ['tenantId' => $oid, 'isOwner' => true])['_id'];
$r = $a->post("/api/users/$ownerId/status", ['status' => 'inactive']);
check('Owner cannot be deactivated (409)', $r['status'] === 409, status($r));
$u = $login("bilal@erp$run.test", 'Bilal12345');
check('Employee user logs in', $u->last['status'] === 200, status($u->last));
$r = $u->get('/api/hr/employees');
$r2 = $u->get('/api/finance/accounts');
$r3 = $u->get('/api/reports/sales');
check('RBAC: employee cannot list employees / accounts / reports (403)', $r['status'] === 403 && $r2['status'] === 403 && $r3['status'] === 403,
    "{$r['status']} {$r2['status']} {$r3['status']}");
$r = $u->post('/api/me/attendance/check-in');
$r2 = $u->post('/api/me/attendance/check-in');
check('Self-service check-in; a second check-in the same day refused', $r['status'] === 200 && $r2['status'] >= 400, status($r) . ' / ' . status($r2));

$paid = array_values(array_filter($leaveTypes, fn($l) => $l['isPaid']))[0] ?? $leaveTypes[0];
$ls = date('Y-m-d', strtotime('next monday +7 days'));
$le = date('Y-m-d', strtotime("$ls +1 day"));
$r = $u->post('/api/me/leave', ['leave_type_id' => $paid['id'], 'start_date' => $ls, 'end_date' => $le, 'reason' => 'Family event']);
$lr = $db->findOne('leaveRequests', ['tenantId' => $oid, 'employeeId' => Database::id($e2)]);
check('Employee applies for leave (2 working days)', $r['status'] === 201 && $lr && (int)$lr['days'] === 2, status($r));
$r = $u->post('/api/me/leave', ['leave_type_id' => $paid['id'], 'start_date' => $le, 'end_date' => $le, 'reason' => 'Overlap']);
check('Overlapping leave request rejected', $r['status'] === 422, status($r));
$r = $u->post('/api/me/leave', ['leave_type_id' => $paid['id'], 'start_date' => '2027-02-01', 'end_date' => '2027-12-31', 'reason' => 'Too long']);
check('Leave beyond the remaining balance rejected', $r['status'] === 422, status($r));
$r = $a->post("/api/hr/leave/{$lr['_id']}/approve");
$r2 = $a->post("/api/hr/leave/{$lr['_id']}/approve");
check('Leave approved; deciding twice refused (409)', $r['status'] === 200 && $r2['status'] === 409, status($r) . ' / ' . status($r2));
$r = $a->get("/api/hr/employees/$e2/balances?year=" . substr($ls, 0, 4));
$bal = array_column($r['json']['data'] ?? [], null, 'leaveTypeId')[$paid['id']] ?? [];
check('Leave balance reflects the approved leave (used 2)', $r['status'] === 200 && (float)($bal['used'] ?? 0) === 2.0, json_encode($bal));

$month = date('Y-m');
$r = $a->post('/api/hr/payroll', ['month' => date('Y-m', strtotime('first day of +2 months'))]);
check('Payroll for a future month rejected', err($r, 'month'), status($r));
$r = $a->post('/api/hr/payroll', ['month' => $month]);
$runId = (string)($r['json']['data']['id'] ?? '');
$run1 = $runId ? $find('payrollRuns', $runId) : null;
$ps = $run1 ? array_column($run1['payslips'], null, 'employeeCode') : [];
$ps1 = $ps['EMP-0001'] ?? null;
check('Payroll generated for 2 employees (gross 130,000, 5 % tax → net 123,500)', $r['status'] === 201 && count($ps) === 2
    && cents($ps1['gross'] ?? 0) === 13000000 && cents($ps1['net'] ?? 0) === 12350000, status($r) . ' ' . json_encode($ps1['net'] ?? null));
$r = $a->post('/api/hr/payroll', ['month' => $month]);
check('Second payroll run for the same month rejected', $r['status'] === 422, status($r));
$r = $a->post("/api/hr/payroll/$runId/pay", ['date' => $today]);
check('Paying an unapproved payroll refused', $r['status'] === 409 || $r['status'] === 422, status($r));
$r = $a->post("/api/hr/payroll/$runId/approve");
$r2 = $a->post("/api/hr/payroll/$runId/pay", ['date' => $today]);
$run1 = $find('payrollRuns', $runId);
check('Payroll approved (accrual journal) and paid (payment journal)', $r['status'] === 200 && $r2['status'] === 200 && $run1['status'] === 'paid'
    && $db->count('journalEntries', ['tenantId' => $oid, 'source.type' => ['$in' => ['payroll', 'payroll_payment']]]) === 2, status($r) . ' / ' . status($r2));
$r = $u->get('/api/me/payslips');
check('Employee sees only their own payslip', $r['status'] === 200 && count($r['json']['data'] ?? []) === 1 && !str_contains($r['body'], 'EMP-0001'), substr($r['body'], 0, 150));

$r = $a->post('/api/hr/reviews', ['employee_id' => $e2, 'period_start' => '2026-01-01', 'period_end' => '2026-06-30', 'rating' => 6, 'submit' => true]);
check('Review rating outside 1–5 rejected', err($r, 'rating'), status($r));
$r = $a->post('/api/hr/reviews', ['employee_id' => $e2, 'period_start' => '2026-01-01', 'period_end' => '2026-06-30', 'rating' => 4, 'goals' => 'Grow', 'submit' => true]);
$revId = (string)($r['json']['data']['id'] ?? '');
$r2 = $u->post("/api/me/reviews/$revId/acknowledge");
check('Performance review submitted and acknowledged by the employee', $r['status'] === 201 && $r2['status'] === 200, status($r) . ' / ' . status($r2));

// ======================================================= Phase 8 — inventory
$r = $a->post('/api/inventory/categories', ['name' => 'Electronics']);
$cat1 = (string)($r['json']['data']['id'] ?? '');
$r = $a->post('/api/inventory/categories', ['name' => 'Phones', 'parent_id' => $cat1]);
$cat2 = (string)($r['json']['data']['id'] ?? '');
$c2 = $find('categories', $cat2);
check('Category tree: child stores ancestors and path', $c2 && $c2['path'] === 'Electronics/Phones' && count($c2['ancestors']) === 1, $c2['path'] ?? status($r));
$r = $a->request('PUT', "/api/inventory/categories/$cat1", ['name' => 'Gadgets']);
check('Renaming a parent rewrites the subtree paths', $r['status'] === 200 && $find('categories', $cat2)['path'] === 'Gadgets/Phones', status($r));
$r = $a->request('PUT', "/api/inventory/categories/$cat1", ['name' => 'Gadgets', 'parent_id' => $cat2]);
check('Moving a category under its own child rejected', $r['status'] === 422, status($r));
$r = $a->delete("/api/inventory/categories/$cat1");
check('Category with children cannot be deleted', $r['status'] === 409 || $r['status'] === 422, status($r));

$r = $a->post('/api/inventory/warehouses', ['code' => 'WH2', 'name' => 'Second Store']);
$wh2 = (string)($r['json']['data']['id'] ?? '');
check('Warehouse created', $r['status'] === 201 && $wh2 !== '', status($r));
$mainId = (string)$mainWh['_id'];
$prod = ['sku' => "PH-$run", 'name' => 'Test Phone', 'category_id' => $cat2, 'unit' => 'pcs', 'sale_price' => '80.00', 'reorder_level' => 20, 'is_active' => true];
$r = $a->post('/api/inventory/products', $prod + ['opening' => [['warehouse_id' => $mainId, 'qty' => 100, 'unit_cost' => '50.00']]]);
$pid = (string)($r['json']['data']['id'] ?? '');
$pd = $pid ? $find('products', $pid) : null;
check('Product created with opening stock 100 @ 50.00 (journal Inventory/Capital)', $r['status'] === 201 && $pd && $pd['totalQty'] === 100
    && cents($pd['avgCost']) === 5000 && $db->count('journalEntries', ['tenantId' => $oid, 'source.type' => 'opening']) === 1, status($r));
$r = $a->post('/api/inventory/products', $prod);
check('Duplicate SKU rejected', err($r, 'sku'), status($r));
$r = $a->post('/api/inventory/adjustments', ['product_id' => $pid, 'warehouse_id' => $mainId, 'direction' => 'out', 'qty' => 500, 'reason' => 'damaged']);
check('Adjustment below zero refused', $r['status'] === 409 || $r['status'] === 422, status($r));
$r = $a->post('/api/inventory/adjustments', ['product_id' => $pid, 'warehouse_id' => $mainId, 'direction' => 'out', 'qty' => 5, 'reason' => 'damaged']);
check('Stock adjustment out 5 (loss journal)', $r['status'] === 201 && $find('products', $pid)['totalQty'] === 95, status($r));
$r = $a->post('/api/inventory/transfers', ['from_warehouse_id' => $mainId, 'to_warehouse_id' => $mainId, 'date' => $today, 'items' => [['product_id' => $pid, 'qty' => 1]]]);
check('Transfer to the same warehouse rejected', err($r, 'to_warehouse_id'), status($r));
$r = $a->post('/api/inventory/transfers', ['from_warehouse_id' => $mainId, 'to_warehouse_id' => $wh2, 'date' => $today, 'items' => [['product_id' => $pid, 'qty' => 10]]]);
$pd = $find('products', $pid);
$stock = array_column(array_map(fn($s) => ['w' => (string)$s['warehouseId'], 'q' => $s['qty']], $pd['stock']), 'q', 'w');
check('Transfer 10 MAIN → WH2 (total unchanged, two movements)', $r['status'] === 201 && ($stock[$mainId] ?? 0) === 85 && ($stock[$wh2] ?? 0) === 10 && $pd['totalQty'] === 95, status($r));

// ============================================================ Phase 9 — sales
$r = $a->post('/api/sales/customers', ['name' => 'Test Buyer', 'email' => "buyer@erp$run.test", 'credit_limit' => '100000', 'city' => 'Lahore']);
$cust = (string)($r['json']['data']['id'] ?? '');
check('Customer created with code C-0001', $r['status'] === 201 && ($r['json']['data']['code'] ?? '') === 'C-0001', status($r));
$r = $a->post('/api/sales/customers', ['name' => 'Tiny Credit', 'credit_limit' => '10']);
$tiny = (string)($r['json']['data']['id'] ?? '');
$order = fn(string $c, int $qty, array $x = []) => $x + ['customer_id' => $c, 'warehouse_id' => $mainId, 'order_date' => $today, 'items' => [['product_id' => $pid, 'qty' => $qty, 'discount_pct' => 0]]];
$r = $a->post('/api/sales/orders', $order($cust, 1, ['order_date' => date('Y-m-d', strtotime('+3 days'))]));
check('Order dated in the future rejected', err($r, 'order_date'), status($r));
$r = $a->post('/api/sales/orders', $order($cust, 10, ['confirm' => true]));
$so1 = (string)($r['json']['data']['id'] ?? '');
$o1 = $so1 ? $find('salesOrders', $so1) : null;
check('Order of 10 confirmed: invoice 936.00 (800 + 17 % tax), COGS 500', $r['status'] === 201 && $o1 && cents($o1['invoice']['total']) === 93600 && cents($o1['totals']['cost']) === 50000,
    status($r) . ' ' . json_encode($o1['invoice']['total'] ?? null));
check('Stock issued from MAIN (85 → 75)', $find('products', $pid)['stock'][0]['qty'] === 75, '');
$r = $a->post('/api/sales/orders', $order($cust, 500, ['confirm' => true]));
check('Order larger than the stock refused, nothing issued', $r['status'] >= 400 && $find('products', $pid)['totalQty'] === 85, status($r));
$r = $a->post('/api/sales/orders', $order($tiny, 1, ['confirm' => true]));
check('Credit limit enforced on confirm', $r['status'] >= 400 && str_contains(strtolower($r['json']['message'] ?? '') . json_encode($r['json']['errors'] ?? []), 'credit'), status($r));
$pay = fn(string $amt) => ['amount' => $amt, 'method' => 'bank_transfer', 'date' => $today, 'reference' => 'TT'];
$r = $a->post("/api/sales/orders/$so1/payments", $pay('1000.00'));
check('Overpayment rejected', err($r, 'amount'), status($r));
$r = $a->post("/api/sales/orders/$so1/payments", $pay('400.00'));
$r2 = $a->post("/api/sales/orders/$so1/payments", $pay('536.00'));
$o1 = $find('salesOrders', $so1);
check('Two payments settle the invoice (balance 0, 2 receipts)', $r['status'] === 201 && $r2['status'] === 201 && cents($o1['invoice']['balance']) === 0 && count($o1['invoice']['payments']) === 2,
    status($r) . ' / ' . status($r2));
$r = $a->post("/api/sales/orders/$so1/cancel", ['reason' => 'test']);
check('Paid order cannot be cancelled (409)', $r['status'] === 409, status($r));
$r = $a->post('/api/sales/orders', $order($cust, 4, ['confirm' => true]));
$so2 = (string)($r['json']['data']['id'] ?? '');
$r2 = $a->post("/api/sales/orders/$so2/cancel", ['reason' => 'Customer changed mind']);
$o2 = $find('salesOrders', $so2);
check('Unpaid order cancelled: stock back, invoice void, journal reversed', $r2['status'] === 200 && $o2['status'] === 'cancelled' && $o2['invoice']['status'] === 'void'
    && $find('products', $pid)['stock'][0]['qty'] === 75, status($r2));
$r = $a->get('/api/sales/ageing');
check('Receivables ageing (view vw_invoice_balances)', $r['status'] === 200 && count($r['json']['data'] ?? []) === 5, status($r));

// ===================================================== Phase 10 — procurement
$r = $a->post('/api/procurement/suppliers', ['name' => 'Test Supplier', 'email' => "supplier@erp$run.test", 'payment_terms_days' => 15]);
$sup = (string)($r['json']['data']['id'] ?? '');
check('Supplier created', $r['status'] === 201 && $sup !== '', status($r));
$r = $a->post('/api/procurement/requests', ['justification' => 'Restock phones', 'submit' => true, 'items' => [['product_id' => $pid, 'qty' => 50]]]);
$pr1 = (string)($r['json']['data']['id'] ?? '');
$r2 = $a->post("/api/procurement/requests/$pr1/approve");
check('Segregation of duties: requester cannot approve own request (403)', $r['status'] === 201 && $r2['status'] === 403, status($r) . ' / ' . status($r2));
$r = $u->post('/api/procurement/requests', ['justification' => 'Need cables', 'submit' => true, 'items' => [['product_id' => $pid, 'qty' => 50]]]);
$pr2 = (string)($r['json']['data']['id'] ?? '');
$r2 = $a->post("/api/procurement/requests/$pr2/approve");
check('Employee request approved by another user', $r['status'] === 201 && $r2['status'] === 200, status($r) . ' / ' . status($r2));
$r = $a->post('/api/procurement/orders', ['supplier_id' => $sup, 'warehouse_id' => $mainId, 'order_date' => $today, 'purchase_request_id' => $pr2,
    'items' => [['product_id' => $pid, 'qty' => 50, 'unit_cost' => '40.00']]]);
$po = (string)($r['json']['data']['id'] ?? '');
check('PO drafted from the approved request (request → ordered)', $r['status'] === 201 && $find('purchaseRequests', $pr2)['status'] === 'ordered', status($r));
$rcv = fn(int $q) => ['date' => $today, 'lines' => [['product_id' => $pid, 'qty' => $q]]];
$r = $a->post("/api/procurement/orders/$po/receive", $rcv(10));
check('Receiving an unapproved PO refused', $r['status'] === 409, status($r));
$r = $a->post("/api/procurement/orders/$po/approve");
check('PO approved', $r['status'] === 200, status($r));
$r = $a->post("/api/procurement/orders/$po/receive", $rcv(20));
$r2 = $a->post("/api/procurement/orders/$po/receive", $rcv(31));
check('Partial receipt (20); over-receipt of the remainder refused', $r['status'] === 201 && $r2['status'] === 422
    && $find('purchaseOrders', $po)['status'] === 'partially_received', status($r) . ' / ' . status($r2));
$r = $a->post("/api/procurement/orders/$po/receive", $rcv(30));
$pd = $find('products', $pid);
check('Final receipt → received; moving-average cost (85×50 + 50×40) / 135 ≈ 46.30', $r['status'] === 201 && $pd['totalQty'] === 135
    && $find('purchaseOrders', $po)['status'] === 'received' && abs((float)(string)$pd['avgCost'] - 46.2963) < 0.01, status($r) . ' avg ' . $pd['avgCost']);
$r = $a->post("/api/procurement/orders/$po/invoice", ['invoice_number' => "SUP-$run", 'date' => $today]);
$si = (string)($r['json']['data']['id'] ?? '');
$sid = $si ? $find('supplierInvoices', $si) : null;
check('Supplier invoice 2,340.00 (2,000 + 17 % tax), due in 15 days', $r['status'] === 201 && $sid && cents($sid['total']) === 234000, status($r));
$r = $a->post("/api/procurement/orders/$po/invoice", ['invoice_number' => "SUP-$run", 'date' => $today]);
check('Nothing left to invoice / duplicate invoice refused', $r['status'] >= 400, status($r));
$r = $a->post("/api/procurement/invoices/$si/payments", $pay('9999.00'));
$r2 = $a->post("/api/procurement/invoices/$si/payments", $pay('2340.00'));
check('Supplier overpayment rejected; full payment accepted', err($r, 'amount') && $r2['status'] === 201
    && cents($find('supplierInvoices', $si)['balance']) === 0, status($r) . ' / ' . status($r2));

// ======================================================== Phase 11 — finance
$r = $a->post('/api/finance/journals', ['date' => $today, 'description' => 'Unbalanced', 'lines' => [
    ['account_id' => (string)$acct['BANK']['_id'], 'debit' => '100'], ['account_id' => (string)$acct['CAPITAL']['_id'], 'credit' => '90']]]);
check('Unbalanced manual journal rejected', $r['status'] === 422, status($r));
$r = $a->post('/api/finance/journals', ['date' => $today, 'description' => 'Extra capital', 'lines' => [
    ['account_id' => (string)$acct['BANK']['_id'], 'debit' => '5000'], ['account_id' => (string)$acct['CAPITAL']['_id'], 'credit' => '5000']]]);
$je = (string)($r['json']['data']['id'] ?? '');
check('Balanced manual journal posted', $r['status'] === 201 && $je !== '', status($r));
$r = $a->post("/api/finance/journals/$je/reverse");
$r2 = $a->post("/api/finance/journals/$je/reverse");
check('Journal reversed once; second reversal refused', $r['status'] === 201 && $r2['status'] === 409, status($r) . ' / ' . status($r2));
$expense = $db->findOne('accounts', ['tenantId' => $oid, 'type' => 'expense', 'isGroup' => false, 'systemKey' => null]);
$r = $a->post('/api/finance/transactions/expense', ['account_id' => (string)$acct['SALES']['_id'], 'amount' => '100', 'method' => 'cash', 'date' => $today, 'description' => 'Wrong']);
check('Expense against a revenue account rejected', err($r, 'account_id'), status($r));
$r = $a->post('/api/finance/transactions/expense', ['account_id' => (string)$expense['_id'], 'amount' => '250.00', 'method' => 'cash', 'date' => $today, 'description' => 'Office tea']);
check('Cash expense recorded', $r['status'] === 201, status($r));
$r = $a->get('/api/finance/accounts/' . $acct['BANK']['_id'] . '/ledger');
check('Account ledger with running balance ($setWindowFields)', $r['status'] === 200 && str_contains($r['body'], 'running'), substr($r['body'], 0, 120));

$tb = $a->get('/api/finance/trial-balance')['json']['data'] ?? [];
check('Trial balance balances', ($tb['balanced'] ?? false) === true && $tb['totalDebit'] === $tb['totalCredit'], ($tb['totalDebit'] ?? '?') . ' / ' . ($tb['totalCredit'] ?? '?'));
$bs = $a->get('/api/finance/balance-sheet')['json']['data'] ?? [];
check('Balance sheet balances (assets = liabilities + equity)', ($bs['balanced'] ?? false) === true, ($bs['totalAssets'] ?? '?') . ' / ' . ($bs['totalLiabilitiesEquity'] ?? '?'));
$pl = $a->get('/api/finance/profit-loss')['json']['data'] ?? [];
check('P&L: revenue 800.00 from the one completed sale', cents($pl['totalRevenue'] ?? 0) === 80000, json_encode([$pl['totalRevenue'] ?? null, $pl['netProfit'] ?? null]));
$v = $a->get('/api/inventory/valuation')['json']['data'] ?? [];
check('Inventory ledger account = Σ qty × average cost', abs((float)($v['total'][0]['value'] ?? 0) - (float)($v['ledgerBalance'] ?? -1)) < 0.05,
    json_encode([$v['total'][0]['value'] ?? null, $v['ledgerBalance'] ?? null]));

// ============================================================ reports + misc
foreach (['sales', 'receivables', 'inventory', 'purchasing', 'hr', 'finance'] as $rep) {
    $r = $a->get("/api/reports/$rep?from=" . date('Y-01-01') . "&to=$today");
    check("Report $rep (kpis, charts, tables)", $r['status'] === 200 && isset($r['json']['data']['kpis'], $r['json']['data']['charts']), status($r));
}
$tables = array_keys($a->get('/api/reports/sales')['json']['data']['tables'] ?? []);
$r = $a->request('GET', '/api/reports/sales?format=csv&table=' . ($tables[0] ?? 'x'), null, true, ['Accept: text/csv']);
check('CSV export with UTF-8 BOM', $r['status'] === 200 && str_starts_with($r['body'], "\xEF\xBB\xBF") && str_contains(implode('', $r['headers']['content-type'] ?? []), 'text/csv'), (string)$r['status']);
$r = $a->get('/api/dashboard');
check('Dashboard KPIs', $r['status'] === 200 && isset($r['json']['data']['sales']), status($r));

$r = $u->get('/api/notifications/count');
$n = (int)($r['json']['data']['unread'] ?? 0);
$r2 = $u->post('/api/notifications/read-all');
$r3 = $u->get('/api/notifications/count');
check('Employee notified (leave, payslip, request); read-all clears', $n >= 2 && $r2['status'] === 200 && (int)($r3['json']['data']['unread'] ?? -1) === 0, "unread $n");
$r = $a->get('/api/audit');
check('Audit trail records the salary/settings changes', $r['status'] === 200 && count($r['json']['data'] ?? []) >= 1, status($r));

$n = new HttpClient($base);
$n->page('/login');
$n->post('/api/auth/login', ['company_code' => 'nimbus', 'email' => 'admin@nimbus.test', 'password' => 'Demo@12345']);
$r = $n->get("/api/sales/orders/$so1");
$r2 = $n->get("/api/hr/employees/$e1");
$r3 = $n->post("/api/sales/orders/$so1/payments", $pay('1.00'));
check('Tenant isolation: another company cannot read or pay these records (404)', $r['status'] === 404 && $r2['status'] === 404 && $r3['status'] === 404,
    "{$r['status']} {$r2['status']} {$r3['status']}");
$r = $a->request('POST', '/api/finance/journals', ['date' => $today, 'description' => 'x', 'lines' => []], false);
check('CSRF: write without token refused (419/403)', in_array($r['status'], [403, 419], true), (string)$r['status']);
$r = $a->get('/api/sales/customers?search[$ne]=x&sort[$gt]=1');
check('Operator injection in list parameters ignored', $r['status'] === 200, (string)$r['status']);

// clean-up + report: see the shutdown function registered at set-up
