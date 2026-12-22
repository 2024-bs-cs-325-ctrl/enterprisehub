// =============================================================================
// EnterpriseHub — 05_queries.js
// Advanced queries (non-aggregation): text search, regex, logical/array/
// element operators, $expr field comparisons, date ranges, collation,
// keyset pagination, tree queries, distinct — each scoped to one tenant.
//
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/05_queries.js
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');
const T = db.tenants.findOne({ slug: 'nimbus' })._id;
const DAY = 86400000;
const today = new Date();
const title = (s) => print(`\n--- Q${++title.n}. ${s}`);
title.n = 0;
const row = (o) => print('   ' + EJSON.stringify(o, { relaxed: true }));

// 1 ------------------------------------------------------------- full-text search
title('Full-text search on products (text index, weighted name > sku > description), ranked by score');
db.products.find({ tenantId: T, $text: { $search: 'phone pro' } }, { _id: 0, sku: 1, name: 1, score: { $meta: 'textScore' } })
    .sort({ score: { $meta: 'textScore' } }).limit(5).forEach(row);

// 2 ------------------------------------------------------------- case-insensitive prefix
title('Customer lookup by name prefix, case-insensitive (/^khan/i scans every index key; a case-sensitive /^Khan/ gets tight index bounds)');
db.customers.find({ tenantId: T, name: { $regex: '^khan', $options: 'i' } }, { _id: 0, code: 1, name: 1 }).limit(5).forEach(row);

// 3 ------------------------------------------------------------- collation
title('Collation (strength 2) — email equality ignoring case');
row(db.customers.find({ tenantId: T, email: 'BUYER7@CUST-NIMBUS.TEST' }, { _id: 0, code: 1, email: 1 })
    .collation({ locale: 'en', strength: 2 }).toArray());

// 4 ------------------------------------------------------------- $or / $and / $nin
title('Employees who are contract/intern OR hired in the last 2 years, excluding terminated');
row({ count: db.employees.countDocuments({ tenantId: T, status: { $nin: ['terminated'] },
    $or: [{ employmentType: { $in: ['contract', 'intern'] } }, { hireDate: { $gte: new Date(today - 730 * DAY) } }] }) });

// 5 ------------------------------------------------------------- $expr field-to-field
title('$expr: products whose stock is at or below their reorder level (field vs field)');
db.products.find({ tenantId: T, $expr: { $lte: [{ $min: '$stock.qty' }, '$reorderLevel'] } },
    { _id: 0, sku: 1, reorderLevel: 1, stock: { $map: { input: '$stock', as: 's', in: '$$s.qty' } } }).limit(5).forEach(row);

title('$expr: invoices where amount paid exceeds half the total but is not fully paid');
row({ count: db.salesOrders.countDocuments({ tenantId: T, 'invoice.balance': { $gt: NumberDecimal('0') },
    $expr: { $gt: ['$invoice.amountPaid', { $divide: ['$invoice.total', 2] }] } }) });

// 6 ------------------------------------------------------------- arrays
title('$elemMatch: orders containing ONE line with qty >= 5 AND a discount (same element)');
row({ count: db.salesOrders.countDocuments({ tenantId: T, items: { $elemMatch: { qty: { $gte: 5 }, discountPct: { $gt: 0 } } } }) });

title('$size / $all: orders with exactly 4 lines; roles holding both inventory.adjust AND inventory.transfer');
row({ fourLineOrders: db.salesOrders.countDocuments({ tenantId: T, items: { $size: 4 } }),
      roles: db.roles.find({ tenantId: T, permissions: { $all: ['inventory.adjust', 'inventory.transfer'] } }).toArray().map((r) => r.name) });

title('Positional projection: only the matching stock row of each product (warehouse WH2, qty < 50)');
const wh2 = db.warehouses.findOne({ tenantId: T, code: 'WH2' })._id;
db.products.find({ tenantId: T, stock: { $elemMatch: { warehouseId: wh2, qty: { $lt: 50 } } } }, { _id: 0, sku: 1, 'stock.$': 1 }).limit(3).forEach(row);

title('Array of payments: invoices paid in two or more instalments ($expr + $size)');
row({ count: db.salesOrders.countDocuments({ tenantId: T, $expr: { $gte: [{ $size: { $ifNull: ['$invoice.payments', []] } }, 2] } }) });

// 7 ------------------------------------------------------------- element operators
title('$exists / $type: products without a barcode; users not linked to an employee');
row({ noBarcode: db.products.countDocuments({ tenantId: T, barcode: { $type: 'null' } }),
      usersNoEmployee: db.users.countDocuments({ tenantId: T, employeeId: { $not: { $type: 'objectId' } } }),
      ordersWithoutInvoiceField: db.salesOrders.countDocuments({ tenantId: T, invoice: { $exists: false } }) });

// 8 ------------------------------------------------------------- dates
title('Date range: sales orders this month vs last month (uses tenant_status_date index)');
const m0 = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 1));
const m1 = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - 1, 1));
row({ thisMonth: db.salesOrders.countDocuments({ tenantId: T, status: { $in: ['confirmed', 'delivered'] }, orderDate: { $gte: m0 } }),
      lastMonth: db.salesOrders.countDocuments({ tenantId: T, status: { $in: ['confirmed', 'delivered'] }, orderDate: { $gte: m1, $lt: m0 } }) });

title('Overdue receivables: issued invoices past due with a balance, oldest first');
db.salesOrders.find({ tenantId: T, 'invoice.status': 'issued', 'invoice.balance': { $gt: NumberDecimal('0') }, 'invoice.dueDate': { $lt: today } },
    { _id: 0, 'invoice.number': 1, 'customer.name': 1, 'invoice.dueDate': 1, 'invoice.balance': 1 }).sort({ 'invoice.dueDate': 1 }).limit(3).forEach(row);

title('Employees with a work anniversary in the next 30 days ($expr date parts)');
row({ count: db.employees.countDocuments({ tenantId: T, status: 'active', $expr: { $lte: [
    { $mod: [{ $add: [{ $subtract: [{ $dayOfYear: '$hireDate' }, { $dayOfYear: '$$NOW' }] }, 366] }, 366] }, 30] } }) });

// 9 ------------------------------------------------------------- tree (categories)
title('Tree queries: all categories below "Electronics" (ancestors array) and the parent of "Phones"');
const elec = db.categories.findOne({ tenantId: T, name: 'Electronics' });
row({ descendants: db.categories.find({ tenantId: T, ancestors: elec._id }).toArray().map((c) => c.path) });
const phones = db.categories.findOne({ tenantId: T, name: 'Phones' });
row({ parent: db.categories.findOne({ _id: phones.parentId }).name,
      productsUnderElectronics: db.products.countDocuments({ tenantId: T, categoryId: { $in: [elec._id, ...db.categories.find({ tenantId: T, ancestors: elec._id }).toArray().map((c) => c._id)] } }) });

// 10 ------------------------------------------------------------ pagination
title('Keyset pagination (stable, index-friendly) vs skip/limit: journal entries, 3 per page');
let last = null;
for (let p = 1; p <= 2; p++) {
    const filter = { tenantId: T, ...(last ? { $or: [{ date: { $lt: last.date } }, { date: last.date, _id: { $lt: last._id } }] } : {}) };
    const pageDocs = db.journalEntries.find(filter, { number: 1, date: 1 }).sort({ date: -1, _id: -1 }).limit(3).toArray();
    print(`   page ${p}: ${pageDocs.map((j) => j.number).join(', ')}`);
    last = pageDocs[pageDocs.length - 1];
}

// 11 ------------------------------------------------------------ distinct / misc
title('distinct: cities where Nimbus has customers; designations in use');
row({ cities: db.customers.distinct('address.city', { tenantId: T }).sort(), designations: db.employees.distinct('designation', { tenantId: T }).sort() });

title('Ledger of one account: last 3 postings to Accounts Receivable (multikey index on lines.accountId)');
const ar = db.accounts.findOne({ tenantId: T, systemKey: 'AR' });
db.journalEntries.find({ tenantId: T, 'lines.accountId': ar._id }, { _id: 0, number: 1, date: 1, description: 1,
    line: { $filter: { input: '$lines', as: 'l', cond: { $eq: ['$$l.accountId', ar._id] } } } }).sort({ date: -1 }).limit(3)
    .forEach((j) => row({ number: j.number, date: j.date, description: j.description, debit: j.line[0].debit, credit: j.line[0].credit }));

title('Leave requests overlapping a given week (interval overlap: start <= weekEnd AND end >= weekStart)');
const ws = new Date(today - 14 * DAY), we = new Date(today - 7 * DAY);
row({ count: db.leaveRequests.countDocuments({ tenantId: T, status: 'approved', startDate: { $lte: we }, endDate: { $gte: ws } }) });

print('\n05_queries.js finished.');
