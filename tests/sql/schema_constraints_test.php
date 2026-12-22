<?php
declare(strict_types=1);

/**
 * EnterpriseHub — Phase 3 schema constraint tests.
 *
 * Proves that integrity and tenant-isolation rules are enforced by the
 * DATABASE itself (not only by PHP). Each test either expects success or
 * expects the DBMS to reject the statement.
 *
 * Usage:  php tests/sql/schema_constraints_test.php [host] [port] [user] [password]
 * Runs inside a transaction that is rolled back at the end, so the
 * database is left unchanged. (DDL-free, so rollback is complete.)
 */

$host = $argv[1] ?? '127.0.0.1';
$port = $argv[2] ?? '3306';
$user = $argv[3] ?? 'root';
$pass = $argv[4] ?? (getenv('MYSQL_PWD') ?: '');

$pdo = new PDO("mysql:host=$host;port=$port;dbname=enterprisehub;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
// Same session settings the application's Database class uses: strict mode turns
// data problems (bad generated-column writes, truncation) into errors, not warnings.
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

$results = [];
$pass_count = 0;
$fail_count = 0;

/** Run a statement that MUST succeed. */
function ok(string $name, callable $fn): void {
    global $results, $pass_count, $fail_count;
    try {
        $fn();
        $results[] = ['PASS', $name, 'accepted'];
        $pass_count++;
    } catch (Throwable $e) {
        $results[] = ['FAIL', $name, 'unexpected error: ' . $e->getMessage()];
        $fail_count++;
    }
}

/** Run a statement that MUST be rejected; $expect is a fragment of the expected error. */
function rejects(string $name, string $expect, callable $fn): void {
    global $pdo, $results, $pass_count, $fail_count;
    $pdo->exec('SAVEPOINT t');
    try {
        $fn();
        $results[] = ['FAIL', $name, 'statement was ACCEPTED but should be rejected'];
        $fail_count++;
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (stripos($msg, $expect) !== false) {
            $results[] = ['PASS', $name, 'rejected: ' . short($msg)];
            $pass_count++;
        } else {
            $results[] = ['FAIL', $name, 'rejected for wrong reason: ' . short($msg)];
            $fail_count++;
        }
    }
    $pdo->exec('ROLLBACK TO SAVEPOINT t');
}

/** Assert a scalar query result. */
function equals(string $name, string $sql, $expected, array $params = []): void {
    global $pdo, $results, $pass_count, $fail_count;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $actual = $st->fetchColumn();
    if ((string)$actual === (string)$expected) {
        $results[] = ['PASS', $name, "= $actual"];
        $pass_count++;
    } else {
        $results[] = ['FAIL', $name, "expected $expected, got " . var_export($actual, true)];
        $fail_count++;
    }
}

function short(string $msg): string {
    $msg = preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d+ /', '', $msg);
    return mb_strimwidth($msg, 0, 110, '…');
}

function q(string $sql, array $p = []): PDOStatement {
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
}
function id(): int { global $pdo; return (int)$pdo->lastInsertId(); }

// ---------------------------------------------------------------------------
$pdo->beginTransaction();

// ---- fixture: platform + two tenants ---------------------------------------
q("INSERT INTO subscription_plans (code,name,price_monthly,max_users,max_employees,max_warehouses) VALUES ('t-basic','Basic',0,5,10,1)");
$plan = id();
q("INSERT INTO platform_admins (name,email,password_hash) VALUES ('Root','t-root@x.test','x')");
$admin = id();

q("INSERT INTO tenants (name,slug,email,status) VALUES ('Alpha','t-alpha','a@x.test','active')");
$A = id();
q("INSERT INTO tenants (name,slug,email,status) VALUES ('Beta','t-beta','b@x.test','active')");
$B = id();

foreach ([$A, $B] as $t) {
    q("INSERT INTO tenant_settings (tenant_id) VALUES (?)", [$t]);
}
q("INSERT INTO users (tenant_id,name,email,password_hash) VALUES (?,?,?,?)", [$A, 'Ann', 'ann@x.test', 'x']); $userA = id();
q("INSERT INTO users (tenant_id,name,email,password_hash) VALUES (?,?,?,?)", [$B, 'Bob', 'bob@x.test', 'x']); $userB = id();
q("INSERT INTO roles (tenant_id,name) VALUES (?, 'Admin')", [$A]); $roleA = id();
q("INSERT INTO roles (tenant_id,name) VALUES (?, 'Admin')", [$B]); $roleB = id();

q("INSERT INTO warehouses (tenant_id,code,name) VALUES (?,'W1','Main')", [$A]); $whA1 = id();
q("INSERT INTO warehouses (tenant_id,code,name) VALUES (?,'W2','Second')", [$A]); $whA2 = id();
q("INSERT INTO warehouses (tenant_id,code,name) VALUES (?,'W1','Main')", [$B]); $whB = id();
q("INSERT INTO products (tenant_id,sku,name,sale_price) VALUES (?,'P-1','Widget',100)", [$A]); $prodA = id();
q("INSERT INTO products (tenant_id,sku,name,sale_price) VALUES (?,'P-1','Widget',100)", [$B]); $prodB = id();
q("INSERT INTO customers (tenant_id,customer_code,name) VALUES (?,'C-1','Acme')", [$A]); $custA = id();
q("INSERT INTO customers (tenant_id,customer_code,name) VALUES (?,'C-1','Bolt')", [$B]); $custB = id();
q("INSERT INTO departments (tenant_id,code,name) VALUES (?,'HR','Human Resources')", [$A]); $deptA = id();
q("INSERT INTO employees (tenant_id,employee_code,first_name,last_name,email,date_of_birth,gender,hire_date,department_id,basic_salary)
   VALUES (?,'E-1','Sara','Khan','sara@x.test','1995-01-01','female','2022-01-01',?,100000)", [$A, $deptA]); $empA = id();
q("INSERT INTO accounts (tenant_id,code,name,account_type) VALUES (?,'1010','Cash','asset')", [$A]); $cashA = id();
q("INSERT INTO accounts (tenant_id,code,name,account_type) VALUES (?,'4010','Sales','revenue')", [$A]); $salesA = id();
q("INSERT INTO accounts (tenant_id,code,name,account_type) VALUES (?,'1010','Cash','asset')", [$B]); $cashB = id();
q("INSERT INTO journal_entries (tenant_id,entry_no,entry_date,description) VALUES (?,'JE-1','2026-01-01','Test')", [$A]); $jeA = id();

// ---------------------------------------------------------------------------
// 1. TENANT ISOLATION ENFORCED BY COMPOSITE FOREIGN KEYS
// ---------------------------------------------------------------------------
ok('Same-tenant sales order (A order → A customer, A warehouse)', fn() =>
    q("INSERT INTO sales_orders (tenant_id,order_no,customer_id,warehouse_id,order_date) VALUES (?,?,?,?,CURDATE())", [$A, 'SO-1', $custA, $whA1]));

rejects('Cross-tenant: tenant A order referencing tenant B customer', 'foreign key', fn() =>
    q("INSERT INTO sales_orders (tenant_id,order_no,customer_id,warehouse_id,order_date) VALUES (?,?,?,?,CURDATE())", [$A, 'SO-X', $custB, $whA1]));

rejects('Cross-tenant: user of A given role of B', 'foreign key', fn() =>
    q("INSERT INTO user_roles (tenant_id,user_id,role_id) VALUES (?,?,?)", [$A, $userA, $roleB]));

rejects('Cross-tenant: forged tenant_id (B) on A user/role pair', 'foreign key', fn() =>
    q("INSERT INTO user_roles (tenant_id,user_id,role_id) VALUES (?,?,?)", [$B, $userA, $roleA]));

rejects('Cross-tenant: A journal line posted to B account', 'foreign key', fn() =>
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,debit) VALUES (?,?,1,?,10)", [$A, $jeA, $cashB]));

rejects('Cross-tenant: stock of B product in A warehouse', 'foreign key', fn() =>
    q("INSERT INTO stock_movements (tenant_id,product_id,warehouse_id,movement_type,quantity) VALUES (?,?,?,'opening',5)", [$A, $prodB, $whA1]));

// ---------------------------------------------------------------------------
// 2. TENANT-SCOPED UNIQUE CONSTRAINTS
// ---------------------------------------------------------------------------
equals('Same SKU allowed in two different tenants', "SELECT COUNT(*) FROM products WHERE sku='P-1' AND tenant_id IN (?,?)", 2, [$A, $B]);
rejects('Duplicate SKU inside one tenant', 'Duplicate entry', fn() =>
    q("INSERT INTO products (tenant_id,sku,name) VALUES (?,'P-1','Copy')", [$A]));
rejects('Duplicate user e-mail inside one tenant', 'Duplicate entry', fn() =>
    q("INSERT INTO users (tenant_id,name,email,password_hash) VALUES (?,?,?,?)", [$A, 'Ann2', 'ann@x.test', 'x']));
ok('Same user e-mail in another tenant', fn() =>
    q("INSERT INTO users (tenant_id,name,email,password_hash) VALUES (?,?,?,?)", [$B, 'Ann', 'ann@x.test', 'x']));

// ---------------------------------------------------------------------------
// 3. ONE ACTIVE SUBSCRIPTION (generated column + unique)
// ---------------------------------------------------------------------------
ok('First active subscription', fn() =>
    q("INSERT INTO tenant_subscriptions (tenant_id,plan_id,start_date,status,price_monthly) VALUES (?,?,'2026-01-01','active',0)", [$A, $plan]));
ok('Expired subscriptions do not collide', fn() => [
    q("INSERT INTO tenant_subscriptions (tenant_id,plan_id,start_date,end_date,status,price_monthly) VALUES (?,?,'2025-01-01','2025-12-31','expired',0)", [$A, $plan]),
    q("INSERT INTO tenant_subscriptions (tenant_id,plan_id,start_date,end_date,status,price_monthly) VALUES (?,?,'2024-01-01','2024-12-31','expired',0)", [$A, $plan]),
]);
rejects('Second ACTIVE subscription for same tenant', 'Duplicate entry', fn() =>
    q("INSERT INTO tenant_subscriptions (tenant_id,plan_id,start_date,status,price_monthly) VALUES (?,?,'2026-06-01','active',0)", [$A, $plan]));

// ---------------------------------------------------------------------------
// 4. CHECK CONSTRAINTS
// ---------------------------------------------------------------------------
rejects('Negative stock level', 'chk_stock_levels_non_negative', fn() =>
    q("INSERT INTO stock_levels (tenant_id,product_id,warehouse_id,quantity) VALUES (?,?,?,-1)", [$A, $prodA, $whA1]));
rejects('Journal line with BOTH debit and credit', 'chk_journal_lines_one_side', fn() =>
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,debit,credit) VALUES (?,?,1,?,10,10)", [$A, $jeA, $cashA]));
rejects('Journal line with zero amounts', 'chk_journal_lines_one_side', fn() =>
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,debit,credit) VALUES (?,?,1,?,0,0)", [$A, $jeA, $cashA]));
rejects('Journal line with negative debit', 'chk_journal_lines_one_side', fn() =>
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,debit) VALUES (?,?,1,?,-5)", [$A, $jeA, $cashA]));
ok('Valid one-sided journal lines', fn() => [
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,debit) VALUES (?,?,1,?,50)", [$A, $jeA, $cashA]),
    q("INSERT INTO journal_lines (tenant_id,journal_entry_id,line_no,account_id,credit) VALUES (?,?,2,?,50)", [$A, $jeA, $salesA]),
]);
rejects('Posted journal entry without posted_at', 'chk_journal_entries_posted', fn() =>
    q("INSERT INTO journal_entries (tenant_id,entry_no,entry_date,description,status) VALUES (?,'JE-2',CURDATE(),'x','posted')", [$A]));
rejects('Stock transfer to the same warehouse', 'chk_stock_transfers_distinct', fn() =>
    q("INSERT INTO stock_transfers (tenant_id,transfer_no,from_warehouse_id,to_warehouse_id,transfer_date) VALUES (?,'TR-1',?,?,CURDATE())", [$A, $whA1, $whA1]));
rejects('Attendance check-out before check-in', 'chk_attendance_times', fn() =>
    q("INSERT INTO attendance (tenant_id,employee_id,attendance_date,check_in,check_out,status) VALUES (?,?,CURDATE(),'17:00','09:00','present')", [$A, $empA]));
rejects('Leave ending before it starts', 'chk_leave_requests_dates', fn() =>
    q("INSERT INTO leave_types (tenant_id,name) VALUES (?, 'Annual')", [$A]) &&
    q("INSERT INTO leave_requests (tenant_id,employee_id,leave_type_id,start_date,end_date,days) VALUES (?,?,LAST_INSERT_ID(),'2026-05-10','2026-05-01',1)", [$A, $empA]));
rejects('Termination before hire date', 'chk_employees_termination', fn() =>
    q("UPDATE employees SET termination_date='2020-01-01' WHERE id=?", [$empA]));
rejects('Negative salary', 'chk_employees_salary', fn() =>
    q("UPDATE employees SET basic_salary=-1 WHERE id=?", [$empA]));
rejects('Performance rating 6 (allowed 1–5)', 'chk_reviews_rating', fn() =>
    q("INSERT INTO performance_reviews (tenant_id,employee_id,reviewer_id,period_start,period_end,rating) VALUES (?,?,?,'2026-01-01','2026-06-30',6)", [$A, $empA, $userA]));
rejects('Stock adjustment "increase" with reason "damaged"', 'chk_stock_adj_reason', fn() =>
    q("INSERT INTO stock_adjustments (tenant_id,adjustment_no,warehouse_id,product_id,adjustment_type,quantity,reason) VALUES (?,'ADJ-1',?,?,'increase',1,'damaged')", [$A, $whA1, $prodA]));
rejects('Invalid company slug (uppercase/space)', 'chk_tenants_slug', fn() =>
    q("INSERT INTO tenants (name,slug,email) VALUES ('Bad','Bad Slug','x@x.test')"));
rejects('Tax rate above 100%', 'chk_settings_sales_tax', fn() =>
    q("UPDATE tenant_settings SET sales_tax_rate=150 WHERE tenant_id=?", [$A]));
rejects('Tenant backup log without tenant', 'chk_backup_logs_scope', fn() =>
    q("INSERT INTO backup_logs (admin_id,scope,file_name,status) VALUES (?,'tenant','f.sql','success')", [$admin]));
rejects('Invalid JSON in audit log', 'old_values', fn() =>
    q("INSERT INTO audit_logs (table_name,record_id,action,old_values) VALUES ('x',1,'UPDATE','{not json')"));

// ---------------------------------------------------------------------------
// 5. UNIQUE BUSINESS RULES
// ---------------------------------------------------------------------------
ok('Attendance for an employee/day', fn() =>
    q("INSERT INTO attendance (tenant_id,employee_id,attendance_date,check_in,check_out,status) VALUES (?,?,'2026-03-02','09:00','17:30','present')", [$A, $empA]));
rejects('Second attendance row same employee same day', 'Duplicate entry', fn() =>
    q("INSERT INTO attendance (tenant_id,employee_id,attendance_date,status) VALUES (?,?,'2026-03-02','absent')", [$A, $empA]));
ok('1:1 user ↔ employee link', fn() => q("UPDATE users SET employee_id=? WHERE id=?", [$empA, $userA]));
rejects('Second user linked to the same employee (1:1)', 'Duplicate entry', fn() =>
    q("INSERT INTO users (tenant_id,employee_id,name,email,password_hash) VALUES (?,?,?,?,?)", [$A, $empA, 'Dup', 'dup@x.test', 'x']));

// ---------------------------------------------------------------------------
// 6. GENERATED COLUMNS
// ---------------------------------------------------------------------------
equals('attendance.worked_minutes (09:00 → 17:30)', "SELECT worked_minutes FROM attendance WHERE tenant_id=? AND employee_id=? AND attendance_date='2026-03-02'", 510, [$A, $empA]);

$so = (int)q("SELECT id FROM sales_orders WHERE tenant_id=? AND order_no='SO-1'", [$A])->fetchColumn();
q("INSERT INTO sales_order_items (tenant_id,sales_order_id,product_id,quantity,unit_price,discount_pct) VALUES (?,?,?,3,200,10)", [$A, $so, $prodA]);
equals('sales_order_items.line_total = 3 × 200 × 0.90', "SELECT line_total FROM sales_order_items WHERE tenant_id=? AND sales_order_id=?", '540.00', [$A, $so]);

q("INSERT INTO stock_movements (tenant_id,product_id,warehouse_id,movement_type,quantity) VALUES (?,?,?,'sale',4)", [$A, $prodA, $whA1]);
equals('stock_movements.quantity_change is negative for a sale', "SELECT quantity_change FROM stock_movements WHERE tenant_id=? ORDER BY id DESC LIMIT 1", '-4.000', [$A]);

q("INSERT INTO payroll_runs (tenant_id,period_year,period_month,processed_by) VALUES (?,2026,3,?)", [$A, $userA]);
$run = id();
q("INSERT INTO payslips (tenant_id,payroll_run_id,employee_id,basic_salary,allowances,deductions,working_days,paid_days,leave_deduction,tax_amount)
   VALUES (?,?,?,100000,20000,5000,26,26,0,6000)", [$A, $run, $empA]);
equals('payslips.net_pay = 100000+20000−5000−0−6000', "SELECT net_pay FROM payslips WHERE payroll_run_id=?", '109000.00', [$run]);

rejects('Writing a generated column directly', 'generated', fn() =>
    q("UPDATE payslips SET net_pay = 1 WHERE payroll_run_id=?", [$run]));

// ---------------------------------------------------------------------------
// 7. REFERENTIAL ACTIONS
// ---------------------------------------------------------------------------
rejects('Delete customer that has orders (RESTRICT)', 'foreign key', fn() =>
    q("DELETE FROM customers WHERE id=?", [$custA]));
ok('Delete draft order cascades to its lines', fn() => q("DELETE FROM sales_orders WHERE id=?", [$so]));
equals('Order lines removed by ON DELETE CASCADE', "SELECT COUNT(*) FROM sales_order_items WHERE sales_order_id=?", 0, [$so]);

// ---------------------------------------------------------------------------
// 8. TRANSACTION ROLLBACK (atomicity)
// ---------------------------------------------------------------------------
$before = (int)q("SELECT COUNT(*) FROM customers WHERE tenant_id=?", [$A])->fetchColumn();
$pdo->exec('SAVEPOINT atomic');
try {
    q("INSERT INTO customers (tenant_id,customer_code,name) VALUES (?,'C-2','Good row')", [$A]);
    q("INSERT INTO customers (tenant_id,customer_code,name) VALUES (?,'C-1','Duplicate code')", [$A]); // fails
} catch (PDOException) {
    $pdo->exec('ROLLBACK TO SAVEPOINT atomic');
}
equals('Multi-statement unit rolled back completely (no partial insert)', "SELECT COUNT(*) FROM customers WHERE tenant_id=?", $before, [$A]);

// ---------------------------------------------------------------------------
$pdo->rollBack();   // leave database untouched

// ---------------------------------------------------------------------------
$w = 0;
foreach ($results as $r) { $w = max($w, mb_strlen($r[1])); }
foreach ($results as $i => [$status, $name, $detail]) {
    printf("%2d. [%s] %s  %s\n", $i + 1, $status, str_pad($name, $w), $detail);
}
printf("\n%d passed, %d failed, %d total\n", $pass_count, $fail_count, $pass_count + $fail_count);
exit($fail_count === 0 ? 0 : 1);
