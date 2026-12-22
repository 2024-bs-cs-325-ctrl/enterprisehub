<?php
declare(strict_types=1);

/**
 * What every new company receives at registration (TenantProvisioner).
 * Role permissions are permission codes or "module.*" (all codes of a module).
 * The chart of accounts marks the accounts that automatic postings use with
 * a systemKey (unique per tenant).
 */
return [
    'roles' => [
        'Company Admin'    => ['Full access to every module of the company', ['*']],
        'HR Manager'       => ['Employees, attendance, leave, payroll and performance', ['hr.*', 'reports.view', 'users.view']],
        'Accountant'       => ['Finance, receivables, payables and financial reports',
                               ['finance.*', 'sales.view', 'sales.payments', 'procurement.view', 'procurement.payments', 'reports.view', 'reports.export']],
        'Sales Officer'    => ['Customers, sales orders and invoices', ['sales.view', 'sales.manage', 'sales.confirm', 'sales.payments', 'inventory.view', 'reports.view']],
        'Store Keeper'     => ['Inventory, warehouses and goods receipts', ['inventory.*', 'procurement.view', 'procurement.receive']],
        'Purchase Officer' => ['Suppliers, purchase requests and purchase orders',
                               ['procurement.view', 'procurement.request', 'procurement.manage', 'procurement.receive', 'inventory.view', 'reports.view']],
        'Employee'         => ['Self-service: profile, attendance, leave, payslips', ['procurement.request']],
    ],
    'owner_role' => 'Company Admin',

    // code, name, type, parent code, systemKey, isGroup
    'accounts' => [
        ['1000', 'Assets', 'asset', null, null, true],
        ['2000', 'Liabilities', 'liability', null, null, true],
        ['3000', 'Equity', 'equity', null, null, true],
        ['4000', 'Revenue', 'revenue', null, null, true],
        ['5000', 'Expenses', 'expense', null, null, true],
        ['1010', 'Cash on Hand', 'asset', '1000', 'CASH', false],
        ['1020', 'Bank Account', 'asset', '1000', 'BANK', false],
        ['1100', 'Accounts Receivable', 'asset', '1000', 'AR', false],
        ['1200', 'Inventory', 'asset', '1000', 'INVENTORY', false],
        ['1300', 'Input Sales Tax', 'asset', '1000', 'TAX_RECEIVABLE', false],
        ['2010', 'Accounts Payable', 'liability', '2000', 'AP', false],
        ['2050', 'Goods Received Not Invoiced', 'liability', '2000', 'GRNI', false],
        ['2100', 'Sales Tax Payable', 'liability', '2000', 'TAX_PAYABLE', false],
        ['2200', 'Salaries Payable', 'liability', '2000', 'SALARY_PAYABLE', false],
        ['2210', 'Payroll Tax Payable', 'liability', '2000', 'PAYROLL_TAX', false],
        ['2220', 'Employee Deductions Payable', 'liability', '2000', 'PAYROLL_DEDUCTIONS', false],
        ['3010', "Owner's Capital", 'equity', '3000', 'CAPITAL', false],
        ['3100', 'Retained Earnings', 'equity', '3000', 'RETAINED', false],
        ['4010', 'Sales Revenue', 'revenue', '4000', 'SALES', false],
        ['4100', 'Other Income', 'revenue', '4000', 'OTHER_INCOME', false],
        ['4200', 'Inventory Gain', 'revenue', '4000', 'INV_GAIN', false],
        ['5010', 'Cost of Goods Sold', 'expense', '5000', 'COGS', false],
        ['5100', 'Salaries Expense', 'expense', '5000', 'SALARY_EXPENSE', false],
        ['5200', 'Rent Expense', 'expense', '5000', 'RENT', false],
        ['5300', 'Utilities Expense', 'expense', '5000', 'UTILITIES', false],
        ['5400', 'Office Supplies', 'expense', '5000', null, false],
        ['5500', 'Marketing Expense', 'expense', '5000', 'MARKETING', false],
        ['5600', 'Inventory Loss', 'expense', '5000', 'INV_LOSS', false],
        ['5900', 'Miscellaneous Expense', 'expense', '5000', null, false],
    ],

    // name, days per year, paid
    'leave_types' => [
        ['Annual Leave', 14, true], ['Sick Leave', 10, true], ['Casual Leave', 8, true], ['Unpaid Leave', 0, false],
    ],

    'settings' => [
        'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'salesTaxRate' => 17, 'payrollTaxRate' => 5,
        'workingDaysPerMonth' => 26, 'lowStockAlerts' => true,
        'prefixes' => ['salesOrder' => 'SO-', 'invoice' => 'INV-', 'purchaseOrder' => 'PO-', 'receipt' => 'GRN-'],
    ],

    'department' => ['ADMIN', 'Administration'],
    'warehouse'  => ['MAIN', 'Main Warehouse'],
];
