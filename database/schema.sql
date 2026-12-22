-- =============================================================================
-- EnterpriseHub — Multi-Tenant ERP
-- schema.sql : database, tables, keys, constraints (53 tables)
--
-- Target  : MySQL 8.0+ and MariaDB 10.11+ (InnoDB, utf8mb4)
-- Design  : docs/02-phase2-database-design.md
-- Order   : schema.sql → indexes.sql → views.sql → procedures.sql → triggers.sql → seed.sql
--
-- WARNING : this script DROPS and re-creates the `enterprisehub` database.
--
-- Multi-tenancy pattern used throughout:
--   * every tenant-owned table has  tenant_id INT UNSIGNED NOT NULL → tenants(id)
--   * every referenced tenant table has  UNIQUE (tenant_id, id)
--   * children reference parents with composite FKs (tenant_id, parent_id),
--     so the DBMS itself rejects any cross-tenant reference.
-- =============================================================================

DROP DATABASE IF EXISTS enterprisehub;
CREATE DATABASE enterprisehub
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;
USE enterprisehub;

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- =============================================================================
-- 1. PLATFORM
-- =============================================================================

CREATE TABLE subscription_plans (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    code            VARCHAR(30)   NOT NULL,
    name            VARCHAR(80)   NOT NULL,
    description     VARCHAR(255)  NULL,
    price_monthly   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    max_users       INT UNSIGNED  NOT NULL,
    max_employees   INT UNSIGNED  NOT NULL,
    max_warehouses  INT UNSIGNED  NOT NULL,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_plans_code (code),
    CONSTRAINT chk_plans_price      CHECK (price_monthly >= 0),
    CONSTRAINT chk_plans_limits     CHECK (max_users > 0 AND max_employees > 0 AND max_warehouses > 0)
) ENGINE=InnoDB COMMENT='SaaS subscription plan catalogue (global)';

CREATE TABLE platform_admins (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name            VARCHAR(120)  NOT NULL,
    email           VARCHAR(150)  NOT NULL,
    password_hash   VARCHAR(255)  NOT NULL,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    last_login_at   DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_platform_admins_email (email)
) ENGINE=InnoDB COMMENT='Super Administrators (platform staff, not tenant users)';

CREATE TABLE tenants (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name            VARCHAR(150)  NOT NULL,
    slug            VARCHAR(60)   NOT NULL COMMENT 'Company login code',
    legal_name      VARCHAR(200)  NULL,
    email           VARCHAR(150)  NOT NULL,
    phone           VARCHAR(30)   NULL,
    address         VARCHAR(255)  NULL,
    city            VARCHAR(80)   NULL,
    country         VARCHAR(80)   NULL,
    tax_number      VARCHAR(40)   NULL,
    logo_path       VARCHAR(255)  NULL,
    status          ENUM('pending','active','suspended','rejected') NOT NULL DEFAULT 'pending',
    status_reason   VARCHAR(255)  NULL,
    approved_at     DATETIME      NULL,
    approved_by     INT UNSIGNED  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenants_slug (slug),
    KEY idx_tenants_status_created (status, created_at),
    CONSTRAINT fk_tenants_approved_by FOREIGN KEY (approved_by) REFERENCES platform_admins (id),
    CONSTRAINT chk_tenants_slug CHECK (slug REGEXP '^[a-z0-9][a-z0-9-]{1,58}[a-z0-9]$')
) ENGINE=InnoDB COMMENT='Companies (tenants)';

CREATE TABLE tenant_subscriptions (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    plan_id         INT UNSIGNED  NOT NULL,
    start_date      DATE          NOT NULL,
    end_date        DATE          NULL,
    status          ENUM('active','expired','cancelled') NOT NULL DEFAULT 'active',
    price_monthly   DECIMAL(10,2) NOT NULL COMMENT 'Price agreed at signing (historical)',
    -- 1 for the active row, NULL otherwise: UNIQUE(tenant_id, active_flag) allows
    -- many historical rows but only ONE active subscription per tenant.
    active_flag     TINYINT       GENERATED ALWAYS AS (IF(status = 'active', 1, NULL)) STORED,
    assigned_by     INT UNSIGNED  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenant_subs_one_active (tenant_id, active_flag),
    KEY idx_tenant_subs_plan (plan_id),
    CONSTRAINT fk_tenant_subs_tenant FOREIGN KEY (tenant_id)   REFERENCES tenants (id),
    CONSTRAINT fk_tenant_subs_plan   FOREIGN KEY (plan_id)     REFERENCES subscription_plans (id),
    CONSTRAINT fk_tenant_subs_admin  FOREIGN KEY (assigned_by) REFERENCES platform_admins (id),
    CONSTRAINT chk_tenant_subs_dates CHECK (end_date IS NULL OR end_date >= start_date),
    CONSTRAINT chk_tenant_subs_price CHECK (price_monthly >= 0)
) ENGINE=InnoDB COMMENT='Subscription history; current plan = active row';

CREATE TABLE tenant_settings (
    tenant_id               INT UNSIGNED  NOT NULL,
    currency_code           CHAR(3)       NOT NULL DEFAULT 'PKR',
    timezone                VARCHAR(64)   NOT NULL DEFAULT 'Asia/Karachi',
    date_format             VARCHAR(20)   NOT NULL DEFAULT 'd M Y',
    sales_tax_rate          DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
    payroll_tax_rate        DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
    working_days_per_month  TINYINT UNSIGNED NOT NULL DEFAULT 26,
    fiscal_year_start_month TINYINT UNSIGNED NOT NULL DEFAULT 7,
    invoice_prefix          VARCHAR(10)   NOT NULL DEFAULT 'INV-',
    so_prefix               VARCHAR(10)   NOT NULL DEFAULT 'SO-',
    po_prefix               VARCHAR(10)   NOT NULL DEFAULT 'PO-',
    grn_prefix              VARCHAR(10)   NOT NULL DEFAULT 'GRN-',
    low_stock_alerts        TINYINT(1)    NOT NULL DEFAULT 1,
    updated_at              TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id),                              -- shared PK  ⇒ 1:1 with tenants
    CONSTRAINT fk_tenant_settings_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_settings_sales_tax    CHECK (sales_tax_rate   BETWEEN 0 AND 100),
    CONSTRAINT chk_settings_payroll_tax  CHECK (payroll_tax_rate BETWEEN 0 AND 100),
    CONSTRAINT chk_settings_working_days CHECK (working_days_per_month BETWEEN 1 AND 31),
    CONSTRAINT chk_settings_fiscal_month CHECK (fiscal_year_start_month BETWEEN 1 AND 12),
    CONSTRAINT chk_settings_currency     CHECK (currency_code REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB COMMENT='Per-tenant configuration (1:1)';

-- =============================================================================
-- 2. IDENTITY & ACCESS
-- =============================================================================

CREATE TABLE users (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    employee_id     INT UNSIGNED  NULL COMMENT '1:1 link to employees (FK added after employees)',
    name            VARCHAR(120)  NOT NULL,
    email           VARCHAR(150)  NOT NULL,
    password_hash   VARCHAR(255)  NOT NULL,
    phone           VARCHAR(30)   NULL,
    avatar_path     VARCHAR(255)  NULL,
    is_owner        TINYINT(1)    NOT NULL DEFAULT 0,
    status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
    last_login_at   DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_tenant_id       (tenant_id, id),
    UNIQUE KEY uq_users_tenant_email    (tenant_id, email),
    UNIQUE KEY uq_users_tenant_employee (tenant_id, employee_id),
    CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB COMMENT='Tenant user accounts';

CREATE TABLE roles (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    name            VARCHAR(60)   NOT NULL,
    description     VARCHAR(255)  NULL,
    is_system       TINYINT(1)    NOT NULL DEFAULT 0,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_roles_tenant_name (tenant_id, name),
    CONSTRAINT fk_roles_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB COMMENT='Per-tenant roles';

CREATE TABLE permissions (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    code            VARCHAR(80)   NOT NULL COMMENT 'module.resource.action',
    module          VARCHAR(30)   NOT NULL,
    description     VARCHAR(200)  NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (code),
    KEY idx_permissions_module (module)
) ENGINE=InnoDB COMMENT='Global permission catalogue';

CREATE TABLE role_permissions (
    role_id         INT UNSIGNED  NOT NULL,
    permission_id   INT UNSIGNED  NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_perm (permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id)       REFERENCES roles (id)       ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_perm FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='M:N roles × permissions';

CREATE TABLE user_roles (
    tenant_id       INT UNSIGNED  NOT NULL,
    user_id         INT UNSIGNED  NOT NULL,
    role_id         INT UNSIGNED  NOT NULL,
    PRIMARY KEY (tenant_id, user_id, role_id),
    KEY idx_user_roles_role (tenant_id, role_id),
    CONSTRAINT fk_user_roles_tenant FOREIGN KEY (tenant_id)          REFERENCES tenants (id),
    -- the shared tenant_id forces user and role to belong to the SAME company
    CONSTRAINT fk_user_roles_user   FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_user_roles_role   FOREIGN KEY (tenant_id, role_id) REFERENCES roles (tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='M:N users × roles (tenant-safe)';

CREATE TABLE password_resets (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    user_id         INT UNSIGNED  NOT NULL,
    token_hash      CHAR(64)      NOT NULL COMMENT 'SHA-256 of the emailed token',
    expires_at      DATETIME      NOT NULL,
    used_at         DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (tenant_id, user_id),
    CONSTRAINT fk_password_resets_tenant FOREIGN KEY (tenant_id)          REFERENCES tenants (id),
    CONSTRAINT fk_password_resets_user   FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_slug     VARCHAR(60)   NULL,
    email           VARCHAR(150)  NOT NULL,
    ip_address      VARCHAR(45)   NOT NULL,
    success         TINYINT(1)    NOT NULL,
    attempted_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_email (email, attempted_at),
    KEY idx_login_attempts_ip    (ip_address, attempted_at)
) ENGINE=InnoDB COMMENT='Brute-force throttling (no FK by design)';

-- =============================================================================
-- 3. CROSS-CUTTING
-- =============================================================================

CREATE TABLE notifications (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    user_id         INT UNSIGNED  NOT NULL,
    type            VARCHAR(40)   NOT NULL,
    title           VARCHAR(150)  NOT NULL,
    message         VARCHAR(500)  NOT NULL,
    link            VARCHAR(255)  NULL,
    is_read         TINYINT(1)    NOT NULL DEFAULT 0,
    read_at         DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_inbox (tenant_id, user_id, is_read, created_at),
    CONSTRAINT fk_notifications_tenant FOREIGN KEY (tenant_id)          REFERENCES tenants (id),
    CONSTRAINT fk_notifications_user   FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE activity_logs (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NULL,
    actor_type      ENUM('user','platform_admin','system') NOT NULL,
    actor_id        INT UNSIGNED  NULL,
    action          VARCHAR(60)   NOT NULL,
    entity_type     VARCHAR(60)   NULL,
    entity_id       INT UNSIGNED  NULL,
    description     VARCHAR(500)  NOT NULL,
    ip_address      VARCHAR(45)   NULL,
    user_agent      VARCHAR(255)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_tenant_created (tenant_id, created_at),
    KEY idx_activity_actor          (actor_type, actor_id, created_at)
) ENGINE=InnoDB COMMENT='Business events (application-written; no FKs so logs outlive rows)';

CREATE TABLE audit_logs (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NULL,
    table_name      VARCHAR(64)   NOT NULL,
    record_id       INT UNSIGNED  NOT NULL,
    action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
    old_values      JSON          NULL,
    new_values      JSON          NULL,
    changed_by      INT UNSIGNED  NULL COMMENT 'users.id from @app_user_id',
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_record  (tenant_id, table_name, record_id),
    KEY idx_audit_created (tenant_id, created_at)
) ENGINE=InnoDB COMMENT='Row-level change history (trigger-written)';

CREATE TABLE backup_logs (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    admin_id        INT UNSIGNED  NOT NULL,
    scope           ENUM('full','tenant') NOT NULL,
    tenant_id       INT UNSIGNED  NULL,
    file_name       VARCHAR(255)  NOT NULL,
    file_size       BIGINT UNSIGNED NULL,
    status          ENUM('success','failed') NOT NULL,
    message         VARCHAR(500)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_backup_logs_created (created_at),
    CONSTRAINT fk_backup_logs_admin  FOREIGN KEY (admin_id)  REFERENCES platform_admins (id),
    CONSTRAINT fk_backup_logs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_backup_logs_scope CHECK ((scope = 'full' AND tenant_id IS NULL) OR (scope = 'tenant' AND tenant_id IS NOT NULL))
) ENGINE=InnoDB;

-- =============================================================================
-- 4. FINANCE (created early: many modules reference journal_entries)
-- =============================================================================

CREATE TABLE accounts (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    code            VARCHAR(20)   NOT NULL,
    name            VARCHAR(120)  NOT NULL,
    account_type    ENUM('asset','liability','equity','revenue','expense') NOT NULL,
    parent_id       INT UNSIGNED  NULL,
    is_group        TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'Header account: no postings',
    system_key      VARCHAR(30)   NULL COMMENT 'Control account used by procedures (AR, AP, CASH…)',
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    description     VARCHAR(255)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_accounts_tenant_id     (tenant_id, id),
    UNIQUE KEY uq_accounts_tenant_code   (tenant_id, code),
    UNIQUE KEY uq_accounts_tenant_syskey (tenant_id, system_key),
    KEY idx_accounts_type   (tenant_id, account_type),
    KEY idx_accounts_parent (tenant_id, parent_id),
    CONSTRAINT fk_accounts_tenant FOREIGN KEY (tenant_id)            REFERENCES tenants (id),
    CONSTRAINT fk_accounts_parent FOREIGN KEY (tenant_id, parent_id) REFERENCES accounts (tenant_id, id)
) ENGINE=InnoDB COMMENT='Chart of accounts (recursive)';

CREATE TABLE journal_entries (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    entry_no          VARCHAR(30)   NOT NULL,
    entry_date        DATE          NOT NULL,
    description       VARCHAR(255)  NOT NULL,
    source_type       ENUM('manual','sale','customer_payment','goods_receipt','supplier_invoice',
                           'supplier_payment','payroll','payroll_payment','stock_adjustment',
                           'income','expense','reversal') NOT NULL DEFAULT 'manual',
    source_id         INT UNSIGNED  NULL,
    status            ENUM('draft','posted','void') NOT NULL DEFAULT 'draft',
    reversed_entry_id INT UNSIGNED  NULL,
    created_by        INT UNSIGNED  NULL,
    posted_by         INT UNSIGNED  NULL,
    posted_at         DATETIME      NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_journal_entries_tenant_id (tenant_id, id),
    UNIQUE KEY uq_journal_entries_no        (tenant_id, entry_no),
    KEY idx_journal_entries_source (tenant_id, source_type, source_id),
    CONSTRAINT fk_journal_entries_tenant   FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_journal_entries_reversed FOREIGN KEY (tenant_id, reversed_entry_id) REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_journal_entries_creator  FOREIGN KEY (tenant_id, created_by)        REFERENCES users (tenant_id, id),
    CONSTRAINT fk_journal_entries_poster   FOREIGN KEY (tenant_id, posted_by)         REFERENCES users (tenant_id, id),
    CONSTRAINT chk_journal_entries_posted  CHECK (status <> 'posted' OR posted_at IS NOT NULL)
) ENGINE=InnoDB COMMENT='Journal entry headers (double-entry)';

CREATE TABLE journal_lines (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    journal_entry_id  INT UNSIGNED  NOT NULL,
    line_no           SMALLINT UNSIGNED NOT NULL,
    account_id        INT UNSIGNED  NOT NULL,
    debit             DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    credit            DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    description       VARCHAR(255)  NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_journal_lines_line (tenant_id, journal_entry_id, line_no),
    CONSTRAINT fk_journal_lines_tenant  FOREIGN KEY (tenant_id)                   REFERENCES tenants (id),
    CONSTRAINT fk_journal_lines_entry   FOREIGN KEY (tenant_id, journal_entry_id) REFERENCES journal_entries (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_journal_lines_account FOREIGN KEY (tenant_id, account_id)       REFERENCES accounts (tenant_id, id),
    -- every line is exactly one-sided and non-negative
    CONSTRAINT chk_journal_lines_one_side CHECK (
        debit >= 0 AND credit >= 0 AND
        ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))
    )
) ENGINE=InnoDB COMMENT='Journal entry lines';

-- =============================================================================
-- 5. HUMAN RESOURCES
-- =============================================================================

CREATE TABLE departments (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id           INT UNSIGNED  NOT NULL,
    code                VARCHAR(20)   NOT NULL,
    name                VARCHAR(100)  NOT NULL,
    description         VARCHAR(255)  NULL,
    manager_employee_id INT UNSIGNED  NULL COMMENT 'FK added after employees (circular)',
    is_active           TINYINT(1)    NOT NULL DEFAULT 1,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_departments_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_departments_tenant_code (tenant_id, code),
    UNIQUE KEY uq_departments_tenant_name (tenant_id, name),
    CONSTRAINT fk_departments_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB;

CREATE TABLE designations (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    title           VARCHAR(100)  NOT NULL,
    grade_level     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    description     VARCHAR(255)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_designations_tenant_id    (tenant_id, id),
    UNIQUE KEY uq_designations_tenant_title (tenant_id, title),
    CONSTRAINT fk_designations_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_designations_grade CHECK (grade_level BETWEEN 1 AND 20)
) ENGINE=InnoDB;

CREATE TABLE employees (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED  NOT NULL,
    employee_code    VARCHAR(20)   NOT NULL,
    first_name       VARCHAR(60)   NOT NULL,
    last_name        VARCHAR(60)   NOT NULL,
    email            VARCHAR(150)  NOT NULL,
    phone            VARCHAR(30)   NULL,
    national_id      VARCHAR(30)   NULL,
    date_of_birth    DATE          NOT NULL,
    gender           ENUM('male','female','other') NOT NULL,
    hire_date        DATE          NOT NULL,
    termination_date DATE          NULL,
    department_id    INT UNSIGNED  NULL,
    designation_id   INT UNSIGNED  NULL,
    manager_id       INT UNSIGNED  NULL,
    employment_type  ENUM('full_time','part_time','contract','intern') NOT NULL DEFAULT 'full_time',
    status           ENUM('active','on_leave','terminated') NOT NULL DEFAULT 'active',
    basic_salary     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    allowances       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    deductions       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    bank_account     VARCHAR(40)   NULL,
    address          VARCHAR(255)  NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_employees_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_employees_tenant_code (tenant_id, employee_code),
    UNIQUE KEY uq_employees_tenant_email(tenant_id, email),
    UNIQUE KEY uq_employees_tenant_nid  (tenant_id, national_id),
    CONSTRAINT fk_employees_tenant      FOREIGN KEY (tenant_id)                 REFERENCES tenants (id),
    CONSTRAINT fk_employees_department  FOREIGN KEY (tenant_id, department_id)  REFERENCES departments (tenant_id, id),
    CONSTRAINT fk_employees_designation FOREIGN KEY (tenant_id, designation_id) REFERENCES designations (tenant_id, id),
    CONSTRAINT fk_employees_manager     FOREIGN KEY (tenant_id, manager_id)     REFERENCES employees (tenant_id, id),
    CONSTRAINT chk_employees_salary     CHECK (basic_salary >= 0 AND allowances >= 0 AND deductions >= 0),
    CONSTRAINT chk_employees_termination CHECK (termination_date IS NULL OR termination_date >= hire_date),
    CONSTRAINT chk_employees_dob        CHECK (date_of_birth < hire_date)
) ENGINE=InnoDB COMMENT='Employees (self-reference = reporting line)';

-- circular / deferred foreign keys
ALTER TABLE users
    ADD CONSTRAINT fk_users_employee FOREIGN KEY (tenant_id, employee_id) REFERENCES employees (tenant_id, id);
ALTER TABLE departments
    ADD CONSTRAINT fk_departments_manager FOREIGN KEY (tenant_id, manager_employee_id) REFERENCES employees (tenant_id, id);

CREATE TABLE employee_salary_history (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED  NOT NULL,
    employee_id      INT UNSIGNED  NOT NULL,
    old_basic_salary DECIMAL(15,2) NOT NULL,
    new_basic_salary DECIMAL(15,2) NOT NULL,
    old_allowances   DECIMAL(15,2) NOT NULL,
    new_allowances   DECIMAL(15,2) NOT NULL,
    old_deductions   DECIMAL(15,2) NOT NULL,
    new_deductions   DECIMAL(15,2) NOT NULL,
    reason           VARCHAR(255)  NULL,
    changed_by       INT UNSIGNED  NULL,
    changed_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_salary_history_employee (tenant_id, employee_id, changed_at),
    CONSTRAINT fk_salary_history_tenant   FOREIGN KEY (tenant_id)              REFERENCES tenants (id),
    CONSTRAINT fk_salary_history_employee FOREIGN KEY (tenant_id, employee_id) REFERENCES employees (tenant_id, id),
    CONSTRAINT fk_salary_history_user     FOREIGN KEY (tenant_id, changed_by)  REFERENCES users (tenant_id, id)
) ENGINE=InnoDB COMMENT='Written by trg_employees_salary_audit';

CREATE TABLE attendance (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED  NOT NULL,
    employee_id      INT UNSIGNED  NOT NULL,
    attendance_date  DATE          NOT NULL,
    check_in         TIME          NULL,
    check_out        TIME          NULL,
    status           ENUM('present','absent','late','half_day','on_leave') NOT NULL,
    worked_minutes   INT GENERATED ALWAYS AS ((TIME_TO_SEC(check_out) - TIME_TO_SEC(check_in)) DIV 60) VIRTUAL,
    remarks          VARCHAR(255)  NULL,
    recorded_by      INT UNSIGNED  NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attendance_day (tenant_id, employee_id, attendance_date),
    CONSTRAINT fk_attendance_tenant   FOREIGN KEY (tenant_id)               REFERENCES tenants (id),
    CONSTRAINT fk_attendance_employee FOREIGN KEY (tenant_id, employee_id)  REFERENCES employees (tenant_id, id),
    CONSTRAINT fk_attendance_recorder FOREIGN KEY (tenant_id, recorded_by)  REFERENCES users (tenant_id, id),
    CONSTRAINT chk_attendance_times   CHECK (check_in IS NULL OR check_out IS NULL OR check_out > check_in)
) ENGINE=InnoDB;

CREATE TABLE leave_types (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    name            VARCHAR(60)   NOT NULL,
    days_per_year   DECIMAL(5,1)  NOT NULL DEFAULT 0,
    is_paid         TINYINT(1)    NOT NULL DEFAULT 1,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_leave_types_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_leave_types_tenant_name (tenant_id, name),
    CONSTRAINT fk_leave_types_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_leave_types_days  CHECK (days_per_year >= 0 AND days_per_year <= 366)
) ENGINE=InnoDB;

CREATE TABLE leave_allocations (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    employee_id     INT UNSIGNED  NOT NULL,
    leave_type_id   INT UNSIGNED  NOT NULL,
    leave_year      SMALLINT UNSIGNED NOT NULL,
    allocated_days  DECIMAL(5,1)  NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_leave_alloc (tenant_id, employee_id, leave_type_id, leave_year),
    CONSTRAINT fk_leave_alloc_tenant   FOREIGN KEY (tenant_id)                 REFERENCES tenants (id),
    CONSTRAINT fk_leave_alloc_employee FOREIGN KEY (tenant_id, employee_id)    REFERENCES employees (tenant_id, id),
    CONSTRAINT fk_leave_alloc_type     FOREIGN KEY (tenant_id, leave_type_id)  REFERENCES leave_types (tenant_id, id),
    CONSTRAINT chk_leave_alloc_year    CHECK (leave_year BETWEEN 2000 AND 2100),
    CONSTRAINT chk_leave_alloc_days    CHECK (allocated_days >= 0)
) ENGINE=InnoDB COMMENT='Entitlements; used/remaining computed in vw_leave_balances';

CREATE TABLE leave_requests (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    employee_id     INT UNSIGNED  NOT NULL,
    leave_type_id   INT UNSIGNED  NOT NULL,
    start_date      DATE          NOT NULL,
    end_date        DATE          NOT NULL,
    days            DECIMAL(4,1)  NOT NULL,
    reason          VARCHAR(500)  NULL,
    status          ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    reviewed_by     INT UNSIGNED  NULL,
    reviewed_at     DATETIME      NULL,
    review_comment  VARCHAR(255)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_leave_requests_employee (tenant_id, employee_id, status, start_date),
    CONSTRAINT fk_leave_requests_tenant   FOREIGN KEY (tenant_id)                REFERENCES tenants (id),
    CONSTRAINT fk_leave_requests_employee FOREIGN KEY (tenant_id, employee_id)   REFERENCES employees (tenant_id, id),
    CONSTRAINT fk_leave_requests_type     FOREIGN KEY (tenant_id, leave_type_id) REFERENCES leave_types (tenant_id, id),
    CONSTRAINT fk_leave_requests_reviewer FOREIGN KEY (tenant_id, reviewed_by)   REFERENCES users (tenant_id, id),
    CONSTRAINT chk_leave_requests_dates   CHECK (end_date >= start_date),
    CONSTRAINT chk_leave_requests_days    CHECK (days > 0)
) ENGINE=InnoDB;

CREATE TABLE payroll_runs (
    id                       INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id                INT UNSIGNED  NOT NULL,
    period_year              SMALLINT UNSIGNED NOT NULL,
    period_month             TINYINT UNSIGNED  NOT NULL,
    status                   ENUM('draft','approved','paid') NOT NULL DEFAULT 'draft',
    journal_entry_id         INT UNSIGNED  NULL,
    payment_journal_entry_id INT UNSIGNED  NULL,
    processed_by             INT UNSIGNED  NOT NULL,
    approved_by              INT UNSIGNED  NULL,
    approved_at              DATETIME      NULL,
    paid_at                  DATETIME      NULL,
    created_at               TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payroll_runs_tenant_id (tenant_id, id),
    UNIQUE KEY uq_payroll_runs_period    (tenant_id, period_year, period_month),
    CONSTRAINT fk_payroll_runs_tenant    FOREIGN KEY (tenant_id)                           REFERENCES tenants (id),
    CONSTRAINT fk_payroll_runs_journal   FOREIGN KEY (tenant_id, journal_entry_id)         REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_payroll_runs_payjournal FOREIGN KEY (tenant_id, payment_journal_entry_id) REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_payroll_runs_processor FOREIGN KEY (tenant_id, processed_by)             REFERENCES users (tenant_id, id),
    CONSTRAINT fk_payroll_runs_approver  FOREIGN KEY (tenant_id, approved_by)              REFERENCES users (tenant_id, id),
    CONSTRAINT chk_payroll_runs_month    CHECK (period_month BETWEEN 1 AND 12),
    CONSTRAINT chk_payroll_runs_year     CHECK (period_year BETWEEN 2000 AND 2100)
) ENGINE=InnoDB;

CREATE TABLE payslips (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    payroll_run_id    INT UNSIGNED  NOT NULL,
    employee_id       INT UNSIGNED  NOT NULL,
    basic_salary      DECIMAL(15,2) NOT NULL,
    allowances        DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    deductions        DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    working_days      TINYINT UNSIGNED NOT NULL,
    paid_days         DECIMAL(4,1)  NOT NULL,
    unpaid_leave_days DECIMAL(4,1)  NOT NULL DEFAULT 0,
    leave_deduction   DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    tax_amount        DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    gross_pay         DECIMAL(15,2) GENERATED ALWAYS AS (basic_salary + allowances) STORED,
    net_pay           DECIMAL(15,2) GENERATED ALWAYS AS (basic_salary + allowances - deductions - leave_deduction - tax_amount) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payslips_run_employee (tenant_id, payroll_run_id, employee_id),
    KEY idx_payslips_employee (tenant_id, employee_id),
    CONSTRAINT fk_payslips_tenant   FOREIGN KEY (tenant_id)                 REFERENCES tenants (id),
    CONSTRAINT fk_payslips_run      FOREIGN KEY (tenant_id, payroll_run_id) REFERENCES payroll_runs (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_payslips_employee FOREIGN KEY (tenant_id, employee_id)    REFERENCES employees (tenant_id, id),
    CONSTRAINT chk_payslips_amounts CHECK (basic_salary >= 0 AND allowances >= 0 AND deductions >= 0
                                           AND leave_deduction >= 0 AND tax_amount >= 0),
    CONSTRAINT chk_payslips_days    CHECK (paid_days >= 0 AND unpaid_leave_days >= 0 AND paid_days <= working_days)
) ENGINE=InnoDB COMMENT='Payslip = historical salary snapshot';

CREATE TABLE performance_reviews (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    employee_id     INT UNSIGNED  NOT NULL,
    reviewer_id     INT UNSIGNED  NOT NULL,
    period_start    DATE          NOT NULL,
    period_end      DATE          NOT NULL,
    rating          TINYINT UNSIGNED NOT NULL,
    goals           TEXT          NULL,
    strengths       TEXT          NULL,
    improvements    TEXT          NULL,
    comments        TEXT          NULL,
    status          ENUM('draft','submitted','acknowledged') NOT NULL DEFAULT 'draft',
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reviews_employee (tenant_id, employee_id, period_end),
    CONSTRAINT fk_reviews_tenant   FOREIGN KEY (tenant_id)              REFERENCES tenants (id),
    CONSTRAINT fk_reviews_employee FOREIGN KEY (tenant_id, employee_id) REFERENCES employees (tenant_id, id),
    CONSTRAINT fk_reviews_reviewer FOREIGN KEY (tenant_id, reviewer_id) REFERENCES users (tenant_id, id),
    CONSTRAINT chk_reviews_rating  CHECK (rating BETWEEN 1 AND 5),
    CONSTRAINT chk_reviews_period  CHECK (period_end >= period_start)
) ENGINE=InnoDB;

-- income / expense register (needs accounts + journal_entries)
CREATE TABLE financial_transactions (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id           INT UNSIGNED  NOT NULL,
    txn_no              VARCHAR(30)   NOT NULL,
    txn_type            ENUM('income','expense') NOT NULL,
    txn_date            DATE          NOT NULL,
    category_account_id INT UNSIGNED  NOT NULL COMMENT 'revenue / expense account',
    payment_account_id  INT UNSIGNED  NOT NULL COMMENT 'cash / bank account',
    amount              DECIMAL(15,2) NOT NULL,
    party_name          VARCHAR(150)  NULL,
    reference           VARCHAR(60)   NULL,
    description         VARCHAR(255)  NULL,
    journal_entry_id    INT UNSIGNED  NULL,
    created_by          INT UNSIGNED  NULL,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fin_txn_no (tenant_id, txn_no),
    CONSTRAINT fk_fin_txn_tenant   FOREIGN KEY (tenant_id)                      REFERENCES tenants (id),
    CONSTRAINT fk_fin_txn_category FOREIGN KEY (tenant_id, category_account_id) REFERENCES accounts (tenant_id, id),
    CONSTRAINT fk_fin_txn_payment  FOREIGN KEY (tenant_id, payment_account_id)  REFERENCES accounts (tenant_id, id),
    CONSTRAINT fk_fin_txn_journal  FOREIGN KEY (tenant_id, journal_entry_id)    REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_fin_txn_creator  FOREIGN KEY (tenant_id, created_by)          REFERENCES users (tenant_id, id),
    CONSTRAINT chk_fin_txn_amount  CHECK (amount > 0),
    CONSTRAINT chk_fin_txn_accounts CHECK (category_account_id <> payment_account_id)
) ENGINE=InnoDB COMMENT='Income and expense register';

-- =============================================================================
-- 6. INVENTORY
-- =============================================================================

CREATE TABLE product_categories (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    parent_id       INT UNSIGNED  NULL,
    name            VARCHAR(100)  NOT NULL,
    description     VARCHAR(255)  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_categories_tenant_name (tenant_id, name),
    CONSTRAINT fk_categories_tenant FOREIGN KEY (tenant_id)            REFERENCES tenants (id),
    CONSTRAINT fk_categories_parent FOREIGN KEY (tenant_id, parent_id) REFERENCES product_categories (tenant_id, id)
) ENGINE=InnoDB COMMENT='Category tree (recursive)';

CREATE TABLE products (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    category_id     INT UNSIGNED  NULL,
    sku             VARCHAR(40)   NOT NULL,
    barcode         VARCHAR(40)   NULL,
    name            VARCHAR(150)  NOT NULL,
    description     TEXT          NULL,
    unit            VARCHAR(20)   NOT NULL DEFAULT 'pcs',
    cost_price      DECIMAL(15,4) NOT NULL DEFAULT 0 COMMENT 'Moving weighted-average cost',
    sale_price      DECIMAL(15,2) NOT NULL DEFAULT 0,
    reorder_level   DECIMAL(12,3) NOT NULL DEFAULT 0,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_tenant_id      (tenant_id, id),
    UNIQUE KEY uq_products_tenant_sku     (tenant_id, sku),
    UNIQUE KEY uq_products_tenant_barcode (tenant_id, barcode),
    FULLTEXT KEY ft_products_search (name, sku),
    CONSTRAINT fk_products_tenant   FOREIGN KEY (tenant_id)              REFERENCES tenants (id),
    CONSTRAINT fk_products_category FOREIGN KEY (tenant_id, category_id) REFERENCES product_categories (tenant_id, id),
    CONSTRAINT chk_products_prices  CHECK (cost_price >= 0 AND sale_price >= 0 AND reorder_level >= 0)
) ENGINE=InnoDB;

CREATE TABLE warehouses (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id           INT UNSIGNED  NOT NULL,
    code                VARCHAR(20)   NOT NULL,
    name                VARCHAR(100)  NOT NULL,
    address             VARCHAR(255)  NULL,
    manager_employee_id INT UNSIGNED  NULL,
    is_active           TINYINT(1)    NOT NULL DEFAULT 1,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_warehouses_tenant_id   (tenant_id, id),
    UNIQUE KEY uq_warehouses_tenant_code (tenant_id, code),
    UNIQUE KEY uq_warehouses_tenant_name (tenant_id, name),
    CONSTRAINT fk_warehouses_tenant  FOREIGN KEY (tenant_id)                      REFERENCES tenants (id),
    CONSTRAINT fk_warehouses_manager FOREIGN KEY (tenant_id, manager_employee_id) REFERENCES employees (tenant_id, id)
) ENGINE=InnoDB;

CREATE TABLE stock_levels (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    warehouse_id    INT UNSIGNED  NOT NULL,
    quantity        DECIMAL(12,3) NOT NULL DEFAULT 0,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_levels_item (tenant_id, product_id, warehouse_id),
    CONSTRAINT fk_stock_levels_tenant    FOREIGN KEY (tenant_id)               REFERENCES tenants (id),
    CONSTRAINT fk_stock_levels_product   FOREIGN KEY (tenant_id, product_id)   REFERENCES products (tenant_id, id),
    CONSTRAINT fk_stock_levels_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES warehouses (tenant_id, id),
    CONSTRAINT chk_stock_levels_non_negative CHECK (quantity >= 0)
) ENGINE=InnoDB COMMENT='On-hand quantity; written ONLY by trg_stock_movements_apply';

CREATE TABLE stock_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    warehouse_id    INT UNSIGNED  NOT NULL,
    movement_type   ENUM('opening','purchase_receipt','sale','transfer_in','transfer_out',
                         'adjustment_in','adjustment_out') NOT NULL,
    quantity        DECIMAL(12,3) NOT NULL,
    quantity_change DECIMAL(12,3) GENERATED ALWAYS AS (
                        CASE WHEN movement_type IN ('sale','transfer_out','adjustment_out')
                             THEN -quantity ELSE quantity END) STORED,
    unit_cost       DECIMAL(15,4) NOT NULL DEFAULT 0,
    reference_type  VARCHAR(30)   NULL,
    reference_id    INT UNSIGNED  NULL,
    notes           VARCHAR(255)  NULL,
    created_by      INT UNSIGNED  NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_stock_movements_reference (tenant_id, reference_type, reference_id),
    CONSTRAINT fk_stock_movements_tenant    FOREIGN KEY (tenant_id)               REFERENCES tenants (id),
    CONSTRAINT fk_stock_movements_product   FOREIGN KEY (tenant_id, product_id)   REFERENCES products (tenant_id, id),
    CONSTRAINT fk_stock_movements_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_stock_movements_user      FOREIGN KEY (tenant_id, created_by)   REFERENCES users (tenant_id, id),
    CONSTRAINT chk_stock_movements_qty      CHECK (quantity > 0),
    CONSTRAINT chk_stock_movements_cost     CHECK (unit_cost >= 0)
) ENGINE=InnoDB COMMENT='Append-only stock ledger';

CREATE TABLE stock_transfers (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    transfer_no       VARCHAR(30)   NOT NULL,
    from_warehouse_id INT UNSIGNED  NOT NULL,
    to_warehouse_id   INT UNSIGNED  NOT NULL,
    transfer_date     DATE          NOT NULL,
    status            ENUM('draft','completed','cancelled') NOT NULL DEFAULT 'draft',
    notes             VARCHAR(255)  NULL,
    created_by        INT UNSIGNED  NULL,
    completed_by      INT UNSIGNED  NULL,
    completed_at      DATETIME      NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_transfers_tenant_id (tenant_id, id),
    UNIQUE KEY uq_stock_transfers_no        (tenant_id, transfer_no),
    CONSTRAINT fk_stock_transfers_tenant    FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_stock_transfers_from      FOREIGN KEY (tenant_id, from_warehouse_id) REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_stock_transfers_to        FOREIGN KEY (tenant_id, to_warehouse_id)   REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_stock_transfers_creator   FOREIGN KEY (tenant_id, created_by)        REFERENCES users (tenant_id, id),
    CONSTRAINT fk_stock_transfers_completer FOREIGN KEY (tenant_id, completed_by)      REFERENCES users (tenant_id, id),
    CONSTRAINT chk_stock_transfers_distinct CHECK (from_warehouse_id <> to_warehouse_id)
) ENGINE=InnoDB;

CREATE TABLE stock_transfer_items (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    stock_transfer_id INT UNSIGNED  NOT NULL,
    product_id        INT UNSIGNED  NOT NULL,
    quantity          DECIMAL(12,3) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_transfer_items (tenant_id, stock_transfer_id, product_id),
    CONSTRAINT fk_transfer_items_tenant   FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_transfer_items_transfer FOREIGN KEY (tenant_id, stock_transfer_id) REFERENCES stock_transfers (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_transfer_items_product  FOREIGN KEY (tenant_id, product_id)        REFERENCES products (tenant_id, id),
    CONSTRAINT chk_transfer_items_qty     CHECK (quantity > 0)
) ENGINE=InnoDB;

CREATE TABLE stock_adjustments (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED  NOT NULL,
    adjustment_no    VARCHAR(30)   NOT NULL,
    warehouse_id     INT UNSIGNED  NOT NULL,
    product_id       INT UNSIGNED  NOT NULL,
    adjustment_type  ENUM('increase','decrease') NOT NULL,
    quantity         DECIMAL(12,3) NOT NULL,
    unit_cost        DECIMAL(15,4) NOT NULL DEFAULT 0,
    reason           ENUM('opening','found','damaged','lost','expired','correction') NOT NULL,
    notes            VARCHAR(255)  NULL,
    journal_entry_id INT UNSIGNED  NULL,
    created_by       INT UNSIGNED  NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_adjustments_no (tenant_id, adjustment_no),
    CONSTRAINT fk_stock_adj_tenant    FOREIGN KEY (tenant_id)                   REFERENCES tenants (id),
    CONSTRAINT fk_stock_adj_warehouse FOREIGN KEY (tenant_id, warehouse_id)     REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_stock_adj_product   FOREIGN KEY (tenant_id, product_id)       REFERENCES products (tenant_id, id),
    CONSTRAINT fk_stock_adj_journal   FOREIGN KEY (tenant_id, journal_entry_id) REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_stock_adj_user      FOREIGN KEY (tenant_id, created_by)       REFERENCES users (tenant_id, id),
    CONSTRAINT chk_stock_adj_qty      CHECK (quantity > 0 AND unit_cost >= 0),
    CONSTRAINT chk_stock_adj_reason   CHECK (
        (adjustment_type = 'increase' AND reason IN ('opening','found','correction')) OR
        (adjustment_type = 'decrease' AND reason IN ('damaged','lost','expired','correction')))
) ENGINE=InnoDB COMMENT='Manual stock in/out';

-- =============================================================================
-- 7. SALES
-- =============================================================================

CREATE TABLE customers (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    customer_code   VARCHAR(20)   NOT NULL,
    name            VARCHAR(150)  NOT NULL,
    email           VARCHAR(150)  NULL,
    phone           VARCHAR(30)   NULL,
    address         VARCHAR(255)  NULL,
    city            VARCHAR(80)   NULL,
    country         VARCHAR(80)   NULL,
    tax_number      VARCHAR(40)   NULL,
    credit_limit    DECIMAL(15,2) NOT NULL DEFAULT 0,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_tenant_id    (tenant_id, id),
    UNIQUE KEY uq_customers_tenant_code  (tenant_id, customer_code),
    UNIQUE KEY uq_customers_tenant_email (tenant_id, email),
    FULLTEXT KEY ft_customers_name (name),
    CONSTRAINT fk_customers_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_customers_credit CHECK (credit_limit >= 0)
) ENGINE=InnoDB;

CREATE TABLE sales_orders (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    order_no        VARCHAR(30)   NOT NULL,
    customer_id     INT UNSIGNED  NOT NULL,
    warehouse_id    INT UNSIGNED  NOT NULL,
    order_date      DATE          NOT NULL,
    tax_rate        DECIMAL(5,2)  NOT NULL DEFAULT 0,
    status          ENUM('draft','confirmed','delivered','cancelled') NOT NULL DEFAULT 'draft',
    notes           VARCHAR(500)  NULL,
    created_by      INT UNSIGNED  NULL,
    confirmed_by    INT UNSIGNED  NULL,
    confirmed_at    DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sales_orders_tenant_id (tenant_id, id),
    UNIQUE KEY uq_sales_orders_no        (tenant_id, order_no),
    CONSTRAINT fk_sales_orders_tenant    FOREIGN KEY (tenant_id)               REFERENCES tenants (id),
    CONSTRAINT fk_sales_orders_customer  FOREIGN KEY (tenant_id, customer_id)  REFERENCES customers (tenant_id, id),
    CONSTRAINT fk_sales_orders_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_sales_orders_creator   FOREIGN KEY (tenant_id, created_by)   REFERENCES users (tenant_id, id),
    CONSTRAINT fk_sales_orders_confirmer FOREIGN KEY (tenant_id, confirmed_by) REFERENCES users (tenant_id, id),
    CONSTRAINT chk_sales_orders_tax      CHECK (tax_rate BETWEEN 0 AND 100)
) ENGINE=InnoDB;

CREATE TABLE sales_order_items (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    sales_order_id  INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    quantity        DECIMAL(12,3) NOT NULL,
    unit_price      DECIMAL(15,2) NOT NULL,
    discount_pct    DECIMAL(5,2)  NOT NULL DEFAULT 0,
    line_total      DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(quantity * unit_price * (1 - discount_pct / 100), 2)) STORED,
    unit_cost       DECIMAL(15,4) NULL COMMENT 'COGS snapshot set on confirmation',
    PRIMARY KEY (id),
    UNIQUE KEY uq_so_items (tenant_id, sales_order_id, product_id),
    CONSTRAINT fk_so_items_tenant  FOREIGN KEY (tenant_id)                 REFERENCES tenants (id),
    CONSTRAINT fk_so_items_order   FOREIGN KEY (tenant_id, sales_order_id) REFERENCES sales_orders (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_so_items_product FOREIGN KEY (tenant_id, product_id)     REFERENCES products (tenant_id, id),
    CONSTRAINT chk_so_items_values CHECK (quantity > 0 AND unit_price >= 0 AND discount_pct BETWEEN 0 AND 100)
) ENGINE=InnoDB;

CREATE TABLE invoices (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED  NOT NULL,
    invoice_no       VARCHAR(30)   NOT NULL,
    sales_order_id   INT UNSIGNED  NOT NULL,
    invoice_date     DATE          NOT NULL,
    due_date         DATE          NOT NULL,
    subtotal         DECIMAL(15,2) NOT NULL,
    tax_amount       DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_amount     DECIMAL(15,2) GENERATED ALWAYS AS (subtotal + tax_amount) STORED,
    status           ENUM('issued','void') NOT NULL DEFAULT 'issued',
    journal_entry_id INT UNSIGNED  NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoices_tenant_id (tenant_id, id),
    UNIQUE KEY uq_invoices_no        (tenant_id, invoice_no),
    UNIQUE KEY uq_invoices_order     (tenant_id, sales_order_id),     -- 1:1 with sales_orders
    CONSTRAINT fk_invoices_tenant  FOREIGN KEY (tenant_id)                   REFERENCES tenants (id),
    CONSTRAINT fk_invoices_order   FOREIGN KEY (tenant_id, sales_order_id)   REFERENCES sales_orders (tenant_id, id),
    CONSTRAINT fk_invoices_journal FOREIGN KEY (tenant_id, journal_entry_id) REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT chk_invoices_amounts CHECK (subtotal >= 0 AND tax_amount >= 0),
    CONSTRAINT chk_invoices_dates   CHECK (due_date >= invoice_date)
) ENGINE=InnoDB COMMENT='Customer invoices; balance derived in vw_invoice_balances';

CREATE TABLE customer_payments (
    id                 INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id          INT UNSIGNED  NOT NULL,
    payment_no         VARCHAR(30)   NOT NULL,
    invoice_id         INT UNSIGNED  NOT NULL,
    payment_date       DATE          NOT NULL,
    amount             DECIMAL(15,2) NOT NULL,
    method             ENUM('cash','bank_transfer','cheque','card') NOT NULL,
    reference          VARCHAR(60)   NULL,
    deposit_account_id INT UNSIGNED  NOT NULL,
    journal_entry_id   INT UNSIGNED  NULL,
    created_by         INT UNSIGNED  NULL,
    created_at         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_payments_no (tenant_id, payment_no),
    KEY idx_customer_payments_invoice  (tenant_id, invoice_id),
    CONSTRAINT fk_cust_pay_tenant  FOREIGN KEY (tenant_id)                     REFERENCES tenants (id),
    CONSTRAINT fk_cust_pay_invoice FOREIGN KEY (tenant_id, invoice_id)         REFERENCES invoices (tenant_id, id),
    CONSTRAINT fk_cust_pay_account FOREIGN KEY (tenant_id, deposit_account_id) REFERENCES accounts (tenant_id, id),
    CONSTRAINT fk_cust_pay_journal FOREIGN KEY (tenant_id, journal_entry_id)   REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_cust_pay_user    FOREIGN KEY (tenant_id, created_by)         REFERENCES users (tenant_id, id),
    CONSTRAINT chk_cust_pay_amount CHECK (amount > 0)
) ENGINE=InnoDB;

-- =============================================================================
-- 8. PROCUREMENT
-- =============================================================================

CREATE TABLE suppliers (
    id                 INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id          INT UNSIGNED  NOT NULL,
    supplier_code      VARCHAR(20)   NOT NULL,
    name               VARCHAR(150)  NOT NULL,
    contact_person     VARCHAR(120)  NULL,
    email              VARCHAR(150)  NULL,
    phone              VARCHAR(30)   NULL,
    address            VARCHAR(255)  NULL,
    city               VARCHAR(80)   NULL,
    country            VARCHAR(80)   NULL,
    tax_number         VARCHAR(40)   NULL,
    payment_terms_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    is_active          TINYINT(1)    NOT NULL DEFAULT 1,
    created_at         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_suppliers_tenant_id    (tenant_id, id),
    UNIQUE KEY uq_suppliers_tenant_code  (tenant_id, supplier_code),
    UNIQUE KEY uq_suppliers_tenant_email (tenant_id, email),
    FULLTEXT KEY ft_suppliers_name (name),
    CONSTRAINT fk_suppliers_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
    CONSTRAINT chk_suppliers_terms CHECK (payment_terms_days <= 365)
) ENGINE=InnoDB;

CREATE TABLE purchase_requests (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id       INT UNSIGNED  NOT NULL,
    request_no      VARCHAR(30)   NOT NULL,
    requested_by    INT UNSIGNED  NOT NULL,
    department_id   INT UNSIGNED  NULL,
    request_date    DATE          NOT NULL,
    required_by     DATE          NULL,
    justification   VARCHAR(500)  NULL,
    status          ENUM('draft','submitted','approved','rejected','ordered') NOT NULL DEFAULT 'draft',
    reviewed_by     INT UNSIGNED  NULL,
    reviewed_at     DATETIME      NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_requests_tenant_id (tenant_id, id),
    UNIQUE KEY uq_purchase_requests_no        (tenant_id, request_no),
    CONSTRAINT fk_pr_tenant     FOREIGN KEY (tenant_id)                REFERENCES tenants (id),
    CONSTRAINT fk_pr_requester  FOREIGN KEY (tenant_id, requested_by)  REFERENCES users (tenant_id, id),
    CONSTRAINT fk_pr_department FOREIGN KEY (tenant_id, department_id) REFERENCES departments (tenant_id, id),
    CONSTRAINT fk_pr_reviewer   FOREIGN KEY (tenant_id, reviewed_by)   REFERENCES users (tenant_id, id),
    CONSTRAINT chk_pr_dates     CHECK (required_by IS NULL OR required_by >= request_date)
) ENGINE=InnoDB;

CREATE TABLE purchase_request_items (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id           INT UNSIGNED  NOT NULL,
    purchase_request_id INT UNSIGNED  NOT NULL,
    product_id          INT UNSIGNED  NOT NULL,
    quantity            DECIMAL(12,3) NOT NULL,
    estimated_unit_cost DECIMAL(15,4) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pr_items (tenant_id, purchase_request_id, product_id),
    CONSTRAINT fk_pr_items_tenant  FOREIGN KEY (tenant_id)                      REFERENCES tenants (id),
    CONSTRAINT fk_pr_items_request FOREIGN KEY (tenant_id, purchase_request_id) REFERENCES purchase_requests (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_pr_items_product FOREIGN KEY (tenant_id, product_id)          REFERENCES products (tenant_id, id),
    CONSTRAINT chk_pr_items_values CHECK (quantity > 0 AND estimated_unit_cost >= 0)
) ENGINE=InnoDB;

CREATE TABLE purchase_orders (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id           INT UNSIGNED  NOT NULL,
    po_no               VARCHAR(30)   NOT NULL,
    supplier_id         INT UNSIGNED  NOT NULL,
    purchase_request_id INT UNSIGNED  NULL,
    warehouse_id        INT UNSIGNED  NOT NULL,
    order_date          DATE          NOT NULL,
    expected_date       DATE          NULL,
    tax_rate            DECIMAL(5,2)  NOT NULL DEFAULT 0,
    status              ENUM('draft','approved','partially_received','received','cancelled') NOT NULL DEFAULT 'draft',
    notes               VARCHAR(500)  NULL,
    created_by          INT UNSIGNED  NULL,
    approved_by         INT UNSIGNED  NULL,
    approved_at         DATETIME      NULL,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_orders_tenant_id (tenant_id, id),
    UNIQUE KEY uq_purchase_orders_no        (tenant_id, po_no),
    CONSTRAINT fk_po_tenant    FOREIGN KEY (tenant_id)                      REFERENCES tenants (id),
    CONSTRAINT fk_po_supplier  FOREIGN KEY (tenant_id, supplier_id)         REFERENCES suppliers (tenant_id, id),
    CONSTRAINT fk_po_request   FOREIGN KEY (tenant_id, purchase_request_id) REFERENCES purchase_requests (tenant_id, id),
    CONSTRAINT fk_po_warehouse FOREIGN KEY (tenant_id, warehouse_id)        REFERENCES warehouses (tenant_id, id),
    CONSTRAINT fk_po_creator   FOREIGN KEY (tenant_id, created_by)          REFERENCES users (tenant_id, id),
    CONSTRAINT fk_po_approver  FOREIGN KEY (tenant_id, approved_by)         REFERENCES users (tenant_id, id),
    CONSTRAINT chk_po_dates    CHECK (expected_date IS NULL OR expected_date >= order_date),
    CONSTRAINT chk_po_tax      CHECK (tax_rate BETWEEN 0 AND 100)
) ENGINE=InnoDB;

CREATE TABLE purchase_order_items (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    purchase_order_id INT UNSIGNED  NOT NULL,
    product_id        INT UNSIGNED  NOT NULL,
    quantity_ordered  DECIMAL(12,3) NOT NULL,
    unit_cost         DECIMAL(15,4) NOT NULL,
    line_total        DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(quantity_ordered * unit_cost, 2)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_po_items_tenant_id (tenant_id, id),
    UNIQUE KEY uq_po_items           (tenant_id, purchase_order_id, product_id),
    CONSTRAINT fk_po_items_tenant  FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_po_items_order   FOREIGN KEY (tenant_id, purchase_order_id) REFERENCES purchase_orders (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_po_items_product FOREIGN KEY (tenant_id, product_id)        REFERENCES products (tenant_id, id),
    CONSTRAINT chk_po_items_values CHECK (quantity_ordered > 0 AND unit_cost >= 0)
) ENGINE=InnoDB COMMENT='Received quantity derived from goods_receipt_items';

CREATE TABLE goods_receipts (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    grn_no            VARCHAR(30)   NOT NULL,
    purchase_order_id INT UNSIGNED  NOT NULL,
    received_date     DATE          NOT NULL,
    received_by       INT UNSIGNED  NULL,
    notes             VARCHAR(500)  NULL,
    journal_entry_id  INT UNSIGNED  NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_goods_receipts_tenant_id (tenant_id, id),
    UNIQUE KEY uq_goods_receipts_no        (tenant_id, grn_no),
    CONSTRAINT fk_grn_tenant   FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_grn_order    FOREIGN KEY (tenant_id, purchase_order_id) REFERENCES purchase_orders (tenant_id, id),
    CONSTRAINT fk_grn_receiver FOREIGN KEY (tenant_id, received_by)       REFERENCES users (tenant_id, id),
    CONSTRAINT fk_grn_journal  FOREIGN KEY (tenant_id, journal_entry_id)  REFERENCES journal_entries (tenant_id, id)
) ENGINE=InnoDB COMMENT='Warehouse comes from the PO (3NF)';

CREATE TABLE goods_receipt_items (
    id                     INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id              INT UNSIGNED  NOT NULL,
    goods_receipt_id       INT UNSIGNED  NOT NULL,
    purchase_order_item_id INT UNSIGNED  NOT NULL,
    quantity_received      DECIMAL(12,3) NOT NULL,
    unit_cost              DECIMAL(15,4) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_grn_items (tenant_id, goods_receipt_id, purchase_order_item_id),
    KEY idx_grn_items_po_item (tenant_id, purchase_order_item_id),
    CONSTRAINT fk_grn_items_tenant  FOREIGN KEY (tenant_id)                         REFERENCES tenants (id),
    CONSTRAINT fk_grn_items_receipt FOREIGN KEY (tenant_id, goods_receipt_id)       REFERENCES goods_receipts (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_grn_items_po_item FOREIGN KEY (tenant_id, purchase_order_item_id) REFERENCES purchase_order_items (tenant_id, id),
    CONSTRAINT chk_grn_items_values CHECK (quantity_received > 0 AND unit_cost >= 0)
) ENGINE=InnoDB COMMENT='Product comes from the PO line (3NF)';

CREATE TABLE supplier_invoices (
    id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id         INT UNSIGNED  NOT NULL,
    invoice_number    VARCHAR(40)   NOT NULL COMMENT "Supplier's own number",
    purchase_order_id INT UNSIGNED  NOT NULL,
    invoice_date      DATE          NOT NULL,
    due_date          DATE          NOT NULL,
    subtotal          DECIMAL(15,2) NOT NULL,
    tax_amount        DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_amount      DECIMAL(15,2) GENERATED ALWAYS AS (subtotal + tax_amount) STORED,
    status            ENUM('open','void') NOT NULL DEFAULT 'open',
    journal_entry_id  INT UNSIGNED  NULL,
    created_by        INT UNSIGNED  NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_invoices_tenant_id (tenant_id, id),
    UNIQUE KEY uq_supplier_invoices_number    (tenant_id, purchase_order_id, invoice_number),
    CONSTRAINT fk_sinv_tenant  FOREIGN KEY (tenant_id)                    REFERENCES tenants (id),
    CONSTRAINT fk_sinv_order   FOREIGN KEY (tenant_id, purchase_order_id) REFERENCES purchase_orders (tenant_id, id),
    CONSTRAINT fk_sinv_journal FOREIGN KEY (tenant_id, journal_entry_id)  REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_sinv_creator FOREIGN KEY (tenant_id, created_by)        REFERENCES users (tenant_id, id),
    CONSTRAINT chk_sinv_amounts CHECK (subtotal >= 0 AND tax_amount >= 0),
    CONSTRAINT chk_sinv_dates   CHECK (due_date >= invoice_date)
) ENGINE=InnoDB;

CREATE TABLE supplier_payments (
    id                   INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_id            INT UNSIGNED  NOT NULL,
    payment_no           VARCHAR(30)   NOT NULL,
    supplier_invoice_id  INT UNSIGNED  NOT NULL,
    payment_date         DATE          NOT NULL,
    amount               DECIMAL(15,2) NOT NULL,
    method               ENUM('cash','bank_transfer','cheque','card') NOT NULL,
    reference            VARCHAR(60)   NULL,
    paid_from_account_id INT UNSIGNED  NOT NULL,
    journal_entry_id     INT UNSIGNED  NULL,
    created_by           INT UNSIGNED  NULL,
    created_at           TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_payments_no (tenant_id, payment_no),
    KEY idx_supplier_payments_invoice  (tenant_id, supplier_invoice_id),
    CONSTRAINT fk_sup_pay_tenant  FOREIGN KEY (tenant_id)                       REFERENCES tenants (id),
    CONSTRAINT fk_sup_pay_invoice FOREIGN KEY (tenant_id, supplier_invoice_id)  REFERENCES supplier_invoices (tenant_id, id),
    CONSTRAINT fk_sup_pay_account FOREIGN KEY (tenant_id, paid_from_account_id) REFERENCES accounts (tenant_id, id),
    CONSTRAINT fk_sup_pay_journal FOREIGN KEY (tenant_id, journal_entry_id)     REFERENCES journal_entries (tenant_id, id),
    CONSTRAINT fk_sup_pay_user    FOREIGN KEY (tenant_id, created_by)           REFERENCES users (tenant_id, id),
    CONSTRAINT chk_sup_pay_amount CHECK (amount > 0)
) ENGINE=InnoDB;

-- =============================================================================
-- End of schema.sql — 53 tables
-- =============================================================================
