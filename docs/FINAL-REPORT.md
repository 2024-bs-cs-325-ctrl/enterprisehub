# EnterpriseHub: final report

**Course:** Advanced Database Management Systems, PBL/CCP (MongoDB)
**System:** EnterpriseHub, a multi-tenant (SaaS) ERP for small and medium companies
**Stack:** MongoDB 9.0 (replica set), PHP 8 (OOP, MVC, `mongodb` extension), Bootstrap 5, Chart.js
**Date:** 22 December 2026

---

## 1. Problem and scope

Small companies run sales, stock, purchasing, HR and accounts in separate spreadsheets, so the numbers never agree. EnterpriseHub is one hosted system that many companies share. Each company sees only its own data, and its features depend on its subscription plan.

| Area | Delivered |
|---|---|
| Platform (super administrator) | company approval and suspension, plans and limits, platform reports, backups, audit |
| Company administration | users, roles and a permission matrix, settings, leave types, activity log, notifications |
| HR | departments, employees (reporting tree), attendance, leave, payroll, performance reviews, employee self-service |
| Inventory | category tree, warehouses, products, stock movements, adjustments, transfers, valuation |
| Sales | customers, orders, invoices, payments, ageing, printable invoice |
| Procurement | suppliers, purchase requests, purchase orders, partial goods receipts, supplier invoices, payments |
| Finance | chart of accounts, double-entry journals, reversals, ledger, trial balance, P&L, balance sheet |
| Reports | 6 dashboards (KPIs, charts, tables, CSV) and a role-aware home dashboard |

Detailed requirements: [mongodb/01-proposal-and-requirements.md](mongodb/01-proposal-and-requirements.md).

## 2. Database design (MongoDB)

**Size:**
- 34 collections, all with `$jsonSchema` validation (`strict` / `error`)
- 5 read-only views and 115 indexes
- demo data at scale 1: **243,571 documents** for 3 companies

Full design: [mongodb/02-database-design.md](mongodb/02-database-design.md).

**Embedding versus referencing.** We embedded when the child data is always read with its parent, is bounded in size, and must change atomically with it:

| Embedded | Why |
|---|---|
| order lines, invoice and payments inside a sales order | read together; a single-document update is atomic |
| journal lines inside a journal entry | Σ debit = Σ credit is checked by the validator on one document |
| payslips inside a payroll run | bounded by the number of employees; approved as a unit |
| per-warehouse stock inside a product | the conditional `$elemMatch` decrement makes overselling impossible |
| customer, product and price snapshots | the invoice must not change when the master data changes later |

We referenced when the related data is unbounded or shared: customers, suppliers, products, employees, users and stock movements (an append-only ledger with more than 100k documents). The category hierarchy uses the ancestors/path tree pattern. Document numbers come from a `counters` collection updated with `$inc`.

**Multi-tenancy:** shared collections with a `tenantId` field.
- `tenantId` comes from the session only, never from the request.
- Every index starts with `tenantId`, and unique keys are tenant-scoped.
- Database-per-tenant and collection-per-tenant were evaluated and rejected (§2 of the design document).

**Integrity:**
- validators, including `$expr` cross-field rules
- unique and partial-unique indexes
- multi-document transactions for every business operation that touches more than one document (confirm order, receive goods, payroll, journal posting)
- TTL indexes for expiring data
- a field-level audit trail

**Querying:**
- CRUD, plus aggregations using `$lookup`, `$facet`, `$group`, `$bucket`, `$setWindowFields` (running balances, moving averages) and `$graphLookup` (reporting lines)
- pipeline updates

Scripts: `mongodb/04_crud.js`, `05_queries.js`, `06_aggregations.js`.

## 3. Alternative design: relational (MySQL)

Before the move to MongoDB, the same system was designed and built on MySQL 8 / MariaDB. That design is kept as the alternative.
- Design and data dictionary: `docs/02-phase2-database-design.md` and `docs/data-dictionary.md`
- DDL: `database/schema.sql` (53 tables), `indexes.sql`, `procedures.sql`

| Concern | MySQL design | MongoDB design | Assessment |
|---|---|---|---|
| Order with lines, invoice, payments | 4 tables, joined on every read | 1 document | Mongo: fewer reads and an atomic single-document update; MySQL: easier ad-hoc line-level SQL |
| Balanced journal (Σ Dr = Σ Cr) | needs a trigger or procedure (a CHECK cannot span rows) | validator `$expr` on the embedded lines | Mongo enforces it in the schema itself |
| Referential integrity | foreign keys, declarative | application checks inside transactions | **MySQL is stronger**; Mongo depends on disciplined service code and tests |
| Unique per tenant | `UNIQUE(tenant_id, sku)` | compound unique index | equivalent |
| Historical prices on invoices | copy columns into the line table | snapshot sub-document | equivalent idea; more natural as a document |
| Hierarchies (categories, reporting lines) | recursive CTE | ancestors array, `$graphLookup` | both fine; ancestors make subtree queries a single index lookup |
| Reporting | SQL `GROUP BY`, window functions | aggregation pipeline, `$facet` and `$setWindowFields` | similar power; `$facet` returns a whole dashboard in one round trip |
| Schema evolution (plan features, settings) | `ALTER TABLE` or EAV tables | optional fields, versioned by the validator | Mongo is more flexible |
| Transactions | always available | needs a replica set | MySQL is simpler to operate |
| Horizontal scale-out | manual sharding | shard key `{tenantId, …}` is ready | Mongo design scales out by tenant |

**Conclusion:** For this workload (document-shaped business records read whole, per-tenant access, flexible plan features), the MongoDB design gives simpler reads, atomic updates of one record, and built-in validation of aggregate rules. The cost is weaker referential integrity, which we covered with transactions, tenant-aware reference checks and an automated test suite. A team that needed heavy ad-hoc cross-entity SQL would be better served by the relational design.

## 4. Indexing and performance

Measured with `explain('executionStats')`, the median of 30 runs, at scale 5. Source: `mongodb/07_performance.js`. Full results: [mongodb/03-performance-results.md](mongodb/03-performance-results.md).

| Experiment | Without a suitable index | With the index |
|---|---|---|
| E3 general ledger of one account (multikey) | 87,365 docs scanned, 131.6 ms | 12 keys / 12 docs, 3.2 ms (**41.2×**) |
| E1 order list (status, date, page of 20) | 44,325 docs, 35.9 ms | 20 / 20, 3.3 ms (**11×**) |
| E9 ESR rule: same 4 fields, 3 orders | range-first order: 23,552 keys and an in-memory sort | **E-S-R order: 22 keys, no sort** |

We also reported the cases where an index **did not** pay off: E6, where the query was not selective, and E8, a 12-document collection. We kept the E8 index for growth.

## 5. Security

* **Application:**
  * the tenant is taken from the session
  * RBAC is checked on the server for every route
  * CSRF tokens; a CSP without inline scripts
  * hashed passwords, login throttling
  * audit logs and a CSV formula-injection guard
* **Database:**
  * SCRAM authentication with a keyfile
  * a least-privilege app role (`ehApp`: CRUD on one database only, so it cannot drop collections, change validators or create users)
  * a separate backup user
  * verified with 20/20 checks on a temporary authenticated instance

Details: [mongodb/07-security-hardening.md](mongodb/07-security-hardening.md).

## 6. Testing

| Suite | Result |
|---|---|
| Database tests (`08_tests.js`) | 104/104 |
| Auth and tenancy API | 55/55 |
| Platform API | 73/73 |
| ERP API (phases 6–11) | 95/95 |
| Browser UI in headless Chrome | 66/66 |
| MongoDB authentication | 20/20 |

The ERP suite also checks accounting invariants after every run:
- the trial balance balances
- the balance sheet balances
- the Inventory GL equals Σ qty × average cost

The tests found 7 real defects, all fixed ([TESTING.md](TESTING.md)).

## 7. Limitations and future work

* Referential integrity lives in application code, not the database (see §3).
* Single-node replica set: no high availability yet. The next step is three members, then sharding on `tenantId`.
* The development server still runs without authentication. Switching over takes 4 documented steps.
* Not done: multi-currency, bank reconciliation, e-mail delivery (notifications are in-app only).

## 8. Deliverables index

| Deliverable | Location |
|---|---|
| Proposal and requirements | `docs/mongodb/01-proposal-and-requirements.md` |
| Entities, constraints, collections, embed/reference justification | `docs/mongodb/02-database-design.md` |
| Schema validation, views | `mongodb/01_collections.js` |
| Indexes | `mongodb/02_indexes.js` |
| Sample data | `mongodb/03_seed.js` (seeded and reproducible; `EH_SCALE`) |
| CRUD, queries, aggregations | `mongodb/04_crud.js`, `05_queries.js`, `06_aggregations.js` |
| Performance / explain() | `mongodb/07_performance.js`, `docs/mongodb/03-performance-results.md` |
| Test cases | `mongodb/08_tests.js`, `tests/api/*`, `tests/browser/ui_smoke.js`, `docs/TESTING.md` |
| Security | `mongodb/09_security.js`, `mongodb/security/*` |
| Alternative design | `database/*.sql`, `docs/02-phase2-database-design.md` |
| Application | `app/`, `public/`, `routes/`; API reference in `docs/API.md` |
| Install, demo, viva | `docs/INSTALL.md`, `docs/DEMO-SCRIPT.md`, `docs/VIVA-NOTES.md` |
