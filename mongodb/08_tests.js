// =============================================================================
// EnterpriseHub — 08_tests.js
// Automated test suite (PASS/FAIL) for the MongoDB design.
//   A. valid documents are accepted (baseline for every negative test)
//   B. missing required fields are rejected            (validator, code 121)
//   C. invalid types / ranges / enums / formats          (validator, code 121)
//   D. business rules enforced by $expr                  (validator, code 121)
//   E. duplicates rejected by unique indexes             (code 11000)
//   F. concurrency & transactions (no oversell, atomic rollback)
//   G. tenant isolation
//   H. consistency of the seeded data (stock, ledger, invoices, POs)
//   I. performance & index design (plans use indexes, ESR, TTL, tenant prefix)
//
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/08_tests.js
// Writes only into a throw-away test tenant, removed at the end. Exit code 1 on failure.
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');
const TT = new ObjectId();                       // throw-away test tenant
const OTHER = new ObjectId();                    // a second test tenant
const NIMBUS = db.tenants.findOne({ slug: 'nimbus' })._id;
const INDUS = db.tenants.findOne({ slug: 'indus' })._id;
const DAY = 86400000;
const N = (s) => NumberDecimal(s);
let pass = 0, fail = 0, section = '';
const failures = [];

function test(name, fn) {
    try {
        const r = fn();
        if (r === false) throw new Error('assertion returned false');
        pass++; print(`  ✓ ${name}`);
    } catch (e) {
        fail++; failures.push(`${section} — ${name}: ${e.message}`); print(`  ✗ ${name}\n      → ${e.message}`);
    }
}
function group(title) { section = title; print(`\n${title}`); }
function expectCode(code, fn) {
    try { fn(); } catch (e) {
        const c = e.code ?? e.writeErrors?.[0]?.code ?? e.result?.writeErrors?.[0]?.code;
        if (c === code) return true;
        throw new Error(`expected error ${code}, got ${c}: ${e.message}`);
    }
    throw new Error(`expected error ${code}, but the write was ACCEPTED`);
}
const rejects = (coll, doc) => expectCode(121, () => db.getCollection(coll).insertOne(doc));
const duplicate = (fn) => expectCode(11000, fn);
const accepts = (coll, doc) => { db.getCollection(coll).insertOne(doc); return true; };
const without = (o, ...keys) => { const c = { ...o }; keys.forEach((k) => delete c[k]); return c; };
const assertEq = (a, b, msg) => { if (EJSON.stringify(a) !== EJSON.stringify(b)) throw new Error(`${msg || 'not equal'}: ${EJSON.stringify(a)} ≠ ${EJSON.stringify(b)}`); return true; };

// ---------------------------------------------------------------- factories
const acct = { a: new ObjectId(), b: new ObjectId() };
const wh = { a: new ObjectId(), b: new ObjectId() };
const F = {
    customer: () => ({ tenantId: TT, code: `C-${Math.floor(Math.random() * 1e6)}`, name: 'Test Customer', email: null, phone: null, address: null,
                       taxNumber: null, creditLimit: N('1000.00'), isActive: true, createdAt: new Date() }),
    product: () => ({ tenantId: TT, sku: `T-${Math.floor(Math.random() * 1e9)}`, barcode: null, name: 'Test Product', description: null, categoryId: null,
                      unit: 'pcs', salePrice: N('100.00'), avgCost: N('60.0000'), reorderLevel: 5, isActive: true,
                      stock: [{ warehouseId: wh.a, qty: 10 }], totalQty: 10, createdAt: new Date() }),
    employee: () => ({ _id: new ObjectId(), tenantId: TT, code: `E-${Math.floor(Math.random() * 1e6)}`, firstName: 'Test', lastName: 'Employee',
                       email: `e${Math.floor(Math.random() * 1e9)}@test.test`, dateOfBirth: new Date('1990-01-01'), gender: 'female',
                       hireDate: new Date('2020-01-01'), terminationDate: null, departmentId: null, managerId: null, status: 'active',
                       employmentType: 'full_time', salary: { basic: N('100000.00'), allowances: N('0.00'), deductions: N('0.00') }, createdAt: new Date() }),
    journal: () => ({ tenantId: TT, number: `JE-T${Math.floor(Math.random() * 1e9)}`, date: new Date(), description: 'Test entry',
                      source: { type: 'manual', id: null, number: null }, status: 'posted',
                      lines: [{ accountId: acct.a, debit: N('500.00'), credit: N('0.00') }, { accountId: acct.b, debit: N('0.00'), credit: N('500.00') }],
                      totals: { debit: N('500.00'), credit: N('500.00') }, createdAt: new Date() }),
    movement: () => ({ tenantId: TT, productId: new ObjectId(), warehouseId: wh.a, type: 'sale', qty: 3, qtyChange: -3, unitCost: N('60.0000'), createdAt: new Date() }),
    attendance: () => ({ tenantId: TT, employeeId: new ObjectId(), date: new Date(Date.UTC(2026, 0, 5)), checkIn: '09:00', checkOut: '17:30', status: 'present', createdAt: new Date() }),
    leave: () => ({ tenantId: TT, employeeId: new ObjectId(), leaveTypeId: new ObjectId(), startDate: new Date('2026-03-01'), endDate: new Date('2026-03-03'),
                    days: 3, status: 'pending', createdAt: new Date() }),
    order: () => ({ tenantId: TT, number: `SO-T${Math.floor(Math.random() * 1e9)}`, customer: { _id: new ObjectId(), name: 'X' }, warehouseId: wh.a,
                    orderDate: new Date(), taxRate: 17, status: 'draft',
                    items: [{ productId: new ObjectId(), qty: 2, unitPrice: N('100.00'), discountPct: 0, lineTotal: N('200.00') }],
                    totals: { subtotal: N('200.00'), tax: N('34.00'), total: N('234.00') }, invoice: null, createdAt: new Date() }),
    supplierInvoice: () => ({ tenantId: TT, purchaseOrderId: new ObjectId(), supplier: { _id: new ObjectId(), name: 'S' }, invoiceNumber: `SI-${Math.floor(Math.random() * 1e9)}`,
                              date: new Date('2026-01-01'), dueDate: new Date('2026-01-31'), subtotal: N('1000.00'), tax: N('160.00'), total: N('1160.00'),
                              amountPaid: N('0.00'), balance: N('1160.00'), status: 'open', payments: [], createdAt: new Date() }),
    transfer: () => ({ tenantId: TT, number: `TR-T${Math.floor(Math.random() * 1e9)}`, fromWarehouseId: wh.a, toWarehouseId: wh.b, date: new Date(), status: 'draft',
                       items: [{ productId: new ObjectId(), qty: 1 }], createdAt: new Date() }),
};

// ============================================================================ A
group('A. Valid documents are accepted');
for (const [coll, f] of [['customers', F.customer], ['products', F.product], ['employees', F.employee], ['journalEntries', F.journal],
    ['stockMovements', F.movement], ['attendance', F.attendance], ['leaveRequests', F.leave], ['salesOrders', F.order],
    ['supplierInvoices', F.supplierInvoice], ['stockTransfers', F.transfer]]) {
    test(`valid ${coll} document inserted`, () => accepts(coll, f()));
}
test('stock-in movement with positive qtyChange accepted', () => accepts('stockMovements', { ...F.movement(), type: 'purchase_receipt', qtyChange: 3 }));
test('confirmed order with consistent invoice accepted', () => accepts('salesOrders', { ...F.order(), status: 'confirmed',
    invoice: { number: `INV-T${Math.random()}`.slice(0, 20), date: new Date('2026-01-01'), dueDate: new Date('2026-01-31'), total: N('234.00'), amountPaid: N('34.00'), balance: N('200.00'), status: 'issued', payments: [] } }));

// ============================================================================ B
group('B. Missing required fields are rejected');
test('customer without name', () => rejects('customers', without(F.customer(), 'name')));
test('customer without tenantId (every tenant document needs its owner)', () => rejects('customers', without(F.customer(), 'tenantId')));
test('product without sku', () => rejects('products', without(F.product(), 'sku')));
test('product without salePrice', () => rejects('products', without(F.product(), 'salePrice')));
test('employee without salary', () => rejects('employees', without(F.employee(), 'salary')));
test('employee salary without basic', () => rejects('employees', { ...F.employee(), salary: { allowances: N('0'), deductions: N('0') } }));
test('journal entry without lines', () => rejects('journalEntries', without(F.journal(), 'lines')));
test('journal line without accountId', () => rejects('journalEntries', { ...F.journal(), lines: [{ debit: N('500.00'), credit: N('0.00') }, F.journal().lines[1]] }));
test('sales order without items', () => rejects('salesOrders', without(F.order(), 'items')));
test('stock movement without createdAt', () => rejects('stockMovements', without(F.movement(), 'createdAt')));
test('leave request without endDate', () => rejects('leaveRequests', without(F.leave(), 'endDate')));
test('tenant without settings', () => rejects('tenants', { name: 'X', slug: 'x-test-co', email: 'x@x.test', status: 'pending', subscription: {}, createdAt: new Date() }));

// ============================================================================ C
group('C. Invalid types, ranges, enums and formats are rejected');
test('price stored as string', () => rejects('products', { ...F.product(), salePrice: '100.00' }));
test('price stored as double (money must be Decimal128)', () => rejects('products', { ...F.product(), salePrice: 100.0 }));
test('negative sale price', () => rejects('products', { ...F.product(), salePrice: N('-1.00') }));
test('negative stock quantity in a warehouse', () => rejects('products', { ...F.product(), stock: [{ warehouseId: wh.a, qty: -1 }] }));
test('zero-quantity order line', () => rejects('salesOrders', { ...F.order(), items: [{ ...F.order().items[0], qty: 0 }] }));
test('discount above 100%', () => rejects('salesOrders', { ...F.order(), items: [{ ...F.order().items[0], discountPct: 150 }] }));
test('unknown order status "shipped"', () => rejects('salesOrders', { ...F.order(), status: 'shipped' }));
test('unknown movement type', () => rejects('stockMovements', { ...F.movement(), type: 'theft' }));
test('invalid email format', () => rejects('employees', { ...F.employee(), email: 'not-an-email' }));
test('invalid gender enum', () => rejects('employees', { ...F.employee(), gender: 'x' }));
test('tenantId not an ObjectId', () => rejects('customers', { ...F.customer(), tenantId: 'nimbus' }));
test('performance rating 6 (allowed 1–5)', () => rejects('performanceReviews', { tenantId: TT, employeeId: new ObjectId(), reviewerId: new ObjectId(),
    period: { start: new Date('2025-01-01'), end: new Date('2025-12-31') }, rating: 6, status: 'draft' }));
test('tenant slug with uppercase/space', () => rejects('tenants', { name: 'X', slug: 'Bad Slug', email: 'x@x.test', status: 'pending', createdAt: new Date(),
    settings: { currency: 'PKR', salesTaxRate: 0, payrollTaxRate: 0, workingDaysPerMonth: 26, leaveTypes: [] },
    subscription: { planId: new ObjectId(), planCode: 'free', priceMonthly: N('0'), limits: {}, startDate: new Date() } }));
test('counter key in wrong format', () => rejects('counters', { _id: 'SO', seq: 1 }));
test('payroll month 13', () => rejects('payrollRuns', { tenantId: TT, period: { year: 2026, month: 13 }, status: 'draft', payslips: [],
    totals: { gross: N('0'), deductions: N('0'), net: N('0') } }));
test('validator also guards UPDATES: $set salePrice to a string', () =>
    expectCode(121, () => db.products.updateOne({ tenantId: TT }, { $set: { salePrice: 'free' } })));

// ============================================================================ D
group('D. Business rules enforced by $expr in the validator');
test('unbalanced journal entry (Σdebit ≠ Σcredit)', () => rejects('journalEntries', { ...F.journal(),
    lines: [{ accountId: acct.a, debit: N('500.00'), credit: N('0') }, { accountId: acct.b, debit: N('0'), credit: N('499.99') }] }));
test('journal totals that disagree with the lines', () => rejects('journalEntries', { ...F.journal(), totals: { debit: N('600.00'), credit: N('600.00') } }));
test('journal line with both debit and credit', () => rejects('journalEntries', { ...F.journal(),
    lines: [{ accountId: acct.a, debit: N('500.00'), credit: N('500.00') }, { accountId: acct.b, debit: N('500.00'), credit: N('500.00') }], totals: { debit: N('1000.00'), credit: N('1000.00') } }));
test('journal entry with a single line', () => rejects('journalEntries', { ...F.journal(), lines: [{ accountId: acct.a, debit: N('0'), credit: N('0') }] }));
test('sale movement with positive qtyChange (sign must match type)', () => rejects('stockMovements', { ...F.movement(), qtyChange: 3 }));
test('receipt movement with qtyChange ≠ qty', () => rejects('stockMovements', { ...F.movement(), type: 'purchase_receipt', qtyChange: 2 }));
test('attendance check-out before check-in', () => rejects('attendance', { ...F.attendance(), checkIn: '17:00', checkOut: '09:00' }));
test('leave ending before it starts', () => rejects('leaveRequests', { ...F.leave(), endDate: new Date('2026-02-01') }));
test('employee born after being hired', () => rejects('employees', { ...F.employee(), dateOfBirth: new Date('2021-01-01') }));
test('employee terminated before hire date', () => rejects('employees', { ...F.employee(), terminationDate: new Date('2019-01-01') }));
test('employee as their own manager', () => { const e = F.employee(); return rejects('employees', { ...e, managerId: e._id }); });
test('stock transfer to the same warehouse', () => rejects('stockTransfers', { ...F.transfer(), toWarehouseId: wh.a }));
test('supplier invoice where total ≠ subtotal + tax', () => rejects('supplierInvoices', { ...F.supplierInvoice(), total: N('1200.00'), balance: N('1200.00') }));
test('supplier invoice balance ≠ total − paid', () => rejects('supplierInvoices', { ...F.supplierInvoice(), amountPaid: N('100.00') }));
test('customer invoice balance ≠ total − paid', () => rejects('salesOrders', { ...F.order(), status: 'confirmed',
    invoice: { number: 'INV-TX', date: new Date('2026-01-01'), dueDate: new Date('2026-01-31'), total: N('234.00'), amountPaid: N('34.00'), balance: N('234.00'), status: 'issued', payments: [] } }));
test('invoice due before it was issued', () => rejects('salesOrders', { ...F.order(), status: 'confirmed',
    invoice: { number: 'INV-TY', date: new Date('2026-01-31'), dueDate: new Date('2026-01-01'), total: N('234.00'), amountPaid: N('0'), balance: N('234.00'), status: 'issued', payments: [] } }));
test('purchase order expected before it was ordered', () => rejects('purchaseOrders', { tenantId: TT, number: 'PO-TX', supplier: { _id: new ObjectId(), name: 'S' },
    warehouseId: wh.a, orderDate: new Date('2026-02-01'), expectedDate: new Date('2026-01-01'), taxRate: 0, status: 'draft',
    items: [{ productId: new ObjectId(), qtyOrdered: 1, qtyReceived: 0, unitCost: N('1'), lineTotal: N('1') }], totals: { subtotal: N('1'), tax: N('0'), total: N('1') } }));

// ============================================================================ E
group('E. Duplicates are rejected by unique indexes');
const p1 = F.product(); db.products.insertOne(p1);
test('same SKU twice in one company', () => duplicate(() => db.products.insertOne({ ...F.product(), sku: p1.sku })));
test('same SKU in a DIFFERENT company is allowed (tenant-scoped uniqueness)', () => accepts('products', { ...F.product(), tenantId: OTHER, sku: p1.sku }));
test('same barcode twice in one company', () => { db.products.insertOne({ ...F.product(), barcode: 'BC-TEST-1' });
    return duplicate(() => db.products.insertOne({ ...F.product(), barcode: 'BC-TEST-1' })); });
test('many products WITHOUT barcode allowed (partial unique index ignores null)', () => accepts('products', F.product()) && accepts('products', F.product()));
test('duplicate user email within a company', () => {
    const u = { tenantId: TT, name: 'U', email: 'dup@test.test', passwordHash: 'x'.repeat(60), status: 'active', roleIds: [], isOwner: false, createdAt: new Date() };
    db.users.insertOne(u); return duplicate(() => db.users.insertOne({ ...u, _id: new ObjectId() }));
});
test('duplicate company slug', () => duplicate(() => db.tenants.insertOne({ ...db.tenants.findOne({ slug: 'nimbus' }), _id: new ObjectId() })));
test('duplicate sales order number', () => { const o = F.order(); db.salesOrders.insertOne(o); return duplicate(() => db.salesOrders.insertOne({ ...o, _id: new ObjectId() })); });
test('duplicate invoice number in one company', () => {
    const inv = (n) => ({ ...F.order(), status: 'confirmed', invoice: { number: n, date: new Date('2026-01-01'), dueDate: new Date('2026-01-31'), total: N('234.00'), amountPaid: N('0'), balance: N('234.00'), status: 'issued', payments: [] } });
    db.salesOrders.insertOne(inv('INV-DUP')); return duplicate(() => db.salesOrders.insertOne(inv('INV-DUP')));
});
test('two attendance records for one employee on one day', () => { const a = F.attendance(); db.attendance.insertOne(a);
    return duplicate(() => db.attendance.insertOne({ ...a, _id: new ObjectId(), status: 'late' })); });
test('two payroll runs for the same month', () => {
    const r = { tenantId: TT, period: { year: 2026, month: 1 }, status: 'draft', payslips: [], totals: { gross: N('0'), deductions: N('0'), net: N('0') } };
    db.payrollRuns.insertOne(r); return duplicate(() => db.payrollRuns.insertOne({ ...r, _id: new ObjectId() }));
});
test('same supplier invoice number twice for one supplier', () => { const s = F.supplierInvoice(); db.supplierInvoices.insertOne(s);
    return duplicate(() => db.supplierInvoices.insertOne({ ...s, _id: new ObjectId() })); });
test('two accounts with the same system key in one company', () => {
    const a = { tenantId: TT, code: '9001', name: 'A', type: 'asset', isGroup: false, systemKey: 'TEST_KEY', isActive: true };
    db.accounts.insertOne(a); return duplicate(() => db.accounts.insertOne({ ...a, _id: new ObjectId(), code: '9002' }));
});
test('one user account per employee (1:1)', () => {
    const e = new ObjectId(); const u = (m) => ({ tenantId: TT, name: 'U', email: m, passwordHash: 'x'.repeat(60), status: 'active', roleIds: [], isOwner: false, employeeId: e });
    db.users.insertOne(u('one@test.test')); return duplicate(() => db.users.insertOne(u('two@test.test')));
});

// ============================================================================ F
group('F. Concurrency and transactions');
const stockProduct = { _id: new ObjectId(), ...F.product(), sku: 'T-CONC', stock: [{ warehouseId: wh.a, qty: 5 }], totalQty: 5 };
db.products.insertOne(stockProduct);
const sell = (q) => db.products.updateOne({ _id: stockProduct._id, stock: { $elemMatch: { warehouseId: wh.a, qty: { $gte: q } } } },
    { $inc: { 'stock.$.qty': -q, totalQty: -q } }).modifiedCount;
test('first sale of 4 (stock 5) succeeds', () => sell(4) === 1);
test('second sale of 4 (stock 1) is refused by the conditional update — no oversell', () => sell(4) === 0);
test('stock is 1, never negative', () => assertEq(db.products.findOne({ _id: stockProduct._id }).stock[0].qty, 1));
test('a direct $inc below zero is blocked by the validator', () => expectCode(121, () => db.products.updateOne({ _id: stockProduct._id }, { $inc: { 'stock.0.qty': -5 } })));
test('aborted transaction leaves no partial writes', () => {
    const s = db.getMongo().startSession(); const sdb = s.getDatabase('enterprisehub');
    s.startTransaction();
    sdb.products.updateOne({ _id: stockProduct._id }, { $inc: { 'stock.0.qty': 1, totalQty: 1 } });
    sdb.stockMovements.insertOne({ ...F.movement(), productId: stockProduct._id, type: 'adjustment_in', qty: 1, qtyChange: 1, notes: 'tx-test' });
    s.abortTransaction(); s.endSession();
    return assertEq(db.products.findOne({ _id: stockProduct._id }).stock[0].qty, 1, 'stock') && assertEq(db.stockMovements.countDocuments({ notes: 'tx-test' }), 0, 'movements');
});
test('a validation error inside a transaction rolls back the earlier writes', () => {
    const s = db.getMongo().startSession(); const sdb = s.getDatabase('enterprisehub');
    s.startTransaction();
    let failed = false;
    try {
        sdb.stockMovements.insertOne({ ...F.movement(), productId: stockProduct._id, notes: 'tx-test-2' });
        sdb.journalEntries.insertOne({ ...F.journal(), totals: { debit: N('1'), credit: N('1') } });     // invalid → throws
        s.commitTransaction();
    } catch (e) { failed = true; s.abortTransaction(); } finally { s.endSession(); }
    return failed && assertEq(db.stockMovements.countDocuments({ notes: 'tx-test-2' }), 0);
});
test('write conflict: two transactions updating the same document — second one fails', () => {
    const s1 = db.getMongo().startSession(), s2 = db.getMongo().startSession();
    s1.startTransaction(); s2.startTransaction();
    s1.getDatabase('enterprisehub').products.updateOne({ _id: stockProduct._id }, { $set: { name: 'T1' } });
    let conflict = false;
    try { s2.getDatabase('enterprisehub').products.updateOne({ _id: stockProduct._id }, { $set: { name: 'T2' } }); }
    catch (e) { conflict = e.code === 112 || (e.errorLabels || []).includes('TransientTransactionError'); }
    s1.commitTransaction(); try { s2.abortTransaction(); } catch (e) { /* already aborted */ }
    s1.endSession(); s2.endSession();
    return conflict && db.products.findOne({ _id: stockProduct._id }).name === 'T1';
});
test('document numbers from the counter are unique under 200 rapid increments', () => {
    const key = `${TT.toHexString()}:TEST`;
    const seen = new Set();
    for (let i = 0; i < 200; i++) seen.add(db.counters.findOneAndUpdate({ _id: key }, { $inc: { seq: 1 } }, { upsert: true, returnDocument: 'after' }).seq);
    db.counters.deleteOne({ _id: key });
    return assertEq(seen.size, 200);
});

// ============================================================================ G
group('G. Tenant isolation');
const nimbusOrder = db.salesOrders.findOne({ tenantId: NIMBUS });
test('a Nimbus order is invisible to an Indus-scoped query (even by _id)', () => assertEq(db.salesOrders.countDocuments({ _id: nimbusOrder._id, tenantId: INDUS }), 0));
test('an Indus-scoped update cannot modify Nimbus data', () => assertEq(db.salesOrders.updateOne({ _id: nimbusOrder._id, tenantId: INDUS }, { $set: { notes: 'hacked' } }).matchedCount, 0));
test('an Indus-scoped delete cannot remove Nimbus data', () => assertEq(db.customers.deleteOne({ tenantId: INDUS, _id: db.customers.findOne({ tenantId: NIMBUS })._id }).deletedCount, 0));
test('no Nimbus order references an Indus customer', () => {
    const indusCustomers = db.customers.distinct('_id', { tenantId: INDUS });
    return assertEq(db.salesOrders.countDocuments({ tenantId: NIMBUS, 'customer._id': { $in: indusCustomers } }), 0);
});
test('every journal line references an account of the same company', () => {
    const bad = db.journalEntries.aggregate([{ $match: { tenantId: { $in: [NIMBUS, INDUS] } } }, { $unwind: '$lines' },
        { $lookup: { from: 'accounts', localField: 'lines.accountId', foreignField: '_id', as: 'a' } },
        { $match: { $expr: { $ne: [{ $first: '$a.tenantId' }, '$tenantId'] } } }, { $count: 'n' }]).toArray();
    return assertEq(bad.length ? bad[0].n : 0, 0);
});
test('every product stock row points to a warehouse of the same company', () => {
    const bad = db.products.aggregate([{ $unwind: '$stock' }, { $match: { tenantId: { $in: [NIMBUS, INDUS] } } },
        { $lookup: { from: 'warehouses', localField: 'stock.warehouseId', foreignField: '_id', as: 'w' } },
        { $match: { $expr: { $ne: [{ $first: '$w.tenantId' }, '$tenantId'] } } }, { $count: 'n' }]).toArray();
    return assertEq(bad.length ? bad[0].n : 0, 0);
});

// ============================================================================ H
group('H. Consistency of the seeded data');
const REAL = { tenantId: { $in: [NIMBUS, INDUS] } };
test('product stock equals the sum of its stock movements (per warehouse)', () => {
    const mv = {}; db.stockMovements.aggregate([{ $match: REAL }, { $group: { _id: { p: '$productId', w: '$warehouseId' }, q: { $sum: '$qtyChange' } } }])
        .forEach((r) => { mv[`${r._id.p}:${r._id.w}`] = r.q; });
    let bad = 0; db.products.find(REAL).forEach((p) => p.stock.forEach((s) => { if ((mv[`${p._id}:${s.warehouseId}`] || 0) !== s.qty) bad++; }));
    return assertEq(bad, 0, 'mismatched stock rows');
});
test('product totalQty equals the sum of its warehouse rows', () => assertEq(db.products.countDocuments({ ...REAL, $expr: { $ne: ['$totalQty', { $sum: '$stock.qty' }] } }), 0));
test('trial balance: total debits = total credits for every company', () => {
    db.vw_trial_balance.aggregate([{ $match: REAL }, { $group: { _id: '$tenantId', d: { $sum: '$debit' }, c: { $sum: '$credit' } } }])
        .forEach((r) => assertEq(r.d.toString(), r.c.toString(), 'trial balance'));
    return true;
});
test('invoice amountPaid equals the sum of its payments', () => assertEq(db.salesOrders.countDocuments({ ...REAL, invoice: { $type: 'object' },
    $expr: { $ne: ['$invoice.amountPaid', { $sum: '$invoice.payments.amount' }] } }), 0));
test('every confirmed/delivered order has an invoice; drafts and cancelled have none', () =>
    assertEq(db.salesOrders.countDocuments({ ...REAL, $or: [{ status: { $in: ['confirmed', 'delivered'] }, invoice: null }, { status: { $in: ['draft', 'cancelled'] }, invoice: { $ne: null } }] }), 0));
test('PO qtyReceived equals the quantities on its goods receipts', () => {
    let bad = 0;
    db.purchaseOrders.find(REAL).forEach((po) => po.items.forEach((it) => {
        const rec = po.receipts.reduce((s, r) => s + r.lines.filter((l) => l.productId.equals(it.productId)).reduce((a, l) => a + l.qty, 0), 0);
        if (rec !== it.qtyReceived) bad++;
    }));
    return assertEq(bad, 0);
});
test('every sale journal entry points to an existing sales order', () => {
    const ids = db.journalEntries.distinct('source.id', { ...REAL, 'source.type': 'sale' });
    return assertEq(db.salesOrders.countDocuments({ _id: { $in: ids } }), ids.length);
});
test('Accounts Receivable ledger balance equals open invoice balances', () => {
    for (const t of [NIMBUS, INDUS]) {
        const ar = db.accounts.findOne({ tenantId: t, systemKey: 'AR' })._id;
        const led = db.journalEntries.aggregate([{ $match: { tenantId: t, status: 'posted' } }, { $unwind: '$lines' }, { $match: { 'lines.accountId': ar } },
            { $group: { _id: null, b: { $sum: { $subtract: ['$lines.debit', '$lines.credit'] } } } }]).toArray()[0].b;
        const inv = db.salesOrders.aggregate([{ $match: { tenantId: t, 'invoice.status': 'issued' } }, { $group: { _id: null, b: { $sum: '$invoice.balance' } } }]).toArray()[0].b;
        assertEq(led.toString(), inv.toString(), 'AR vs invoices');
    }
    return true;
});

// ============================================================================ I
group('I. Performance and index design');
const plan = (ex) => { let p = ex.queryPlanner.winningPlan; p = p.queryPlan || p; const s = []; while (p) { s.push(p.stage); p = p.inputStage || (p.inputStages && p.inputStages[0]); } return s; };
const cust = db.salesOrders.findOne({ tenantId: NIMBUS }).customer._id;
const hot = [
    ['order list by status/date', () => db.salesOrders.find({ tenantId: NIMBUS, status: 'confirmed' }).sort({ orderDate: -1 }).limit(20)],
    ['customer statement', () => db.salesOrders.find({ tenantId: NIMBUS, 'customer._id': cust }).sort({ orderDate: -1 })],
    ['product stock card', () => db.stockMovements.find({ tenantId: NIMBUS, productId: db.products.findOne({ tenantId: NIMBUS })._id }).sort({ createdAt: -1 })],
    ['account ledger', () => db.journalEntries.find({ tenantId: NIMBUS, 'lines.accountId': db.accounts.findOne({ tenantId: NIMBUS, systemKey: 'RENT' })._id }).sort({ date: 1 })],
    ['login by email', () => db.users.find({ tenantId: NIMBUS, email: 'admin@nimbus.test' })],
    ['product by SKU', () => db.products.find({ tenantId: NIMBUS, sku: 'NE-1024' })],
];
for (const [name, q] of hot) {
    test(`${name}: uses an index, no COLLSCAN, no in-memory SORT`, () => { const s = plan(q().explain('queryPlanner'));
        if (s.includes('COLLSCAN') || s.includes('SORT')) throw new Error(s.join('>')); return true; });
}
test('order list examines no more documents than it returns (ESR index)', () => {
    const s = db.salesOrders.find({ tenantId: NIMBUS, status: 'confirmed', orderDate: { $gte: new Date(Date.now() - 60 * DAY) } }).sort({ orderDate: -1 }).limit(20).explain('executionStats').executionStats;
    return assertEq(s.totalDocsExamined, s.nReturned);
});
test('order list returns in under 50 ms', () => { const t = Date.now(); db.salesOrders.find({ tenantId: NIMBUS, status: 'confirmed' }).sort({ orderDate: -1 }).limit(20).toArray();
    const ms = Date.now() - t; if (ms >= 50) throw new Error(`${ms} ms`); return true; });
test('dashboard monthly-sales aggregation over 12 months in under 1.5 s', () => { const t = Date.now();
    db.salesOrders.aggregate([{ $match: { tenantId: NIMBUS, status: { $in: ['confirmed', 'delivered'] }, orderDate: { $gte: new Date(Date.now() - 365 * DAY) } } },
        { $group: { _id: { $dateTrunc: { date: '$orderDate', unit: 'month' } }, r: { $sum: '$totals.subtotal' } } }]).toArray();
    const ms = Date.now() - t; if (ms >= 1500) throw new Error(`${ms} ms`); return true; });
test('every index on a tenant collection starts with tenantId (except TTL/text/global)', () => {
    const tenantColls = ['roles', 'users', 'departments', 'employees', 'attendance', 'leaveRequests', 'payrollRuns', 'performanceReviews', 'categories',
        'warehouses', 'products', 'stockMovements', 'stockTransfers', 'customers', 'salesOrders', 'suppliers', 'purchaseRequests', 'purchaseOrders',
        'supplierInvoices', 'accounts', 'journalEntries'];
    const bad = [];
    tenantColls.forEach((c) => db.getCollection(c).getIndexes().forEach((ix) => {
        const first = Object.keys(ix.key)[0];
        if (ix.name !== '_id_' && !ix.textIndexVersion && first !== 'tenantId') bad.push(`${c}.${ix.name}`);
    }));
    if (bad.length) throw new Error(bad.join(', ')); return true;
});
test('TTL indexes expire login attempts (15 min) and password-reset tokens', () => {
    const la = db.loginAttempts.getIndexes().find((i) => i.expireAfterSeconds !== undefined);
    const pr = db.passwordResets.getIndexes().find((i) => i.expireAfterSeconds !== undefined);
    return assertEq(la.expireAfterSeconds, 900, 'loginAttempts TTL') && !!pr;
});
test('validators are strict with action "error" on every collection', () => {
    const lax = db.getCollectionInfos({ type: 'collection' }).filter((c) => !c.name.startsWith('system.') && !['perfResults', 'rpt_daily_sales'].includes(c.name))
        .filter((c) => !c.options.validator || c.options.validationLevel !== 'strict' || c.options.validationAction !== 'error').map((c) => c.name);
    if (lax.length) throw new Error(lax.join(', ')); return true;
});

// ------------------------------------------------------------------ cleanup
db.getCollectionInfos({ type: 'collection' }).forEach((c) => {
    if (!c.name.startsWith('system.')) db.getCollection(c.name).deleteMany({ tenantId: { $in: [TT, OTHER] } });
});
print(`\n${pass + fail} tests: ${pass} passed, ${fail} failed.`);
if (fail) { print('\nFailures:'); failures.forEach((f) => print(`  - ${f}`)); quit(1); }
