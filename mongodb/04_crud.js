// =============================================================================
// EnterpriseHub — 04_crud.js
// CRUD operations as the application performs them, for ONE tenant.
// Covers: insertOne/insertMany, find (filter, projection, sort, paging),
// updateOne ($set, $inc, $push, $pull, arrayFilters), upserts,
// findOneAndUpdate (document numbers), soft and hard deletes with reference
// checks, and multi-document ACID transactions (sales order confirmation,
// customer payment) including a rollback.
//
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/04_crud.js
// Re-runnable: removes its own demo documents (SKU DEMO-*, customer C-DEMO) first.
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');

// The application never takes tenantId from the client: it comes from the
// server-side session. Here we "log in" as the Nimbus company admin.
const tenant = db.tenants.findOne({ slug: 'nimbus' });
const T = tenant._id;
const actor = db.users.findOne({ tenantId: T, email: 'admin@nimbus.test' });
const acc = Object.fromEntries(db.accounts.find({ tenantId: T, systemKey: { $ne: null } }).toArray().map((a) => [a.systemKey, a]));
const mainWh = db.warehouses.findOne({ tenantId: T, code: 'MAIN' });

const cents = (d) => Math.round(parseFloat(d.toString()) * 100);
const D = (c) => NumberDecimal((c / 100).toFixed(2));
const D4 = (c) => NumberDecimal((c / 100).toFixed(4));
const title = (s) => print(`\n=== ${s} ${'='.repeat(Math.max(0, 70 - s.length))}`);
const show = (label, v) => print(`  ${label}: ${typeof v === 'string' ? v : EJSON.stringify(v, { relaxed: true })}`);

/** next document number for this tenant — atomic, gap-free per counter */
function nextNumber(code, session) {
    const c = db.getCollection('counters');
    const opts = { upsert: true, returnDocument: 'after' };
    const r = session
        ? session.getDatabase('enterprisehub').counters.findOneAndUpdate({ _id: `${T.toHexString()}:${code}` }, { $inc: { seq: NumberInt(1) } }, opts)
        : c.findOneAndUpdate({ _id: `${T.toHexString()}:${code}` }, { $inc: { seq: NumberInt(1) } }, opts);
    return `${code}-${String(r.seq).padStart(6, '0')}`;
}

/** post a balanced two-line journal: stock value must always reach the ledger (Inventory = Σ qty × avgCost) */
function stockJournal(desc, type, productId, debitAcc, creditAcc, c) {
    const jl = (a, d, cr) => ({ accountId: a._id, accountCode: a.code, accountName: a.name, debit: D(d), credit: D(cr), memo: null });
    return db.journalEntries.insertOne({ tenantId: T, number: nextNumber('JE'), date: new Date(), description: desc,
        source: { type, id: productId, number: null }, status: 'posted', lines: [jl(debitAcc, c, 0), jl(creditAcc, 0, c)],
        totals: { debit: D(c), credit: D(c) }, party: null, createdBy: actor._id, postedAt: new Date(), createdAt: new Date() }).insertedId;
}

// ------------------------------------------------------------- clean up
const oldOrders = db.salesOrders.find({ tenantId: T, 'customer.code': 'C-DEMO' }, { _id: 1 }).toArray().map((o) => o._id);
const oldProducts = db.products.find({ tenantId: T, sku: /^DEMO-/ }, { _id: 1 }).toArray().map((p) => p._id);
db.stockMovements.deleteMany({ tenantId: T, productId: { $in: oldProducts } });
db.journalEntries.deleteMany({ tenantId: T, 'source.id': { $in: [...oldOrders, ...oldProducts] } });
db.salesOrders.deleteMany({ _id: { $in: oldOrders } });
db.products.deleteMany({ _id: { $in: oldProducts } });
db.customers.deleteMany({ tenantId: T, code: { $in: ['C-DEMO', 'C-TEMP'] } });

// ====================================================================== CREATE
title('CREATE — insertOne / insertMany');
const cust = {
    _id: new ObjectId(), tenantId: T, code: 'C-DEMO', name: 'Demo Retail (Pvt) Ltd', email: 'demo@retail.test', phone: '+92-300-1234567',
    address: { line: '12 Mall Road', city: 'Lahore', country: 'Pakistan' }, taxNumber: null,
    creditLimit: NumberDecimal('500000.00'), isActive: true, createdAt: new Date(),
};
show('customers.insertOne', db.customers.insertOne(cust).insertedId);

const cat = db.categories.findOne({ tenantId: T, path: 'Electronics/Phones' });
const demoProducts = [
    ['DEMO-PH1', 'Demo Phone X1', 85000, 61000, 40], ['DEMO-PH2', 'Demo Phone X2', 120000, 90000, 5], ['DEMO-CB1', 'Demo USB-C Cable', 1500, 600, 200],
].map(([sku, name, price, cost, qty]) => ({
    tenantId: T, sku, barcode: null, name, description: 'Created by 04_crud.js', categoryId: cat._id, unit: 'pcs',
    salePrice: D(price * 100), avgCost: D4(cost * 100), reorderLevel: 10, isActive: true,
    stock: [{ warehouseId: mainWh._id, qty }], totalQty: qty, createdAt: new Date(), updatedAt: new Date(),
}));
const ins = db.products.insertMany(demoProducts);
show('products.insertMany', Object.values(ins.insertedIds));
demoProducts.forEach((p, i) => { p._id = ins.insertedIds[i]; });   // mongosh does not mutate the input documents
db.stockMovements.insertMany(demoProducts.map((p) => ({ tenantId: T, productId: p._id, warehouseId: mainWh._id, type: 'opening',
    qty: p.totalQty, qtyChange: p.totalQty, unitCost: p.avgCost, reason: 'opening', ref: null, notes: null, createdBy: actor._id, createdAt: new Date() })));
show('opening stock journal (Inventory / Capital)', stockJournal('Opening stock — DEMO products', 'opening', demoProducts[0]._id,
    acc.INVENTORY, acc.CAPITAL, demoProducts.reduce((t, p) => t + p.totalQty * cents(p.avgCost), 0)));

// draft sales order — prices and names are SNAPSHOTS of the product at order time
const lines = [['DEMO-PH1', 3, 0], ['DEMO-CB1', 10, 10]];
let subtotal = 0;
const items = lines.map(([sku, qty, disc]) => {
    const p = db.products.findOne({ tenantId: T, sku });
    const lineTotal = Math.round(qty * cents(p.salePrice) * (100 - disc) / 100);
    subtotal += lineTotal;
    return { productId: p._id, sku, name: p.name, qty, unitPrice: p.salePrice, discountPct: NumberInt(disc), lineTotal: D(lineTotal), unitCost: null };
});
const tax = Math.round(subtotal * tenant.settings.salesTaxRate / 100);
const order = {
    _id: new ObjectId(), tenantId: T, number: nextNumber('SO'), customer: { _id: cust._id, code: cust.code, name: cust.name },
    warehouseId: mainWh._id, orderDate: new Date(), taxRate: tenant.settings.salesTaxRate, notes: null, status: 'draft', items,
    totals: { subtotal: D(subtotal), tax: D(tax), total: D(subtotal + tax), cost: D(0) }, invoice: null,
    createdBy: actor._id, confirmedBy: null, confirmedAt: null, createdAt: new Date(),
};
db.salesOrders.insertOne(order);
show('draft order', `${order.number}  subtotal ${D(subtotal)}  tax ${D(tax)}  total ${D(subtotal + tax)}`);

// ======================================================================== READ
title('READ — find with filter, projection, sort, pagination');
const page = 2, perPage = 5;
const q = { tenantId: T, isActive: true, 'address.city': 'Lahore' };
show('customers in Lahore (total)', db.customers.countDocuments(q));
db.customers.find(q, { _id: 0, code: 1, name: 1, creditLimit: 1 }).sort({ name: 1 }).skip((page - 1) * perPage).limit(perPage)
    .forEach((c) => show(`  page ${page}`, c));

show('findOne by business key', db.products.findOne({ tenantId: T, sku: 'DEMO-PH1' }, { _id: 0, sku: 1, name: 1, salePrice: 1, totalQty: 1 }));
show('products priced 50k–100k, in stock (count)', db.products.countDocuments({
    tenantId: T, salePrice: { $gte: NumberDecimal('50000'), $lte: NumberDecimal('100000') }, totalQty: { $gt: 0 } }));
show('array query: products stocked at MAIN with qty < 20', db.products.countDocuments({
    tenantId: T, stock: { $elemMatch: { warehouseId: mainWh._id, qty: { $lt: 20 } } } }));
show('embedded query: open invoices of this customer', db.salesOrders.countDocuments({
    tenantId: T, 'customer._id': cust._id, 'invoice.balance': { $gt: NumberDecimal('0') } }));

// ====================================================================== UPDATE
title('UPDATE — $set, $inc, $push, $pull, arrayFilters, upsert');
show('$set price & updatedAt', db.products.updateOne({ tenantId: T, sku: 'DEMO-PH2' },
    { $set: { salePrice: NumberDecimal('115000.00'), updatedAt: new Date() } }).modifiedCount);

const emp = db.employees.findOne({ tenantId: T, code: 'EMP-0010' });
const newBasic = cents(emp.salary.basic) + 1500000;
show('salary change ($set + $push history)', db.employees.updateOne({ _id: emp._id, tenantId: T }, {
    $set: { 'salary.basic': D(newBasic), updatedAt: new Date() },
    $push: { salaryHistory: { basic: D(newBasic), allowances: emp.salary.allowances, deductions: emp.salary.deductions,
                              effectiveFrom: new Date(), reason: 'Promotion (04_crud.js)', changedBy: actor._id } },
}).modifiedCount);
db.employees.updateOne({ _id: emp._id }, { $pull: { salaryHistory: { reason: 'Promotion (04_crud.js)' } }, $set: { salary: emp.salary } });   // undo: keep re-runs stable
show('$pull (undo the demo raise)', 'ok');

// arrayFilters: set a stock row for a second warehouse that does not exist yet → $push, then $inc via arrayFilters
const wh2 = db.warehouses.findOne({ tenantId: T, code: 'WH2' });
db.products.updateOne({ tenantId: T, sku: 'DEMO-CB1', 'stock.warehouseId': { $ne: wh2._id } }, { $push: { stock: { warehouseId: wh2._id, qty: 0 } } });
show('arrayFilters $inc stock at WH2 +25', db.products.updateOne({ tenantId: T, sku: 'DEMO-CB1' },
    { $inc: { 'stock.$[s].qty': 25, totalQty: 25 } }, { arrayFilters: [{ 's.warehouseId': wh2._id }] }).modifiedCount);
db.stockMovements.insertOne({ tenantId: T, productId: demoProducts[2]._id, warehouseId: wh2._id, type: 'adjustment_in', qty: 25, qtyChange: 25,
    unitCost: demoProducts[2].avgCost, reason: 'found', ref: null, notes: 'stock count', createdBy: actor._id, createdAt: new Date() });
stockJournal('Stock count gain — DEMO-CB1', 'stock_adjustment', demoProducts[2]._id, acc.INVENTORY, acc.INV_LOSS, 25 * cents(demoProducts[2].avgCost));

show('upsert counter (created on first use)', nextNumber('DEMO'));
db.counters.deleteOne({ _id: `${T.toHexString()}:DEMO` });

show('updateMany: deactivate customers without email', db.customers.updateMany({ tenantId: T, email: null }, { $set: { isActive: false } }).matchedCount);

// ============================================================== TRANSACTIONS
title('TRANSACTION — confirm sales order (stock + movements + invoice + journal)');
/**
 * Confirms a draft order atomically. Stock is decremented with a CONDITIONAL
 * update ($elemMatch qty >= requested): if any line lacks stock the whole
 * transaction aborts, so stock can never go negative even under concurrency.
 */
function confirmOrder(orderId) {
    const session = db.getMongo().startSession();
    const sdb = session.getDatabase('enterprisehub');
    try {
        session.startTransaction({ readConcern: { level: 'snapshot' }, writeConcern: { w: 'majority' } });
        const so = sdb.salesOrders.findOne({ _id: orderId, tenantId: T, status: 'draft' });
        if (!so) throw new Error('order not found or not a draft');
        let cost = 0;
        so.items.forEach((it, i) => {
            const p = sdb.products.findOne({ _id: it.productId, tenantId: T });
            const r = sdb.products.updateOne(
                { _id: it.productId, tenantId: T, stock: { $elemMatch: { warehouseId: so.warehouseId, qty: { $gte: it.qty } } } },
                { $inc: { 'stock.$.qty': -it.qty, totalQty: -it.qty }, $set: { updatedAt: new Date() } });
            if (r.modifiedCount !== 1) throw new Error(`insufficient stock for ${it.sku}`);
            const unitCost = cents(p.avgCost);
            cost += unitCost * it.qty;
            so.items[i].unitCost = D4(unitCost);
            sdb.stockMovements.insertOne({ tenantId: T, productId: it.productId, warehouseId: so.warehouseId, type: 'sale', qty: it.qty,
                qtyChange: -it.qty, unitCost: p.avgCost, reason: null, ref: { type: 'sales_order', id: so._id, number: so.number },
                notes: null, createdBy: actor._id, createdAt: new Date() });
        });
        const sub = cents(so.totals.subtotal), tx = cents(so.totals.tax), total = sub + tx;
        const invNo = nextNumber('INV', session);
        const jl = (a, d, c) => ({ accountId: a._id, accountCode: a.code, accountName: a.name, debit: D(d), credit: D(c), memo: null });
        const je = { tenantId: T, number: nextNumber('JE', session), date: new Date(), description: `Sales invoice ${invNo} — ${so.customer.name}`,
            source: { type: 'sale', id: so._id, number: invNo }, status: 'posted',
            lines: [jl(acc.AR, total, 0), jl(acc.SALES, 0, sub), jl(acc.TAX_PAYABLE, 0, tx), jl(acc.COGS, cost, 0), jl(acc.INVENTORY, 0, cost)].filter((l) => cents(l.debit) + cents(l.credit) > 0),
            totals: { debit: D(total + cost), credit: D(total + cost) }, party: so.customer.name, createdBy: actor._id, postedAt: new Date(), createdAt: new Date() };
        const jeId = sdb.journalEntries.insertOne(je).insertedId;
        const due = new Date(Date.now() + 30 * 86400000);
        sdb.salesOrders.updateOne({ _id: so._id, tenantId: T, status: 'draft' }, { $set: {
            status: 'confirmed', items: so.items, 'totals.cost': D(cost), confirmedBy: actor._id, confirmedAt: new Date(),
            invoice: { number: invNo, date: new Date(), dueDate: due, subtotal: so.totals.subtotal, tax: so.totals.tax, total: so.totals.total,
                       amountPaid: D(0), balance: so.totals.total, status: 'issued', journalEntryId: jeId, payments: [] } } });
        session.commitTransaction();
        return { ok: true, invoice: invNo, journal: je.number, cost: D(cost) };
    } catch (e) {
        session.abortTransaction();
        return { ok: false, error: e.message };
    } finally { session.endSession(); }
}

const before = db.products.findOne({ tenantId: T, sku: 'DEMO-PH1' }).stock[0].qty;
show('confirm', confirmOrder(order._id));
show('DEMO-PH1 stock before → after', `${before} → ${db.products.findOne({ tenantId: T, sku: 'DEMO-PH1' }).stock[0].qty}`);

title('TRANSACTION ROLLBACK — order exceeds stock');
const big = { ...order, _id: new ObjectId(), number: nextNumber('SO'), status: 'draft', invoice: null,
    items: [order.items[1], { ...order.items[0], productId: db.products.findOne({ tenantId: T, sku: 'DEMO-PH2' })._id, sku: 'DEMO-PH2', qty: 999 }] };
db.salesOrders.insertOne(big);
const cableBefore = db.products.findOne({ tenantId: T, sku: 'DEMO-CB1' }).stock[0].qty;
show('confirm', confirmOrder(big._id));
show('DEMO-CB1 stock unchanged (line 1 was rolled back)', `${cableBefore} → ${db.products.findOne({ tenantId: T, sku: 'DEMO-CB1' }).stock[0].qty}`);
show('order still draft', db.salesOrders.findOne({ _id: big._id }).status);

title('TRANSACTION — record customer payment');
function recordPayment(orderId, amountCents, method) {
    const session = db.getMongo().startSession();
    const sdb = session.getDatabase('enterprisehub');
    try {
        session.startTransaction();
        const so = sdb.salesOrders.findOne({ _id: orderId, tenantId: T, 'invoice.status': 'issued' });
        if (!so) throw new Error('invoice not found');
        const balance = cents(so.invoice.balance);
        if (amountCents <= 0 || amountCents > balance) throw new Error(`amount must be between 0.01 and ${D(balance)}`);
        const a = method === 'cash' ? acc.CASH : acc.BANK;
        const num = nextNumber('RCPT', session);
        const jeId = sdb.journalEntries.insertOne({ tenantId: T, number: nextNumber('JE', session), date: new Date(), description: `Receipt ${num} from ${so.customer.name}`,
            source: { type: 'customer_payment', id: so._id, number: num }, status: 'posted',
            lines: [{ accountId: a._id, accountCode: a.code, accountName: a.name, debit: D(amountCents), credit: D(0), memo: null },
                    { accountId: acc.AR._id, accountCode: acc.AR.code, accountName: acc.AR.name, debit: D(0), credit: D(amountCents), memo: null }],
            totals: { debit: D(amountCents), credit: D(amountCents) }, party: so.customer.name, createdBy: actor._id, postedAt: new Date(), createdAt: new Date() }).insertedId;
        // guard on the balance read inside the transaction (optimistic check)
        const r = sdb.salesOrders.updateOne({ _id: so._id, 'invoice.balance': so.invoice.balance }, {
            $push: { 'invoice.payments': { number: num, date: new Date(), amount: D(amountCents), method, reference: null, accountId: a._id, journalEntryId: jeId } },
            $set: { 'invoice.amountPaid': D(cents(so.invoice.amountPaid) + amountCents), 'invoice.balance': D(balance - amountCents) } });
        if (r.modifiedCount !== 1) throw new Error('invoice changed concurrently — retry');
        session.commitTransaction();
        return { ok: true, receipt: num, newBalance: D(balance - amountCents) };
    } catch (e) { session.abortTransaction(); return { ok: false, error: e.message }; } finally { session.endSession(); }
}
const total = cents(db.salesOrders.findOne({ _id: order._id }).invoice.total);
show('partial payment 100,000', recordPayment(order._id, 10000000, 'bank_transfer'));
show('overpayment rejected', recordPayment(order._id, total, 'cash'));
show('settle remaining', recordPayment(order._id, total - 10000000, 'cash'));
show('invoice now', db.salesOrders.findOne({ _id: order._id }, { _id: 0, 'invoice.number': 1, 'invoice.total': 1, 'invoice.amountPaid': 1, 'invoice.balance': 1 }).invoice);

// ====================================================================== DELETE
title('DELETE — reference checks, soft delete, hard delete');
function deleteCustomer(code) {
    const c = db.customers.findOne({ tenantId: T, code });
    const refs = db.salesOrders.countDocuments({ tenantId: T, 'customer._id': c._id });
    if (refs > 0) {   // referenced → keep history, deactivate instead (soft delete)
        db.customers.updateOne({ _id: c._id, tenantId: T }, { $set: { isActive: false, updatedAt: new Date() } });
        return `soft-deleted (${refs} orders reference it)`;
    }
    db.customers.deleteOne({ _id: c._id, tenantId: T });
    return 'hard-deleted';
}
db.customers.insertOne({ tenantId: T, code: 'C-TEMP', name: 'Temporary Customer', email: null, phone: null, address: null,
    taxNumber: null, creditLimit: NumberDecimal('0'), isActive: true, createdAt: new Date() });
show('C-DEMO', deleteCustomer('C-DEMO'));
show('C-TEMP', deleteCustomer('C-TEMP'));
show('draft order delete (drafts only)', db.salesOrders.deleteOne({ _id: big._id, tenantId: T, status: 'draft' }).deletedCount);
show('confirmed order delete refused', db.salesOrders.deleteOne({ _id: order._id, tenantId: T, status: 'draft' }).deletedCount);

title('TENANT ISOLATION — the same query from another tenant');
const indus = db.tenants.findOne({ slug: 'indus' })._id;
show('Indus sees Nimbus order by _id?', db.salesOrders.countDocuments({ _id: order._id, tenantId: indus }));
show('Indus update of Nimbus product', db.products.updateOne({ tenantId: indus, sku: 'DEMO-PH1' }, { $set: { salePrice: NumberDecimal('1') } }).matchedCount);
print('\n04_crud.js finished.');
