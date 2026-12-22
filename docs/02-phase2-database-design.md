# EnterpriseHub — Phase 2: Database Design

> Target: MySQL 8.0+ and MariaDB 10.11 (InnoDB, utf8mb4 / utf8mb4_unicode_ci).
> This document is the specification for `database/schema.sql` (Phase 3). ERD sources: `database/erd/`.

---

## 1. Design conventions

| Convention | Rule |
|---|---|
| Primary keys | Surrogate `id INT UNSIGNED AUTO_INCREMENT`. Natural keys (SKU, invoice no., e-mail) are enforced as **tenant-scoped UNIQUE** constraints instead. |
| Tenant column | Every tenant-owned table has `tenant_id INT UNSIGNED NOT NULL` → `tenants(id)`. |
| Tenant key | Every tenant table that is referenced by another has `UNIQUE KEY uq_<t>_tenant_id (tenant_id, id)`, the target of composite FKs. |
| Composite FKs | A child references a parent through `(tenant_id, parent_id) → parent(tenant_id, id)`. The database therefore rejects any cross-tenant reference. |
| Referential actions | `ON DELETE RESTRICT` by default (business records are deactivated/voided, not deleted). `ON DELETE CASCADE` only from a document header to its own line items. No `ON UPDATE CASCADE` (ids are immutable) — this also keeps us clear of MySQL 8's rule that a CHECK may not use a column with a referential action. |
| Nullable FKs | `MATCH SIMPLE` semantics: if `parent_id` is NULL the composite FK is not checked, so optional relationships still work with a NOT NULL `tenant_id`. |
| Money / qty | `DECIMAL(15,2)` money, `DECIMAL(15,4)` unit cost, `DECIMAL(12,3)` quantity, `DECIMAL(5,2)` percentage. Never FLOAT. |
| Domains | Small closed sets use `ENUM`; numeric ranges use `CHECK`. |
| Timestamps | `created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP`, `updated_at … ON UPDATE CURRENT_TIMESTAMP`. |
| Derived values | Not stored. Exceptions are listed in §4.3 with their justification and the mechanism that keeps them correct. |
| Naming | snake_case, plural tables, `fk_<child>_<parent>`, `uq_…`, `idx_…`, `chk_…`, `trg_…`, `sp_…`, `vw_…`. |

---

## 2. Entity catalogue (53 tables)

Legend: **PK** primary key · **FK** foreign key (composite tenant FK unless marked *global*) · **UQ** unique · **CK** check · *gen* generated column.

### 2.1 Platform (5)

**subscription_plans** — catalogue of SaaS plans (global)
`id` PK · `code VARCHAR(30)` UQ · `name VARCHAR(80)` · `description VARCHAR(255)` · `price_monthly DECIMAL(10,2)` CK ≥0 · `max_users INT` CK >0 · `max_employees INT` CK >0 · `max_warehouses INT` CK >0 · `is_active TINYINT(1)` · timestamps

**tenants** — one row per company
`id` PK · `name VARCHAR(150)` · `slug VARCHAR(60)` UQ (company login code) · `legal_name` · `email` · `phone` · `address` · `city` · `country` · `tax_number` · `logo_path` · `status ENUM('pending','active','suspended','rejected')` · `status_reason VARCHAR(255)` · `approved_at DATETIME` · `approved_by` FK→platform_admins *global* NULL · timestamps
IDX `(status, created_at)`

**tenant_subscriptions** — subscription history (current plan = the `active` row)
`id` PK · `tenant_id` FK *global* · `plan_id` FK *global* · `start_date DATE` · `end_date DATE NULL` · `status ENUM('active','expired','cancelled')` · `price_monthly DECIMAL(10,2)` (price agreed at signing) · `active_flag` *gen* `IF(status='active',1,NULL)` · `assigned_by` FK→platform_admins NULL · `created_at`
UQ `(tenant_id, active_flag)` — **at most one active subscription per tenant** (NULLs don't collide: a portable "partial unique index")
CK `end_date IS NULL OR end_date >= start_date`

**tenant_settings** — **1:1** with tenants (PK = FK)
`tenant_id` PK, FK *global* · `currency_code CHAR(3)` · `timezone VARCHAR(64)` · `date_format VARCHAR(20)` · `sales_tax_rate DECIMAL(5,2)` CK 0–100 · `payroll_tax_rate DECIMAL(5,2)` CK 0–100 · `working_days_per_month TINYINT` CK 1–31 · `fiscal_year_start_month TINYINT` CK 1–12 · `invoice_prefix`, `so_prefix`, `po_prefix`, `grn_prefix VARCHAR(10)` · `low_stock_alerts TINYINT(1)` · `updated_at`

**platform_admins** — Super Administrators (not tenant users)
`id` PK · `name` · `email` UQ · `password_hash VARCHAR(255)` · `is_active` · `last_login_at` · `created_at`

### 2.2 Identity & access (7)

**users** — tenant users
`id` PK · `tenant_id` · `employee_id` FK→employees NULL · `name VARCHAR(120)` · `email VARCHAR(150)` · `password_hash` · `phone` · `avatar_path` · `is_owner TINYINT(1)` (the registering admin; cannot be deleted/demoted) · `status ENUM('active','inactive')` · `last_login_at` · timestamps
UQ `(tenant_id, email)` · UQ `(tenant_id, employee_id)` → **1:1 users–employees** · UQ `(tenant_id, id)`

**roles** — per-tenant roles
`id` PK · `tenant_id` · `name VARCHAR(60)` · `description` · `is_system TINYINT(1)` (provisioned role; not deletable) · timestamps
UQ `(tenant_id, name)` · UQ `(tenant_id, id)`

**permissions** — global catalogue (`module.resource.action`)
`id` PK · `code VARCHAR(80)` UQ · `module VARCHAR(30)` · `description VARCHAR(200)`

**role_permissions** — **M:N** roles × permissions
`role_id` FK→roles(id) CASCADE · `permission_id` FK *global* CASCADE · PK `(role_id, permission_id)`
*(no tenant_id: permissions are global, so the role alone fixes the tenant — see §4.2)*

**user_roles** — **M:N** users × roles
`tenant_id` · `user_id` · `role_id` · PK `(tenant_id, user_id, role_id)`
FK `(tenant_id,user_id)`→users CASCADE · FK `(tenant_id,role_id)`→roles CASCADE — **the shared tenant_id guarantees a user can only hold roles of their own company.**

**password_resets**
`id` PK · `tenant_id` · `user_id` · `token_hash CHAR(64)` UQ (SHA-256; raw token never stored) · `expires_at DATETIME` · `used_at DATETIME NULL` · `created_at`
FK `(tenant_id,user_id)`→users CASCADE

**login_attempts** — brute-force throttling (no FK: attempts may name non-existent accounts)
`id BIGINT` PK · `tenant_slug VARCHAR(60) NULL` · `email VARCHAR(150)` · `ip_address VARCHAR(45)` · `success TINYINT(1)` · `attempted_at DATETIME`
IDX `(email, attempted_at)` · IDX `(ip_address, attempted_at)`

### 2.3 Cross-cutting (4)

**notifications** — per user
`id` PK · `tenant_id` · `user_id` · `type VARCHAR(40)` (low_stock, leave_request, leave_decision, payroll, approval…) · `title` · `message VARCHAR(500)` · `link VARCHAR(255)` · `is_read TINYINT(1)` · `read_at` · `created_at`
FK `(tenant_id,user_id)`→users CASCADE · IDX `(tenant_id, user_id, is_read, created_at)`

**activity_logs** — business events written by the application (no FKs: logs must outlive the rows they describe)
`id BIGINT` PK · `tenant_id NULL` · `actor_type ENUM('user','platform_admin','system')` · `actor_id` · `action VARCHAR(60)` · `entity_type VARCHAR(60)` · `entity_id` · `description VARCHAR(500)` · `ip_address` · `user_agent VARCHAR(255)` · `created_at`
IDX `(tenant_id, created_at)` · IDX `(actor_type, actor_id, created_at)`

**audit_logs** — row-level change history written by **triggers**
`id BIGINT` PK · `tenant_id NULL` · `table_name VARCHAR(64)` · `record_id INT UNSIGNED` · `action ENUM('INSERT','UPDATE','DELETE')` · `old_values LONGTEXT` CK `JSON_VALID` · `new_values LONGTEXT` CK `JSON_VALID` · `changed_by INT NULL` (from `@app_user_id`) · `created_at`
IDX `(tenant_id, table_name, record_id)` · IDX `(tenant_id, created_at)`

**backup_logs**
`id` PK · `admin_id` FK→platform_admins *global* · `scope ENUM('full','tenant')` · `tenant_id NULL` FK *global* · `file_name` · `file_size BIGINT` · `status ENUM('success','failed')` · `message` · `created_at`

### 2.4 Human resources (11)

**departments**
`id` PK · `tenant_id` · `code VARCHAR(20)` · `name VARCHAR(100)` · `description` · `manager_employee_id` FK→employees NULL · `is_active` · timestamps
UQ `(tenant_id, code)` · UQ `(tenant_id, name)` · UQ `(tenant_id, id)`

**designations**
`id` PK · `tenant_id` · `title VARCHAR(100)` · `grade_level TINYINT` CK 1–20 · `description` · timestamps
UQ `(tenant_id, title)` · UQ `(tenant_id, id)`

**employees**
`id` PK · `tenant_id` · `employee_code VARCHAR(20)` · `first_name` · `last_name` · `email` · `phone` · `national_id VARCHAR(30) NULL` · `date_of_birth DATE` · `gender ENUM('male','female','other')` · `hire_date DATE` · `termination_date DATE NULL` · `department_id` FK · `designation_id` FK · `manager_id` FK→employees (self, **recursive**) NULL · `employment_type ENUM('full_time','part_time','contract','intern')` · `status ENUM('active','on_leave','terminated')` · `basic_salary DECIMAL(15,2)` CK ≥0 · `allowances DECIMAL(15,2)` CK ≥0 · `deductions DECIMAL(15,2)` CK ≥0 · `bank_account VARCHAR(40)` · `address` · timestamps
UQ `(tenant_id, employee_code)` · UQ `(tenant_id, email)` · UQ `(tenant_id, national_id)` · UQ `(tenant_id, id)`
CK `termination_date IS NULL OR termination_date >= hire_date` · CK `date_of_birth < hire_date` · CK `manager_id IS NULL OR manager_id <> id` *(enforced by trigger: CHECK cannot reference AUTO_INCREMENT)*
IDX `(tenant_id, department_id, status)` · IDX `(tenant_id, status, last_name)`

**employee_salary_history** — filled by `trg_employees_salary_audit`
`id` PK · `tenant_id` · `employee_id` FK · `old_basic_salary` · `new_basic_salary` · `old_allowances` · `new_allowances` · `old_deductions` · `new_deductions` · `reason VARCHAR(255)` (from `@app_reason`) · `changed_by` (user id) · `changed_at`
IDX `(tenant_id, employee_id, changed_at)`

**attendance**
`id` PK · `tenant_id` · `employee_id` FK · `attendance_date DATE` · `check_in TIME NULL` · `check_out TIME NULL` · `status ENUM('present','absent','late','half_day','on_leave')` · `worked_minutes` *gen (virtual)* `TIMESTAMPDIFF(MINUTE, check_in, check_out)` · `remarks` · `recorded_by` · timestamps
UQ `(tenant_id, employee_id, attendance_date)` — one record per employee per day
CK `check_in IS NULL OR check_out IS NULL OR check_out > check_in`
IDX `(tenant_id, attendance_date, status)`

**leave_types**
`id` PK · `tenant_id` · `name VARCHAR(60)` · `days_per_year DECIMAL(5,1)` CK ≥0 · `is_paid TINYINT(1)` · `is_active` · timestamps
UQ `(tenant_id, name)` · UQ `(tenant_id, id)`

**leave_allocations** — entitlement per employee/type/year (used & remaining days are computed in `vw_leave_balances`)
`id` PK · `tenant_id` · `employee_id` FK · `leave_type_id` FK · `year SMALLINT` CK 2000–2100 · `allocated_days DECIMAL(5,1)` CK ≥0
UQ `(tenant_id, employee_id, leave_type_id, year)`

**leave_requests**
`id` PK · `tenant_id` · `employee_id` FK · `leave_type_id` FK · `start_date` · `end_date` · `days DECIMAL(4,1)` CK >0 · `reason VARCHAR(500)` · `status ENUM('pending','approved','rejected','cancelled')` · `reviewed_by` FK→users NULL · `reviewed_at` · `review_comment` · timestamps
CK `end_date >= start_date` · overlap with another pending/approved request rejected by `trg_leave_requests_no_overlap`
IDX `(tenant_id, employee_id, status, start_date)` · IDX `(tenant_id, status, start_date)`

**payroll_runs** — one per company per month
`id` PK · `tenant_id` · `period_year SMALLINT` · `period_month TINYINT` CK 1–12 · `status ENUM('draft','approved','paid')` · `journal_entry_id` FK NULL (accrual) · `payment_journal_entry_id` FK NULL · `processed_by` FK→users · `approved_by` FK→users NULL · `approved_at` · `paid_at` · `created_at`
UQ `(tenant_id, period_year, period_month)` · UQ `(tenant_id, id)`

**payslips**
`id` PK · `tenant_id` · `payroll_run_id` FK CASCADE · `employee_id` FK · `basic_salary` · `allowances` · `deductions` · `working_days TINYINT` · `paid_days DECIMAL(4,1)` · `unpaid_leave_days DECIMAL(4,1)` · `leave_deduction DECIMAL(15,2)` · `tax_amount DECIMAL(15,2)` · `gross_pay` *gen stored* `basic_salary + allowances` · `net_pay` *gen stored* `gross_pay − deductions − leave_deduction − tax_amount`
UQ `(tenant_id, payroll_run_id, employee_id)` · CK all amounts ≥0 · IDX `(tenant_id, employee_id)`

**performance_reviews**
`id` PK · `tenant_id` · `employee_id` FK · `reviewer_id` FK→users · `period_start` · `period_end` · `rating TINYINT` CK 1–5 · `goals TEXT` · `strengths TEXT` · `improvements TEXT` · `comments TEXT` · `status ENUM('draft','submitted','acknowledged')` · timestamps
CK `period_end >= period_start` · IDX `(tenant_id, employee_id, period_end)`

### 2.5 Inventory (8)

**product_categories** — hierarchical (**recursive**)
`id` PK · `tenant_id` · `parent_id` FK→product_categories NULL · `name VARCHAR(100)` · `description` · timestamps
UQ `(tenant_id, name)` · UQ `(tenant_id, id)`

**products**
`id` PK · `tenant_id` · `category_id` FK · `sku VARCHAR(40)` · `barcode VARCHAR(40) NULL` · `name VARCHAR(150)` · `description TEXT` · `unit VARCHAR(20)` · `cost_price DECIMAL(15,4)` (moving-average cost, maintained by `sp_receive_goods`) · `sale_price DECIMAL(15,2)` · `reorder_level DECIMAL(12,3)` · `is_active` · timestamps
UQ `(tenant_id, sku)` · UQ `(tenant_id, barcode)` · UQ `(tenant_id, id)` · CK prices, reorder ≥0 · FULLTEXT `(name, sku)` · IDX `(tenant_id, category_id)` · IDX `(tenant_id, is_active, name)`

**warehouses**
`id` PK · `tenant_id` · `code VARCHAR(20)` · `name VARCHAR(100)` · `address` · `manager_employee_id` FK→employees NULL · `is_active` · timestamps
UQ `(tenant_id, code)` · UQ `(tenant_id, name)` · UQ `(tenant_id, id)`

**stock_levels** — **M:N** products × warehouses carrying the on-hand quantity
`id` PK · `tenant_id` · `product_id` FK · `warehouse_id` FK · `quantity DECIMAL(12,3)` **CK ≥0 (no negative stock)** · `updated_at`
UQ `(tenant_id, product_id, warehouse_id)` · IDX `(tenant_id, warehouse_id)`
*Written only by `trg_stock_movements_apply`.*

**stock_movements** — append-only stock ledger
`id BIGINT` PK · `tenant_id` · `product_id` FK · `warehouse_id` FK · `movement_type ENUM('opening','purchase_receipt','sale','transfer_in','transfer_out','adjustment_in','adjustment_out')` · `quantity DECIMAL(12,3)` CK >0 · `quantity_change` *gen stored* (`+quantity` for inbound types, `−quantity` for outbound) · `unit_cost DECIMAL(15,4)` · `reference_type VARCHAR(30)` · `reference_id INT` · `notes` · `created_by` FK→users · `created_at`
IDX `(tenant_id, product_id, warehouse_id, created_at)` · IDX `(tenant_id, reference_type, reference_id)` · IDX `(tenant_id, created_at)`
UPDATE/DELETE blocked by trigger (immutable ledger).

**stock_transfers**
`id` PK · `tenant_id` · `transfer_no VARCHAR(30)` · `from_warehouse_id` FK · `to_warehouse_id` FK · `transfer_date` · `status ENUM('draft','completed','cancelled')` · `notes` · `created_by` · `completed_by` · `completed_at` · timestamps
UQ `(tenant_id, transfer_no)` · UQ `(tenant_id, id)` · CK `from_warehouse_id <> to_warehouse_id`

**stock_transfer_items**
`id` PK · `tenant_id` · `stock_transfer_id` FK CASCADE · `product_id` FK · `quantity` CK >0
UQ `(tenant_id, stock_transfer_id, product_id)`

**stock_adjustments** — manual stock in/out (opening, found, damaged, lost, expired, correction)
`id` PK · `tenant_id` · `adjustment_no` · `warehouse_id` FK · `product_id` FK · `adjustment_type ENUM('increase','decrease')` · `quantity` CK >0 · `unit_cost DECIMAL(15,4)` · `reason ENUM('opening','found','damaged','lost','expired','correction')` · `notes` · `journal_entry_id` FK NULL · `created_by` · `created_at`
UQ `(tenant_id, adjustment_no)` · IDX `(tenant_id, created_at)`

### 2.6 Sales (5)

**customers**
`id` PK · `tenant_id` · `customer_code VARCHAR(20)` · `name VARCHAR(150)` · `email` · `phone` · `address` · `city` · `country` · `tax_number` · `credit_limit DECIMAL(15,2)` CK ≥0 · `is_active` · timestamps
UQ `(tenant_id, customer_code)` · UQ `(tenant_id, email)` · UQ `(tenant_id, id)` · FULLTEXT `(name)`

**sales_orders**
`id` PK · `tenant_id` · `order_no VARCHAR(30)` · `customer_id` FK · `warehouse_id` FK (issuing warehouse) · `order_date DATE` · `tax_rate DECIMAL(5,2)` (rate in force when ordered) · `status ENUM('draft','confirmed','delivered','cancelled')` · `notes` · `created_by` · `confirmed_by` NULL · `confirmed_at` · timestamps
UQ `(tenant_id, order_no)` · UQ `(tenant_id, id)` · IDX `(tenant_id, status, order_date)` · IDX `(tenant_id, customer_id, order_date)`

**sales_order_items**
`id` PK · `tenant_id` · `sales_order_id` FK CASCADE · `product_id` FK · `quantity` CK >0 · `unit_price DECIMAL(15,2)` CK ≥0 · `discount_pct DECIMAL(5,2)` CK 0–100 · `line_total` *gen stored* `ROUND(quantity*unit_price*(1-discount_pct/100),2)` · `unit_cost DECIMAL(15,4) NULL` (COGS snapshot set on confirmation)
UQ `(tenant_id, sales_order_id, product_id)` · IDX `(tenant_id, product_id)`

**invoices** — **1:1** with confirmed sales orders
`id` PK · `tenant_id` · `invoice_no VARCHAR(30)` · `sales_order_id` FK · `invoice_date` · `due_date` · `subtotal DECIMAL(15,2)` · `tax_amount DECIMAL(15,2)` · `total_amount` *gen stored* `subtotal + tax_amount` · `status ENUM('issued','void')` · `journal_entry_id` FK · `created_at`
UQ `(tenant_id, invoice_no)` · UQ `(tenant_id, sales_order_id)` (1:1) · UQ `(tenant_id, id)` · CK `due_date >= invoice_date` · IDX `(tenant_id, invoice_date)`
*Paid / balance / payment status are derived in `vw_invoice_balances`.*

**customer_payments**
`id` PK · `tenant_id` · `payment_no` · `invoice_id` FK · `payment_date` · `amount DECIMAL(15,2)` CK >0 · `method ENUM('cash','bank_transfer','cheque','card')` · `reference` · `deposit_account_id` FK→accounts · `journal_entry_id` FK · `created_by` · `created_at`
UQ `(tenant_id, payment_no)` · IDX `(tenant_id, invoice_id)` · IDX `(tenant_id, payment_date)`
*Over-payment rejected by `sp_record_customer_payment`.*

### 2.7 Procurement (9)

**suppliers**
`id` PK · `tenant_id` · `supplier_code` · `name` · `contact_person` · `email` · `phone` · `address` · `city` · `country` · `tax_number` · `payment_terms_days SMALLINT` CK 0–365 · `is_active` · timestamps
UQ `(tenant_id, supplier_code)` · UQ `(tenant_id, email)` · UQ `(tenant_id, id)` · FULLTEXT `(name)`

**purchase_requests**
`id` PK · `tenant_id` · `request_no` · `requested_by` FK→users · `department_id` FK NULL · `request_date` · `required_by DATE NULL` · `justification VARCHAR(500)` · `status ENUM('draft','submitted','approved','rejected','ordered')` · `reviewed_by` FK→users NULL · `reviewed_at` · timestamps
UQ `(tenant_id, request_no)` · UQ `(tenant_id, id)` · CK `required_by IS NULL OR required_by >= request_date`

**purchase_request_items**
`id` PK · `tenant_id` · `purchase_request_id` FK CASCADE · `product_id` FK · `quantity` CK >0 · `estimated_unit_cost DECIMAL(15,4)` CK ≥0
UQ `(tenant_id, purchase_request_id, product_id)`

**purchase_orders**
`id` PK · `tenant_id` · `po_no` · `supplier_id` FK · `purchase_request_id` FK NULL · `warehouse_id` FK (delivery) · `order_date` · `expected_date` · `tax_rate DECIMAL(5,2)` · `status ENUM('draft','approved','partially_received','received','cancelled')` · `notes` · `created_by` · `approved_by` NULL · `approved_at` · timestamps
UQ `(tenant_id, po_no)` · UQ `(tenant_id, id)` · CK `expected_date IS NULL OR expected_date >= order_date` · IDX `(tenant_id, status, order_date)` · IDX `(tenant_id, supplier_id, order_date)`

**purchase_order_items**
`id` PK · `tenant_id` · `purchase_order_id` FK CASCADE · `product_id` FK · `quantity_ordered` CK >0 · `unit_cost DECIMAL(15,4)` CK ≥0 · `line_total` *gen stored* `ROUND(quantity_ordered*unit_cost,2)`
UQ `(tenant_id, purchase_order_id, product_id)` · UQ `(tenant_id, id)`
*Quantity received is derived from `goods_receipt_items`.*

**goods_receipts** (GRN)
`id` PK · `tenant_id` · `grn_no` · `purchase_order_id` FK · `received_date` · `received_by` FK→users · `notes` · `journal_entry_id` FK · `created_at`
UQ `(tenant_id, grn_no)` · UQ `(tenant_id, id)` · IDX `(tenant_id, purchase_order_id)`
*Warehouse comes from the PO (not repeated — 3NF).*

**goods_receipt_items**
`id` PK · `tenant_id` · `goods_receipt_id` FK CASCADE · `purchase_order_item_id` FK · `quantity_received` CK >0 · `unit_cost DECIMAL(15,4)`
UQ `(tenant_id, goods_receipt_id, purchase_order_item_id)`
*Product comes from the PO line (not repeated).* Over-receipt rejected by `sp_receive_goods`.

**supplier_invoices**
`id` PK · `tenant_id` · `invoice_number VARCHAR(40)` (supplier's number) · `purchase_order_id` FK · `invoice_date` · `due_date` · `subtotal` · `tax_amount` · `total_amount` *gen stored* · `status ENUM('open','void')` · `journal_entry_id` FK · `created_by` · `created_at`
UQ `(tenant_id, purchase_order_id, invoice_number)` · UQ `(tenant_id, id)` · CK `due_date >= invoice_date`

**supplier_payments**
`id` PK · `tenant_id` · `payment_no` · `supplier_invoice_id` FK · `payment_date` · `amount` CK >0 · `method ENUM(...)` · `reference` · `paid_from_account_id` FK→accounts · `journal_entry_id` FK · `created_by` · `created_at`
UQ `(tenant_id, payment_no)` · IDX `(tenant_id, supplier_invoice_id)`

### 2.8 Finance (4)

**accounts** — chart of accounts (**recursive**)
`id` PK · `tenant_id` · `code VARCHAR(20)` · `name VARCHAR(120)` · `account_type ENUM('asset','liability','equity','revenue','expense')` · `parent_id` FK→accounts NULL · `is_group TINYINT(1)` (header; no postings) · `system_key VARCHAR(30) NULL` (AR, AP, CASH, BANK, INVENTORY, SALES, COGS, GRNI, …) · `is_active` · `description` · timestamps
UQ `(tenant_id, code)` · UQ `(tenant_id, system_key)` · UQ `(tenant_id, id)` · IDX `(tenant_id, account_type)`

**journal_entries**
`id` PK · `tenant_id` · `entry_no` · `entry_date DATE` · `description VARCHAR(255)` · `source_type ENUM('manual','sale','customer_payment','goods_receipt','supplier_invoice','supplier_payment','payroll','payroll_payment','stock_adjustment','income','expense','reversal')` · `source_id INT NULL` · `status ENUM('draft','posted','void')` · `reversed_entry_id` FK→journal_entries NULL · `created_by` · `posted_by` NULL · `posted_at` · `created_at`
UQ `(tenant_id, entry_no)` · UQ `(tenant_id, id)` · IDX `(tenant_id, status, entry_date)` · IDX `(tenant_id, source_type, source_id)`

**journal_lines**
`id BIGINT` PK · `tenant_id` · `journal_entry_id` FK CASCADE · `line_no SMALLINT` · `account_id` FK · `debit DECIMAL(15,2)` · `credit DECIMAL(15,2)` · `description`
CK `debit >= 0 AND credit >= 0 AND ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))` — each line is exactly one side
UQ `(tenant_id, journal_entry_id, line_no)` · IDX `(tenant_id, account_id, journal_entry_id)` (covering for ledger/trial balance)

**financial_transactions** — income & expense register
`id` PK · `tenant_id` · `txn_no` · `txn_type ENUM('income','expense')` · `txn_date` · `category_account_id` FK→accounts (revenue/expense) · `payment_account_id` FK→accounts (cash/bank) · `amount` CK >0 · `party_name VARCHAR(150)` · `reference` · `description` · `journal_entry_id` FK · `created_by` · `created_at`
UQ `(tenant_id, txn_no)` · IDX `(tenant_id, txn_type, txn_date)`

**Total: 5 + 7 + 4 + 11 + 8 + 5 + 9 + 4 = 53 tables.**

---

## 3. Relationships

| Type | Examples |
|---|---|
| **1:1** | `tenants`–`tenant_settings` (shared PK) · `users`–`employees` (UQ on `users(tenant_id, employee_id)`) · `sales_orders`–`invoices` (UQ on `invoices(tenant_id, sales_order_id)`) |
| **1:N** | tenant → every tenant table · department → employees · customer → sales orders · sales order → items · PO → GRNs · journal entry → lines · account → lines |
| **M:N** | `roles`↔`permissions` via `role_permissions` · `users`↔`roles` via `user_roles` · `products`↔`warehouses` via `stock_levels` (with attribute `quantity`) · `products`↔`sales_orders` via `sales_order_items` · `products`↔`purchase_orders` via `purchase_order_items` |
| **Recursive** | `employees.manager_id` (org chart), `product_categories.parent_id` (category tree), `accounts.parent_id` (CoA tree), `journal_entries.reversed_entry_id` |
| **Circular (resolved)** | `departments.manager_employee_id` ↔ `employees.department_id`: both nullable FKs; insert department → employee → set manager. |
| **Optional** | `users.employee_id` (a user may not be an employee), `purchase_orders.purchase_request_id`, `employees.manager_id` |

---

## 4. Normalisation

### 4.1 Walk-through

**1NF — atomic values, no repeating groups.**
*Violation avoided:* a `sales_orders` row with `product1, qty1, product2, qty2…` or a comma-separated `permissions` column on `roles`. Repeating groups are moved to child tables (`sales_order_items`, `role_permissions`). Names are split (`first_name`, `last_name`); addresses are a single descriptive attribute because the system never queries their parts.

**2NF — no partial dependency on part of a composite key.**
`sales_order_items` has candidate key `(sales_order_id, product_id)`. `product_name` and `customer_id` would depend on only one part (product / order) → kept in `products` and `sales_orders`. Only facts about *the pair* stay in the line: `quantity`, `unit_price`, `discount_pct`.
`role_permissions(role_id, permission_id)` has no non-key attributes, so it is trivially in 2NF/3NF/BCNF.

**3NF — no transitive dependency.**
- `invoices` does **not** store `customer_id`: `invoice → sales_order_id → customer_id` would be transitive.
- `goods_receipts` does **not** store `warehouse_id` (comes from PO); `goods_receipt_items` does **not** store `product_id` (comes from the PO line).
- `customer_payments` and `supplier_payments` reference the invoice only; the party is reached through it.
- `accounts` does not store `normal_balance` (it is a function of `account_type` → derived in views).
- `employees` stores `department_id`, not department name/manager.

**BCNF — every determinant is a candidate key.**
Each table's non-trivial FDs have a candidate key on the left. Examples:
- `products`: `id → all`, `(tenant_id, sku) → all`, `(tenant_id, barcode) → all` — all three determinants are candidate keys.
- `attendance`: `id → all`, `(tenant_id, employee_id, attendance_date) → all` — both candidate keys.
- `stock_levels`: `(tenant_id, product_id, warehouse_id) → quantity` — candidate key.
- `tenant_subscriptions`: `(tenant_id, active_flag)` is unique only for active rows, and is not used as a determinant of other attributes.

### 4.2 The tenant_id question (deliberate, controlled redundancy)

In a child table such as `sales_order_items`, `tenant_id` is functionally determined by `sales_order_id` (`sales_order_id → tenant_id`), so strictly it is a non-key attribute depending on part of a key. It is stored deliberately because it:
1. **Makes cross-tenant references impossible.** It is part of the composite FKs `(tenant_id, sales_order_id)` and `(tenant_id, product_id)`, which force the order and the product to belong to the **same** tenant. Without it the DBMS could not express that rule.
2. **Supports tenant isolation by predicate.** Every query can filter `WHERE tenant_id = ?` directly, without joining up to the header.
3. **Enables tenant-leading indexes**, so each tenant's data is a contiguous index range.

**No update anomaly is possible.** `tenant_id` never changes after insert, and the composite FK guarantees it always equals the parent's `tenant_id`. The redundancy is therefore *constrained*, not free.
`role_permissions` omits `tenant_id` because `permissions` is global: there is no second tenant-owned parent to keep consistent.

### 4.3 Other stored derived data (justified)

| Stored value | Why stored | Kept correct by |
|---|---|---|
| `stock_levels.quantity` (= Σ `stock_movements.quantity_change`) | O(1) availability check under row lock; CHECK ≥0 prevents overselling | Only `trg_stock_movements_apply` writes it; reconciliation query in tests |
| `products.cost_price` (moving average) | The average is path-dependent (cannot be recomputed cheaply), and is needed at every sale | `sp_receive_goods` / opening adjustments only |
| `payslips` salary components | **Historical snapshot**: salaries change later; a payslip must not | Written once by `sp_calculate_payroll`; run locked once approved |
| `sales_order_items.unit_price`, `unit_cost`; `invoices.subtotal/tax_amount`; `supplier_invoices` amounts | Legal/financial documents must not change when price lists change | Written in procedures; triggers block edits on posted documents |
| `line_total`, `total_amount`, `gross_pay`, `net_pay`, `quantity_change`, `worked_minutes` | Arithmetic within the same row | **Generated columns**, so they cannot diverge from their inputs |
| `purchase_orders.status` (partially_received / received) | Workflow state (draft/approved/cancelled are not derivable) | `sp_receive_goods` sets it inside the same transaction |

Explicitly **not** stored (computed in views): invoice paid amount/balance/payment status, customer & supplier balances, leave days used/remaining, PO received quantities, account balances, trial balance, P&L, balance sheet.

---

## 5. Accounting model

### 5.1 Default chart of accounts (created by `sp_provision_tenant`)

| Code | Account | Type | system_key |
|---|---|---|---|
| 1000 | Assets *(group)* | asset | |
| 1010 | Cash on Hand | asset | CASH |
| 1020 | Bank Account | asset | BANK |
| 1100 | Accounts Receivable | asset | AR |
| 1200 | Inventory | asset | INVENTORY |
| 1300 | Input Sales Tax | asset | TAX_RECEIVABLE |
| 2000 | Liabilities *(group)* | liability | |
| 2010 | Accounts Payable | liability | AP |
| 2050 | Goods Received Not Invoiced | liability | GRNI |
| 2100 | Sales Tax Payable | liability | TAX_PAYABLE |
| 2200 | Salaries Payable | liability | SALARY_PAYABLE |
| 2210 | Payroll Tax Payable | liability | PAYROLL_TAX |
| 2220 | Employee Deductions Payable | liability | PAYROLL_DEDUCTIONS |
| 3000 | Equity *(group)* | equity | |
| 3010 | Owner's Capital | equity | CAPITAL |
| 3100 | Retained Earnings | equity | RETAINED |
| 4000 | Revenue *(group)* | revenue | |
| 4010 | Sales Revenue | revenue | SALES |
| 4100 | Other Income | revenue | OTHER_INCOME |
| 4200 | Inventory Gain | revenue | INV_GAIN |
| 5000 | Expenses *(group)* | expense | |
| 5010 | Cost of Goods Sold | expense | COGS |
| 5100 | Salaries Expense | expense | SALARY_EXPENSE |
| 5200 | Rent Expense | expense | |
| 5300 | Utilities Expense | expense | |
| 5400 | Office Supplies | expense | |
| 5500 | Marketing Expense | expense | |
| 5600 | Inventory Loss | expense | INV_LOSS |
| 5900 | Miscellaneous Expense | expense | |

### 5.2 Posting rules (all postings are made by stored procedures inside a transaction)

| Event | Debit | Credit |
|---|---|---|
| Sales order confirmed (`sp_process_sales_order`) | AR = subtotal + tax; COGS = Σ qty × avg cost | SALES = subtotal; TAX_PAYABLE = tax; INVENTORY = Σ qty × avg cost |
| Customer payment | CASH/BANK | AR |
| Goods received (`sp_receive_goods`) | INVENTORY | GRNI |
| Supplier invoice | GRNI = subtotal; TAX_RECEIVABLE = tax | AP = total |
| Supplier payment | AP | CASH/BANK |
| Payroll approved | SALARY_EXPENSE = Σ(gross − leave deduction) | SALARY_PAYABLE = Σ net; PAYROLL_TAX = Σ tax; PAYROLL_DEDUCTIONS = Σ deductions |
| Payroll paid | SALARY_PAYABLE | BANK |
| Stock adjustment − / + | INV_LOSS / INVENTORY | INVENTORY / INV_GAIN |
| Expense / income | expense acct / CASH-BANK | CASH-BANK / income acct |

Balance sheet "current-period earnings" = revenue − expense (no closing entries required); assets = liabilities + equity + current earnings is verified in tests.

---

## 6. Advanced database objects (final list)

### 6.1 Stored procedures (`procedures.sql`)

| Procedure | Purpose | Transaction notes |
|---|---|---|
| `sp_provision_tenant(p_tenant_id)` | Settings, default roles + permission grants, CoA, leave types, default warehouse | One transaction on registration |
| `sp_post_journal_entry(p_tenant_id, p_entry_id, p_user_id)` | Validate Σdebit = Σcredit > 0, ≥2 lines, postable accounts of same tenant; mark posted | Called inside callers' transactions |
| `sp_record_financial_transaction(p_tenant_id, p_type, p_date, p_category_acct, p_payment_acct, p_amount, …, p_user_id, OUT p_txn_id)` | Income/expense + balanced journal | `START TRANSACTION … COMMIT`, handler → ROLLBACK + RESIGNAL |
| `sp_process_sales_order(p_tenant_id, p_order_id, p_user_id, OUT p_invoice_id)` | Lock order & stock (`FOR UPDATE`), check availability, stock-out movements, COGS snapshot, invoice, AR/Sales/Tax + COGS/Inventory journal | Atomic; insufficient stock → SQLSTATE 45000, full rollback |
| `sp_record_customer_payment(...)` | Payment ≤ outstanding balance; journal | Atomic |
| `sp_process_purchase_order(p_tenant_id, p_po_id, p_user_id)` | Approve PO: validate lines, supplier active, set approved, mark source PR ordered | Atomic |
| `sp_receive_goods(p_tenant_id, p_po_id, p_items_json, p_user_id, OUT p_grn_id)` | GRN + items, no over-receipt, stock-in movements, moving-average cost update, PO status, Inventory/GRNI journal | Atomic |
| `sp_record_supplier_invoice(...)`, `sp_record_supplier_payment(...)` | AP side with journals | Atomic |
| `sp_transfer_stock(p_tenant_id, p_transfer_id, p_user_id)` | Lock, check source stock, transfer_out + transfer_in movements, complete | Atomic |
| `sp_adjust_stock(...)` | Adjustment + movement + loss/gain journal | Atomic |
| `sp_calculate_payroll(p_tenant_id, p_year, p_month, p_user_id, OUT p_run_id)` | Payslips for all active employees using attendance + unpaid approved leave, tax from settings | Atomic; re-run only while draft |
| `sp_approve_payroll(...)`, `sp_pay_payroll(...)` | Accrual and payment journals | Atomic |
| `sp_generate_company_report(p_tenant_id, p_from, p_to)` | Multiple result sets: KPI summary, monthly revenue/expense/profit, top products, top customers | Read-only (CTEs + window functions) |

### 6.2 Triggers (`triggers.sql`)

| Trigger | Event | Action |
|---|---|---|
| `trg_employees_salary_audit` | AFTER UPDATE employees | If salary fields change → `employee_salary_history` + `audit_logs` |
| `trg_employees_manager_check` | BEFORE INSERT/UPDATE employees | Reject self-management |
| `trg_stock_movements_apply` | AFTER INSERT stock_movements | Upsert `stock_levels` (`INSERT … ON DUPLICATE KEY UPDATE quantity = quantity + change`); CHECK rejects negatives |
| `trg_stock_movements_immutable` | BEFORE UPDATE/DELETE stock_movements | SIGNAL — ledger is append-only |
| `trg_stock_levels_low_alert` | AFTER UPDATE stock_levels | Crossing below reorder level → `notifications` for users holding `inventory.view` |
| `trg_journal_entries_post_check` | BEFORE UPDATE journal_entries | Status → posted only if balanced; posted entries can only become void |
| `trg_journal_lines_lock` | BEFORE INSERT/UPDATE/DELETE journal_lines | No changes to lines of posted entries |
| `trg_*_audit` (journal_entries, financial_transactions, invoices, customer_payments, supplier_invoices, supplier_payments, accounts, users, user_roles) | AFTER INSERT/UPDATE/DELETE | `audit_logs` with JSON old/new values |
| `trg_leave_requests_no_overlap` | BEFORE INSERT/UPDATE leave_requests | Reject overlapping pending/approved leave |

### 6.3 Views (`views.sql`)

`vw_employee_overview`, `vw_leave_balances`, `vw_inventory_overview` (qty, value, low-stock flag per product/warehouse), `vw_stock_valuation`, `vw_sales_order_totals`, `vw_invoice_balances`, `vw_sales_summary` (monthly per tenant), `vw_customer_balances`, `vw_purchase_order_totals`, `vw_purchase_summary`, `vw_supplier_balances`, `vw_account_balances`, `vw_trial_balance`, `vw_financial_overview` (monthly revenue/expense/profit), `vw_platform_tenant_stats`.

Views carry `tenant_id` as a column; the application always filters them by the session tenant (MySQL views cannot be parameterised).

### 6.4 Session variables used by triggers
The PHP `Database` class sets, per request: `SET @app_tenant_id = ?, @app_user_id = ?`, and `@app_reason` for salary changes. Triggers read these to attribute audit rows to the real application user (the DB connection user is shared).

---

## 7. Index strategy (`indexes.sql`)

1. **Tenant-leading**: every secondary index starts with `tenant_id`; tenant queries become index range scans.
2. **Equality → range → sort** column order, e.g. `(tenant_id, status, order_date)` serves "confirmed orders this month, newest first".
3. **Covering** indexes for hot aggregates: `journal_lines(tenant_id, account_id, journal_entry_id)` plus debit/credit served via PK lookup; `stock_movements(tenant_id, product_id, warehouse_id, created_at)` for movement history.
4. **UNIQUE constraints double as indexes** (no duplicates created).
5. **FULLTEXT** on product, customer and supplier names for search.
6. Evidence: `EXPLAIN` before/after for 5 report queries in Phase 8.

*UNIQUE and FK-supporting indexes are declared in `schema.sql` (they are constraints). `indexes.sql` holds the additional performance indexes, so they can be dropped and re-created for the optimisation demonstration.*

---

## 8. Data dictionary

The column-level dictionary (name, type, nullability, default, key, comment for every column) will be **generated from `INFORMATION_SCHEMA`** after Phase 3 (`database/tools/data_dictionary.php` → `docs/data-dictionary.md`), so it always matches the real schema. §2 above is the design-level specification.
