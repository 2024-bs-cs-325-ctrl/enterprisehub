# EnterpriseHub — Data Dictionary

> Generated from `INFORMATION_SCHEMA` by `database/tools/data_dictionary.php` on 2026-12-22 17:33.
> 53 tables.

## Tables

- [`accounts`](#accounts) — Chart of accounts (recursive)
- [`activity_logs`](#activity_logs) — Business events (application-written; no FKs so logs outlive rows)
- [`attendance`](#attendance) — 
- [`audit_logs`](#audit_logs) — Row-level change history (trigger-written)
- [`backup_logs`](#backup_logs) — 
- [`customers`](#customers) — 
- [`customer_payments`](#customer_payments) — 
- [`departments`](#departments) — 
- [`designations`](#designations) — 
- [`employees`](#employees) — Employees (self-reference = reporting line)
- [`employee_salary_history`](#employee_salary_history) — Written by trg_employees_salary_audit
- [`financial_transactions`](#financial_transactions) — Income and expense register
- [`goods_receipts`](#goods_receipts) — Warehouse comes from the PO (3NF)
- [`goods_receipt_items`](#goods_receipt_items) — Product comes from the PO line (3NF)
- [`invoices`](#invoices) — Customer invoices; balance derived in vw_invoice_balances
- [`journal_entries`](#journal_entries) — Journal entry headers (double-entry)
- [`journal_lines`](#journal_lines) — Journal entry lines
- [`leave_allocations`](#leave_allocations) — Entitlements; used/remaining computed in vw_leave_balances
- [`leave_requests`](#leave_requests) — 
- [`leave_types`](#leave_types) — 
- [`login_attempts`](#login_attempts) — Brute-force throttling (no FK by design)
- [`notifications`](#notifications) — 
- [`password_resets`](#password_resets) — 
- [`payroll_runs`](#payroll_runs) — 
- [`payslips`](#payslips) — Payslip = historical salary snapshot
- [`performance_reviews`](#performance_reviews) — 
- [`permissions`](#permissions) — Global permission catalogue
- [`platform_admins`](#platform_admins) — Super Administrators (platform staff, not tenant users)
- [`products`](#products) — 
- [`product_categories`](#product_categories) — Category tree (recursive)
- [`purchase_orders`](#purchase_orders) — 
- [`purchase_order_items`](#purchase_order_items) — Received quantity derived from goods_receipt_items
- [`purchase_requests`](#purchase_requests) — 
- [`purchase_request_items`](#purchase_request_items) — 
- [`roles`](#roles) — Per-tenant roles
- [`role_permissions`](#role_permissions) — M:N roles × permissions
- [`sales_orders`](#sales_orders) — 
- [`sales_order_items`](#sales_order_items) — 
- [`stock_adjustments`](#stock_adjustments) — Manual stock in/out
- [`stock_levels`](#stock_levels) — On-hand quantity; written ONLY by trg_stock_movements_apply
- [`stock_movements`](#stock_movements) — Append-only stock ledger
- [`stock_transfers`](#stock_transfers) — 
- [`stock_transfer_items`](#stock_transfer_items) — 
- [`subscription_plans`](#subscription_plans) — SaaS subscription plan catalogue (global)
- [`suppliers`](#suppliers) — 
- [`supplier_invoices`](#supplier_invoices) — 
- [`supplier_payments`](#supplier_payments) — 
- [`tenants`](#tenants) — Companies (tenants)
- [`tenant_settings`](#tenant_settings) — Per-tenant configuration (1:1)
- [`tenant_subscriptions`](#tenant_subscriptions) — Subscription history; current plan = active row
- [`users`](#users) — Tenant user accounts
- [`user_roles`](#user_roles) — M:N users × roles (tenant-safe)
- [`warehouses`](#warehouses) — 

---

### accounts

Chart of accounts (recursive)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `code` | varchar(20) | NO |  |  |  |  |
| `name` | varchar(120) | NO |  |  |  |  |
| `account_type` | enum('asset','liability','equity','revenue','expense') | NO |  |  |  |  |
| `parent_id` | int(10) unsigned | YES | NULL |  |  |  |
| `is_group` | tinyint(1) | NO | 0 |  |  | Header account: no postings |
| `system_key` | varchar(30) | YES | NULL |  |  | Control account used by procedures (AR, AP, CASH…) |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_accounts_tenant_code` (tenant_id,code)
- UNIQUE `uq_accounts_tenant_id` (tenant_id,id)
- UNIQUE `uq_accounts_tenant_syskey` (tenant_id,system_key)
- INDEX `idx_accounts_parent` (tenant_id,parent_id)
- INDEX `idx_accounts_type` (tenant_id,account_type)

**Foreign keys**

- `fk_accounts_parent`: (tenant_id,parent_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_accounts_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### activity_logs

Business events (application-written; no FKs so logs outlive rows)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | bigint(20) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | YES | NULL | MUL |  |  |
| `actor_type` | enum('user','platform_admin','system') | NO |  | MUL |  |  |
| `actor_id` | int(10) unsigned | YES | NULL |  |  |  |
| `action` | varchar(60) | NO |  |  |  |  |
| `entity_type` | varchar(60) | YES | NULL |  |  |  |
| `entity_id` | int(10) unsigned | YES | NULL |  |  |  |
| `description` | varchar(500) | NO |  |  |  |  |
| `ip_address` | varchar(45) | YES | NULL |  |  |  |
| `user_agent` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() | MUL |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `idx_activity_actor` (actor_type,actor_id,created_at)
- INDEX `idx_activity_created` (created_at)
- INDEX `idx_activity_tenant_created` (tenant_id,created_at)

---

### attendance

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `attendance_date` | date | NO |  |  |  |  |
| `check_in` | time | YES | NULL |  |  |  |
| `check_out` | time | YES | NULL |  |  |  |
| `status` | enum('present','absent','late','half_day','on_leave') | NO |  |  |  |  |
| `worked_minutes` | int(11) | YES | NULL |  | VIRTUAL GENERATED |  |
| `remarks` | varchar(255) | YES | NULL |  |  |  |
| `recorded_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_attendance_day` (tenant_id,employee_id,attendance_date)
- INDEX `fk_attendance_recorder` (tenant_id,recorded_by)
- INDEX `idx_attendance_date_status` (tenant_id,attendance_date,status)

**Foreign keys**

- `fk_attendance_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_attendance_recorder`: (tenant_id,recorded_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_attendance_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_attendance_times`: ``check_in` is null or `check_out` is null or `check_out` > `check_in``

---

### audit_logs

Row-level change history (trigger-written)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | bigint(20) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | YES | NULL | MUL |  |  |
| `table_name` | varchar(64) | NO |  |  |  |  |
| `record_id` | int(10) unsigned | NO |  |  |  |  |
| `action` | enum('INSERT','UPDATE','DELETE') | NO |  |  |  |  |
| `old_values` | longtext | YES | NULL |  |  |  |
| `new_values` | longtext | YES | NULL |  |  |  |
| `changed_by` | int(10) unsigned | YES | NULL |  |  | users.id from @app_user_id |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `idx_audit_created` (tenant_id,created_at)
- INDEX `idx_audit_record` (tenant_id,table_name,record_id)

**Check constraints**

- `new_values`: `json_valid(`new_values`)`
- `old_values`: `json_valid(`old_values`)`

---

### backup_logs

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `admin_id` | int(10) unsigned | NO |  | MUL |  |  |
| `scope` | enum('full','tenant') | NO |  |  |  |  |
| `tenant_id` | int(10) unsigned | YES | NULL | MUL |  |  |
| `file_name` | varchar(255) | NO |  |  |  |  |
| `file_size` | bigint(20) unsigned | YES | NULL |  |  |  |
| `status` | enum('success','failed') | NO |  |  |  |  |
| `message` | varchar(500) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() | MUL |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `fk_backup_logs_admin` (admin_id)
- INDEX `fk_backup_logs_tenant` (tenant_id)
- INDEX `idx_backup_logs_created` (created_at)

**Foreign keys**

- `fk_backup_logs_admin`: (admin_id) → `platform_admins`(id) ON DELETE RESTRICT
- `fk_backup_logs_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_backup_logs_scope`: ``scope` = 'full' and `tenant_id` is null or `scope` = 'tenant' and `tenant_id` is not null`

---

### customers

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `customer_code` | varchar(20) | NO |  |  |  |  |
| `name` | varchar(150) | NO |  | MUL |  |  |
| `email` | varchar(150) | YES | NULL |  |  |  |
| `phone` | varchar(30) | YES | NULL |  |  |  |
| `address` | varchar(255) | YES | NULL |  |  |  |
| `city` | varchar(80) | YES | NULL |  |  |  |
| `country` | varchar(80) | YES | NULL |  |  |  |
| `tax_number` | varchar(40) | YES | NULL |  |  |  |
| `credit_limit` | decimal(15,2) | NO | 0.00 |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_customers_tenant_code` (tenant_id,customer_code)
- UNIQUE `uq_customers_tenant_email` (tenant_id,email)
- UNIQUE `uq_customers_tenant_id` (tenant_id,id)
- FULLTEXT `ft_customers_name` (name)

**Foreign keys**

- `fk_customers_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_customers_credit`: ``credit_limit` >= 0`

---

### customer_payments

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `payment_no` | varchar(30) | NO |  |  |  |  |
| `invoice_id` | int(10) unsigned | NO |  |  |  |  |
| `payment_date` | date | NO |  |  |  |  |
| `amount` | decimal(15,2) | NO |  |  |  |  |
| `method` | enum('cash','bank_transfer','cheque','card') | NO |  |  |  |  |
| `reference` | varchar(60) | YES | NULL |  |  |  |
| `deposit_account_id` | int(10) unsigned | NO |  |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_customer_payments_no` (tenant_id,payment_no)
- INDEX `fk_cust_pay_account` (tenant_id,deposit_account_id)
- INDEX `fk_cust_pay_journal` (tenant_id,journal_entry_id)
- INDEX `fk_cust_pay_user` (tenant_id,created_by)
- INDEX `idx_customer_payments_date` (tenant_id,payment_date)
- INDEX `idx_customer_payments_invoice` (tenant_id,invoice_id)

**Foreign keys**

- `fk_cust_pay_account`: (tenant_id,deposit_account_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_cust_pay_invoice`: (tenant_id,invoice_id) → `invoices`(tenant_id,id) ON DELETE RESTRICT
- `fk_cust_pay_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_cust_pay_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_cust_pay_user`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_cust_pay_amount`: ``amount` > 0`

---

### departments

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `code` | varchar(20) | NO |  |  |  |  |
| `name` | varchar(100) | NO |  |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `manager_employee_id` | int(10) unsigned | YES | NULL |  |  | FK added after employees (circular) |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_departments_tenant_code` (tenant_id,code)
- UNIQUE `uq_departments_tenant_id` (tenant_id,id)
- UNIQUE `uq_departments_tenant_name` (tenant_id,name)
- INDEX `fk_departments_manager` (tenant_id,manager_employee_id)

**Foreign keys**

- `fk_departments_manager`: (tenant_id,manager_employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_departments_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### designations

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `title` | varchar(100) | NO |  |  |  |  |
| `grade_level` | tinyint(3) unsigned | NO | 1 |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_designations_tenant_id` (tenant_id,id)
- UNIQUE `uq_designations_tenant_title` (tenant_id,title)

**Foreign keys**

- `fk_designations_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_designations_grade`: ``grade_level` between 1 and 20`

---

### employees

Employees (self-reference = reporting line)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_code` | varchar(20) | NO |  |  |  |  |
| `first_name` | varchar(60) | NO |  |  |  |  |
| `last_name` | varchar(60) | NO |  |  |  |  |
| `email` | varchar(150) | NO |  |  |  |  |
| `phone` | varchar(30) | YES | NULL |  |  |  |
| `national_id` | varchar(30) | YES | NULL |  |  |  |
| `date_of_birth` | date | NO |  |  |  |  |
| `gender` | enum('male','female','other') | NO |  |  |  |  |
| `hire_date` | date | NO |  |  |  |  |
| `termination_date` | date | YES | NULL |  |  |  |
| `department_id` | int(10) unsigned | YES | NULL |  |  |  |
| `designation_id` | int(10) unsigned | YES | NULL |  |  |  |
| `manager_id` | int(10) unsigned | YES | NULL |  |  |  |
| `employment_type` | enum('full_time','part_time','contract','intern') | NO | 'full_time' |  |  |  |
| `status` | enum('active','on_leave','terminated') | NO | 'active' |  |  |  |
| `basic_salary` | decimal(15,2) | NO | 0.00 |  |  |  |
| `allowances` | decimal(15,2) | NO | 0.00 |  |  |  |
| `deductions` | decimal(15,2) | NO | 0.00 |  |  |  |
| `bank_account` | varchar(40) | YES | NULL |  |  |  |
| `address` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_employees_tenant_code` (tenant_id,employee_code)
- UNIQUE `uq_employees_tenant_email` (tenant_id,email)
- UNIQUE `uq_employees_tenant_id` (tenant_id,id)
- UNIQUE `uq_employees_tenant_nid` (tenant_id,national_id)
- INDEX `fk_employees_designation` (tenant_id,designation_id)
- INDEX `fk_employees_manager` (tenant_id,manager_id)
- INDEX `idx_employees_dept_status` (tenant_id,department_id,status)
- INDEX `idx_employees_status_name` (tenant_id,status,last_name,first_name)

**Foreign keys**

- `fk_employees_department`: (tenant_id,department_id) → `departments`(tenant_id,id) ON DELETE RESTRICT
- `fk_employees_designation`: (tenant_id,designation_id) → `designations`(tenant_id,id) ON DELETE RESTRICT
- `fk_employees_manager`: (tenant_id,manager_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_employees_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_employees_dob`: ``date_of_birth` < `hire_date``
- `chk_employees_salary`: ``basic_salary` >= 0 and `allowances` >= 0 and `deductions` >= 0`
- `chk_employees_termination`: ``termination_date` is null or `termination_date` >= `hire_date``

---

### employee_salary_history

Written by trg_employees_salary_audit

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `old_basic_salary` | decimal(15,2) | NO |  |  |  |  |
| `new_basic_salary` | decimal(15,2) | NO |  |  |  |  |
| `old_allowances` | decimal(15,2) | NO |  |  |  |  |
| `new_allowances` | decimal(15,2) | NO |  |  |  |  |
| `old_deductions` | decimal(15,2) | NO |  |  |  |  |
| `new_deductions` | decimal(15,2) | NO |  |  |  |  |
| `reason` | varchar(255) | YES | NULL |  |  |  |
| `changed_by` | int(10) unsigned | YES | NULL |  |  |  |
| `changed_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `fk_salary_history_user` (tenant_id,changed_by)
- INDEX `idx_salary_history_employee` (tenant_id,employee_id,changed_at)

**Foreign keys**

- `fk_salary_history_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_salary_history_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_salary_history_user`: (tenant_id,changed_by) → `users`(tenant_id,id) ON DELETE RESTRICT

---

### financial_transactions

Income and expense register

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `txn_no` | varchar(30) | NO |  |  |  |  |
| `txn_type` | enum('income','expense') | NO |  |  |  |  |
| `txn_date` | date | NO |  |  |  |  |
| `category_account_id` | int(10) unsigned | NO |  |  |  | revenue / expense account |
| `payment_account_id` | int(10) unsigned | NO |  |  |  | cash / bank account |
| `amount` | decimal(15,2) | NO |  |  |  |  |
| `party_name` | varchar(150) | YES | NULL |  |  |  |
| `reference` | varchar(60) | YES | NULL |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_fin_txn_no` (tenant_id,txn_no)
- INDEX `fk_fin_txn_category` (tenant_id,category_account_id)
- INDEX `fk_fin_txn_creator` (tenant_id,created_by)
- INDEX `fk_fin_txn_journal` (tenant_id,journal_entry_id)
- INDEX `fk_fin_txn_payment` (tenant_id,payment_account_id)
- INDEX `idx_fin_txn_type_date` (tenant_id,txn_type,txn_date)

**Foreign keys**

- `fk_fin_txn_category`: (tenant_id,category_account_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_fin_txn_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_fin_txn_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_fin_txn_payment`: (tenant_id,payment_account_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_fin_txn_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_fin_txn_accounts`: ``category_account_id` <> `payment_account_id``
- `chk_fin_txn_amount`: ``amount` > 0`

---

### goods_receipts

Warehouse comes from the PO (3NF)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `grn_no` | varchar(30) | NO |  |  |  |  |
| `purchase_order_id` | int(10) unsigned | NO |  |  |  |  |
| `received_date` | date | NO |  |  |  |  |
| `received_by` | int(10) unsigned | YES | NULL |  |  |  |
| `notes` | varchar(500) | YES | NULL |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_goods_receipts_no` (tenant_id,grn_no)
- UNIQUE `uq_goods_receipts_tenant_id` (tenant_id,id)
- INDEX `fk_grn_journal` (tenant_id,journal_entry_id)
- INDEX `fk_grn_order` (tenant_id,purchase_order_id)
- INDEX `fk_grn_receiver` (tenant_id,received_by)
- INDEX `idx_goods_receipts_date` (tenant_id,received_date)

**Foreign keys**

- `fk_grn_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_grn_order`: (tenant_id,purchase_order_id) → `purchase_orders`(tenant_id,id) ON DELETE RESTRICT
- `fk_grn_receiver`: (tenant_id,received_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_grn_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### goods_receipt_items

Product comes from the PO line (3NF)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `goods_receipt_id` | int(10) unsigned | NO |  |  |  |  |
| `purchase_order_item_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity_received` | decimal(12,3) | NO |  |  |  |  |
| `unit_cost` | decimal(15,4) | NO |  |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_grn_items` (tenant_id,goods_receipt_id,purchase_order_item_id)
- INDEX `idx_grn_items_po_item` (tenant_id,purchase_order_item_id)

**Foreign keys**

- `fk_grn_items_po_item`: (tenant_id,purchase_order_item_id) → `purchase_order_items`(tenant_id,id) ON DELETE RESTRICT
- `fk_grn_items_receipt`: (tenant_id,goods_receipt_id) → `goods_receipts`(tenant_id,id) ON DELETE CASCADE
- `fk_grn_items_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_grn_items_values`: ``quantity_received` > 0 and `unit_cost` >= 0`

---

### invoices

Customer invoices; balance derived in vw_invoice_balances

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `invoice_no` | varchar(30) | NO |  |  |  |  |
| `sales_order_id` | int(10) unsigned | NO |  |  |  |  |
| `invoice_date` | date | NO |  |  |  |  |
| `due_date` | date | NO |  |  |  |  |
| `subtotal` | decimal(15,2) | NO |  |  |  |  |
| `tax_amount` | decimal(15,2) | NO | 0.00 |  |  |  |
| `total_amount` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |
| `status` | enum('issued','void') | NO | 'issued' |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_invoices_no` (tenant_id,invoice_no)
- UNIQUE `uq_invoices_order` (tenant_id,sales_order_id)
- UNIQUE `uq_invoices_tenant_id` (tenant_id,id)
- INDEX `fk_invoices_journal` (tenant_id,journal_entry_id)
- INDEX `idx_invoices_date_status` (tenant_id,invoice_date,status)

**Foreign keys**

- `fk_invoices_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_invoices_order`: (tenant_id,sales_order_id) → `sales_orders`(tenant_id,id) ON DELETE RESTRICT
- `fk_invoices_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_invoices_amounts`: ``subtotal` >= 0 and `tax_amount` >= 0`
- `chk_invoices_dates`: ``due_date` >= `invoice_date``

---

### journal_entries

Journal entry headers (double-entry)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `entry_no` | varchar(30) | NO |  |  |  |  |
| `entry_date` | date | NO |  |  |  |  |
| `description` | varchar(255) | NO |  |  |  |  |
| `source_type` | enum('manual','sale','customer_payment','goods_receipt','supplier_invoice','supplier_payment','payroll','payroll_payment','stock_adjustment','income','expense','reversal') | NO | 'manual' |  |  |  |
| `source_id` | int(10) unsigned | YES | NULL |  |  |  |
| `status` | enum('draft','posted','void') | NO | 'draft' |  |  |  |
| `reversed_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `posted_by` | int(10) unsigned | YES | NULL |  |  |  |
| `posted_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_journal_entries_no` (tenant_id,entry_no)
- UNIQUE `uq_journal_entries_tenant_id` (tenant_id,id)
- INDEX `fk_journal_entries_creator` (tenant_id,created_by)
- INDEX `fk_journal_entries_poster` (tenant_id,posted_by)
- INDEX `fk_journal_entries_reversed` (tenant_id,reversed_entry_id)
- INDEX `idx_journal_entries_source` (tenant_id,source_type,source_id)
- INDEX `idx_journal_entries_status_date` (tenant_id,status,entry_date)

**Foreign keys**

- `fk_journal_entries_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_journal_entries_poster`: (tenant_id,posted_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_journal_entries_reversed`: (tenant_id,reversed_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_journal_entries_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_journal_entries_posted`: ``status` <> 'posted' or `posted_at` is not null`

---

### journal_lines

Journal entry lines

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | bigint(20) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `journal_entry_id` | int(10) unsigned | NO |  |  |  |  |
| `line_no` | smallint(5) unsigned | NO |  |  |  |  |
| `account_id` | int(10) unsigned | NO |  |  |  |  |
| `debit` | decimal(15,2) | NO | 0.00 |  |  |  |
| `credit` | decimal(15,2) | NO | 0.00 |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_journal_lines_line` (tenant_id,journal_entry_id,line_no)
- INDEX `idx_journal_lines_acct_cover` (tenant_id,account_id,journal_entry_id,debit,credit)

**Foreign keys**

- `fk_journal_lines_account`: (tenant_id,account_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_journal_lines_entry`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE CASCADE
- `fk_journal_lines_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_journal_lines_one_side`: ``debit` >= 0 and `credit` >= 0 and (`debit` > 0 and `credit` = 0 or `credit` > 0 and `debit` = 0)`

---

### leave_allocations

Entitlements; used/remaining computed in vw_leave_balances

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `leave_type_id` | int(10) unsigned | NO |  |  |  |  |
| `leave_year` | smallint(5) unsigned | NO |  |  |  |  |
| `allocated_days` | decimal(5,1) | NO |  |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_leave_alloc` (tenant_id,employee_id,leave_type_id,leave_year)
- INDEX `fk_leave_alloc_type` (tenant_id,leave_type_id)

**Foreign keys**

- `fk_leave_alloc_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_leave_alloc_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_leave_alloc_type`: (tenant_id,leave_type_id) → `leave_types`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_leave_alloc_days`: ``allocated_days` >= 0`
- `chk_leave_alloc_year`: ``leave_year` between 2000 and 2100`

---

### leave_requests

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `leave_type_id` | int(10) unsigned | NO |  |  |  |  |
| `start_date` | date | NO |  |  |  |  |
| `end_date` | date | NO |  |  |  |  |
| `days` | decimal(4,1) | NO |  |  |  |  |
| `reason` | varchar(500) | YES | NULL |  |  |  |
| `status` | enum('pending','approved','rejected','cancelled') | NO | 'pending' |  |  |  |
| `reviewed_by` | int(10) unsigned | YES | NULL |  |  |  |
| `reviewed_at` | datetime | YES | NULL |  |  |  |
| `review_comment` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `fk_leave_requests_reviewer` (tenant_id,reviewed_by)
- INDEX `fk_leave_requests_type` (tenant_id,leave_type_id)
- INDEX `idx_leave_requests_employee` (tenant_id,employee_id,status,start_date)
- INDEX `idx_leave_requests_status_date` (tenant_id,status,start_date)

**Foreign keys**

- `fk_leave_requests_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_leave_requests_reviewer`: (tenant_id,reviewed_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_leave_requests_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_leave_requests_type`: (tenant_id,leave_type_id) → `leave_types`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_leave_requests_dates`: ``end_date` >= `start_date``
- `chk_leave_requests_days`: ``days` > 0`

---

### leave_types

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `name` | varchar(60) | NO |  |  |  |  |
| `days_per_year` | decimal(5,1) | NO | 0.0 |  |  |  |
| `is_paid` | tinyint(1) | NO | 1 |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_leave_types_tenant_id` (tenant_id,id)
- UNIQUE `uq_leave_types_tenant_name` (tenant_id,name)

**Foreign keys**

- `fk_leave_types_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_leave_types_days`: ``days_per_year` >= 0 and `days_per_year` <= 366`

---

### login_attempts

Brute-force throttling (no FK by design)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | bigint(20) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_slug` | varchar(60) | YES | NULL |  |  |  |
| `email` | varchar(150) | NO |  | MUL |  |  |
| `ip_address` | varchar(45) | NO |  | MUL |  |  |
| `success` | tinyint(1) | NO |  |  |  |  |
| `attempted_at` | datetime | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `idx_login_attempts_email` (email,attempted_at)
- INDEX `idx_login_attempts_ip` (ip_address,attempted_at)

---

### notifications

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `user_id` | int(10) unsigned | NO |  |  |  |  |
| `type` | varchar(40) | NO |  |  |  |  |
| `title` | varchar(150) | NO |  |  |  |  |
| `message` | varchar(500) | NO |  |  |  |  |
| `link` | varchar(255) | YES | NULL |  |  |  |
| `is_read` | tinyint(1) | NO | 0 |  |  |  |
| `read_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `idx_notifications_inbox` (tenant_id,user_id,is_read,created_at)

**Foreign keys**

- `fk_notifications_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_notifications_user`: (tenant_id,user_id) → `users`(tenant_id,id) ON DELETE CASCADE

---

### password_resets

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `user_id` | int(10) unsigned | NO |  |  |  |  |
| `token_hash` | char(64) | NO |  | UNI |  | SHA-256 of the emailed token |
| `expires_at` | datetime | NO |  |  |  |  |
| `used_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_password_resets_token` (token_hash)
- INDEX `idx_password_resets_user` (tenant_id,user_id)

**Foreign keys**

- `fk_password_resets_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_password_resets_user`: (tenant_id,user_id) → `users`(tenant_id,id) ON DELETE CASCADE

---

### payroll_runs

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `period_year` | smallint(5) unsigned | NO |  |  |  |  |
| `period_month` | tinyint(3) unsigned | NO |  |  |  |  |
| `status` | enum('draft','approved','paid') | NO | 'draft' |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `payment_journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `processed_by` | int(10) unsigned | NO |  |  |  |  |
| `approved_by` | int(10) unsigned | YES | NULL |  |  |  |
| `approved_at` | datetime | YES | NULL |  |  |  |
| `paid_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_payroll_runs_period` (tenant_id,period_year,period_month)
- UNIQUE `uq_payroll_runs_tenant_id` (tenant_id,id)
- INDEX `fk_payroll_runs_approver` (tenant_id,approved_by)
- INDEX `fk_payroll_runs_journal` (tenant_id,journal_entry_id)
- INDEX `fk_payroll_runs_payjournal` (tenant_id,payment_journal_entry_id)
- INDEX `fk_payroll_runs_processor` (tenant_id,processed_by)

**Foreign keys**

- `fk_payroll_runs_approver`: (tenant_id,approved_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_payroll_runs_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_payroll_runs_payjournal`: (tenant_id,payment_journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_payroll_runs_processor`: (tenant_id,processed_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_payroll_runs_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_payroll_runs_month`: ``period_month` between 1 and 12`
- `chk_payroll_runs_year`: ``period_year` between 2000 and 2100`

---

### payslips

Payslip = historical salary snapshot

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `payroll_run_id` | int(10) unsigned | NO |  |  |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `basic_salary` | decimal(15,2) | NO |  |  |  |  |
| `allowances` | decimal(15,2) | NO | 0.00 |  |  |  |
| `deductions` | decimal(15,2) | NO | 0.00 |  |  |  |
| `working_days` | tinyint(3) unsigned | NO |  |  |  |  |
| `paid_days` | decimal(4,1) | NO |  |  |  |  |
| `unpaid_leave_days` | decimal(4,1) | NO | 0.0 |  |  |  |
| `leave_deduction` | decimal(15,2) | NO | 0.00 |  |  |  |
| `tax_amount` | decimal(15,2) | NO | 0.00 |  |  |  |
| `gross_pay` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |
| `net_pay` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_payslips_run_employee` (tenant_id,payroll_run_id,employee_id)
- INDEX `idx_payslips_employee` (tenant_id,employee_id)

**Foreign keys**

- `fk_payslips_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_payslips_run`: (tenant_id,payroll_run_id) → `payroll_runs`(tenant_id,id) ON DELETE CASCADE
- `fk_payslips_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_payslips_amounts`: ``basic_salary` >= 0 and `allowances` >= 0 and `deductions` >= 0 and `leave_deduction` >= 0 and `tax_amount` >= 0`
- `chk_payslips_days`: ``paid_days` >= 0 and `unpaid_leave_days` >= 0 and `paid_days` <= `working_days``

---

### performance_reviews

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | NO |  |  |  |  |
| `reviewer_id` | int(10) unsigned | NO |  |  |  |  |
| `period_start` | date | NO |  |  |  |  |
| `period_end` | date | NO |  |  |  |  |
| `rating` | tinyint(3) unsigned | NO |  |  |  |  |
| `goals` | text | YES | NULL |  |  |  |
| `strengths` | text | YES | NULL |  |  |  |
| `improvements` | text | YES | NULL |  |  |  |
| `comments` | text | YES | NULL |  |  |  |
| `status` | enum('draft','submitted','acknowledged') | NO | 'draft' |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `fk_reviews_reviewer` (tenant_id,reviewer_id)
- INDEX `idx_reviews_employee` (tenant_id,employee_id,period_end)

**Foreign keys**

- `fk_reviews_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_reviews_reviewer`: (tenant_id,reviewer_id) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_reviews_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_reviews_period`: ``period_end` >= `period_start``
- `chk_reviews_rating`: ``rating` between 1 and 5`

---

### permissions

Global permission catalogue

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `code` | varchar(80) | NO |  | UNI |  | module.resource.action |
| `module` | varchar(30) | NO |  | MUL |  |  |
| `description` | varchar(200) | NO |  |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_permissions_code` (code)
- INDEX `idx_permissions_module` (module)

---

### platform_admins

Super Administrators (platform staff, not tenant users)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `name` | varchar(120) | NO |  |  |  |  |
| `email` | varchar(150) | NO |  | UNI |  |  |
| `password_hash` | varchar(255) | NO |  |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `last_login_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_platform_admins_email` (email)

---

### products

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `category_id` | int(10) unsigned | YES | NULL |  |  |  |
| `sku` | varchar(40) | NO |  |  |  |  |
| `barcode` | varchar(40) | YES | NULL |  |  |  |
| `name` | varchar(150) | NO |  | MUL |  |  |
| `description` | text | YES | NULL |  |  |  |
| `unit` | varchar(20) | NO | 'pcs' |  |  |  |
| `cost_price` | decimal(15,4) | NO | 0.0000 |  |  | Moving weighted-average cost |
| `sale_price` | decimal(15,2) | NO | 0.00 |  |  |  |
| `reorder_level` | decimal(12,3) | NO | 0.000 |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_products_tenant_barcode` (tenant_id,barcode)
- UNIQUE `uq_products_tenant_id` (tenant_id,id)
- UNIQUE `uq_products_tenant_sku` (tenant_id,sku)
- INDEX `fk_products_category` (tenant_id,category_id)
- FULLTEXT `ft_products_search` (name,sku)
- INDEX `idx_products_active_name` (tenant_id,is_active,name)

**Foreign keys**

- `fk_products_category`: (tenant_id,category_id) → `product_categories`(tenant_id,id) ON DELETE RESTRICT
- `fk_products_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_products_prices`: ``cost_price` >= 0 and `sale_price` >= 0 and `reorder_level` >= 0`

---

### product_categories

Category tree (recursive)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `parent_id` | int(10) unsigned | YES | NULL |  |  |  |
| `name` | varchar(100) | NO |  |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_categories_tenant_id` (tenant_id,id)
- UNIQUE `uq_categories_tenant_name` (tenant_id,name)
- INDEX `fk_categories_parent` (tenant_id,parent_id)

**Foreign keys**

- `fk_categories_parent`: (tenant_id,parent_id) → `product_categories`(tenant_id,id) ON DELETE RESTRICT
- `fk_categories_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### purchase_orders

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `po_no` | varchar(30) | NO |  |  |  |  |
| `supplier_id` | int(10) unsigned | NO |  |  |  |  |
| `purchase_request_id` | int(10) unsigned | YES | NULL |  |  |  |
| `warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `order_date` | date | NO |  |  |  |  |
| `expected_date` | date | YES | NULL |  |  |  |
| `tax_rate` | decimal(5,2) | NO | 0.00 |  |  |  |
| `status` | enum('draft','approved','partially_received','received','cancelled') | NO | 'draft' |  |  |  |
| `notes` | varchar(500) | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `approved_by` | int(10) unsigned | YES | NULL |  |  |  |
| `approved_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_purchase_orders_no` (tenant_id,po_no)
- UNIQUE `uq_purchase_orders_tenant_id` (tenant_id,id)
- INDEX `fk_po_approver` (tenant_id,approved_by)
- INDEX `fk_po_creator` (tenant_id,created_by)
- INDEX `fk_po_request` (tenant_id,purchase_request_id)
- INDEX `fk_po_warehouse` (tenant_id,warehouse_id)
- INDEX `idx_purchase_orders_status` (tenant_id,status,order_date)
- INDEX `idx_purchase_orders_supplier` (tenant_id,supplier_id,order_date)

**Foreign keys**

- `fk_po_approver`: (tenant_id,approved_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_po_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_po_request`: (tenant_id,purchase_request_id) → `purchase_requests`(tenant_id,id) ON DELETE RESTRICT
- `fk_po_supplier`: (tenant_id,supplier_id) → `suppliers`(tenant_id,id) ON DELETE RESTRICT
- `fk_po_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_po_warehouse`: (tenant_id,warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_po_dates`: ``expected_date` is null or `expected_date` >= `order_date``
- `chk_po_tax`: ``tax_rate` between 0 and 100`

---

### purchase_order_items

Received quantity derived from goods_receipt_items

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `purchase_order_id` | int(10) unsigned | NO |  |  |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity_ordered` | decimal(12,3) | NO |  |  |  |  |
| `unit_cost` | decimal(15,4) | NO |  |  |  |  |
| `line_total` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_po_items` (tenant_id,purchase_order_id,product_id)
- UNIQUE `uq_po_items_tenant_id` (tenant_id,id)
- INDEX `fk_po_items_product` (tenant_id,product_id)

**Foreign keys**

- `fk_po_items_order`: (tenant_id,purchase_order_id) → `purchase_orders`(tenant_id,id) ON DELETE CASCADE
- `fk_po_items_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_po_items_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_po_items_values`: ``quantity_ordered` > 0 and `unit_cost` >= 0`

---

### purchase_requests

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `request_no` | varchar(30) | NO |  |  |  |  |
| `requested_by` | int(10) unsigned | NO |  |  |  |  |
| `department_id` | int(10) unsigned | YES | NULL |  |  |  |
| `request_date` | date | NO |  |  |  |  |
| `required_by` | date | YES | NULL |  |  |  |
| `justification` | varchar(500) | YES | NULL |  |  |  |
| `status` | enum('draft','submitted','approved','rejected','ordered') | NO | 'draft' |  |  |  |
| `reviewed_by` | int(10) unsigned | YES | NULL |  |  |  |
| `reviewed_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_purchase_requests_no` (tenant_id,request_no)
- UNIQUE `uq_purchase_requests_tenant_id` (tenant_id,id)
- INDEX `fk_pr_department` (tenant_id,department_id)
- INDEX `fk_pr_requester` (tenant_id,requested_by)
- INDEX `fk_pr_reviewer` (tenant_id,reviewed_by)
- INDEX `idx_purchase_requests_status` (tenant_id,status,request_date)

**Foreign keys**

- `fk_pr_department`: (tenant_id,department_id) → `departments`(tenant_id,id) ON DELETE RESTRICT
- `fk_pr_requester`: (tenant_id,requested_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_pr_reviewer`: (tenant_id,reviewed_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_pr_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_pr_dates`: ``required_by` is null or `required_by` >= `request_date``

---

### purchase_request_items

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `purchase_request_id` | int(10) unsigned | NO |  |  |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO |  |  |  |  |
| `estimated_unit_cost` | decimal(15,4) | NO | 0.0000 |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_pr_items` (tenant_id,purchase_request_id,product_id)
- INDEX `fk_pr_items_product` (tenant_id,product_id)

**Foreign keys**

- `fk_pr_items_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_pr_items_request`: (tenant_id,purchase_request_id) → `purchase_requests`(tenant_id,id) ON DELETE CASCADE
- `fk_pr_items_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_pr_items_values`: ``quantity` > 0 and `estimated_unit_cost` >= 0`

---

### roles

Per-tenant roles

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `name` | varchar(60) | NO |  |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `is_system` | tinyint(1) | NO | 0 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_roles_tenant_id` (tenant_id,id)
- UNIQUE `uq_roles_tenant_name` (tenant_id,name)

**Foreign keys**

- `fk_roles_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### role_permissions

M:N roles × permissions

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `role_id` | int(10) unsigned | NO |  | PRI |  |  |
| `permission_id` | int(10) unsigned | NO |  | PRI |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (role_id,permission_id)
- INDEX `idx_role_permissions_perm` (permission_id)

**Foreign keys**

- `fk_role_permissions_perm`: (permission_id) → `permissions`(id) ON DELETE CASCADE
- `fk_role_permissions_role`: (role_id) → `roles`(id) ON DELETE CASCADE

---

### sales_orders

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `order_no` | varchar(30) | NO |  |  |  |  |
| `customer_id` | int(10) unsigned | NO |  |  |  |  |
| `warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `order_date` | date | NO |  |  |  |  |
| `tax_rate` | decimal(5,2) | NO | 0.00 |  |  |  |
| `status` | enum('draft','confirmed','delivered','cancelled') | NO | 'draft' |  |  |  |
| `notes` | varchar(500) | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `confirmed_by` | int(10) unsigned | YES | NULL |  |  |  |
| `confirmed_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_sales_orders_no` (tenant_id,order_no)
- UNIQUE `uq_sales_orders_tenant_id` (tenant_id,id)
- INDEX `fk_sales_orders_confirmer` (tenant_id,confirmed_by)
- INDEX `fk_sales_orders_creator` (tenant_id,created_by)
- INDEX `fk_sales_orders_warehouse` (tenant_id,warehouse_id)
- INDEX `idx_sales_orders_cust_date` (tenant_id,customer_id,order_date)
- INDEX `idx_sales_orders_status_date` (tenant_id,status,order_date)

**Foreign keys**

- `fk_sales_orders_confirmer`: (tenant_id,confirmed_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_sales_orders_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_sales_orders_customer`: (tenant_id,customer_id) → `customers`(tenant_id,id) ON DELETE RESTRICT
- `fk_sales_orders_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_sales_orders_warehouse`: (tenant_id,warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_sales_orders_tax`: ``tax_rate` between 0 and 100`

---

### sales_order_items

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `sales_order_id` | int(10) unsigned | NO |  |  |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO |  |  |  |  |
| `unit_price` | decimal(15,2) | NO |  |  |  |  |
| `discount_pct` | decimal(5,2) | NO | 0.00 |  |  |  |
| `line_total` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |
| `unit_cost` | decimal(15,4) | YES | NULL |  |  | COGS snapshot set on confirmation |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_so_items` (tenant_id,sales_order_id,product_id)
- INDEX `idx_so_items_product_cover` (tenant_id,product_id,sales_order_id,quantity,line_total)

**Foreign keys**

- `fk_so_items_order`: (tenant_id,sales_order_id) → `sales_orders`(tenant_id,id) ON DELETE CASCADE
- `fk_so_items_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_so_items_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_so_items_values`: ``quantity` > 0 and `unit_price` >= 0 and `discount_pct` between 0 and 100`

---

### stock_adjustments

Manual stock in/out

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `adjustment_no` | varchar(30) | NO |  |  |  |  |
| `warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `adjustment_type` | enum('increase','decrease') | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO |  |  |  |  |
| `unit_cost` | decimal(15,4) | NO | 0.0000 |  |  |  |
| `reason` | enum('opening','found','damaged','lost','expired','correction') | NO |  |  |  |  |
| `notes` | varchar(255) | YES | NULL |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_stock_adjustments_no` (tenant_id,adjustment_no)
- INDEX `fk_stock_adj_journal` (tenant_id,journal_entry_id)
- INDEX `fk_stock_adj_product` (tenant_id,product_id)
- INDEX `fk_stock_adj_user` (tenant_id,created_by)
- INDEX `fk_stock_adj_warehouse` (tenant_id,warehouse_id)
- INDEX `idx_stock_adj_date` (tenant_id,created_at)

**Foreign keys**

- `fk_stock_adj_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_adj_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_adj_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_stock_adj_user`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_adj_warehouse`: (tenant_id,warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_stock_adj_qty`: ``quantity` > 0 and `unit_cost` >= 0`
- `chk_stock_adj_reason`: ``adjustment_type` = 'increase' and `reason` in ('opening','found','correction') or `adjustment_type` = 'decrease' and `reason` in ('damaged','lost','expired','correction')`

---

### stock_levels

On-hand quantity; written ONLY by trg_stock_movements_apply

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO | 0.000 |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_stock_levels_item` (tenant_id,product_id,warehouse_id)
- INDEX `idx_stock_levels_wh_cover` (tenant_id,warehouse_id,product_id,quantity)

**Foreign keys**

- `fk_stock_levels_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_levels_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_stock_levels_warehouse`: (tenant_id,warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_stock_levels_non_negative`: ``quantity` >= 0`

---

### stock_movements

Append-only stock ledger

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | bigint(20) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `movement_type` | enum('opening','purchase_receipt','sale','transfer_in','transfer_out','adjustment_in','adjustment_out') | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO |  |  |  |  |
| `quantity_change` | decimal(12,3) | YES | NULL |  | STORED GENERATED |  |
| `unit_cost` | decimal(15,4) | NO | 0.0000 |  |  |  |
| `reference_type` | varchar(30) | YES | NULL |  |  |  |
| `reference_id` | int(10) unsigned | YES | NULL |  |  |  |
| `notes` | varchar(255) | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- INDEX `fk_stock_movements_user` (tenant_id,created_by)
- INDEX `fk_stock_movements_warehouse` (tenant_id,warehouse_id)
- INDEX `idx_stock_movements_reference` (tenant_id,reference_type,reference_id)
- INDEX `idx_stock_mov_date` (tenant_id,created_at,movement_type)
- INDEX `idx_stock_mov_item_date` (tenant_id,product_id,warehouse_id,created_at)

**Foreign keys**

- `fk_stock_movements_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_movements_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_stock_movements_user`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_movements_warehouse`: (tenant_id,warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_stock_movements_cost`: ``unit_cost` >= 0`
- `chk_stock_movements_qty`: ``quantity` > 0`

---

### stock_transfers

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `transfer_no` | varchar(30) | NO |  |  |  |  |
| `from_warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `to_warehouse_id` | int(10) unsigned | NO |  |  |  |  |
| `transfer_date` | date | NO |  |  |  |  |
| `status` | enum('draft','completed','cancelled') | NO | 'draft' |  |  |  |
| `notes` | varchar(255) | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `completed_by` | int(10) unsigned | YES | NULL |  |  |  |
| `completed_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_stock_transfers_no` (tenant_id,transfer_no)
- UNIQUE `uq_stock_transfers_tenant_id` (tenant_id,id)
- INDEX `fk_stock_transfers_completer` (tenant_id,completed_by)
- INDEX `fk_stock_transfers_creator` (tenant_id,created_by)
- INDEX `fk_stock_transfers_from` (tenant_id,from_warehouse_id)
- INDEX `fk_stock_transfers_to` (tenant_id,to_warehouse_id)
- INDEX `idx_stock_transfers_status` (tenant_id,status,transfer_date)

**Foreign keys**

- `fk_stock_transfers_completer`: (tenant_id,completed_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_transfers_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_transfers_from`: (tenant_id,from_warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT
- `fk_stock_transfers_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_stock_transfers_to`: (tenant_id,to_warehouse_id) → `warehouses`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_stock_transfers_distinct`: ``from_warehouse_id` <> `to_warehouse_id``

---

### stock_transfer_items

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `stock_transfer_id` | int(10) unsigned | NO |  |  |  |  |
| `product_id` | int(10) unsigned | NO |  |  |  |  |
| `quantity` | decimal(12,3) | NO |  |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_transfer_items` (tenant_id,stock_transfer_id,product_id)
- INDEX `fk_transfer_items_product` (tenant_id,product_id)

**Foreign keys**

- `fk_transfer_items_product`: (tenant_id,product_id) → `products`(tenant_id,id) ON DELETE RESTRICT
- `fk_transfer_items_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_transfer_items_transfer`: (tenant_id,stock_transfer_id) → `stock_transfers`(tenant_id,id) ON DELETE CASCADE

**Check constraints**

- `chk_transfer_items_qty`: ``quantity` > 0`

---

### subscription_plans

SaaS subscription plan catalogue (global)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `code` | varchar(30) | NO |  | UNI |  |  |
| `name` | varchar(80) | NO |  |  |  |  |
| `description` | varchar(255) | YES | NULL |  |  |  |
| `price_monthly` | decimal(10,2) | NO | 0.00 |  |  |  |
| `max_users` | int(10) unsigned | NO |  |  |  |  |
| `max_employees` | int(10) unsigned | NO |  |  |  |  |
| `max_warehouses` | int(10) unsigned | NO |  |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_plans_code` (code)

**Check constraints**

- `chk_plans_limits`: ``max_users` > 0 and `max_employees` > 0 and `max_warehouses` > 0`
- `chk_plans_price`: ``price_monthly` >= 0`

---

### suppliers

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `supplier_code` | varchar(20) | NO |  |  |  |  |
| `name` | varchar(150) | NO |  | MUL |  |  |
| `contact_person` | varchar(120) | YES | NULL |  |  |  |
| `email` | varchar(150) | YES | NULL |  |  |  |
| `phone` | varchar(30) | YES | NULL |  |  |  |
| `address` | varchar(255) | YES | NULL |  |  |  |
| `city` | varchar(80) | YES | NULL |  |  |  |
| `country` | varchar(80) | YES | NULL |  |  |  |
| `tax_number` | varchar(40) | YES | NULL |  |  |  |
| `payment_terms_days` | smallint(5) unsigned | NO | 30 |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_suppliers_tenant_code` (tenant_id,supplier_code)
- UNIQUE `uq_suppliers_tenant_email` (tenant_id,email)
- UNIQUE `uq_suppliers_tenant_id` (tenant_id,id)
- FULLTEXT `ft_suppliers_name` (name)

**Foreign keys**

- `fk_suppliers_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_suppliers_terms`: ``payment_terms_days` <= 365`

---

### supplier_invoices

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `invoice_number` | varchar(40) | NO |  |  |  | Supplier's own number |
| `purchase_order_id` | int(10) unsigned | NO |  |  |  |  |
| `invoice_date` | date | NO |  |  |  |  |
| `due_date` | date | NO |  |  |  |  |
| `subtotal` | decimal(15,2) | NO |  |  |  |  |
| `tax_amount` | decimal(15,2) | NO | 0.00 |  |  |  |
| `total_amount` | decimal(15,2) | YES | NULL |  | STORED GENERATED |  |
| `status` | enum('open','void') | NO | 'open' |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_supplier_invoices_number` (tenant_id,purchase_order_id,invoice_number)
- UNIQUE `uq_supplier_invoices_tenant_id` (tenant_id,id)
- INDEX `fk_sinv_creator` (tenant_id,created_by)
- INDEX `fk_sinv_journal` (tenant_id,journal_entry_id)
- INDEX `idx_supplier_invoices_due` (tenant_id,status,due_date)

**Foreign keys**

- `fk_sinv_creator`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT
- `fk_sinv_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_sinv_order`: (tenant_id,purchase_order_id) → `purchase_orders`(tenant_id,id) ON DELETE RESTRICT
- `fk_sinv_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_sinv_amounts`: ``subtotal` >= 0 and `tax_amount` >= 0`
- `chk_sinv_dates`: ``due_date` >= `invoice_date``

---

### supplier_payments

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `payment_no` | varchar(30) | NO |  |  |  |  |
| `supplier_invoice_id` | int(10) unsigned | NO |  |  |  |  |
| `payment_date` | date | NO |  |  |  |  |
| `amount` | decimal(15,2) | NO |  |  |  |  |
| `method` | enum('cash','bank_transfer','cheque','card') | NO |  |  |  |  |
| `reference` | varchar(60) | YES | NULL |  |  |  |
| `paid_from_account_id` | int(10) unsigned | NO |  |  |  |  |
| `journal_entry_id` | int(10) unsigned | YES | NULL |  |  |  |
| `created_by` | int(10) unsigned | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_supplier_payments_no` (tenant_id,payment_no)
- INDEX `fk_sup_pay_account` (tenant_id,paid_from_account_id)
- INDEX `fk_sup_pay_journal` (tenant_id,journal_entry_id)
- INDEX `fk_sup_pay_user` (tenant_id,created_by)
- INDEX `idx_supplier_payments_date` (tenant_id,payment_date)
- INDEX `idx_supplier_payments_invoice` (tenant_id,supplier_invoice_id)

**Foreign keys**

- `fk_sup_pay_account`: (tenant_id,paid_from_account_id) → `accounts`(tenant_id,id) ON DELETE RESTRICT
- `fk_sup_pay_invoice`: (tenant_id,supplier_invoice_id) → `supplier_invoices`(tenant_id,id) ON DELETE RESTRICT
- `fk_sup_pay_journal`: (tenant_id,journal_entry_id) → `journal_entries`(tenant_id,id) ON DELETE RESTRICT
- `fk_sup_pay_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_sup_pay_user`: (tenant_id,created_by) → `users`(tenant_id,id) ON DELETE RESTRICT

**Check constraints**

- `chk_sup_pay_amount`: ``amount` > 0`

---

### tenants

Companies (tenants)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `name` | varchar(150) | NO |  |  |  |  |
| `slug` | varchar(60) | NO |  | UNI |  | Company login code |
| `legal_name` | varchar(200) | YES | NULL |  |  |  |
| `email` | varchar(150) | NO |  |  |  |  |
| `phone` | varchar(30) | YES | NULL |  |  |  |
| `address` | varchar(255) | YES | NULL |  |  |  |
| `city` | varchar(80) | YES | NULL |  |  |  |
| `country` | varchar(80) | YES | NULL |  |  |  |
| `tax_number` | varchar(40) | YES | NULL |  |  |  |
| `logo_path` | varchar(255) | YES | NULL |  |  |  |
| `status` | enum('pending','active','suspended','rejected') | NO | 'pending' | MUL |  |  |
| `status_reason` | varchar(255) | YES | NULL |  |  |  |
| `approved_at` | datetime | YES | NULL |  |  |  |
| `approved_by` | int(10) unsigned | YES | NULL | MUL |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_tenants_slug` (slug)
- INDEX `fk_tenants_approved_by` (approved_by)
- INDEX `idx_tenants_status_created` (status,created_at)

**Foreign keys**

- `fk_tenants_approved_by`: (approved_by) → `platform_admins`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_tenants_slug`: ``slug` regexp '^[a-z0-9][a-z0-9-]{1,58}[a-z0-9]$'`

---

### tenant_settings

Per-tenant configuration (1:1)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `tenant_id` | int(10) unsigned | NO |  | PRI |  |  |
| `currency_code` | char(3) | NO | 'PKR' |  |  |  |
| `timezone` | varchar(64) | NO | 'Asia/Karachi' |  |  |  |
| `date_format` | varchar(20) | NO | 'd M Y' |  |  |  |
| `sales_tax_rate` | decimal(5,2) | NO | 0.00 |  |  |  |
| `payroll_tax_rate` | decimal(5,2) | NO | 0.00 |  |  |  |
| `working_days_per_month` | tinyint(3) unsigned | NO | 26 |  |  |  |
| `fiscal_year_start_month` | tinyint(3) unsigned | NO | 7 |  |  |  |
| `invoice_prefix` | varchar(10) | NO | 'INV-' |  |  |  |
| `so_prefix` | varchar(10) | NO | 'SO-' |  |  |  |
| `po_prefix` | varchar(10) | NO | 'PO-' |  |  |  |
| `grn_prefix` | varchar(10) | NO | 'GRN-' |  |  |  |
| `low_stock_alerts` | tinyint(1) | NO | 1 |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (tenant_id)

**Foreign keys**

- `fk_tenant_settings_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_settings_currency`: ``currency_code` regexp '^[A-Z]{3}$'`
- `chk_settings_fiscal_month`: ``fiscal_year_start_month` between 1 and 12`
- `chk_settings_payroll_tax`: ``payroll_tax_rate` between 0 and 100`
- `chk_settings_sales_tax`: ``sales_tax_rate` between 0 and 100`
- `chk_settings_working_days`: ``working_days_per_month` between 1 and 31`

---

### tenant_subscriptions

Subscription history; current plan = active row

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `plan_id` | int(10) unsigned | NO |  | MUL |  |  |
| `start_date` | date | NO |  |  |  |  |
| `end_date` | date | YES | NULL |  |  |  |
| `status` | enum('active','expired','cancelled') | NO | 'active' |  |  |  |
| `price_monthly` | decimal(10,2) | NO |  |  |  | Price agreed at signing (historical) |
| `active_flag` | tinyint(4) | YES | NULL |  | STORED GENERATED |  |
| `assigned_by` | int(10) unsigned | YES | NULL | MUL |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_tenant_subs_one_active` (tenant_id,active_flag)
- INDEX `fk_tenant_subs_admin` (assigned_by)
- INDEX `idx_tenant_subs_plan` (plan_id)

**Foreign keys**

- `fk_tenant_subs_admin`: (assigned_by) → `platform_admins`(id) ON DELETE RESTRICT
- `fk_tenant_subs_plan`: (plan_id) → `subscription_plans`(id) ON DELETE RESTRICT
- `fk_tenant_subs_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

**Check constraints**

- `chk_tenant_subs_dates`: ``end_date` is null or `end_date` >= `start_date``
- `chk_tenant_subs_price`: ``price_monthly` >= 0`

---

### users

Tenant user accounts

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `employee_id` | int(10) unsigned | YES | NULL |  |  | 1:1 link to employees (FK added after employees) |
| `name` | varchar(120) | NO |  |  |  |  |
| `email` | varchar(150) | NO |  |  |  |  |
| `password_hash` | varchar(255) | NO |  |  |  |  |
| `phone` | varchar(30) | YES | NULL |  |  |  |
| `avatar_path` | varchar(255) | YES | NULL |  |  |  |
| `is_owner` | tinyint(1) | NO | 0 |  |  |  |
| `status` | enum('active','inactive') | NO | 'active' |  |  |  |
| `last_login_at` | datetime | YES | NULL |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_users_tenant_email` (tenant_id,email)
- UNIQUE `uq_users_tenant_employee` (tenant_id,employee_id)
- UNIQUE `uq_users_tenant_id` (tenant_id,id)
- INDEX `idx_users_tenant_status` (tenant_id,status,name)

**Foreign keys**

- `fk_users_employee`: (tenant_id,employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_users_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT

---

### user_roles

M:N users × roles (tenant-safe)

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `tenant_id` | int(10) unsigned | NO |  | PRI |  |  |
| `user_id` | int(10) unsigned | NO |  | PRI |  |  |
| `role_id` | int(10) unsigned | NO |  | PRI |  |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (tenant_id,user_id,role_id)
- INDEX `idx_user_roles_role` (tenant_id,role_id)

**Foreign keys**

- `fk_user_roles_role`: (tenant_id,role_id) → `roles`(tenant_id,id) ON DELETE CASCADE
- `fk_user_roles_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
- `fk_user_roles_user`: (tenant_id,user_id) → `users`(tenant_id,id) ON DELETE CASCADE

---

### warehouses

| Column | Type | Null | Default | Key | Extra | Comment |
|---|---|---|---|---|---|---|
| `id` | int(10) unsigned | NO |  | PRI | auto_increment |  |
| `tenant_id` | int(10) unsigned | NO |  | MUL |  |  |
| `code` | varchar(20) | NO |  |  |  |  |
| `name` | varchar(100) | NO |  |  |  |  |
| `address` | varchar(255) | YES | NULL |  |  |  |
| `manager_employee_id` | int(10) unsigned | YES | NULL |  |  |  |
| `is_active` | tinyint(1) | NO | 1 |  |  |  |
| `created_at` | timestamp | NO | current_timestamp() |  |  |  |
| `updated_at` | timestamp | NO | current_timestamp() |  | on update current_timestamp() |  |

**Indexes**

- PRIMARY KEY `PRIMARY` (id)
- UNIQUE `uq_warehouses_tenant_code` (tenant_id,code)
- UNIQUE `uq_warehouses_tenant_id` (tenant_id,id)
- UNIQUE `uq_warehouses_tenant_name` (tenant_id,name)
- INDEX `fk_warehouses_manager` (tenant_id,manager_employee_id)

**Foreign keys**

- `fk_warehouses_manager`: (tenant_id,manager_employee_id) → `employees`(tenant_id,id) ON DELETE RESTRICT
- `fk_warehouses_tenant`: (tenant_id) → `tenants`(id) ON DELETE RESTRICT
