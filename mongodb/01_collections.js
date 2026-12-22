// =============================================================================
// EnterpriseHub — 01_collections.js
// Creates every collection with a $jsonSchema validator (+ $expr business rules)
// and the read-only views.  Re-runnable: existing collections are updated with
// collMod instead of being dropped.
//
//   mongosh "mongodb://localhost:27017/?replicaSet=rs0" mongodb/01_collections.js
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');

// ---------------------------------------------------------------- helpers ---
const oid = { bsonType: 'objectId' };
const oidOrNull = { bsonType: ['objectId', 'null'] };
const str = (max, min = 1) => ({ bsonType: 'string', minLength: min, maxLength: max });
const optStr = (max) => ({ bsonType: ['string', 'null'], maxLength: max });
const money = { bsonType: 'decimal', minimum: NumberDecimal('0') };
const posMoney = { bsonType: 'decimal', minimum: NumberDecimal('0'), exclusiveMinimum: true };
const qty = { bsonType: ['decimal', 'int', 'long', 'double'], minimum: 0 };
const posQty = { bsonType: ['decimal', 'int', 'long', 'double'], minimum: 0, exclusiveMinimum: true };
const pct = { bsonType: ['decimal', 'int', 'double'], minimum: 0, maximum: 100 };
const date = { bsonType: 'date' };
const optDate = { bsonType: ['date', 'null'] };
const bool = { bsonType: 'bool' };
const email = { bsonType: 'string', pattern: '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$', maxLength: 150 };
const enumOf = (...values) => ({ bsonType: 'string', enum: values });
const address = {
    bsonType: ['object', 'null'],
    properties: { line: optStr(255), city: optStr(80), country: optStr(80) },
};
const tenantDoc = (required, properties) => ({
    bsonType: 'object',
    required: ['tenantId', ...required],
    properties: { _id: oid, tenantId: oid, createdAt: date, updatedAt: date, ...properties },
});

/** create the collection with its validator, or update the validator if it exists */
function ensure(name, schema, extraExpr) {
    const validator = extraExpr ? { $and: [{ $jsonSchema: schema }, { $expr: extraExpr }] } : { $jsonSchema: schema };
    const exists = db.getCollectionNames().includes(name);
    if (exists) {
        db.runCommand({ collMod: name, validator, validationLevel: 'strict', validationAction: 'error' });
    } else {
        db.createCollection(name, { validator, validationLevel: 'strict', validationAction: 'error' });
    }
    print(`  ${exists ? '~' : '+'} ${name}`);
}

print('Collections:');

// =============================================================== PLATFORM ===
ensure('plans', {
    bsonType: 'object',
    required: ['code', 'name', 'priceMonthly', 'limits', 'isActive'],
    properties: {
        code: { bsonType: 'string', pattern: '^[a-z0-9_-]{2,30}$' },
        name: str(80), description: optStr(255),
        priceMonthly: money,
        limits: {
            bsonType: 'object', required: ['users', 'employees', 'warehouses'],
            properties: { users: { bsonType: 'int', minimum: 1 }, employees: { bsonType: 'int', minimum: 1 }, warehouses: { bsonType: 'int', minimum: 1 } },
        },
        isActive: bool,
    },
});

ensure('platformAdmins', {
    bsonType: 'object',
    required: ['name', 'email', 'passwordHash', 'isActive'],
    properties: { name: str(120), email, passwordHash: str(255, 20), isActive: bool, lastLoginAt: optDate, createdAt: date },
});

ensure('tenants', {
    bsonType: 'object',
    required: ['name', 'slug', 'email', 'status', 'settings', 'subscription', 'createdAt'],
    properties: {
        name: str(150),
        slug: { bsonType: 'string', pattern: '^[a-z0-9][a-z0-9-]{1,58}[a-z0-9]$' },
        email, phone: optStr(30), address, taxNumber: optStr(40),
        status: enumOf('pending', 'active', 'suspended', 'rejected'),
        statusReason: optStr(255), approvedAt: optDate, approvedBy: oidOrNull,
        settings: {
            bsonType: 'object',
            required: ['currency', 'salesTaxRate', 'payrollTaxRate', 'workingDaysPerMonth', 'leaveTypes'],
            properties: {
                currency: { bsonType: 'string', pattern: '^[A-Z]{3}$' },
                timezone: optStr(64),
                salesTaxRate: pct, payrollTaxRate: pct,
                workingDaysPerMonth: { bsonType: 'int', minimum: 1, maximum: 31 },
                lowStockAlerts: bool,
                prefixes: { bsonType: 'object' },
                leaveTypes: {
                    bsonType: 'array', maxItems: 20,
                    items: {
                        bsonType: 'object', required: ['_id', 'name', 'daysPerYear', 'isPaid'],
                        properties: { _id: oid, name: str(60), daysPerYear: { bsonType: ['int', 'double', 'decimal'], minimum: 0, maximum: 366 }, isPaid: bool },
                    },
                },
            },
        },
        subscription: {
            bsonType: 'object', required: ['planId', 'planCode', 'priceMonthly', 'limits', 'startDate'],
            properties: { planId: oid, planCode: str(30), planName: str(80), priceMonthly: money, limits: { bsonType: 'object' }, startDate: date },
        },
        subscriptionHistory: {
            bsonType: 'array', maxItems: 200,
            items: { bsonType: 'object', required: ['planCode', 'startDate', 'status'],
                     properties: { planCode: str(30), priceMonthly: money, startDate: date, endDate: optDate,
                                   status: enumOf('active', 'expired', 'cancelled') } },
        },
        createdAt: date, updatedAt: date,
    },
});

// ======================================================= IDENTITY & ACCESS ===
ensure('permissions', {
    bsonType: 'object', required: ['code', 'module', 'description'],
    properties: { code: { bsonType: 'string', pattern: '^[a-z]+(\\.[a-z]+){1,2}$' }, module: str(30), description: str(200) },
});

ensure('roles', tenantDoc(['name', 'permissions', 'isSystem'], {
    name: str(60), description: optStr(255), isSystem: bool,
    permissions: { bsonType: 'array', uniqueItems: true, items: { bsonType: 'string', pattern: '^[a-z]+(\\.[a-z]+){1,2}$' } },
}));

ensure('users', tenantDoc(['name', 'email', 'passwordHash', 'status', 'roleIds', 'isOwner'], {
    name: str(120), email, passwordHash: str(255, 20), phone: optStr(30),
    isOwner: bool, status: enumOf('active', 'inactive'),
    roleIds: { bsonType: 'array', uniqueItems: true, items: oid },
    employeeId: oidOrNull, lastLoginAt: optDate,
}));

ensure('passwordResets', tenantDoc(['userId', 'tokenHash', 'expiresAt'], {
    userId: oid, tokenHash: { bsonType: 'string', pattern: '^[a-f0-9]{64}$' }, expiresAt: date, usedAt: optDate,
}));

ensure('loginAttempts', {
    bsonType: 'object', required: ['email', 'ip', 'success', 'attemptedAt'],
    properties: { tenantSlug: optStr(60), email: str(150), ip: str(45), success: bool, attemptedAt: date },
});

// ======================================================= HUMAN RESOURCES ===
ensure('departments', tenantDoc(['code', 'name', 'isActive'], {
    code: { bsonType: 'string', pattern: '^[A-Z0-9_-]{1,20}$' }, name: str(100), description: optStr(255),
    managerId: oidOrNull, isActive: bool,
}));

const salary = {
    bsonType: 'object', required: ['basic', 'allowances', 'deductions'],
    properties: { basic: money, allowances: money, deductions: money },
};
ensure('employees', tenantDoc(
    ['code', 'firstName', 'lastName', 'email', 'dateOfBirth', 'gender', 'hireDate', 'status', 'employmentType', 'salary'], {
        code: { bsonType: 'string', pattern: '^[A-Z0-9_-]{1,20}$' },
        firstName: str(60), lastName: str(60), email, phone: optStr(30), nationalId: optStr(30),
        dateOfBirth: date, gender: enumOf('male', 'female', 'other'),
        hireDate: date, terminationDate: optDate,
        departmentId: oidOrNull, designation: optStr(100), managerId: oidOrNull,
        employmentType: enumOf('full_time', 'part_time', 'contract', 'intern'),
        status: enumOf('active', 'on_leave', 'terminated'),
        salary,
        salaryHistory: {
            bsonType: 'array', maxItems: 500,
            items: { bsonType: 'object', required: ['basic', 'allowances', 'deductions', 'effectiveFrom'],
                     properties: { basic: money, allowances: money, deductions: money, effectiveFrom: date,
                                   reason: optStr(255), changedBy: oidOrNull } },
        },
        leaveAllocations: {
            bsonType: 'array',
            items: { bsonType: 'object', required: ['year', 'leaveTypeId', 'days'],
                     properties: { year: { bsonType: 'int', minimum: 2000, maximum: 2100 }, leaveTypeId: oid,
                                   days: { bsonType: ['int', 'double', 'decimal'], minimum: 0 } } },
        },
        bankAccount: optStr(40), address,
    }),
    // C-7: dates in order; an employee cannot manage themself
    { $and: [
        { $lt: ['$dateOfBirth', '$hireDate'] },
        { $or: [{ $eq: [{ $ifNull: ['$terminationDate', null] }, null] }, { $gte: ['$terminationDate', '$hireDate'] }] },
        { $ne: ['$managerId', '$_id'] },
    ] });

ensure('attendance', tenantDoc(['employeeId', 'date', 'status'], {
    employeeId: oid, date, checkIn: optStr(5), checkOut: optStr(5),
    status: enumOf('present', 'absent', 'late', 'half_day', 'on_leave'),
    workedMinutes: { bsonType: ['int', 'null'], minimum: 0, maximum: 1440 },
    remarks: optStr(255), recordedBy: oidOrNull,
}), { $or: [
    { $eq: [{ $ifNull: ['$checkIn', null] }, null] },
    { $eq: [{ $ifNull: ['$checkOut', null] }, null] },
    { $gt: ['$checkOut', '$checkIn'] },          // "HH:MM" strings compare correctly
] });

ensure('leaveRequests', tenantDoc(['employeeId', 'leaveTypeId', 'startDate', 'endDate', 'days', 'status'], {
    employeeId: oid, employeeName: optStr(130), leaveTypeId: oid, leaveTypeName: optStr(60),
    startDate: date, endDate: date, days: { bsonType: ['int', 'double', 'decimal'], minimum: 0, exclusiveMinimum: true, maximum: 366 },
    reason: optStr(500), status: enumOf('pending', 'approved', 'rejected', 'cancelled'),
    review: { bsonType: ['object', 'null'] },
}), { $gte: ['$endDate', '$startDate'] });

ensure('payrollRuns', tenantDoc(['period', 'status', 'payslips', 'totals'], {
    period: { bsonType: 'object', required: ['year', 'month'],
              properties: { year: { bsonType: 'int', minimum: 2000, maximum: 2100 }, month: { bsonType: 'int', minimum: 1, maximum: 12 } } },
    status: enumOf('draft', 'approved', 'paid'),
    totals: { bsonType: 'object', required: ['gross', 'deductions', 'net'], properties: { gross: money, deductions: money, net: money } },
    payslips: {
        bsonType: 'array',
        items: { bsonType: 'object',
                 required: ['employeeId', 'employeeName', 'basic', 'allowances', 'deductions', 'leaveDeduction', 'tax', 'gross', 'net', 'workingDays', 'paidDays'],
                 properties: { employeeId: oid, employeeName: str(130), basic: money, allowances: money, deductions: money,
                               leaveDeduction: money, tax: money, gross: money, net: money,
                               workingDays: { bsonType: 'int', minimum: 1, maximum: 31 },
                               paidDays: { bsonType: ['int', 'double', 'decimal'], minimum: 0 },
                               unpaidLeaveDays: { bsonType: ['int', 'double', 'decimal'], minimum: 0 } } },
    },
    journalEntryId: oidOrNull, paymentJournalEntryId: oidOrNull,
    processedBy: oidOrNull, approvedBy: oidOrNull, approvedAt: optDate, paidAt: optDate,
}));

ensure('performanceReviews', tenantDoc(['employeeId', 'reviewerId', 'period', 'rating', 'status'], {
    employeeId: oid, reviewerId: oid,
    period: { bsonType: 'object', required: ['start', 'end'], properties: { start: date, end: date } },
    rating: { bsonType: 'int', minimum: 1, maximum: 5 },
    goals: optStr(4000), strengths: optStr(4000), improvements: optStr(4000), comments: optStr(4000),
    status: enumOf('draft', 'submitted', 'acknowledged'),
}), { $gte: ['$period.end', '$period.start'] });

// ============================================================== INVENTORY ===
ensure('categories', tenantDoc(['name', 'ancestors', 'path'], {
    name: str(100), parentId: oidOrNull, ancestors: { bsonType: 'array', items: oid }, path: str(500), description: optStr(255),
}));

ensure('warehouses', tenantDoc(['code', 'name', 'isActive'], {
    code: { bsonType: 'string', pattern: '^[A-Z0-9_-]{1,20}$' }, name: str(100), address: optStr(255),
    managerId: oidOrNull, isActive: bool,
}));

ensure('products', tenantDoc(['sku', 'name', 'unit', 'salePrice', 'avgCost', 'reorderLevel', 'stock', 'totalQty', 'isActive'], {
    sku: { bsonType: 'string', pattern: '^[A-Za-z0-9._-]{1,40}$' }, barcode: optStr(40),
    name: str(150), description: optStr(2000), categoryId: oidOrNull, unit: str(20),
    salePrice: money, avgCost: money, reorderLevel: qty, isActive: bool,
    stock: {                                    // C-4: never negative
        bsonType: 'array', maxItems: 1000,
        items: { bsonType: 'object', required: ['warehouseId', 'qty'], properties: { warehouseId: oid, qty } },
    },
    totalQty: qty,
}));

const movementTypes = ['opening', 'purchase_receipt', 'sale', 'transfer_in', 'transfer_out', 'adjustment_in', 'adjustment_out'];
ensure('stockMovements', tenantDoc(['productId', 'warehouseId', 'type', 'qty', 'qtyChange', 'unitCost', 'createdAt'], {
    productId: oid, warehouseId: oid, type: enumOf(...movementTypes),
    qty: posQty, qtyChange: { bsonType: ['decimal', 'int', 'long', 'double'] },
    unitCost: money, reason: optStr(40),
    ref: { bsonType: ['object', 'null'], properties: { type: optStr(30), id: oidOrNull, number: optStr(40) } },
    notes: optStr(255), createdBy: oidOrNull,
}), {   // sign of qtyChange must match the movement direction
    $cond: [
        { $in: ['$type', ['sale', 'transfer_out', 'adjustment_out']] },
        { $eq: ['$qtyChange', { $multiply: ['$qty', -1] }] },
        { $eq: ['$qtyChange', '$qty'] },
    ],
});

ensure('stockTransfers', tenantDoc(['number', 'fromWarehouseId', 'toWarehouseId', 'date', 'status', 'items'], {
    number: str(30), fromWarehouseId: oid, toWarehouseId: oid, date, notes: optStr(255),
    status: enumOf('draft', 'completed', 'cancelled'),
    items: { bsonType: 'array', minItems: 1,
             items: { bsonType: 'object', required: ['productId', 'qty'], properties: { productId: oid, sku: optStr(40), name: optStr(150), qty: posQty } } },
    createdBy: oidOrNull, completedBy: oidOrNull, completedAt: optDate,
}), { $ne: ['$fromWarehouseId', '$toWarehouseId'] });

// ================================================================== SALES ===
const party = {
    code: { bsonType: 'string', pattern: '^[A-Z0-9_-]{1,20}$' }, name: str(150), email: { bsonType: ['string', 'null'], maxLength: 150 },
    phone: optStr(30), address, taxNumber: optStr(40), isActive: bool,
};
ensure('customers', tenantDoc(['code', 'name', 'creditLimit', 'isActive'], { ...party, creditLimit: money }));

const payment = {
    bsonType: 'object', required: ['number', 'date', 'amount', 'method'],
    properties: { number: str(30), date, amount: posMoney, method: enumOf('cash', 'bank_transfer', 'cheque', 'card'),
                  reference: optStr(60), accountId: oidOrNull, journalEntryId: oidOrNull },
};
ensure('salesOrders', tenantDoc(['number', 'customer', 'warehouseId', 'orderDate', 'status', 'taxRate', 'items', 'totals'], {
    number: str(30),
    customer: { bsonType: 'object', required: ['_id', 'name'], properties: { _id: oid, code: optStr(20), name: str(150) } },
    warehouseId: oid, orderDate: date, taxRate: pct, notes: optStr(500),
    status: enumOf('draft', 'confirmed', 'delivered', 'cancelled'),
    items: { bsonType: 'array', minItems: 1, maxItems: 500,
             items: { bsonType: 'object', required: ['productId', 'qty', 'unitPrice', 'discountPct', 'lineTotal'],
                      properties: { productId: oid, sku: optStr(40), name: optStr(150), qty: posQty, unitPrice: money,
                                    discountPct: pct, lineTotal: money, unitCost: { bsonType: ['decimal', 'null'], minimum: NumberDecimal('0') } } } },
    totals: { bsonType: 'object', required: ['subtotal', 'tax', 'total'], properties: { subtotal: money, tax: money, total: money, cost: money } },
    invoice: {
        bsonType: ['object', 'null'],
        required: ['number', 'date', 'dueDate', 'total', 'amountPaid', 'balance', 'status'],
        properties: { number: str(30), date, dueDate: date, subtotal: money, tax: money, total: money,
                      amountPaid: money, balance: money, status: enumOf('issued', 'void'), journalEntryId: oidOrNull,
                      payments: { bsonType: 'array', items: payment } },
    },
    createdBy: oidOrNull, confirmedBy: oidOrNull, confirmedAt: optDate,
}), { $or: [                                   // a confirmed order must have an invoice; due date after invoice date
    { $eq: [{ $ifNull: ['$invoice', null] }, null] },
    { $and: [{ $gte: ['$invoice.dueDate', '$invoice.date'] },
             { $eq: ['$invoice.balance', { $subtract: ['$invoice.total', '$invoice.amountPaid'] }] }] },
] });

// ============================================================ PROCUREMENT ===
ensure('suppliers', tenantDoc(['code', 'name', 'paymentTermsDays', 'isActive'], {
    ...party, contactPerson: optStr(120), paymentTermsDays: { bsonType: 'int', minimum: 0, maximum: 365 },
}));

ensure('purchaseRequests', tenantDoc(['number', 'requestedBy', 'date', 'status', 'items'], {
    number: str(30), requestedBy: oid, departmentId: oidOrNull, date, requiredBy: optDate, justification: optStr(500),
    status: enumOf('draft', 'submitted', 'approved', 'rejected', 'ordered'),
    items: { bsonType: 'array', minItems: 1,
             items: { bsonType: 'object', required: ['productId', 'qty'], properties: { productId: oid, sku: optStr(40), name: optStr(150), qty: posQty, estUnitCost: money } } },
    review: { bsonType: ['object', 'null'] },
}));

ensure('purchaseOrders', tenantDoc(['number', 'supplier', 'warehouseId', 'orderDate', 'status', 'taxRate', 'items', 'totals'], {
    number: str(30),
    supplier: { bsonType: 'object', required: ['_id', 'name'], properties: { _id: oid, code: optStr(20), name: str(150) } },
    purchaseRequestId: oidOrNull, warehouseId: oid, orderDate: date, expectedDate: optDate, taxRate: pct, notes: optStr(500),
    status: enumOf('draft', 'approved', 'partially_received', 'received', 'cancelled'),
    items: { bsonType: 'array', minItems: 1, maxItems: 500,
             items: { bsonType: 'object', required: ['productId', 'qtyOrdered', 'qtyReceived', 'unitCost', 'lineTotal'],
                      properties: { productId: oid, sku: optStr(40), name: optStr(150), qtyOrdered: posQty, qtyReceived: qty,
                                    unitCost: money, lineTotal: money } } },
    totals: { bsonType: 'object', required: ['subtotal', 'tax', 'total'], properties: { subtotal: money, tax: money, total: money } },
    receipts: { bsonType: 'array', items: { bsonType: 'object', required: ['number', 'date', 'lines'] } },
    createdBy: oidOrNull, approvedBy: oidOrNull, approvedAt: optDate,
}), { $or: [{ $eq: [{ $ifNull: ['$expectedDate', null] }, null] }, { $gte: ['$expectedDate', '$orderDate'] }] });

ensure('supplierInvoices', tenantDoc(['purchaseOrderId', 'supplier', 'invoiceNumber', 'date', 'dueDate', 'subtotal', 'tax', 'total', 'amountPaid', 'balance', 'status'], {
    purchaseOrderId: oid,
    supplier: { bsonType: 'object', required: ['_id', 'name'], properties: { _id: oid, name: str(150) } },
    invoiceNumber: str(40), date, dueDate: date, subtotal: money, tax: money, total: money, amountPaid: money, balance: money,
    status: enumOf('open', 'void'), journalEntryId: oidOrNull,
    payments: { bsonType: 'array', items: payment }, createdBy: oidOrNull,
}), { $and: [
    { $gte: ['$dueDate', '$date'] },
    { $eq: ['$total', { $add: ['$subtotal', '$tax'] }] },
    { $eq: ['$balance', { $subtract: ['$total', '$amountPaid'] }] },
] });

// ================================================================ FINANCE ===
ensure('accounts', tenantDoc(['code', 'name', 'type', 'isGroup', 'isActive'], {
    code: { bsonType: 'string', pattern: '^[0-9]{3,10}$' }, name: str(120),
    type: enumOf('asset', 'liability', 'equity', 'revenue', 'expense'),
    parentId: oidOrNull, isGroup: bool, systemKey: optStr(30), isActive: bool, description: optStr(255),
}));

const sourceTypes = ['manual', 'sale', 'customer_payment', 'goods_receipt', 'supplier_invoice', 'supplier_payment',
                     'payroll', 'payroll_payment', 'stock_adjustment', 'income', 'expense', 'reversal', 'opening'];
ensure('journalEntries', tenantDoc(['number', 'date', 'description', 'source', 'status', 'lines', 'totals'], {
    number: str(30), date, description: str(255),
    source: { bsonType: 'object', required: ['type'], properties: { type: enumOf(...sourceTypes), id: oidOrNull, number: optStr(40) } },
    status: enumOf('posted', 'void'),
    lines: {
        bsonType: 'array', minItems: 2, maxItems: 200,
        items: { bsonType: 'object', required: ['accountId', 'debit', 'credit'],
                 properties: { accountId: oid, accountCode: optStr(10), accountName: optStr(120), debit: money, credit: money, memo: optStr(255) } },
    },
    totals: { bsonType: 'object', required: ['debit', 'credit'], properties: { debit: posMoney, credit: posMoney } },
    party: optStr(150), reference: optStr(60), createdBy: oidOrNull, postedAt: optDate,
}), { $and: [
    // C-5a: double-entry — the entry balances (enforced by the DATABASE)
    { $eq: [{ $sum: '$lines.debit' }, { $sum: '$lines.credit' }] },
    { $eq: ['$totals.debit', { $sum: '$lines.debit' }] },
    { $eq: ['$totals.credit', { $sum: '$lines.credit' }] },
    // C-5b: every line is exactly one-sided (debit XOR credit > 0)
    { $allElementsTrue: [{ $map: { input: '$lines', as: 'l', in:
        { $or: [{ $and: [{ $gt: ['$$l.debit', 0] }, { $eq: ['$$l.credit', 0] }] },
                { $and: [{ $gt: ['$$l.credit', 0] }, { $eq: ['$$l.debit', 0] }] }] } } }] },
] });

// ========================================================== CROSS-CUTTING ===
ensure('counters', {
    bsonType: 'object', required: ['_id', 'seq'],
    properties: { _id: { bsonType: 'string', pattern: '^[a-f0-9]{24}:[A-Z]{2,5}$' }, seq: { bsonType: ['int', 'long'], minimum: 1 } },
});

ensure('notifications', tenantDoc(['userId', 'type', 'title', 'message', 'isRead', 'createdAt'], {
    userId: oid, type: str(40), title: str(150), message: str(500), link: optStr(255), isRead: bool, readAt: optDate,
}));

ensure('activityLogs', {
    bsonType: 'object', required: ['actor', 'action', 'description', 'createdAt'],
    properties: {
        tenantId: oidOrNull,
        actor: { bsonType: 'object', required: ['type'], properties: { type: enumOf('user', 'platform_admin', 'system'), id: oidOrNull, name: optStr(150) } },
        action: str(60), entity: { bsonType: ['object', 'null'] }, description: str(500),
        ip: optStr(45), userAgent: optStr(255), createdAt: date,
    },
});

ensure('auditLogs', {
    bsonType: 'object', required: ['collection', 'documentId', 'action', 'createdAt'],
    properties: {
        tenantId: oidOrNull, collection: str(64), documentId: oid, action: enumOf('insert', 'update', 'delete'),
        before: { bsonType: ['object', 'null'] }, after: { bsonType: ['object', 'null'] },
        changedBy: oidOrNull, createdAt: date,
    },
});

ensure('backups', {
    bsonType: 'object', required: ['adminId', 'scope', 'file', 'status', 'createdAt'],
    properties: { adminId: oid, scope: enumOf('full', 'tenant'), tenantId: oidOrNull, file: str(255),
                  sizeBytes: { bsonType: ['long', 'int', 'null'] }, status: enumOf('success', 'failed'), message: optStr(500), createdAt: date },
});

// ================================================================== VIEWS ===
print('Views:');
function view(name, source, pipeline) {
    if (db.getCollectionNames().includes(name)) db.getCollection(name).drop();
    db.createView(name, source, pipeline);
    print(`  + ${name}`);
}

view('vw_inventory_overview', 'products', [
    { $unwind: '$stock' },
    { $lookup: { from: 'warehouses', localField: 'stock.warehouseId', foreignField: '_id', as: 'wh' } },
    { $unwind: '$wh' },
    { $project: {
        tenantId: 1, productId: '$_id', sku: 1, name: 1, warehouse: '$wh.name', warehouseId: '$wh._id',
        qty: '$stock.qty', avgCost: 1, value: { $multiply: ['$stock.qty', '$avgCost'] },
        reorderLevel: 1, lowStock: { $lte: ['$stock.qty', '$reorderLevel'] },
    } },
]);

view('vw_invoice_balances', 'salesOrders', [
    { $match: { invoice: { $type: 'object' }, 'invoice.status': 'issued' } },
    { $project: {
        tenantId: 1, orderId: '$_id', invoiceNumber: '$invoice.number', customer: '$customer.name', customerId: '$customer._id',
        date: '$invoice.date', dueDate: '$invoice.dueDate', total: '$invoice.total', paid: '$invoice.amountPaid', balance: '$invoice.balance',
        daysOverdue: { $max: [0, { $dateDiff: { startDate: '$invoice.dueDate', endDate: '$$NOW', unit: 'day' } }] },
    } },
    { $set: { ageingBucket: { $switch: { branches: [
        { case: { $eq: ['$balance', 0] }, then: 'paid' },
        { case: { $eq: ['$daysOverdue', 0] }, then: 'current' },
        { case: { $lte: ['$daysOverdue', 30] }, then: '1-30' },
        { case: { $lte: ['$daysOverdue', 60] }, then: '31-60' },
        { case: { $lte: ['$daysOverdue', 90] }, then: '61-90' },
    ], default: '90+' } } } },
]);

view('vw_monthly_sales', 'salesOrders', [
    { $match: { status: { $in: ['confirmed', 'delivered'] } } },
    { $group: {
        _id: { tenantId: '$tenantId', month: { $dateToString: { format: '%Y-%m', date: '$orderDate' } } },
        orders: { $sum: 1 }, revenue: { $sum: '$totals.subtotal' }, tax: { $sum: '$totals.tax' }, cost: { $sum: '$totals.cost' },
    } },
    { $project: { _id: 0, tenantId: '$_id.tenantId', month: '$_id.month', orders: 1, revenue: 1, tax: 1, cost: 1,
                  grossProfit: { $subtract: ['$revenue', '$cost'] } } },
]);

view('vw_trial_balance', 'journalEntries', [
    { $match: { status: 'posted' } },
    { $unwind: '$lines' },
    { $group: { _id: { tenantId: '$tenantId', accountId: '$lines.accountId' },
                code: { $first: '$lines.accountCode' }, name: { $first: '$lines.accountName' },
                debit: { $sum: '$lines.debit' }, credit: { $sum: '$lines.credit' } } },
    { $project: { _id: 0, tenantId: '$_id.tenantId', accountId: '$_id.accountId', code: 1, name: 1, debit: 1, credit: 1,
                  balance: { $subtract: ['$debit', '$credit'] } } },
]);

view('vw_employee_overview', 'employees', [
    { $lookup: { from: 'departments', localField: 'departmentId', foreignField: '_id', as: 'dept' } },
    { $lookup: { from: 'employees', localField: 'managerId', foreignField: '_id', as: 'mgr' } },
    { $project: {
        tenantId: 1, code: 1, name: { $concat: ['$firstName', ' ', '$lastName'] }, email: 1, designation: 1, status: 1,
        hireDate: 1, department: { $first: '$dept.name' },
        manager: { $first: { $map: { input: '$mgr', as: 'm', in: { $concat: ['$$m.firstName', ' ', '$$m.lastName'] } } } },
        monthlyGross: { $add: ['$salary.basic', '$salary.allowances'] },
    } },
]);

print(`Done: ${db.getCollectionInfos({ type: 'collection' }).length} collections, ${db.getCollectionInfos({ type: 'view' }).length} views.`);
