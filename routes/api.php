<?php
declare(strict_types=1);

use App\Controllers\Api\AuthController;
use App\Controllers\Api\Erp\AdminController as Admin;
use App\Controllers\Api\Erp\FinanceController as Finance;
use App\Controllers\Api\Erp\HrController as Hr;
use App\Controllers\Api\Erp\InventoryController as Inventory;
use App\Controllers\Api\Erp\LookupController;
use App\Controllers\Api\Erp\ProcurementController as Procurement;
use App\Controllers\Api\Erp\ReportController as Reports;
use App\Controllers\Api\Erp\SalesController as Sales;
use App\Controllers\Api\Erp\SelfController as Me;
use App\Controllers\Api\Platform\AdminController;
use App\Controllers\Api\Platform\CompanyController;
use App\Controllers\Api\PlatformAuthController;
use App\Core\Router;

/**
 * REST API. Every group runs VerifyCsrf, so every state-changing call
 * (POST/PUT/DELETE) needs the X-CSRF-Token header — including login, which
 * prevents login-CSRF.
 *
 * Company routes: 'auth' resolves the tenant from the session (never from the
 * request) and 'perm:a,b' requires at least one of the permissions. Routes are
 * matched in registration order, so specific paths come before {param} ones.
 */
return static function (Router $r): void {
    $r->group(['prefix' => '/api', 'middleware' => ['csrf']], function (Router $r) {

        // ---- public -----------------------------------------------------
        $r->get('/plans', [AuthController::class, 'plans']);
        $r->post('/auth/register', [AuthController::class, 'register']);
        $r->post('/auth/login', [AuthController::class, 'login']);
        $r->post('/auth/forgot-password', [AuthController::class, 'forgot']);
        $r->post('/auth/reset-password', [AuthController::class, 'reset']);
        $r->post('/platform/auth/login', [PlatformAuthController::class, 'login']);

        // ---- company users ----------------------------------------------
        $r->group(['middleware' => ['auth']], function (Router $r) {
            $r->get('/auth/me', [AuthController::class, 'me']);
            $r->post('/auth/logout', [AuthController::class, 'logout']);

            $r->get('/lookups/{type}', [LookupController::class, 'show']);
            $r->get('/dashboard', [Reports::class, 'dashboard']);

            // Phase 6 — company administration
            $r->get('/users', [Admin::class, 'users'], ['perm:users.view,users.manage']);
            $r->post('/users', [Admin::class, 'createUser'], ['perm:users.manage']);
            $r->put('/users/{id}', [Admin::class, 'updateUser'], ['perm:users.manage']);
            $r->post('/users/{id}/status', [Admin::class, 'userStatus'], ['perm:users.manage']);
            $r->post('/users/{id}/password', [Admin::class, 'userPassword'], ['perm:users.manage']);
            $r->get('/roles', [Admin::class, 'roles'], ['perm:roles.manage,users.view,users.manage']);
            $r->get('/permissions', [Admin::class, 'permissions'], ['perm:roles.manage']);
            $r->post('/roles', [Admin::class, 'createRole'], ['perm:roles.manage']);
            $r->put('/roles/{id}', [Admin::class, 'updateRole'], ['perm:roles.manage']);
            $r->delete('/roles/{id}', [Admin::class, 'deleteRole'], ['perm:roles.manage']);
            $r->get('/settings', [Admin::class, 'settings'], ['perm:company.settings']);
            $r->put('/settings', [Admin::class, 'updateSettings'], ['perm:company.settings']);
            $r->put('/settings/leave-types', [Admin::class, 'updateLeaveTypes'], ['perm:company.settings']);
            $r->get('/activity', [Admin::class, 'activity'], ['perm:audit.view']);
            $r->get('/audit', [Admin::class, 'audit'], ['perm:audit.view']);
            $r->get('/profile', [Admin::class, 'profile']);
            $r->put('/profile', [Admin::class, 'updateProfile']);
            $r->post('/profile/password', [Admin::class, 'changePassword']);
            $r->get('/notifications', [Admin::class, 'notifications']);
            $r->get('/notifications/count', [Admin::class, 'notificationCount']);
            $r->post('/notifications/read-all', [Admin::class, 'readAllNotifications']);
            $r->post('/notifications/{id}/read', [Admin::class, 'readNotification']);

            // Phase 7 — human resources
            $r->get('/hr/departments', [Hr::class, 'departments'], ['perm:hr.employees.view,hr.departments.manage']);
            $r->post('/hr/departments', [Hr::class, 'saveDepartment'], ['perm:hr.departments.manage']);
            $r->put('/hr/departments/{id}', [Hr::class, 'saveDepartment'], ['perm:hr.departments.manage']);
            $r->delete('/hr/departments/{id}', [Hr::class, 'deleteDepartment'], ['perm:hr.departments.manage']);
            $r->get('/hr/employees', [Hr::class, 'employees'], ['perm:hr.employees.view']);
            $r->post('/hr/employees', [Hr::class, 'createEmployee'], ['perm:hr.employees.manage']);
            $r->get('/hr/employees/{id}', [Hr::class, 'employee'], ['perm:hr.employees.view']);
            $r->put('/hr/employees/{id}', [Hr::class, 'updateEmployee'], ['perm:hr.employees.manage']);
            $r->post('/hr/employees/{id}/salary', [Hr::class, 'changeSalary'], ['perm:hr.employees.manage']);
            $r->post('/hr/employees/{id}/terminate', [Hr::class, 'terminate'], ['perm:hr.employees.manage']);
            $r->get('/hr/employees/{id}/balances', [Hr::class, 'balances'], ['perm:hr.leave.view,hr.employees.view']);
            $r->get('/hr/attendance', [Hr::class, 'attendance'], ['perm:hr.attendance.view']);
            $r->get('/hr/attendance/day', [Hr::class, 'attendanceDay'], ['perm:hr.attendance.view,hr.attendance.manage']);
            $r->get('/hr/attendance/summary', [Hr::class, 'attendanceSummary'], ['perm:hr.attendance.view']);
            $r->post('/hr/attendance', [Hr::class, 'saveAttendance'], ['perm:hr.attendance.manage']);
            $r->get('/hr/leave', [Hr::class, 'leave'], ['perm:hr.leave.view']);
            $r->post('/hr/leave', [Hr::class, 'createLeave'], ['perm:hr.leave.approve']);
            $r->post('/hr/leave/{id}/{action}', [Hr::class, 'decideLeave'], ['perm:hr.leave.approve']);
            $r->get('/hr/payroll', [Hr::class, 'payrollRuns'], ['perm:hr.payroll.view']);
            $r->post('/hr/payroll', [Hr::class, 'generatePayroll'], ['perm:hr.payroll.manage']);
            $r->get('/hr/payroll/{id}', [Hr::class, 'payrollRun'], ['perm:hr.payroll.view']);
            $r->post('/hr/payroll/{id}/{action}', [Hr::class, 'payrollAction'], ['perm:hr.payroll.manage']);
            $r->delete('/hr/payroll/{id}', [Hr::class, 'deletePayroll'], ['perm:hr.payroll.manage']);
            $r->get('/hr/reviews', [Hr::class, 'reviews'], ['perm:hr.performance.view,hr.performance.manage']);
            $r->post('/hr/reviews', [Hr::class, 'saveReview'], ['perm:hr.performance.manage']);
            $r->put('/hr/reviews/{id}', [Hr::class, 'saveReview'], ['perm:hr.performance.manage']);

            // employee self-service (own records only)
            $r->get('/me/summary', [Me::class, 'summary']);
            $r->get('/me/attendance', [Me::class, 'attendance']);
            $r->post('/me/attendance/check-in', [Me::class, 'checkIn']);
            $r->post('/me/attendance/check-out', [Me::class, 'checkOut']);
            $r->get('/me/leave', [Me::class, 'leave']);
            $r->post('/me/leave', [Me::class, 'applyLeave']);
            $r->post('/me/leave/{id}/cancel', [Me::class, 'cancelLeave']);
            $r->get('/me/payslips', [Me::class, 'payslips']);
            $r->get('/me/reviews', [Me::class, 'reviews']);
            $r->post('/me/reviews/{id}/acknowledge', [Me::class, 'acknowledgeReview']);

            // Phase 8 — inventory
            $r->get('/inventory/categories', [Inventory::class, 'categories'], ['perm:inventory.view']);
            $r->post('/inventory/categories', [Inventory::class, 'saveCategory'], ['perm:inventory.manage']);
            $r->put('/inventory/categories/{id}', [Inventory::class, 'saveCategory'], ['perm:inventory.manage']);
            $r->delete('/inventory/categories/{id}', [Inventory::class, 'deleteCategory'], ['perm:inventory.manage']);
            $r->get('/inventory/warehouses', [Inventory::class, 'warehouses'], ['perm:inventory.view']);
            $r->post('/inventory/warehouses', [Inventory::class, 'saveWarehouse'], ['perm:inventory.manage']);
            $r->put('/inventory/warehouses/{id}', [Inventory::class, 'saveWarehouse'], ['perm:inventory.manage']);
            $r->get('/inventory/products', [Inventory::class, 'products'], ['perm:inventory.view,sales.view,procurement.view']);
            $r->post('/inventory/products', [Inventory::class, 'createProduct'], ['perm:inventory.manage']);
            $r->get('/inventory/products/{id}', [Inventory::class, 'product'], ['perm:inventory.view,sales.view,procurement.view']);
            $r->put('/inventory/products/{id}', [Inventory::class, 'updateProduct'], ['perm:inventory.manage']);
            $r->get('/inventory/movements', [Inventory::class, 'movements'], ['perm:inventory.view']);
            $r->post('/inventory/adjustments', [Inventory::class, 'adjust'], ['perm:inventory.adjust']);
            $r->get('/inventory/transfers', [Inventory::class, 'transfers'], ['perm:inventory.view']);
            $r->post('/inventory/transfers', [Inventory::class, 'createTransfer'], ['perm:inventory.transfer']);
            $r->get('/inventory/valuation', [Inventory::class, 'valuation'], ['perm:inventory.view']);

            // Phase 9 — sales
            $r->get('/sales/customers', [Sales::class, 'customers'], ['perm:sales.view']);
            $r->post('/sales/customers', [Sales::class, 'saveCustomer'], ['perm:sales.manage']);
            $r->get('/sales/customers/{id}', [Sales::class, 'customer'], ['perm:sales.view']);
            $r->put('/sales/customers/{id}', [Sales::class, 'saveCustomer'], ['perm:sales.manage']);
            $r->delete('/sales/customers/{id}', [Sales::class, 'deleteCustomer'], ['perm:sales.manage']);
            $r->get('/sales/orders', [Sales::class, 'orders'], ['perm:sales.view']);
            $r->post('/sales/orders', [Sales::class, 'createOrder'], ['perm:sales.manage']);
            $r->get('/sales/orders/{id}', [Sales::class, 'order'], ['perm:sales.view']);
            $r->put('/sales/orders/{id}', [Sales::class, 'updateOrder'], ['perm:sales.manage']);
            $r->delete('/sales/orders/{id}', [Sales::class, 'deleteOrder'], ['perm:sales.manage']);
            $r->post('/sales/orders/{id}/payments', [Sales::class, 'payment'], ['perm:sales.payments']);           // before {action}
            $r->post('/sales/orders/{id}/{action}', [Sales::class, 'orderAction'], ['perm:sales.manage,sales.confirm']);
            $r->get('/sales/invoices', [Sales::class, 'invoices'], ['perm:sales.view,sales.payments']);
            $r->get('/sales/ageing', [Sales::class, 'ageing'], ['perm:sales.view,finance.view']);

            // Phase 10 — procurement
            $r->get('/procurement/suppliers', [Procurement::class, 'suppliers'], ['perm:procurement.view']);
            $r->post('/procurement/suppliers', [Procurement::class, 'saveSupplier'], ['perm:procurement.manage']);
            $r->put('/procurement/suppliers/{id}', [Procurement::class, 'saveSupplier'], ['perm:procurement.manage']);
            $r->delete('/procurement/suppliers/{id}', [Procurement::class, 'deleteSupplier'], ['perm:procurement.manage']);
            $r->get('/procurement/requests', [Procurement::class, 'requests'], ['perm:procurement.view,procurement.request,procurement.approve']);
            $r->post('/procurement/requests', [Procurement::class, 'createRequest'], ['perm:procurement.request']);
            $r->post('/procurement/requests/{id}/{action}', [Procurement::class, 'requestAction'], ['perm:procurement.request,procurement.approve']);
            $r->get('/procurement/orders', [Procurement::class, 'orders'], ['perm:procurement.view']);
            $r->post('/procurement/orders', [Procurement::class, 'createOrder'], ['perm:procurement.manage']);
            $r->get('/procurement/orders/{id}', [Procurement::class, 'order'], ['perm:procurement.view']);
            $r->put('/procurement/orders/{id}', [Procurement::class, 'updateOrder'], ['perm:procurement.manage']);
            $r->post('/procurement/orders/{id}/{action}', [Procurement::class, 'orderAction'],
                ['perm:procurement.manage,procurement.approve,procurement.receive,procurement.payments']);
            $r->get('/procurement/invoices', [Procurement::class, 'invoices'], ['perm:procurement.view,procurement.payments']);
            $r->post('/procurement/invoices/{id}/payments', [Procurement::class, 'payInvoice'], ['perm:procurement.payments']);

            // Phase 11 — finance
            $r->get('/finance/accounts', [Finance::class, 'accounts'], ['perm:finance.view']);
            $r->post('/finance/accounts', [Finance::class, 'saveAccount'], ['perm:finance.manage']);
            $r->put('/finance/accounts/{id}', [Finance::class, 'saveAccount'], ['perm:finance.manage']);
            $r->delete('/finance/accounts/{id}', [Finance::class, 'deleteAccount'], ['perm:finance.manage']);
            $r->get('/finance/accounts/{id}/ledger', [Finance::class, 'ledger'], ['perm:finance.view']);
            $r->get('/finance/journals', [Finance::class, 'journals'], ['perm:finance.view']);
            $r->post('/finance/journals', [Finance::class, 'createJournal'], ['perm:finance.manage']);
            $r->get('/finance/journals/{id}', [Finance::class, 'journal'], ['perm:finance.view']);
            $r->post('/finance/journals/{id}/reverse', [Finance::class, 'reverseJournal'], ['perm:finance.manage']);
            $r->post('/finance/transactions/{kind}', [Finance::class, 'transaction'], ['perm:finance.transactions']);
            $r->get('/finance/trial-balance', [Finance::class, 'trialBalance'], ['perm:finance.view']);
            $r->get('/finance/profit-loss', [Finance::class, 'profitLoss'], ['perm:finance.view']);
            $r->get('/finance/balance-sheet', [Finance::class, 'balanceSheet'], ['perm:finance.view']);

            // Phase 11 — reports
            $r->get('/reports/{name}', [Reports::class, 'show'], ['perm:reports.view']);
        });

        // ---- platform administrators ------------------------------------
        $r->group(['prefix' => '/platform', 'middleware' => ['platform']], function (Router $r) {
            $r->get('/auth/me', [PlatformAuthController::class, 'me']);
            $r->post('/auth/logout', [PlatformAuthController::class, 'logout']);

            $r->get('/stats', [AdminController::class, 'stats']);
            $r->get('/company-options', [AdminController::class, 'companyOptions']);

            $r->get('/companies', [CompanyController::class, 'index']);
            $r->get('/companies/{id}', [CompanyController::class, 'show']);
            $r->post('/companies/{id}/plan', [CompanyController::class, 'changePlan']);          // before {action}
            $r->post('/companies/{id}/{action}', [CompanyController::class, 'transition']);     // approve|reject|suspend|reactivate
            $r->delete('/companies/{id}', [CompanyController::class, 'destroy']);

            $r->get('/plans', [AdminController::class, 'plans']);
            $r->post('/plans', [AdminController::class, 'createPlan']);
            $r->put('/plans/{id}', [AdminController::class, 'updatePlan']);
            $r->delete('/plans/{id}', [AdminController::class, 'deletePlan']);

            $r->get('/users', [AdminController::class, 'users']);
            $r->post('/users/{id}/status', [AdminController::class, 'userStatus']);

            $r->get('/activity', [AdminController::class, 'activity']);

            $r->get('/backups', [AdminController::class, 'backups']);
            $r->post('/backups', [AdminController::class, 'createBackup']);
            $r->delete('/backups/{id}', [AdminController::class, 'deleteBackup']);
        });
    });
};
