# EnterpriseHub on MongoDB — Index Performance Results

Produced by `mongodb/07_performance.js`, run on 2026-12-22.

## 1. Test environment

| Item | Value |
|---|---|
| Server | MongoDB Community 9.0.9, single-node replica set `rs0`, WiredTiger, localhost |
| Shell | mongosh 2.14.4 |
| Machine | Windows 10 Pro laptop (development machine, other applications running) |
| Data set | `03_seed.js` with `EH_SCALE=5` (seeded PRNG, so the run can be repeated exactly) |
| Measured tenant | Nimbus Electronics. The second tenant's data sits in the same collections, which is realistic for the shared-collection design. |
| Method | For every experiment: (1) a forced collection scan, `hint({$natural:1})`; (2) the index under test dropped; (3) the index re-created from its saved spec. Each step records `explain('executionStats')` and the **median wall time of 30 executions** (the cursor is fully drained). |

Collection sizes during the test:

| Collection | Documents | Data | Indexes (count / size) | Avg document |
|---|---:|---:|---:|---:|
| salesOrders | 44,325 | 53.4 MB | 7 / 17.0 MB | 1,264 B (embedded lines, invoice and payments) |
| journalEntries | 87,365 | 72.3 MB | 5 / 36.8 MB | 867 B (embedded lines) |
| stockMovements | 106,469 | 27.7 MB | 4 / 27.0 MB | 272 B |
| attendance | 2,790 | 0.6 MB | 3 / 1.3 MB | 209 B |
| payrollRuns | 12 | — | 2 | embedded payslips |

The absolute times are from a laptop and will vary. The **keys examined** and **documents examined** counts are deterministic and are the main evidence.

## 2. Results: with and without each index

"Without the index" means the index under test was dropped while every other index stayed in place. That is the realistic alternative: the planner falls back to the next-best index that starts with `tenantId`.

| # | Query (application screen) | COLLSCAN: docs · median | Without the index: plan · docs · median | With the index: plan · keys / docs · median | Speed-up vs COLLSCAN |
|---|---|---|---|---|---|
| E1 | Sales order list: status = confirmed, last 60 days, newest first, 20 per page | 44,325 · 35.9 ms | SORT←FETCH←IXSCAN(tenant_customer_date) · 3,869 · 14.3 ms | LIMIT←FETCH←IXSCAN(**tenant_status_date**) · 20 / 20 · **3.3 ms** | **11.0×** |
| E2 | Customer statement: all orders of one customer, newest first | 44,325 · 45.1 ms | SORT←FETCH←IXSCAN(uq_tenant_number) · 35,499 · 82.8 ms | FETCH←IXSCAN(**tenant_customer_date**) · 221 / 221 · **10.0 ms** | **4.5×** |
| E3 | General ledger: Rent Expense, last 12 months (multikey `lines.accountId`) | 87,365 · 131.6 ms | FETCH←IXSCAN(tenant_date) · 52,959 · 162.1 ms | FETCH←IXSCAN(**tenant_account_date**) · 12 / 12 · **3.2 ms** | **41.2×** |
| E4 | Stock card: movements of one product, newest first | 106,469 · 88.1 ms | FETCH←IXSCAN(tenant_created_type) · 84,893 · 166.8 ms | FETCH←IXSCAN(**tenant_product_created**) · 1,162 / 1,162 · **17.4 ms** | **5.1×** |
| E5 | Where-used: orders containing a product (multikey `items.productId`) | 44,325 · 67.9 ms | FETCH←IXSCAN(tenant_status_date) · 35,499 · 104.1 ms | FETCH←IXSCAN(**tenant_item_product**) · 1,165 / 1,165 · **9.5 ms** | **7.2×** |
| E6 | Receivables: invoices with a balance, due before today | 44,325 · 158.0 ms | FETCH←IXSCAN(tenant_item_product) · 35,499 · 254.3 ms | FETCH←IXSCAN(**tenant_receivables**) · 5,582 / 4,160 · 143.3 ms | 1.1× |
| E7 | Attendance register for one day | 2,790 · 5.5 ms | FETCH←IXSCAN(uq_employee_day) · 60 · 7.5 ms | FETCH←IXSCAN(**tenant_date_status**) · 60 / 60 · 3.8 ms | 1.4× |
| E8 | One employee's payslips across runs (multikey `payslips.employeeId`) | 12 · 2.7 ms | FETCH←IXSCAN(uq_tenant_period) · 6 · 2.9 ms | FETCH←IXSCAN(**tenant_payslip_employee**) · 6 / 6 · 6.1 ms | 0.5× |

## 3. Additional experiments

### E9: Equality–Sort–Range (ESR) rule

Query: `{tenantId, status:'confirmed', 'totals.total' > 500,000}` sorted by `orderDate` descending, limit 20. Each variant was forced with `hint()`.

| Key order | Plan | Keys examined | Docs examined | In-memory sort | Median |
|---|---|---:|---:|---|---:|
| `tenantId, totals.total, status, orderDate` (Range first) | FETCH←SORT←IXSCAN | 23,552 | 20 | yes | 65.4 ms |
| `tenantId, status, totals.total, orderDate` (E-R-S) | FETCH←SORT←IXSCAN | 496 | 20 | yes | 4.1 ms |
| `tenantId, status, orderDate, totals.total` (**E-S-R**) | LIMIT←FETCH←IXSCAN | **22** | 20 | **no** | **2.7 ms** |

These are the same fields in three different orders. Only the ESR order streams results already sorted, so it can stop after 20 matches. Range-first reads 1,000 times more keys than ESR.

### E10: Covered query

`find({tenantId, status:'confirmed'}, {status:1, orderDate:1})`:

| Projection | Plan | Docs examined |
|---|---|---:|
| includes `_id` | PROJECTION_SIMPLE←FETCH←IXSCAN | 664 |
| `_id: 0` | **PROJECTION_COVERED←IXSCAN** | **0** |

When every projected field is in the index, MongoDB answers from the index alone. `_id` must be excluded explicitly, because it is not part of `tenant_status_date`.

### E11: Text index vs regex

| Search for "laptops" | Plan | Keys / docs | Median |
|---|---|---|---:|
| `$text` (weighted text index) | TEXT_MATCH←IXSCAN(text_search) | 17 / 34 | 1.9 ms |
| `/laptops/i` on name or description | FETCH←IXSCAN(uq_tenant_sku), every product of the tenant | 123 / 123 | 2.3 ms |

With 120 products the two take about the same time. The difference is in the work done: the regex must load every product the tenant owns, so its cost grows with the catalogue size. The text index looks up only the matching terms, and it ranks results by relevance (weights: sku 10, name 5, description 1).

## 4. Analysis

1. **Good selective indexes turn scans into direct lookups.**
   - In E1–E5 the chosen index examined exactly as many documents as it returned (docsExamined = nReturned).
   - The speed-up was 4.5× to 41×. It grows with the ratio of collection size to result size: E3 returns 12 of 87,365 entries.
2. **A wrong index can be worse than no index.**
   - In E2–E6 the planner's fallback plan was slower than a plain collection scan. It walked most of the tenant's index keys and then fetched every document in random order, while a COLLSCAN reads sequentially.
   - This is why each screen's query gets its own index, rather than relying on the generic `tenantId` prefix alone.
3. **The sort must come from the index (E1, E9).**
   - Without `tenant_status_date`, E1 sorted 3,869 documents in memory to return 20.
   - With it, the plan has no SORT stage and stops after 20 keys.
   - This is the ESR rule in practice.
4. **Low-selectivity queries gain little (E6).**
   - About 9% of all invoices are overdue with a balance, so the index still has to fetch about 4,200 large documents.
   - Further options:
     - a covered projection;
     - the `vw_invoice_balances` view;
     - the pre-aggregated `rpt_daily_sales` collection built with `$merge` in `06_aggregations.js`, which the dashboard uses instead of scanning orders.
5. **Small collections don't need indexes for speed (E7, E8).**
   - With 12 payroll documents, the index is slower than scanning because of plan overhead.
   - `tenant_payslip_employee` is kept anyway: payroll grows by one document per month per tenant, and the index makes "my payslips" independent of history length.
   - The unique indexes on these collections (`uq_employee_day`, `uq_tenant_period`) exist for **integrity**, not speed.
6. **Indexes have a cost.**
   - Index size is 32% of data size for salesOrders and 97% for stockMovements.
   - Every insert updates all of a collection's indexes. stockMovements is the most write-heavy collection (one document per stock change), so it has only four indexes.
   - Indexes that no screen needs were left out.

## 5. Index design rules derived from the results

| Rule | Evidence |
|---|---|
| Every tenant index starts with `tenantId`; enforced by a section-I test in `08_tests.js` | Tenant isolation, plus a small index range per tenant |
| Order keys Equality → Sort → Range | E9: 22 keys vs 23,552 keys |
| One index per frequent screen query, not per field | E2–E6: the fallback plans were slower than a COLLSCAN |
| Multikey indexes for embedded arrays that are searched (`items.productId`, `lines.accountId`, `payslips.employeeId`) | E3: 41×; E5: 7× |
| Partial unique indexes for optional unique fields (`barcode`, `email`, `employeeId`) | Many products without a barcode are allowed; duplicate barcodes are rejected (section E of `08_tests.js`) |
| TTL indexes for expiring data (`loginAttempts`, `passwordResets`, `notifications`) | No clean-up job is needed |
| Pre-aggregate for low-selectivity dashboard queries (`$merge` → `rpt_daily_sales`) | E6: an index alone gives only 1.1× |

To reproduce:

```
EH_SCALE=5 mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/03_seed.js
mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/07_performance.js
```

The raw results of the latest run are stored in the `perfResults` collection.
