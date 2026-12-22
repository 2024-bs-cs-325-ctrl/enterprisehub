// =============================================================================
// EnterpriseHub — 02_indexes.js
// All indexes. Re-runnable (createIndexes is idempotent for identical specs).
//
// Rules: 1) every tenant index starts with tenantId  2) Equality → Sort → Range
//        3) unique indexes = business keys (tenant-scoped)  4) partial indexes
//        for optional unique fields  5) TTL for expiring data  6) text search.
// The "performance" indexes are tagged so 07_performance.js can drop and
// re-create them for the explain() comparison.
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');

let total = 0;
function idx(coll, specs) {
    const indexes = specs.map(([key, opts = {}]) => ({
        key, name: opts.name || Object.entries(key).map(([f, d]) => `${f}_${d}`).join('_'), ...opts }));
    const res = db.runCommand({ createIndexes: coll, indexes });
    if (!res.ok) throw new Error(`${coll}: ${res.errmsg}`);
    total += specs.length;
    print(`  ${coll.padEnd(20)} ${specs.map(([k, o = {}]) => (o.name || JSON.stringify(k))).join(', ')}`);
    return res;
}
const whenString = (field) => ({ partialFilterExpression: { [field]: { $type: 'string' } } });
const whenObjectId = (field) => ({ partialFilterExpression: { [field]: { $type: 'objectId' } } });

print('Indexes:');

// ---------------------------------------------------------------- platform
idx('plans', [[{ code: 1 }, { unique: true, name: 'uq_code' }]]);
idx('platformAdmins', [[{ email: 1 }, { unique: true, name: 'uq_email' }]]);
idx('tenants', [
    [{ slug: 1 }, { unique: true, name: 'uq_slug' }],
    [{ status: 1, createdAt: -1 }, { name: 'status_created' }],
]);

// ---------------------------------------------------------------- identity
idx('permissions', [[{ code: 1 }, { unique: true, name: 'uq_code' }]]);
idx('roles', [
    [{ tenantId: 1, name: 1 }, { unique: true, name: 'uq_tenant_name' }],
    [{ tenantId: 1, permissions: 1 }, { name: 'tenant_permission' }],                 // multikey
]);
idx('users', [
    [{ tenantId: 1, email: 1 }, { unique: true, name: 'uq_tenant_email' }],
    [{ tenantId: 1, employeeId: 1 }, { unique: true, name: 'uq_tenant_employee', ...whenObjectId('employeeId') }],  // 1:1
    [{ tenantId: 1, roleIds: 1 }, { name: 'tenant_roles' }],
    [{ tenantId: 1, status: 1, name: 1 }, { name: 'tenant_status_name' }],
]);
idx('passwordResets', [
    [{ tokenHash: 1 }, { unique: true, name: 'uq_token' }],
    [{ expiresAt: 1 }, { expireAfterSeconds: 0, name: 'ttl_expires' }],              // TTL: deleted at expiresAt
    [{ tenantId: 1, userId: 1, createdAt: -1 }, { name: 'tenant_user_created' }],
]);
idx('loginAttempts', [
    [{ attemptedAt: 1 }, { expireAfterSeconds: 900, name: 'ttl_15min' }],           // TTL = throttling window
    [{ email: 1, tenantSlug: 1, success: 1 }, { name: 'email_slug_success' }],
    [{ ip: 1, success: 1 }, { name: 'ip_success' }],
]);

// ---------------------------------------------------------------------- HR
idx('departments', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, name: 1 }, { unique: true, name: 'uq_tenant_name' }],
]);
idx('employees', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, email: 1 }, { unique: true, name: 'uq_tenant_email' }],
    [{ tenantId: 1, nationalId: 1 }, { unique: true, name: 'uq_tenant_nid', ...whenString('nationalId') }],
    [{ tenantId: 1, departmentId: 1, status: 1 }, { name: 'tenant_dept_status' }],
    [{ tenantId: 1, status: 1, lastName: 1, firstName: 1 }, { name: 'tenant_status_name' }],
    [{ tenantId: 1, managerId: 1 }, { name: 'tenant_manager' }],
]);
idx('attendance', [
    [{ tenantId: 1, employeeId: 1, date: 1 }, { unique: true, name: 'uq_employee_day' }],   // C-3
    [{ tenantId: 1, date: 1, status: 1 }, { name: 'tenant_date_status' }],
]);
idx('leaveRequests', [
    [{ tenantId: 1, status: 1, startDate: 1 }, { name: 'tenant_status_start' }],
    [{ tenantId: 1, employeeId: 1, startDate: -1 }, { name: 'tenant_employee_start' }],
]);
idx('payrollRuns', [
    [{ tenantId: 1, 'period.year': 1, 'period.month': 1 }, { unique: true, name: 'uq_tenant_period' }],
    [{ tenantId: 1, 'payslips.employeeId': 1 }, { name: 'tenant_payslip_employee' }],     // "my payslips" (multikey)
]);
idx('performanceReviews', [[{ tenantId: 1, employeeId: 1, 'period.end': -1 }, { name: 'tenant_employee_period' }]]);

// --------------------------------------------------------------- inventory
idx('categories', [
    [{ tenantId: 1, name: 1 }, { unique: true, name: 'uq_tenant_name' }],
    [{ tenantId: 1, ancestors: 1 }, { name: 'tenant_ancestors' }],                    // subtree queries
]);
idx('warehouses', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, name: 1 }, { unique: true, name: 'uq_tenant_name' }],
]);
idx('products', [
    [{ tenantId: 1, sku: 1 }, { unique: true, name: 'uq_tenant_sku' }],
    [{ tenantId: 1, barcode: 1 }, { unique: true, name: 'uq_tenant_barcode', ...whenString('barcode') }],
    [{ tenantId: 1, categoryId: 1 }, { name: 'tenant_category' }],
    [{ tenantId: 1, isActive: 1, name: 1 }, { name: 'tenant_active_name' }],
    [{ tenantId: 1, 'stock.warehouseId': 1 }, { name: 'tenant_stock_warehouse' }],
    [{ name: 'text', sku: 'text', description: 'text' }, { name: 'text_search', weights: { sku: 10, name: 5, description: 1 } }],
]);
idx('stockMovements', [
    [{ tenantId: 1, productId: 1, createdAt: -1 }, { name: 'tenant_product_created' }],    // perf
    [{ tenantId: 1, createdAt: -1, type: 1 }, { name: 'tenant_created_type' }],
    [{ tenantId: 1, 'ref.type': 1, 'ref.id': 1 }, { name: 'tenant_ref' }],
]);
idx('stockTransfers', [
    [{ tenantId: 1, number: 1 }, { unique: true, name: 'uq_tenant_number' }],
    [{ tenantId: 1, status: 1, date: -1 }, { name: 'tenant_status_date' }],
]);

// ------------------------------------------------------------------- sales
idx('customers', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, email: 1 }, { unique: true, name: 'uq_tenant_email', ...whenString('email') }],
    [{ tenantId: 1, name: 1 }, { name: 'tenant_name' }],
]);
idx('salesOrders', [
    [{ tenantId: 1, number: 1 }, { unique: true, name: 'uq_tenant_number' }],
    [{ tenantId: 1, 'invoice.number': 1 }, { unique: true, name: 'uq_tenant_invoice', ...whenString('invoice.number') }],
    [{ tenantId: 1, status: 1, orderDate: -1 }, { name: 'tenant_status_date' }],           // perf (ESR)
    [{ tenantId: 1, 'customer._id': 1, orderDate: -1 }, { name: 'tenant_customer_date' }],
    [{ tenantId: 1, 'items.productId': 1 }, { name: 'tenant_item_product' }],               // multikey
    [{ tenantId: 1, 'invoice.balance': 1, 'invoice.dueDate': 1 }, { name: 'tenant_receivables' }],
]);

// ------------------------------------------------------------- procurement
idx('suppliers', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, email: 1 }, { unique: true, name: 'uq_tenant_email', ...whenString('email') }],
    [{ tenantId: 1, name: 1 }, { name: 'tenant_name' }],
]);
idx('purchaseRequests', [
    [{ tenantId: 1, number: 1 }, { unique: true, name: 'uq_tenant_number' }],
    [{ tenantId: 1, status: 1, date: -1 }, { name: 'tenant_status_date' }],
]);
idx('purchaseOrders', [
    [{ tenantId: 1, number: 1 }, { unique: true, name: 'uq_tenant_number' }],
    [{ tenantId: 1, status: 1, orderDate: -1 }, { name: 'tenant_status_date' }],
    [{ tenantId: 1, 'supplier._id': 1, orderDate: -1 }, { name: 'tenant_supplier_date' }],
]);
idx('supplierInvoices', [
    [{ tenantId: 1, 'supplier._id': 1, invoiceNumber: 1 }, { unique: true, name: 'uq_tenant_supplier_invoice' }],
    [{ tenantId: 1, purchaseOrderId: 1 }, { name: 'tenant_po' }],
    [{ tenantId: 1, status: 1, dueDate: 1 }, { name: 'tenant_status_due' }],
]);

// ----------------------------------------------------------------- finance
idx('accounts', [
    [{ tenantId: 1, code: 1 }, { unique: true, name: 'uq_tenant_code' }],
    [{ tenantId: 1, systemKey: 1 }, { unique: true, name: 'uq_tenant_systemkey', ...whenString('systemKey') }],
    [{ tenantId: 1, type: 1 }, { name: 'tenant_type' }],
]);
idx('journalEntries', [
    [{ tenantId: 1, number: 1 }, { unique: true, name: 'uq_tenant_number' }],
    [{ tenantId: 1, date: -1 }, { name: 'tenant_date' }],
    [{ tenantId: 1, 'lines.accountId': 1, date: 1 }, { name: 'tenant_account_date' }],    // ledger (multikey)
    [{ tenantId: 1, 'source.type': 1, date: -1 }, { name: 'tenant_source_date' }],
]);

// ----------------------------------------------------------- cross-cutting
idx('notifications', [
    [{ tenantId: 1, userId: 1, isRead: 1, createdAt: -1 }, { name: 'inbox' }],
    [{ createdAt: 1 }, { expireAfterSeconds: 180 * 24 * 3600, name: 'ttl_180d' }],
]);
idx('activityLogs', [
    [{ tenantId: 1, createdAt: -1 }, { name: 'tenant_created' }],
    [{ createdAt: -1 }, { name: 'created' }],
]);
idx('auditLogs', [
    [{ tenantId: 1, collection: 1, documentId: 1, createdAt: -1 }, { name: 'tenant_doc' }],
    [{ tenantId: 1, createdAt: -1 }, { name: 'tenant_created' }],
]);
idx('backups', [[{ createdAt: -1 }, { name: 'created' }]]);

print(`Done: ${total} index definitions.`);
