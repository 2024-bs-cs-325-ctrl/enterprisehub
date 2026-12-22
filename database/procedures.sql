-- =============================================================================
-- EnterpriseHub — procedures.sql
-- Stored procedures. Run after schema.sql / indexes.sql / views.sql.
-- Safe to re-run on its own (DROP … IF EXISTS before each CREATE).
--
-- Transaction convention
--   * "Unit-of-work" procedures (sp_register_tenant, and later sp_process_*,
--     sp_transfer_stock, …) own their transaction:
--         DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
--         START TRANSACTION; … COMMIT;
--     The application must NOT call them inside its own transaction
--     (START TRANSACTION would implicitly commit the outer one).
--   * "Helper" procedures (sp_provision_tenant, sp_post_journal_entry) never
--     start or end a transaction; they always run inside their caller's.
-- =============================================================================

USE enterprisehub;

DELIMITER $$

-- -----------------------------------------------------------------------------
-- sp_provision_tenant  (helper — runs inside the caller's transaction)
-- Creates everything a brand-new company needs:
--   settings, 7 system roles + permission grants, chart of accounts,
--   leave types, a default department and a default warehouse.
-- -----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS sp_provision_tenant $$
CREATE PROCEDURE sp_provision_tenant(IN p_tenant_id INT UNSIGNED)
BEGIN
    DECLARE v_assets, v_liab, v_equity, v_rev, v_exp INT UNSIGNED;

    IF NOT EXISTS (SELECT 1 FROM tenants WHERE id = p_tenant_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tenant does not exist';
    END IF;
    IF EXISTS (SELECT 1 FROM roles WHERE tenant_id = p_tenant_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tenant is already provisioned';
    END IF;

    -- 1. settings (1:1)
    INSERT INTO tenant_settings (tenant_id) VALUES (p_tenant_id);

    -- 2. system roles
    INSERT INTO roles (tenant_id, name, description, is_system) VALUES
        (p_tenant_id, 'Company Admin',    'Full access to every module of the company', 1),
        (p_tenant_id, 'HR Manager',       'Employees, attendance, leave, payroll and performance', 1),
        (p_tenant_id, 'Accountant',       'Finance, receivables, payables and financial reports', 1),
        (p_tenant_id, 'Sales Officer',    'Customers, sales orders and invoices', 1),
        (p_tenant_id, 'Store Keeper',     'Inventory, warehouses and goods receipts', 1),
        (p_tenant_id, 'Purchase Officer', 'Suppliers, purchase requests and purchase orders', 1),
        (p_tenant_id, 'Employee',         'Self-service: profile, attendance, leave, payslips', 1);

    -- 3. role → permission grants (M:N), driven by the global catalogue
    INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id
    FROM roles r
    JOIN permissions p ON
           r.name = 'Company Admin'
        OR (r.name = 'HR Manager'       AND (p.module = 'hr' OR p.code IN ('reports.view', 'users.view')))
        OR (r.name = 'Accountant'       AND (p.module = 'finance'
                                             OR p.code IN ('sales.view', 'sales.payments', 'procurement.view',
                                                           'procurement.payments', 'reports.view', 'reports.export')))
        OR (r.name = 'Sales Officer'    AND p.code IN ('sales.view', 'sales.manage', 'sales.confirm', 'sales.payments',
                                                       'inventory.view', 'reports.view'))
        OR (r.name = 'Store Keeper'     AND (p.module = 'inventory' OR p.code IN ('procurement.view', 'procurement.receive')))
        OR (r.name = 'Purchase Officer' AND p.code IN ('procurement.view', 'procurement.request', 'procurement.manage',
                                                       'procurement.receive', 'inventory.view', 'reports.view'))
        OR (r.name = 'Employee'         AND p.code IN ('procurement.request'))
    WHERE r.tenant_id = p_tenant_id;

    -- 4. chart of accounts: group (header) accounts, then postable children
    INSERT INTO accounts (tenant_id, code, name, account_type, is_group) VALUES (p_tenant_id, '1000', 'Assets', 'asset', 1);
    SET v_assets = LAST_INSERT_ID();
    INSERT INTO accounts (tenant_id, code, name, account_type, is_group) VALUES (p_tenant_id, '2000', 'Liabilities', 'liability', 1);
    SET v_liab = LAST_INSERT_ID();
    INSERT INTO accounts (tenant_id, code, name, account_type, is_group) VALUES (p_tenant_id, '3000', 'Equity', 'equity', 1);
    SET v_equity = LAST_INSERT_ID();
    INSERT INTO accounts (tenant_id, code, name, account_type, is_group) VALUES (p_tenant_id, '4000', 'Revenue', 'revenue', 1);
    SET v_rev = LAST_INSERT_ID();
    INSERT INTO accounts (tenant_id, code, name, account_type, is_group) VALUES (p_tenant_id, '5000', 'Expenses', 'expense', 1);
    SET v_exp = LAST_INSERT_ID();

    INSERT INTO accounts (tenant_id, code, name, account_type, parent_id, system_key) VALUES
        (p_tenant_id, '1010', 'Cash on Hand',                'asset',     v_assets, 'CASH'),
        (p_tenant_id, '1020', 'Bank Account',                'asset',     v_assets, 'BANK'),
        (p_tenant_id, '1100', 'Accounts Receivable',         'asset',     v_assets, 'AR'),
        (p_tenant_id, '1200', 'Inventory',                   'asset',     v_assets, 'INVENTORY'),
        (p_tenant_id, '1300', 'Input Sales Tax',             'asset',     v_assets, 'TAX_RECEIVABLE'),
        (p_tenant_id, '2010', 'Accounts Payable',            'liability', v_liab,   'AP'),
        (p_tenant_id, '2050', 'Goods Received Not Invoiced', 'liability', v_liab,   'GRNI'),
        (p_tenant_id, '2100', 'Sales Tax Payable',           'liability', v_liab,   'TAX_PAYABLE'),
        (p_tenant_id, '2200', 'Salaries Payable',            'liability', v_liab,   'SALARY_PAYABLE'),
        (p_tenant_id, '2210', 'Payroll Tax Payable',         'liability', v_liab,   'PAYROLL_TAX'),
        (p_tenant_id, '2220', 'Employee Deductions Payable', 'liability', v_liab,   'PAYROLL_DEDUCTIONS'),
        (p_tenant_id, '3010', 'Owner''s Capital',            'equity',    v_equity, 'CAPITAL'),
        (p_tenant_id, '3100', 'Retained Earnings',           'equity',    v_equity, 'RETAINED'),
        (p_tenant_id, '4010', 'Sales Revenue',               'revenue',   v_rev,    'SALES'),
        (p_tenant_id, '4100', 'Other Income',                'revenue',   v_rev,    'OTHER_INCOME'),
        (p_tenant_id, '4200', 'Inventory Gain',              'revenue',   v_rev,    'INV_GAIN'),
        (p_tenant_id, '5010', 'Cost of Goods Sold',          'expense',   v_exp,    'COGS'),
        (p_tenant_id, '5100', 'Salaries Expense',            'expense',   v_exp,    'SALARY_EXPENSE'),
        (p_tenant_id, '5200', 'Rent Expense',                'expense',   v_exp,    NULL),
        (p_tenant_id, '5300', 'Utilities Expense',           'expense',   v_exp,    NULL),
        (p_tenant_id, '5400', 'Office Supplies',             'expense',   v_exp,    NULL),
        (p_tenant_id, '5500', 'Marketing Expense',           'expense',   v_exp,    NULL),
        (p_tenant_id, '5600', 'Inventory Loss',              'expense',   v_exp,    'INV_LOSS'),
        (p_tenant_id, '5900', 'Miscellaneous Expense',       'expense',   v_exp,    NULL);

    -- 5. leave types
    INSERT INTO leave_types (tenant_id, name, days_per_year, is_paid) VALUES
        (p_tenant_id, 'Annual Leave', 14, 1),
        (p_tenant_id, 'Sick Leave',   10, 1),
        (p_tenant_id, 'Casual Leave',  8, 1),
        (p_tenant_id, 'Unpaid Leave',  0, 0);

    -- 6. defaults so the company can start working immediately
    INSERT INTO departments (tenant_id, code, name, description)
        VALUES (p_tenant_id, 'ADMIN', 'Administration', 'Default department');
    INSERT INTO warehouses (tenant_id, code, name)
        VALUES (p_tenant_id, 'MAIN', 'Main Warehouse');
END $$

-- -----------------------------------------------------------------------------
-- sp_register_tenant  (unit of work — owns its transaction)
-- Company self-registration: tenant + subscription + provisioning + owner
-- account (Company Admin role), all-or-nothing.
-- -----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS sp_register_tenant $$
CREATE PROCEDURE sp_register_tenant(
    IN  p_name          VARCHAR(150),
    IN  p_slug          VARCHAR(60),
    IN  p_email         VARCHAR(150),
    IN  p_phone         VARCHAR(30),
    IN  p_country       VARCHAR(80),
    IN  p_plan_code     VARCHAR(30),
    IN  p_owner_name    VARCHAR(120),
    IN  p_owner_email   VARCHAR(150),
    IN  p_password_hash VARCHAR(255),
    OUT p_tenant_id     INT UNSIGNED,
    OUT p_user_id       INT UNSIGNED)
BEGIN
    DECLARE v_plan_id  INT UNSIGNED DEFAULT NULL;
    DECLARE v_price    DECIMAL(10,2);
    DECLARE v_role_id  INT UNSIGNED DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;            -- pass the original error to the application
    END;

    SELECT id, price_monthly INTO v_plan_id, v_price
    FROM subscription_plans WHERE code = p_plan_code AND is_active = 1;
    IF v_plan_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The selected subscription plan is not available';
    END IF;

    START TRANSACTION;

    INSERT INTO tenants (name, slug, email, phone, country, status)
    VALUES (p_name, LOWER(p_slug), LOWER(p_email), p_phone, p_country, 'pending');
    SET p_tenant_id = LAST_INSERT_ID();

    INSERT INTO tenant_subscriptions (tenant_id, plan_id, start_date, status, price_monthly)
    VALUES (p_tenant_id, v_plan_id, CURDATE(), 'active', v_price);

    CALL sp_provision_tenant(p_tenant_id);

    INSERT INTO users (tenant_id, name, email, password_hash, is_owner)
    VALUES (p_tenant_id, p_owner_name, LOWER(p_owner_email), p_password_hash, 1);
    SET p_user_id = LAST_INSERT_ID();

    SELECT id INTO v_role_id FROM roles WHERE tenant_id = p_tenant_id AND name = 'Company Admin';
    INSERT INTO user_roles (tenant_id, user_id, role_id) VALUES (p_tenant_id, p_user_id, v_role_id);

    COMMIT;
END $$

DELIMITER ;
