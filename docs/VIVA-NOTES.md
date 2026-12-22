# Viva notes: likely questions and short answers

**Why MongoDB for an ERP? Isn't accounting relational?**
Most ERP records are documents that are read whole: an order with its lines, invoice and payments, or a journal with its lines. Embedding them gives one read and an atomic update. The accounting rules are still enforced: Σ Dr = Σ Cr is a validator `$expr`, and multi-document business operations run in transactions. We kept the MySQL design as the alternative and compared the two (FINAL-REPORT §3).

**How do you stop one company from seeing another's data?**
- `tenantId` is taken only from the server session.
- Every query is scoped through `ListQuery::scoped()` and the services.
- Every index starts with `tenantId`, and unique keys include it.
- References are checked to belong to the same tenant.
- The tests try cross-tenant IDs and expect 404.

**Why shared collections and not a database per tenant?**
One set of validators and indexes, cheap sign-up, and platform statistics in a single aggregation. With a database per tenant, thousands of companies would mean thousands of databases × 34 collections × indexes. The shared design can later be sharded on `{tenantId, …}`.

**When did you embed and when did you reference?**
- Embed: the child is bounded, always read with the parent, and must change atomically with it (order lines, journal lines, payslips, per-warehouse stock, snapshots).
- Reference: the data is unbounded or shared (customers, products, stock movements).

**What stops overselling?**
`updateOne({_id, tenantId, stock: {$elemMatch: {warehouseId: w, qty: {$gte: q}}}}, {$inc: {'stock.$.qty': -q, totalQty: -q}})`. If it matches 0 documents, there was not enough stock, and the whole transaction aborts.

**Why do you need a replica set on a single machine?**
Multi-document transactions require a replica set (or sharding). One node is enough for development.

**What is the ESR rule?**
Order the index keys Equality, then Sort, then Range. Our E9 test used the same 4 fields in 3 orders: the E-S-R order examined 22 keys with no in-memory sort, while the range-first order examined 23,552 keys and needed a sort.

**Did every index help?**
No.
- E6 (receivables) was barely faster, because the filter is not selective.
- E8 was slower on a 12-document collection.

We reported both and explained why. E8 is kept because that collection grows by one document per month.

**How is money stored?**
`Decimal128` in the database and integer cents in PHP, so there is no binary floating-point rounding. The average cost is kept to 4 decimals. With 2 decimals, rounding drift made the stock value differ from the GL; our ledger-invariant test caught this.

**What does a transaction cover when an order is confirmed?**
The credit-limit check, the stock decrement per line, the stock-movement documents, the journal (AR / Sales / Tax and COGS / Inventory), the invoice number from `counters`, and the order status. Any failure rolls everything back.

**How do you get document numbers without AUTO_INCREMENT?**
`counters.findOneAndUpdate({tenantId, name}, {$inc: {seq: 1}}, {upsert: true, returnDocument: 'after'})`, run inside the same transaction.

**Which aggregation stages do you use, and where?**
- `$facet`: dashboards in one round trip
- `$setWindowFields`: running ledger balance, cumulative revenue, 3-month moving average
- `$bucket`: order-size distribution
- `$graphLookup`: reporting lines and cycle detection
- `$lookup`: names in reports
- `$merge`: materialised summaries in 06_aggregations

**How is the database secured?**
- keyfile and SCRAM authentication
- the app user has a custom role, `ehApp`, with CRUD on `enterprisehub` only (no drop, no collMod, no createIndex, no user admin)
- a separate backup user
- `bindIp` 127.0.0.1
- verified 20/20

**What are the weaknesses?**
- Referential integrity is in application code rather than declarative foreign keys.
- The replica set has a single node (no high availability).
- The dev server is not yet switched to auth.
- No multi-currency.

**How did you test it?**
- 104 database tests
- 223 API checks over 3 suites
- 66 headless-browser checks
- 20 authentication checks

The tests found 7 real defects, all fixed, for example a PHP array with gaps in its keys that BSON encoded as an object inside `$in`.
