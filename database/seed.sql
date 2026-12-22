-- =============================================================================
-- EnterpriseHub — seed.sql
-- Part 1: reference data required by every installation
--         (subscription plans, permission catalogue, first super administrator)
-- Part 2: demonstration companies and business data (added in Phase 12)
-- =============================================================================

USE enterprisehub;

-- -----------------------------------------------------------------------------
-- Subscription plans
-- -----------------------------------------------------------------------------
INSERT INTO subscription_plans (code, name, description, price_monthly, max_users, max_employees, max_warehouses) VALUES
    ('free',       'Free',       'For trying EnterpriseHub with a small team',       0.00,    3,    10,  1),
    ('standard',   'Standard',   'For small businesses running daily operations',   49.00,   15,   100,  3),
    ('premium',    'Premium',    'For growing companies with several locations',   149.00,  100,  1000, 10),
    ('enterprise', 'Enterprise', 'For large organisations with complex operations', 499.00, 1000, 10000, 50);

-- -----------------------------------------------------------------------------
-- Permission catalogue (module.resource.action). Roles are granted these in
-- sp_provision_tenant; company admins can re-assign them per role.
-- -----------------------------------------------------------------------------
INSERT INTO permissions (code, module, description) VALUES
    -- administration
    ('company.settings',       'admin',       'Manage company profile and settings'),
    ('users.view',             'admin',       'View user accounts'),
    ('users.manage',           'admin',       'Create, edit and deactivate user accounts'),
    ('roles.manage',           'admin',       'Manage roles and their permissions'),
    ('audit.view',             'admin',       'View the audit trail and activity log'),
    -- human resources
    ('hr.employees.view',      'hr',          'View employees'),
    ('hr.employees.manage',    'hr',          'Create and edit employees, salaries and designations'),
    ('hr.departments.manage',  'hr',          'Manage departments'),
    ('hr.attendance.view',     'hr',          'View attendance records'),
    ('hr.attendance.manage',   'hr',          'Record and correct attendance'),
    ('hr.leave.view',          'hr',          'View all leave requests and balances'),
    ('hr.leave.approve',       'hr',          'Approve or reject leave requests'),
    ('hr.payroll.view',        'hr',          'View payroll runs and payslips'),
    ('hr.payroll.manage',      'hr',          'Calculate, approve and pay payroll'),
    ('hr.performance.view',    'hr',          'View performance reviews'),
    ('hr.performance.manage',  'hr',          'Create and submit performance reviews'),
    -- inventory
    ('inventory.view',         'inventory',   'View products, stock levels and movements'),
    ('inventory.manage',       'inventory',   'Manage products, categories and warehouses'),
    ('inventory.adjust',       'inventory',   'Record stock adjustments (stock in / stock out)'),
    ('inventory.transfer',     'inventory',   'Transfer stock between warehouses'),
    -- sales
    ('sales.view',             'sales',       'View customers, orders and invoices'),
    ('sales.manage',           'sales',       'Create and edit customers and draft sales orders'),
    ('sales.confirm',          'sales',       'Confirm sales orders (issues stock and invoices)'),
    ('sales.payments',         'sales',       'Record customer payments'),
    -- procurement
    ('procurement.view',       'procurement', 'View suppliers, purchase orders and receipts'),
    ('procurement.request',    'procurement', 'Raise purchase requests'),
    ('procurement.manage',     'procurement', 'Manage suppliers and draft purchase orders'),
    ('procurement.approve',    'procurement', 'Approve purchase requests and purchase orders'),
    ('procurement.receive',    'procurement', 'Receive goods against purchase orders'),
    ('procurement.payments',   'procurement', 'Record supplier invoices and payments'),
    -- finance
    ('finance.view',           'finance',     'View accounts, journals, ledger and statements'),
    ('finance.manage',         'finance',     'Manage chart of accounts and post journal entries'),
    ('finance.transactions',   'finance',     'Record income and expenses'),
    -- reports
    ('reports.view',           'reports',     'View reports and analytics'),
    ('reports.export',         'reports',     'Export reports (CSV / PDF)');

-- -----------------------------------------------------------------------------
-- First super administrator
--   e-mail:   admin@enterprisehub.local
--   password: Admin@12345      ← change after first sign-in
-- -----------------------------------------------------------------------------
INSERT INTO platform_admins (name, email, password_hash) VALUES
    ('Platform Administrator', 'admin@enterprisehub.local',
     '$2y$12$6ONcpAf7H7icQaHr6E4FEOM6vsqcWrdN0YRqhPljG0x4MakvTV3H2');
