// =============================================================================
// EnterpriseHub — 07_performance.js
// Index performance study with explain('executionStats').
// For each experiment the index under test is DROPPED, the query is explained
// and timed, the index is RE-CREATED from its saved spec, and the query is
// explained and timed again. Extra experiments: ESR rule (wrong vs right key
// order), covered query, $text vs unanchored regex.
//
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/07_performance.js
// For bigger numbers seed first with:  EH_SCALE=5 mongosh … mongodb/03_seed.js
// Results are also stored in the perfResults collection (latest run).
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');
const T = db.tenants.findOne({ slug: 'nimbus' })._id;
const RUNS = 30;
const DAY = 86400000;
const now = new Date();

/** flatten the winning plan into "STAGE>STAGE>IXSCAN(name)" */
function planOf(explain) {
    let p = explain.queryPlanner.winningPlan;
    p = p.queryPlan || p;
    const parts = [];
    while (p) {
        parts.push(p.stage + (p.indexName ? `(${p.indexName})` : ''));
        p = p.inputStage || (p.inputStages && p.inputStages[0]);
    }
    return parts.join('>');
}
/** explain + median wall time over RUNS executions */
function measure(coll, run) {
    const ex = run(db.getCollection(coll)).explain('executionStats');
    const s = ex.executionStats;
    const times = [];
    for (let i = 0; i < RUNS; i++) { const t = performance.now(); run(db.getCollection(coll)).toArray(); times.push(performance.now() - t); }
    times.sort((a, b) => a - b);
    return { plan: planOf(ex), nReturned: s.nReturned, keysExamined: s.totalKeysExamined, docsExamined: s.totalDocsExamined,
             execMs: s.executionTimeMillis, medianMs: Number(times[Math.floor(RUNS / 2)].toFixed(2)) };
}
function savedSpec(coll, name) {
    const ix = db.getCollection(coll).getIndexes().find((i) => i.name === name);
    if (!ix) throw new Error(`index ${coll}.${name} not found — run 02_indexes.js first`);
    const { v, ns, ...spec } = ix;
    return spec;
}

const results = [];
function experiment(id, title, coll, indexName, run) {
    const spec = savedSpec(coll, indexName);
    const scan = measure(coll, (c) => run(c).hint({ $natural: 1 }));     // baseline: no index at all
    db.getCollection(coll).dropIndex(indexName);
    let before;
    try { before = measure(coll, run); } finally { db.runCommand({ createIndexes: coll, indexes: [spec] }); }
    const after = measure(coll, run);
    results.push({ id, title, coll, index: indexName, scan, before, after });
    print(`\n[${id}] ${title}\n     collection ${coll} (${db.getCollection(coll).estimatedDocumentCount()} docs), index ${indexName}`);
    print(`     COLLSCAN${''.padEnd(39)} keys ${String(scan.keysExamined).padStart(7)}  docs ${String(scan.docsExamined).padStart(7)}  returned ${scan.nReturned}  median ${scan.medianMs} ms`);
    print(`     BEFORE  ${before.plan.padEnd(46)} keys ${String(before.keysExamined).padStart(7)}  docs ${String(before.docsExamined).padStart(7)}  returned ${before.nReturned}  median ${before.medianMs} ms`);
    print(`     AFTER   ${after.plan.padEnd(46)} keys ${String(after.keysExamined).padStart(7)}  docs ${String(after.docsExamined).padStart(7)}  returned ${after.nReturned}  median ${after.medianMs} ms`);
}

print(`Index experiments — tenant Nimbus, median of ${RUNS} runs each`);

// ---------------------------------------------------------------- E1..E8
const since = new Date(now - 60 * DAY);
experiment('E1', 'Sales order list: status = confirmed, last 60 days, newest first, page of 20',
    'salesOrders', 'tenant_status_date',
    (c) => c.find({ tenantId: T, status: 'confirmed', orderDate: { $gte: since } }).sort({ orderDate: -1 }).limit(20));

const cust = db.salesOrders.findOne({ tenantId: T }, { 'customer._id': 1 }).customer._id;
experiment('E2', 'Customer statement: all orders of one customer, newest first',
    'salesOrders', 'tenant_customer_date',
    (c) => c.find({ tenantId: T, 'customer._id': cust }).sort({ orderDate: -1 }));

const rent = db.accounts.findOne({ tenantId: T, systemKey: 'RENT' })._id;
experiment('E3', 'General ledger of Rent Expense for the last 12 months (multikey on lines.accountId)',
    'journalEntries', 'tenant_account_date',
    (c) => c.find({ tenantId: T, 'lines.accountId': rent, date: { $gte: new Date(now - 365 * DAY) } }).sort({ date: 1 }));

const prod = db.products.findOne({ tenantId: T, sku: 'NE-1024' })._id;
experiment('E4', 'Stock card: movement history of one product, newest first',
    'stockMovements', 'tenant_product_created',
    (c) => c.find({ tenantId: T, productId: prod }).sort({ createdAt: -1 }));

experiment('E5', 'Where-used: orders that contain a given product (multikey on items.productId)',
    'salesOrders', 'tenant_item_product',
    (c) => c.find({ tenantId: T, 'items.productId': prod }, { number: 1 }));

experiment('E6', 'Receivables: invoices with an outstanding balance due before today',
    'salesOrders', 'tenant_receivables',
    (c) => c.find({ tenantId: T, 'invoice.balance': { $gt: NumberDecimal('0') }, 'invoice.dueDate': { $lt: now } }));

experiment('E7', 'Attendance register for one day',
    'attendance', 'tenant_date_status',
    (c) => c.find({ tenantId: T, date: db.attendance.findOne({ tenantId: T }, { date: 1 }, { sort: { date: -1 } }).date }));

experiment('E8', 'Payroll: one employee\'s payslips across runs (multikey on payslips.employeeId)',
    'payrollRuns', 'tenant_payslip_employee',
    (c) => c.find({ tenantId: T, 'payslips.employeeId': db.employees.findOne({ tenantId: T, code: 'EMP-0010' })._id }, { period: 1 }));

// ---------------------------------------------------------------- E9 ESR rule
print('\n[E9] ESR rule — same query, three key orders. Query: status = confirmed (Equality), sort orderDate (Sort), total > X (Range)');
const esrQuery = (c) => c.find({ tenantId: T, status: 'confirmed', 'totals.total': { $gt: NumberDecimal('500000') } }).sort({ orderDate: -1 }).limit(20);
const hold = savedSpec('salesOrders', 'tenant_status_date');
db.salesOrders.dropIndex('tenant_status_date');
const variants = [
    ['ERS (range before sort)', { tenantId: 1, status: 1, 'totals.total': 1, orderDate: -1 }],
    ['RES (range first)', { tenantId: 1, 'totals.total': 1, status: 1, orderDate: -1 }],
    ['ESR (equality, sort, range)', { tenantId: 1, status: 1, orderDate: -1, 'totals.total': 1 }],
];
const esr = [];
for (const [label, key] of variants) {
    db.salesOrders.createIndex(key, { name: 'esr_test' });
    const m = measure('salesOrders', (c) => esrQuery(c).hint('esr_test'));
    esr.push({ label, key: JSON.stringify(key), ...m });
    print(`     ${label.padEnd(30)} ${m.plan.padEnd(40)} keys ${String(m.keysExamined).padStart(6)}  docs ${String(m.docsExamined).padStart(5)}  in-memory sort: ${m.plan.includes('SORT') ? 'YES' : 'no '}  median ${m.medianMs} ms`);
    db.salesOrders.dropIndex('esr_test');
}
db.runCommand({ createIndexes: 'salesOrders', indexes: [hold] });

// ---------------------------------------------------------------- E10 covered
print('\n[E10] Covered query — projection uses only indexed fields, so no documents are fetched');
const cov1 = measure('salesOrders', (c) => c.find({ tenantId: T, status: 'confirmed' }, { status: 1, orderDate: 1 }));
const cov2 = measure('salesOrders', (c) => c.find({ tenantId: T, status: 'confirmed' }, { _id: 0, status: 1, orderDate: 1 }));
print(`     with _id     ${cov1.plan.padEnd(40)} docs examined ${cov1.docsExamined}  median ${cov1.medianMs} ms`);
print(`     _id excluded ${cov2.plan.padEnd(40)} docs examined ${cov2.docsExamined}  median ${cov2.medianMs} ms`);

// ---------------------------------------------------------------- E11 text
print('\n[E11] Product search: $text (text index) vs unanchored case-insensitive regex (must test every product of the tenant)');
const tx = measure('products', (c) => c.find({ tenantId: T, $text: { $search: 'laptops' } }));
const rx = measure('products', (c) => c.find({ tenantId: T, $or: [{ name: /laptops/i }, { description: /laptops/i }] }));
print(`     $text  ${tx.plan.padEnd(50)} keys ${tx.keysExamined}  docs ${tx.docsExamined}  returned ${tx.nReturned}  median ${tx.medianMs} ms`);
print(`     regex  ${rx.plan.padEnd(50)} keys ${rx.keysExamined}  docs ${rx.docsExamined}  returned ${rx.nReturned}  median ${rx.medianMs} ms`);

// ---------------------------------------------------------------- summary
print('\nMarkdown summary:\n');
print('| # | Query | No index (COLLSCAN · docs · median) | Without the index (plan · docs · median) | With the index (plan · keys/docs · median) | Speed-up vs COLLSCAN |');
print('|---|---|---|---|---|---|');
for (const r of results) {
    const x = (r.scan.medianMs / Math.max(r.after.medianMs, 0.01)).toFixed(1) + '×';
    print(`| ${r.id} | ${r.title} | ${r.scan.docsExamined} · ${r.scan.medianMs} ms | ${r.before.plan} · ${r.before.docsExamined} · ${r.before.medianMs} ms | ${r.after.plan} · ${r.after.keysExamined}/${r.after.docsExamined} · ${r.after.medianMs} ms | ${x} |`);
}
db.perfResults.deleteMany({});
db.perfResults.insertOne({ runAt: now, runs: RUNS, counts: { salesOrders: db.salesOrders.estimatedDocumentCount(), journalEntries: db.journalEntries.estimatedDocumentCount(),
    stockMovements: db.stockMovements.estimatedDocumentCount() }, results, esr, covered: [cov1, cov2], text: { text: tx, regex: rx } });
print('\n07_performance.js finished (results saved in perfResults).');
