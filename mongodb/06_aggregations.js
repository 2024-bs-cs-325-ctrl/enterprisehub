// =============================================================================
// EnterpriseHub — 06_aggregations.js
// Aggregation-pipeline reports used by the dashboards and the Reports module.
// Stages shown: $match $group $project $set $unwind $lookup (incl. pipeline form)
// $facet $bucket $setWindowFields $graphLookup $sortByCount $unionWith $merge
// $dateTrunc $dateDiff $switch $filter $reduce.
// Every tenant report starts with { $match: { tenantId } } so it uses a
// tenant-leading index and can never read another company's data.
//
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/06_aggregations.js
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');
const T = db.tenants.findOne({ slug: 'nimbus' })._id;
const today = new Date();
const yearAgo = new Date(Date.UTC(today.getUTCFullYear() - 1, today.getUTCMonth(), 1));
const SOLD = { $in: ['confirmed', 'delivered'] };
const r2 = (x) => ({ $round: [x, 2] });
let n = 0;
const report = (name, pipeline, coll, max = 12) => {
    print(`\n--- R${++n}. ${name}`);
    const t = Date.now();
    const rows = db.getCollection(coll).aggregate(pipeline, { allowDiskUse: true }).toArray();
    rows.slice(0, max).forEach((r) => print('   ' + EJSON.stringify(r, { relaxed: true })));
    if (rows.length > max) print(`   … ${rows.length - max} more`);
    print(`   (${rows.length} rows, ${Date.now() - t} ms)`);
    return rows;
};

// 1 ----------------------------------------------------------------------------
report('Monthly sales trend with month-over-month growth and 3-month moving average ($setWindowFields)', [
    { $match: { tenantId: T, status: SOLD, orderDate: { $gte: yearAgo } } },
    { $group: { _id: { $dateTrunc: { date: '$orderDate', unit: 'month' } }, orders: { $sum: 1 },
                revenue: { $sum: '$totals.subtotal' }, cost: { $sum: '$totals.cost' } } },
    { $sort: { _id: 1 } },
    { $setWindowFields: { sortBy: { _id: 1 }, output: {
        prevRevenue: { $shift: { output: '$revenue', by: -1 } },
        movingAvg3: { $avg: '$revenue', window: { documents: [-2, 0] } },
        runningTotal: { $sum: '$revenue', window: { documents: ['unbounded', 'current'] } } } } },
    { $project: { _id: 0, month: { $dateToString: { date: '$_id', format: '%Y-%m' } }, orders: 1,
        revenue: { $toDouble: '$revenue' }, grossMarginPct: r2({ $multiply: [{ $divide: [{ $subtract: ['$revenue', '$cost'] }, '$revenue'] }, 100] }),
        growthPct: { $cond: ['$prevRevenue', r2({ $toDouble: { $multiply: [{ $divide: [{ $subtract: ['$revenue', '$prevRevenue'] }, '$prevRevenue'] }, 100] } }), null] },
        movingAvg3: r2({ $toDouble: '$movingAvg3' }), runningTotal: { $toDouble: '$runningTotal' } } },
], 'salesOrders', 13);

// 2 ----------------------------------------------------------------------------
report('Top 10 products by revenue with units, profit and margin ($unwind embedded order lines)', [
    { $match: { tenantId: T, status: SOLD } },
    { $unwind: '$items' },
    { $group: { _id: '$items.productId', sku: { $first: '$items.sku' }, name: { $first: '$items.name' },
                units: { $sum: '$items.qty' }, revenue: { $sum: '$items.lineTotal' },
                cost: { $sum: { $multiply: ['$items.qty', { $ifNull: ['$items.unitCost', 0] }] } } } },
    { $set: { profit: { $subtract: ['$revenue', '$cost'] } } },
    { $sort: { revenue: -1 } }, { $limit: 10 },
    { $project: { _id: 0, sku: 1, name: 1, units: 1, revenue: { $toDouble: '$revenue' }, profit: r2({ $toDouble: '$profit' }),
                  marginPct: r2({ $multiply: [{ $divide: ['$profit', '$revenue'] }, 100] }) } },
], 'salesOrders', 10);

// 3 ----------------------------------------------------------------------------
report('Customer ranking: lifetime value, order count, avg order, days since last order, rank ($setWindowFields $rank)', [
    { $match: { tenantId: T, status: SOLD } },
    { $group: { _id: '$customer._id', name: { $first: '$customer.name' }, orders: { $sum: 1 }, value: { $sum: '$totals.total' },
                lastOrder: { $max: '$orderDate' }, outstanding: { $sum: { $ifNull: ['$invoice.balance', 0] } } } },
    { $setWindowFields: { sortBy: { value: -1 }, output: { rank: { $rank: {} },
        sharePct: { $sum: '$value', window: { documents: ['unbounded', 'unbounded'] } } } } },
    { $project: { _id: 0, rank: 1, name: 1, orders: 1, lifetimeValue: { $toDouble: '$value' }, avgOrder: r2({ $toDouble: { $divide: ['$value', '$orders'] } }),
                  sharePct: r2({ $multiply: [{ $divide: ['$value', '$sharePct'] }, 100] }), outstanding: { $toDouble: '$outstanding' },
                  daysSinceLast: { $dateDiff: { startDate: '$lastOrder', endDate: '$$NOW', unit: 'day' } } } },
    { $limit: 8 },
], 'salesOrders', 8);

// 4 ----------------------------------------------------------------------------
report('Accounts-receivable ageing per customer (buckets pivoted into columns)', [
    { $match: { tenantId: T, 'invoice.status': 'issued', 'invoice.balance': { $gt: NumberDecimal('0') } } },
    { $set: { days: { $dateDiff: { startDate: '$invoice.dueDate', endDate: '$$NOW', unit: 'day' } } } },
    { $group: { _id: '$customer.name',
        current: { $sum: { $cond: [{ $lte: ['$days', 0] }, '$invoice.balance', 0] } },
        d1_30: { $sum: { $cond: [{ $and: [{ $gt: ['$days', 0] }, { $lte: ['$days', 30] }] }, '$invoice.balance', 0] } },
        d31_60: { $sum: { $cond: [{ $and: [{ $gt: ['$days', 30] }, { $lte: ['$days', 60] }] }, '$invoice.balance', 0] } },
        d61_90: { $sum: { $cond: [{ $and: [{ $gt: ['$days', 60] }, { $lte: ['$days', 90] }] }, '$invoice.balance', 0] } },
        over90: { $sum: { $cond: [{ $gt: ['$days', 90] }, '$invoice.balance', 0] } },
        total: { $sum: '$invoice.balance' }, invoices: { $sum: 1 } } },
    { $sort: { total: -1 } }, { $limit: 6 },
    { $project: { customer: '$_id', _id: 0, invoices: 1, current: { $toDouble: '$current' }, d1_30: { $toDouble: '$d1_30' }, d31_60: { $toDouble: '$d31_60' },
                  d61_90: { $toDouble: '$d61_90' }, over90: { $toDouble: '$over90' }, total: { $toDouble: '$total' } } },
], 'salesOrders', 6);

// 5 ----------------------------------------------------------------------------
report('Inventory valuation by warehouse and top-level category ($unwind stock, $lookup categories + warehouses)', [
    { $match: { tenantId: T, isActive: true } },
    { $unwind: '$stock' },
    { $lookup: { from: 'categories', localField: 'categoryId', foreignField: '_id', as: 'cat' } },
    { $set: { cat: { $first: '$cat' } } },
    { $set: { topCategory: { $first: { $split: ['$cat.path', '/'] } } } },
    { $group: { _id: { w: '$stock.warehouseId', c: '$topCategory' }, units: { $sum: '$stock.qty' },
                value: { $sum: { $multiply: ['$stock.qty', '$avgCost'] } }, skus: { $sum: { $cond: [{ $gt: ['$stock.qty', 0] }, 1, 0] } } } },
    { $lookup: { from: 'warehouses', localField: '_id.w', foreignField: '_id', as: 'wh', pipeline: [{ $project: { name: 1 } }] } },
    { $project: { _id: 0, warehouse: { $first: '$wh.name' }, category: '$_id.c', skus: 1, units: 1, value: r2({ $toDouble: '$value' }) } },
    { $sort: { warehouse: 1, value: -1 } },
], 'products', 12);

// 6 ----------------------------------------------------------------------------
const yStart = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
report(`Profit & loss for ${today.getUTCFullYear()} from the general ledger (journal lines joined to account types)`, [
    { $match: { tenantId: T, status: 'posted', date: { $gte: yStart } } },
    { $unwind: '$lines' },
    { $group: { _id: '$lines.accountId', debit: { $sum: '$lines.debit' }, credit: { $sum: '$lines.credit' } } },
    { $lookup: { from: 'accounts', localField: '_id', foreignField: '_id', as: 'a' } },
    { $set: { a: { $first: '$a' } } },
    { $match: { 'a.type': { $in: ['revenue', 'expense'] } } },
    { $project: { type: '$a.type', code: '$a.code', name: '$a.name',
                  amount: { $cond: [{ $eq: ['$a.type', 'revenue'] }, { $subtract: ['$credit', '$debit'] }, { $subtract: ['$debit', '$credit'] }] } } },
    { $group: { _id: null,
        revenue: { $push: { $cond: [{ $eq: ['$type', 'revenue'] }, { code: '$code', name: '$name', amount: { $toDouble: '$amount' } }, '$$REMOVE'] } },
        expenses: { $push: { $cond: [{ $eq: ['$type', 'expense'] }, { code: '$code', name: '$name', amount: { $toDouble: '$amount' } }, '$$REMOVE'] } },
        totalRevenue: { $sum: { $cond: [{ $eq: ['$type', 'revenue'] }, '$amount', 0] } },
        totalExpenses: { $sum: { $cond: [{ $eq: ['$type', 'expense'] }, '$amount', 0] } } } },
    { $project: { _id: 0, revenue: { $sortArray: { input: '$revenue', sortBy: { code: 1 } } }, expenses: { $sortArray: { input: '$expenses', sortBy: { code: 1 } } },
                  totalRevenue: { $toDouble: '$totalRevenue' }, totalExpenses: { $toDouble: '$totalExpenses' },
                  netProfit: { $toDouble: { $subtract: ['$totalRevenue', '$totalExpenses'] } } } },
], 'journalEntries');

// 7 ----------------------------------------------------------------------------
report('Balance sheet as of today, with the accounting-equation check (Assets = Liabilities + Equity + current profit)', [
    { $match: { tenantId: T, status: 'posted' } },
    { $unwind: '$lines' },
    { $group: { _id: '$lines.accountId', bal: { $sum: { $subtract: ['$lines.debit', '$lines.credit'] } } } },
    { $lookup: { from: 'accounts', localField: '_id', foreignField: '_id', as: 'a' } },
    { $group: { _id: { $first: '$a.type' }, debitBalance: { $sum: '$bal' } } },
    { $group: { _id: null, t: { $push: { k: '$_id', v: '$debitBalance' } } } },
    { $replaceWith: { $arrayToObject: '$t' } },
    { $project: { assets: { $toDouble: '$asset' }, liabilities: { $toDouble: { $multiply: ['$liability', -1] } },
                  equity: { $toDouble: { $multiply: ['$equity', -1] } },
                  profitToDate: { $toDouble: { $multiply: [{ $add: ['$revenue', '$expense'] }, -1] } },
                  balanced: { $eq: [{ $add: ['$asset', '$liability', '$equity', '$revenue', '$expense'] }, 0] } } },
], 'journalEntries');

// 8 ----------------------------------------------------------------------------
report('Payroll cost by department for the last 6 paid runs ($unwind embedded payslips; department name is a snapshot)', [
    { $match: { tenantId: T, status: 'paid' } },
    { $sort: { 'period.year': -1, 'period.month': -1 } }, { $limit: 6 },
    { $unwind: '$payslips' },
    { $group: { _id: '$payslips.department', headcount: { $addToSet: '$payslips.employeeId' }, gross: { $sum: '$payslips.gross' },
                net: { $sum: '$payslips.net' }, tax: { $sum: '$payslips.tax' }, unpaidDays: { $sum: '$payslips.unpaidLeaveDays' } } },
    { $project: { _id: 0, department: '$_id', headcount: { $size: '$headcount' }, gross: { $toDouble: '$gross' }, net: { $toDouble: '$net' },
                  tax: { $toDouble: '$tax' }, unpaidDays: 1, avgMonthlyGrossPerHead: r2({ $toDouble: { $divide: ['$gross', { $multiply: [{ $size: '$headcount' }, 6] }] } }) } },
    { $sort: { gross: -1 } },
], 'payrollRuns');

// 9 ----------------------------------------------------------------------------
report('HR dashboard in ONE round-trip ($facet): attendance status mix, punctuality by department, worked-hours histogram ($bucket)', [
    { $match: { tenantId: T, date: { $gte: new Date(today - 30 * 86400000) } } },
    { $lookup: { from: 'employees', localField: 'employeeId', foreignField: '_id', as: 'e', pipeline: [{ $project: { departmentId: 1, employmentType: 1 } }] } },
    { $set: { e: { $first: '$e' } } },
    { $facet: {
        statusMix: [{ $sortByCount: '$status' }],
        byDepartment: [
            { $group: { _id: '$e.departmentId', days: { $sum: 1 }, late: { $sum: { $cond: [{ $eq: ['$status', 'late'] }, 1, 0] } },
                        absent: { $sum: { $cond: [{ $eq: ['$status', 'absent'] }, 1, 0] } }, avgMinutes: { $avg: '$workedMinutes' } } },
            { $lookup: { from: 'departments', localField: '_id', foreignField: '_id', as: 'd' } },
            { $project: { _id: 0, department: { $first: '$d.name' }, latePct: r2({ $multiply: [{ $divide: ['$late', '$days'] }, 100] }),
                          absentPct: r2({ $multiply: [{ $divide: ['$absent', '$days'] }, 100] }), avgHours: r2({ $divide: ['$avgMinutes', 60] }) } },
            { $sort: { latePct: -1 } }],
        workedHoursHistogram: [{ $match: { workedMinutes: { $ne: null } } },
            { $bucket: { groupBy: '$workedMinutes', boundaries: [0, 300, 420, 480, 540, 1441], default: 'other', output: { days: { $sum: 1 } } } }],
    } },
], 'attendance');

// 10 ---------------------------------------------------------------------------
report('Org chart: everyone reporting directly or indirectly to the managing director, with depth ($graphLookup)', [
    { $match: { tenantId: T, code: 'EMP-0001' } },
    { $graphLookup: { from: 'employees', startWith: '$_id', connectFromField: '_id', connectToField: 'managerId', as: 'reports',
                      depthField: 'level', restrictSearchWithMatch: { tenantId: T } } },
    { $project: { _id: 0, manager: { $concat: ['$firstName', ' ', '$lastName'] }, designation: 1, directAndIndirectReports: { $size: '$reports' },
                  byLevel: { $map: { input: { $setUnion: ['$reports.level'] }, as: 'l', in: { level: '$$l', count: { $size: { $filter: { input: '$reports', cond: { $eq: ['$$this.level', '$$l'] } } } } } } },
                  sample: { $slice: [{ $map: { input: '$reports', as: 'r', in: { $concat: ['$$r.firstName', ' ', '$$r.lastName', ' (L', { $toString: '$$r.level' }, ')'] } } }, 5] } } },
], 'employees');

// 11 ---------------------------------------------------------------------------
report('Supplier performance: POs, spend, average lead time to first receipt, share received complete', [
    { $match: { tenantId: T, status: { $ne: 'cancelled' } } },
    { $set: { firstReceipt: { $min: '$receipts.date' },
              fullyReceived: { $allElementsTrue: [{ $map: { input: '$items', as: 'i', in: { $gte: ['$$i.qtyReceived', '$$i.qtyOrdered'] } } }] } } },
    { $group: { _id: '$supplier.name', pos: { $sum: 1 }, spend: { $sum: '$totals.total' },
                avgLeadDays: { $avg: { $cond: ['$firstReceipt', { $dateDiff: { startDate: '$orderDate', endDate: '$firstReceipt', unit: 'day' } }, null] } },
                complete: { $sum: { $cond: ['$fullyReceived', 1, 0] } }, splitDeliveries: { $sum: { $cond: [{ $gt: [{ $size: '$receipts' }, 1] }, 1, 0] } } } },
    { $project: { _id: 0, supplier: '$_id', pos: 1, spend: { $toDouble: '$spend' }, avgLeadDays: r2('$avgLeadDays'),
                  completePct: r2({ $multiply: [{ $divide: ['$complete', '$pos'] }, 100] }), splitDeliveries: 1 } },
    { $sort: { spend: -1 } }, { $limit: 6 },
], 'purchaseOrders', 6);

// 12 ---------------------------------------------------------------------------
report('Stock turnover & days of cover per product (stock movements, last 90 days)', [
    { $match: { tenantId: T, createdAt: { $gte: new Date(today - 90 * 86400000) }, type: 'sale' } },
    { $group: { _id: '$productId', soldUnits: { $sum: '$qty' } } },
    { $lookup: { from: 'products', localField: '_id', foreignField: '_id', as: 'p', pipeline: [{ $project: { sku: 1, totalQty: 1, reorderLevel: 1 } }] } },
    { $set: { p: { $first: '$p' } } },
    { $project: { _id: 0, sku: '$p.sku', soldUnits: 1, onHand: '$p.totalQty', dailyDemand: r2({ $divide: ['$soldUnits', 90] }),
                  daysOfCover: { $cond: [{ $gt: ['$soldUnits', 0] }, { $round: [{ $divide: ['$p.totalQty', { $divide: ['$soldUnits', 90] }] }, 0] }, null] } } },
    { $sort: { daysOfCover: 1 } }, { $limit: 8 },
], 'stockMovements', 8);

// 13 ---------------------------------------------------------------------------
report('Cash book: unified bank/cash movements from sales receipts AND supplier payments ($unionWith)', [
    { $match: { tenantId: T, 'invoice.payments.0': { $exists: true } } },
    { $unwind: '$invoice.payments' },
    { $project: { _id: 0, date: '$invoice.payments.date', direction: 'in', amount: '$invoice.payments.amount', method: '$invoice.payments.method' } },
    { $unionWith: { coll: 'supplierInvoices', pipeline: [
        { $match: { tenantId: T } }, { $unwind: '$payments' },
        { $project: { _id: 0, date: '$payments.date', direction: 'out', amount: '$payments.amount', method: '$payments.method' } }] } },
    { $group: { _id: { month: { $dateToString: { date: '$date', format: '%Y-%m' } }, d: '$direction' }, total: { $sum: '$amount' } } },
    { $group: { _id: '$_id.month', flows: { $push: { k: '$_id.d', v: { $toDouble: '$total' } } } } },
    { $project: { _id: 0, month: '$_id', flow: { $arrayToObject: '$flows' } } },
    { $set: { net: { $round: [{ $subtract: [{ $ifNull: ['$flow.in', 0] }, { $ifNull: ['$flow.out', 0] }] }, 2] } } },
    { $sort: { month: -1 } }, { $limit: 6 },
], 'salesOrders', 6);

// 14 ---------------------------------------------------------------------------
report('PLATFORM (super admin): companies with users, employees, orders, revenue and plan revenue (cross-tenant)', [
    { $lookup: { from: 'users', localField: '_id', foreignField: 'tenantId', as: 'u', pipeline: [{ $count: 'n' }] } },
    { $lookup: { from: 'employees', localField: '_id', foreignField: 'tenantId', as: 'e', pipeline: [{ $count: 'n' }] } },
    { $lookup: { from: 'salesOrders', localField: '_id', foreignField: 'tenantId', as: 's', pipeline: [
        { $match: { status: SOLD } }, { $group: { _id: null, n: { $sum: 1 }, revenue: { $sum: '$totals.subtotal' } } }] } },
    { $project: { _id: 0, company: '$name', status: 1, plan: '$subscription.planName', mrr: { $toDouble: '$subscription.priceMonthly' },
                  users: { $ifNull: [{ $first: '$u.n' }, 0] }, employees: { $ifNull: [{ $first: '$e.n' }, 0] },
                  orders: { $ifNull: [{ $first: '$s.n' }, 0] }, revenue: { $toDouble: { $ifNull: [{ $first: '$s.revenue' }, 0] } } } },
    { $sort: { revenue: -1 } },
], 'tenants');

// 15 ---------------------------------------------------------------------------
print(`\n--- R${++n}. Materialised reporting collection with $merge (incremental refresh of rpt_daily_sales)`);
const t = Date.now();
db.salesOrders.aggregate([
    { $match: { status: SOLD, orderDate: { $gte: new Date(today - 400 * 86400000) } } },
    { $group: { _id: { tenantId: '$tenantId', day: { $dateTrunc: { date: '$orderDate', unit: 'day' } } },
                orders: { $sum: 1 }, revenue: { $sum: '$totals.subtotal' }, tax: { $sum: '$totals.tax' }, cost: { $sum: '$totals.cost' } } },
    { $set: { refreshedAt: '$$NOW' } },
    { $merge: { into: 'rpt_daily_sales', on: '_id', whenMatched: 'replace', whenNotMatched: 'insert' } },
]);
print(`   rpt_daily_sales: ${db.rpt_daily_sales.countDocuments()} day-rows refreshed in ${Date.now() - t} ms`);
const fromRpt = db.rpt_daily_sales.aggregate([{ $match: { '_id.tenantId': T, '_id.day': { $gte: yearAgo } } },
    { $group: { _id: null, revenue: { $sum: '$revenue' } } }]).toArray()[0];
print(`   Nimbus revenue (12 months) read from the summary: ${fromRpt.revenue} — a dashboard reads ~365 rows instead of thousands of orders`);

print('\n06_aggregations.js finished.');
