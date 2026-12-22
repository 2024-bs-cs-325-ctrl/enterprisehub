# EnterpriseHub — Phase 1: Requirements Analysis & Architecture

> Multi-tenant ERP · PHP 8 (OOP, PDO) · MySQL 8 / MariaDB 10.11 (InnoDB, utf8mb4) · Bootstrap 5 · Chart.js
> Status: **Phase 1 complete — architecture frozen, awaiting Phase 2 (database design & ERD).**

---

## 1. Environment findings

| Item | Found | Consequence for design |
|---|---|---|
| Web server | XAMPP Apache (`C:\xampp`) | Served via a directory junction `htdocs\enterprisehub → adbms\public` so source stays in the `adbms` folder and **only `public/` is web-reachable** (config, app code, SQL are outside the document root). |
| PHP | 8.5.12, extensions: PDO, pdo_mysql, mbstring, openssl, session, json | OOP + strict types + enums available. **No `gd`/`zip`** → PDF invoices produced by an in-house minimal PDF writer (text, lines, tables; no images needed). No Composer dependencies. |
| Database | **MariaDB 10.11.16** (XAMPP ships MariaDB, not Oracle MySQL) | All SQL is written in the common dialect of **MySQL 8.0 and MariaDB 10.11**: CHECK constraints, CTEs (incl. recursive), window functions, SIGNAL, generated columns, composite FKs all work on both. Avoided: MySQL-only `JSON_TABLE`, MariaDB-only `SEQUENCE`/system-versioned tables. |
| Backup tooling | `mariadb-dump.exe` / `mysqldump.exe` present | Used by the backup service (Super Admin) and documented recovery procedure. |
| DB credentials | root is password-protected | A dedicated least-privilege application account (`enterprisehub_app`) will be created in Phase 3; credentials live only in `config/database.local.php` (git-ignored, outside web root). |

---

## 2. Assumptions (stated before implementation)

1. **"MySQL 8+"** is satisfied by writing portable SQL that runs on MySQL 8 *and* on the MariaDB bundled with XAMPP. Tests are executed against the installed MariaDB.
2. **Super Administrators are platform staff, not tenant users.** They live in a separate `platform_admins` table and cannot be created through company registration. This keeps every row in `users` tenant-owned (no nullable `tenant_id` holes in isolation logic).
3. **Company registration creates a tenant in `pending` status.** A Super Admin must approve it before its users can log in. Suspended tenants are blocked at the authentication middleware on every request (not just at login).
4. **Roles are per-tenant; permissions are global.** Permissions are a fixed catalogue (`module.action`, e.g. `inventory.adjust`). Each new tenant is provisioned with default roles (Company Admin, HR Manager, Accountant, Sales Officer, Store Keeper, Purchase Officer, Employee) which the Company Admin can edit or extend.
5. **Forgot password:** no SMTP server is available on XAMPP by default. Reset tokens are generated (random 32 bytes), stored **hashed** with a 30-minute expiry, and "sent" through a `Mailer` abstraction whose development driver writes the message to `storage/mail/`. Switching to SMTP is a config change.
6. **Currency:** one base currency per tenant (set in company settings); no multi-currency conversion. Money stored as `DECIMAL(15,2)`, quantities `DECIMAL(12,3)`, unit costs `DECIMAL(15,4)`.
7. **Inventory valuation method:** moving weighted-average cost, recalculated on every stock receipt. COGS is posted at the average cost at the time of sale.
8. **Tax:** a single sales-tax rate per tenant (settings) applied at line level; tax collected is posted to a *Sales Tax Payable* liability account.
9. **Payroll:** monthly. Net pay = basic salary + allowances − deductions − unpaid-leave deduction (basic ÷ working days × unpaid absent days) − tax (flat % from settings). Posting: Dr Salaries Expense / Cr Salaries Payable; payment: Dr Salaries Payable / Cr Cash/Bank.
10. **Front-end libraries (Bootstrap 5, Bootstrap Icons, Chart.js)** are stored locally in `public/assets/vendor/` so the viva demo works offline.
11. **Subscription plans** are enforced as limits (max users, max employees, max warehouses) checked in the service layer before inserts; payments for plans are recorded, not processed through a real gateway.

---

## 3. Requirements analysis

### 3.1 Actors and capabilities

| Actor | Scope | Key capabilities |
|---|---|---|
| **Super Administrator** | Whole platform | Approve / suspend / reactivate tenants, manage subscription plans, assign plans, view all users (read-only), platform statistics, platform audit log, trigger database backups. **Cannot** read tenant business data (sales, payroll…) — privacy by design. |
| **Company Administrator** | One tenant | Company profile & settings, users, roles & permissions, all modules, company analytics. |
| **Employee (and functional roles)** | One tenant, permission-limited | Only modules granted by role. Every employee user has a self-service area: own profile, own attendance, own payslips, leave applications. |

### 3.2 Functional requirements by module (traceability)

| Module | Functional requirements | Core tables | Key DB objects |
|---|---|---|---|
| Platform | Tenant registration, approval, suspension, plans, platform stats | `tenants`, `subscription_plans`, `tenant_subscriptions`, `tenant_settings`, `platform_admins` | `sp_provision_tenant`, `vw_platform_tenant_stats` |
| Identity & Access | Login, logout, forgot/reset password, RBAC, sessions, lockout | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `password_resets`, `login_attempts` | unique `(tenant_id, email)` |
| HR | Employees, departments, designations, attendance, leave, payroll, salary history, performance | `departments`, `designations`, `employees`, `employee_salary_history`, `attendance`, `leave_types`, `leave_allocations`, `leave_requests`, `payroll_runs`, `payslips`, `performance_reviews` | `sp_calculate_payroll`, `trg_employee_salary_audit`, `vw_employee_overview` |
| Inventory | Products, categories (hierarchical), warehouses, stock in/out, transfers, adjustments, low-stock alerts, movement history, valuation | `product_categories`, `products`, `warehouses`, `stock_levels`, `stock_movements`, `stock_transfers`, `stock_transfer_items`, `stock_adjustments` | `sp_transfer_stock`, `trg_stock_movement_apply`, `vw_inventory_overview` |
| Finance | Chart of accounts, income, expenses, journals, ledger, AP, AR, P&L, balance sheet | `accounts`, `journal_entries`, `journal_lines`, `financial_transactions` | `sp_post_journal_entry`, `sp_record_financial_transaction`, `trg_journal_*`, `vw_trial_balance`, `vw_financial_overview` |
| Sales | Customers, sales orders, invoices, payments, balances, analytics | `customers`, `sales_orders`, `sales_order_items`, `invoices`, `customer_payments` | `sp_process_sales_order`, `sp_record_customer_payment`, `vw_sales_summary`, `vw_customer_balances` |
| Procurement | Suppliers, purchase requests, POs, goods receipts, supplier invoices, payments | `suppliers`, `purchase_requests`, `purchase_request_items`, `purchase_orders`, `purchase_order_items`, `goods_receipts`, `goods_receipt_items`, `supplier_invoices`, `supplier_payments` | `sp_process_purchase_order`, `sp_receive_goods`, `vw_purchase_summary` |
| Reports | Dashboards, monthly revenue/expenses/profit, module reports, statements, CSV/PDF | (reads from all) | `sp_generate_company_report`, all views |
| Cross-cutting | Notifications, activity log, audit trail, backups | `notifications`, `activity_logs`, `audit_logs`, `backup_logs` | audit triggers |

### 3.3 Non-functional requirements

| Category | Requirement | How it is met |
|---|---|---|
| Isolation | No cross-tenant read/write | 3 layers — see §6 |
| Integrity | No orphan or cross-tenant references; balanced books; no negative stock | Composite tenant FKs, CHECK constraints, triggers, transactional procedures |
| Atomicity | Multi-table business operations all-or-nothing | Stored procedures with `START TRANSACTION … COMMIT` + `EXIT HANDLER … ROLLBACK; RESIGNAL`; PHP `Database::transaction()` wrapper |
| Security | OWASP Top-10 basics | Prepared statements, `password_hash` (bcrypt/argon2id), CSRF tokens, output escaping, secure cookies, session regeneration, rate-limited login, least-privilege DB user |
| Performance | Dashboards < 1 s on seed data (~thousands of rows/tenant) | Every index leads with `tenant_id`; covering composite indexes for reports; `EXPLAIN` evidence in Phase 8 |
| Auditability | Who changed what, when | Trigger-based `audit_logs` (old/new JSON) + application `activity_logs` |
| Usability | Responsive SaaS UI | Bootstrap 5 grid, collapsible sidebar, AJAX tables with search/sort/paginate |
| Recoverability | Backup & restore | Logical dumps (full + per-tenant CSV), documented restore & PITR strategy |

---

## 4. System architecture

### 4.1 Layered view

```mermaid
flowchart TB
    subgraph Browser
      UI[Page shell HTML + Bootstrap 5]
      JS[JS modules: api.js, datatable.js, forms.js, charts.js]
    end
    subgraph Apache["Apache + PHP 8 (public/ only)"]
      FC[public/index.php — front controller]
      R[Router]
      MW[Middleware pipeline<br/>SecureSession → Auth → TenantContext → CSRF → Permission → SubscriptionLimit]
      C[Controllers<br/>Page controllers / API controllers]
      S[Services — business rules & transactions]
      M[Models / Repositories — TenantScopedRepository]
      DB[(Database PDO wrapper)]
    end
    subgraph MariaDB/MySQL
      T[(InnoDB tables)]
      P[Stored procedures]
      TR[Triggers]
      V[Views]
    end
    UI --> JS -->|fetch JSON + X-CSRF-Token| FC
    UI -->|GET page| FC
    FC --> R --> MW --> C --> S --> M --> DB --> T
    S -->|CALL| P
    P --> T
    T -.fires.-> TR
    M -->|SELECT| V
```

### 4.2 Request lifecycle (API example: confirm a sales order)

1. `POST /api/sales/orders/42/confirm` with header `X-CSRF-Token`.
2. **SecureSession** starts session (HttpOnly, SameSite=Strict, strict mode, idle timeout).
3. **Auth** verifies the session user; **TenantContext** loads `tenant_id` *from the session only* and checks the tenant is `active`.
4. **CSRF** compares the header token with the session token (`hash_equals`).
5. **Permission** checks `sales.confirm` against the user's cached permission set.
6. `SalesOrderController::confirm()` validates input → `SalesService::confirmOrder(42)`.
7. Service sets connection variables `@app_tenant_id`, `@app_user_id` (used by audit triggers), then `CALL sp_process_sales_order(tenant, 42, user)`.
8. Procedure, in one transaction: locks rows (`SELECT … FOR UPDATE`), verifies stock, writes `stock_movements` (trigger updates `stock_levels`, CHECK rejects negatives), creates invoice, posts a **balanced** journal entry (AR/Revenue/Tax, COGS/Inventory). Any error → ROLLBACK + RESIGNAL.
9. Controller returns a uniform JSON envelope; the JS shows a toast and refreshes the table.

### 4.3 Front-end strategy
- **Server-rendered page shells** (PHP views: layout, sidebar filtered by permissions, CSRF meta tag) + **data via REST API** (`fetch`). Presentation and processing are separated: views contain no SQL or business logic.
- Reusable JS components: `Api` (fetch wrapper, CSRF header, error handling), `DataTable` (server-side search/sort/pagination), `FormModal` (validation + submit), `Confirm` dialog, `Toast`, chart helpers.
- Three dashboards: `/platform` (Super Admin), `/dashboard` (Company Admin / managers — widgets shown per permission), `/me` (Employee self-service).

### 4.4 Directory structure

```
adbms/
├── app/
│   ├── Config/            config.php, database.local.php (ignored), permissions catalogue
│   ├── Core/              Database, Router, Request, Response, Session, View, Validator, Csrf, Mailer, PdfWriter, Csv
│   ├── Middleware/        SecureSession, Authenticate, PlatformAdminOnly, TenantContext, VerifyCsrf, RequirePermission, RateLimit
│   ├── Models/            BaseRepository, TenantScopedRepository, + one repository per aggregate
│   ├── Services/          AuthService, TenantService, HrService, PayrollService, InventoryService,
│   │                      SalesService, ProcurementService, FinanceService, ReportService,
│   │                      NotificationService, AuditService, BackupService, SubscriptionService
│   ├── Controllers/
│   │   ├── Web/           page controllers (render shells)
│   │   └── Api/           JSON controllers per module
│   ├── Helpers/           e(), money(), dates, paginator
│   └── Views/             layouts/, partials/, pages per module
├── routes/                web.php, api.php
├── public/                ← Apache document root (junction)
│   ├── index.php          front controller
│   ├── .htaccess          rewrite to index.php, deny dotfiles
│   └── assets/            css/, js/, img/, vendor/ (bootstrap, icons, chart.js)
├── database/
│   ├── schema.sql  seed.sql  procedures.sql  triggers.sql  views.sql  indexes.sql
│   ├── install.php        ordered installer + verification
│   └── erd/               ERD (Mermaid source + rendered)
├── storage/               logs/, mail/, backups/, exports/   (outside web root)
├── tests/                 PHP test runner, API/integration tests, SQL tests
└── docs/                  phase reports, API docs, install guide, testing doc, report, viva notes
```

### 4.5 Key classes and responsibilities

| Class | Responsibility |
|---|---|
| `Core\Database` | Single PDO instance (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES=false`, utf8mb4), `transaction(callable)` with nested-safe savepoints, `call(procedure, params)`, sets `@app_tenant_id/@app_user_id`. |
| `Core\TenantContext` | Immutable holder of the current `tenant_id`, `user_id`, permissions — populated **only** by middleware from the session. |
| `Models\TenantScopedRepository` | Base for all tenant data. Every `find/list/insert/update/delete` automatically adds `tenant_id = :ctx_tenant`; inserts ignore any `tenant_id` in input. Generic paginated list with whitelisted sort/search columns. |
| `Core\Validator` | Declarative rules (`required|email|max:120|decimal|exists:customers`) — `exists` is tenant-aware. |
| `Core\Response` | JSON envelope `{success, data, message, errors, meta}`; maps exceptions to 400/401/403/404/409/422/500 without leaking SQL. |
| Services | Business rules; open transactions; call stored procedures; emit notifications and activity logs. |

---

## 5. API design conventions

- Base path `/api`, resource-oriented, JSON in/out.
- `GET /api/{module}/{resource}?page=1&per_page=20&search=&sort=name&dir=asc&filter[status]=…`
- `GET /api/{module}/{resource}/{id}`, `POST` (create), `PUT` (update), `DELETE` (soft or hard per entity), plus action endpoints for state transitions (`POST /api/sales/orders/{id}/confirm`, `/api/procurement/receipts`, `/api/hr/payroll/{id}/approve`).
- Envelope: `{ "success": true, "data": …, "meta": {"page":1,"per_page":20,"total":134} }`; errors: `{ "success": false, "message": "…", "errors": {"field": ["…"]} }`.
- Status codes: 200/201 success, 401 unauthenticated, 403 no permission / wrong tenant (returned as **404** for foreign IDs so existence is not leaked), 409 business conflict (insufficient stock, unbalanced journal), 422 validation, 429 rate-limited.
- Exports: `GET /api/reports/{report}.csv`, `GET /api/sales/invoices/{id}/pdf`.

---

## 6. Multi-tenancy & security design

**Model:** shared database, shared schema, `tenant_id` discriminator.

### 6.1 Three layers of tenant isolation

| Layer | Mechanism |
|---|---|
| **1. Application** | `tenant_id` comes **only** from the server session via `TenantContext`; never read from request input. All tenant data access goes through `TenantScopedRepository`, which always appends the tenant predicate. Foreign IDs in input are validated with tenant-aware `exists` rules. |
| **2. Database constraints** | Every tenant table has `tenant_id` and a `UNIQUE (tenant_id, id)` key. Child tables reference parents with **composite foreign keys** `(tenant_id, parent_id) → parent(tenant_id, id)`. The database itself therefore *cannot* store a sales order of tenant A pointing at a customer of tenant B — even if the application had a bug. Uniqueness is tenant-scoped, e.g. `UNIQUE (tenant_id, sku)`, `UNIQUE (tenant_id, email)`, `UNIQUE (tenant_id, invoice_no)`. |
| **3. Procedures** | Every stored procedure takes `p_tenant_id` and validates each referenced row belongs to it before acting; violations `SIGNAL SQLSTATE '45000'`. |

### 6.2 Security controls

| Threat | Control |
|---|---|
| SQL injection | PDO prepared statements only, native prepares; sort/column names via whitelist. |
| Password theft | `password_hash(PASSWORD_DEFAULT)`, `password_needs_rehash` on login; reset tokens stored as SHA-256 hashes with expiry, single use. |
| Brute force | `login_attempts` table → lockout after 5 failures / 15 min per email+IP. |
| Session hijacking/fixation | `session.use_strict_mode`, HttpOnly, SameSite=Strict, `session_regenerate_id(true)` on login and privilege change, idle (30 min) + absolute timeout. |
| CSRF | Per-session token; required on all state-changing requests (header for AJAX, hidden field for forms). |
| XSS | `e()` (`htmlspecialchars` ENT_QUOTES, UTF-8) in views; JS renders via `textContent`; CSP header. |
| IDOR / cross-tenant | Tenant-scoped repositories + composite FKs; foreign IDs → 404. |
| Privilege escalation | Permission middleware per route; a Company Admin cannot grant permissions outside the catalogue nor touch another tenant's roles; platform routes require `platform_admins` session. |
| Credential exposure | DB credentials only in `app/Config/database.local.php` outside web root; generic error messages to clients, details to `storage/logs`. |
| Excess DB privilege | App connects as `enterprisehub_app` with `SELECT, INSERT, UPDATE, DELETE, EXECUTE` on the schema only (no DDL, no `FILE`). |

### 6.3 Audit design
- **`audit_logs`** — written by **triggers** (data-level: table, row id, action, old/new values as JSON, tenant, user from `@app_user_id`, timestamp). Covers salary changes, financial records, stock, users/roles.
- **`activity_logs`** — written by services (business-level: "User X confirmed SO-00042", login/logout, failed access attempts).
- Super Admin sees platform-level events (tenant approvals, plan changes, logins) — not tenant business payloads.

---

## 7. Preliminary data model (finalised in Phase 2)

**53 tables in 8 groups** (corrected in Phase 2; originally miscounted as 48). The count exceeds 45 only where each table maps to a listed requirement; no "decorative" tables.

| Group | Tables |
|---|---|
| Platform (5) | `subscription_plans`, `tenants`, `tenant_subscriptions`, `tenant_settings` (1:1 with tenants), `platform_admins` |
| Identity & access (7) | `users`, `roles`, `permissions`, `role_permissions` (M:N), `user_roles` (M:N), `password_resets`, `login_attempts` |
| Cross-cutting (4) | `notifications`, `activity_logs`, `audit_logs`, `backup_logs` |
| HR (11) | `departments`, `designations`, `employees` (1:1 optional with `users`), `employee_salary_history`, `attendance`, `leave_types`, `leave_allocations`, `leave_requests`, `payroll_runs`, `payslips`, `performance_reviews` |
| Inventory (8) | `product_categories` (self-referencing), `products`, `warehouses`, `stock_levels` (M:N product × warehouse with quantity), `stock_movements` (ledger), `stock_transfers`, `stock_transfer_items`, `stock_adjustments` |
| Sales (5) | `customers`, `sales_orders`, `sales_order_items`, `invoices`, `customer_payments` |
| Procurement (9) | `suppliers`, `purchase_requests`, `purchase_request_items`, `purchase_orders`, `purchase_order_items`, `goods_receipts`, `goods_receipt_items`, `supplier_invoices`, `supplier_payments` |
| Finance (4) | `accounts` (chart of accounts, self-referencing), `journal_entries`, `journal_lines`, `financial_transactions` (income/expense) |

**Relationship types demonstrated:** 1:1 (`tenants`–`tenant_settings`, `users`–`employees`, `sales_orders`–`invoices`), 1:N (most), M:N (`roles`–`permissions`, `users`–`roles`, `products`–`warehouses` via `stock_levels`), recursive (`product_categories`, `accounts`, `employees.manager_id`).

### 7.1 Planned advanced DB objects

| Type | Objects |
|---|---|
| **Stored procedures** | `sp_provision_tenant` (default roles, CoA, settings), `sp_calculate_payroll`, `sp_process_sales_order`, `sp_record_customer_payment`, `sp_process_purchase_order`, `sp_receive_goods`, `sp_record_supplier_payment`, `sp_transfer_stock`, `sp_adjust_stock`, `sp_post_journal_entry`, `sp_record_financial_transaction`, `sp_generate_company_report` |
| **Triggers** | `trg_employee_salary_audit` (→ `employee_salary_history` + `audit_logs`), `trg_stock_movement_apply` (movement → `stock_levels`, the single path that changes quantity), `trg_stock_level_low_alert` (→ `notifications`), `trg_journal_line_guard` (no edits to posted entries), `trg_journal_entry_post_check` (refuse status→posted unless Σdebit = Σcredit), financial audit triggers on `journal_entries`, `financial_transactions`, `invoices`, `supplier_payments`, `customer_payments` |
| **Views** | `vw_employee_overview`, `vw_inventory_overview`, `vw_sales_summary`, `vw_purchase_summary`, `vw_financial_overview`, `vw_trial_balance`, `vw_customer_balances`, `vw_supplier_balances`, `vw_platform_tenant_stats` |
| **CHECK constraints** | quantities ≥ 0, prices ≥ 0, `debit ≥ 0 AND credit ≥ 0 AND (debit = 0) <> (credit = 0)` on journal lines, date ranges (`end_date >= start_date`), status/enum domains, rating 1–5 |
| **Indexes** | Every secondary index leads with `tenant_id`; composite indexes for the hot paths (`(tenant_id, status, order_date)`, `(tenant_id, product_id, warehouse_id, created_at)`, `(tenant_id, account_id, entry_date)`), FULLTEXT where search is free text (product/customer name) |

### 7.2 Double-entry posting rules

| Business event | Debit | Credit |
|---|---|---|
| Sales order confirmed / invoiced | Accounts Receivable (total) | Sales Revenue (net) + Sales Tax Payable (tax) |
| …same event, cost side | Cost of Goods Sold | Inventory |
| Customer payment | Cash / Bank | Accounts Receivable |
| Goods received against PO | Inventory | Accounts Payable (GRNI simplified) |
| Supplier payment | Accounts Payable | Cash / Bank |
| Expense recorded | Expense account | Cash / Bank |
| Other income recorded | Cash / Bank | Income account |
| Payroll approved | Salaries Expense | Salaries Payable |
| Payroll paid | Salaries Payable | Cash / Bank |
| Stock adjustment (loss) | Inventory Loss Expense | Inventory |

Balance is enforced twice: inside `sp_post_journal_entry` before commit, and by `trg_journal_entry_post_check` as a last line of defence.

---

## 8. Testing strategy (detailed in Phase 10)

- **SQL tests** (`tests/sql/`): scripted scenarios calling procedures and asserting results — negative stock rejected, unbalanced journal rejected, cross-tenant FK insert rejected, rollback leaves no partial rows, triggers fire.
- **API integration tests** (`tests/run.php`, PHP CLI + cURL against the local Apache): two seeded tenants; each of the 18 required scenarios has a success and a failure case; output is a pass/fail table that goes into the testing document.
- **Security tests**: SQL injection payloads in search/sort/login, missing/invalid CSRF token, tampered `tenant_id` in body, foreign IDs in URLs, role without permission, suspended tenant session.
- **Manual UI checklist**: every page, button, modal and chart for each of the three roles.

---

## 9. Phase plan

| Phase | Output |
|---|---|
| 1 ✅ | This document |
| 2 | Final table-by-table schema design, normalisation justification (1NF→BCNF), ERD (Mermaid + image), data dictionary |
| 3 | `schema.sql`, `indexes.sql`, app DB user, install script; validate on MariaDB |
| 4 | Core framework, auth, sessions, CSRF, RBAC, tenant context, registration/login/forgot password |
| 5 | Super Admin dashboard & platform management |
| 6 | Company Admin dashboard, users, roles, settings |
| 7 | HR, Inventory, Finance, Sales, Procurement, Reports modules |
| 8 | `procedures.sql`, `triggers.sql`, `views.sql`, query optimisation (`EXPLAIN`), backup service |
| 9 | Full front-end ↔ API integration, PDF/CSV, notifications |
| 10 | Test suites & security testing |
| 11 | UI polish, bug fixes |
| 12 | `seed.sql`, API docs, installation guide, testing doc, project report, viva notes |

> Note: procedures/triggers/views are *designed* in Phase 2 and *written* alongside the modules that use them (Phase 7–8), since each module's service calls its procedures directly.
