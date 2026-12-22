# EnterpriseHub — MongoDB Database Design

> Database: `enterprisehub` on MongoDB 9.0 (single-node replica set `rs0`, required for multi-document transactions).
> Implementation: `mongodb/01_collections.js` (collections + validators), `mongodb/02_indexes.js` (indexes).
> Diagram: `design/enterprisehub-model.drawio`.

---

## 1. Modelling method

Each relationship was decided with the same five questions (MongoDB's "data modelling for access patterns" approach):

| Question | Favours **embedding** when… | Favours **referencing** when… |
|---|---|---|
| Cardinality / growth | the "many" side is small and **bounded** (one-to-few) | it is large or **unbounded** (one-to-many / one-to-zillions) |
| Access pattern | child is almost always read **with** the parent | child is queried **on its own** or across parents |
| Atomicity | parent and child must change **together** (single-document atomicity) | they change independently |
| Independence / sharing | child has no life outside the parent | child is shared by many parents or is an entity in its own right |
| Document size | stays far below the 16 MB limit | could approach it |

**Snapshot pattern:** when a document must remember a value *as it was* (customer name on an invoice, unit price on an order line, salary on a payslip), the value is copied in. This is not redundancy in the relational sense: it is historical data that must not change when the master record changes.

---

## 2. Multi-tenancy design — alternatives evaluated

| Approach | Isolation | Operations | Indexes / scale | Decision |
|---|---|---|---|---|
| **Database per tenant** | strongest (separate DB) | new DB + validators + indexes per sign-up; cross-tenant platform statistics need N queries | thousands of DBs × ~30 collections × indexes → huge file/handle count | rejected |
| **Collection per tenant** (`orders_acme`) | good | same proliferation problem; code must build collection names dynamically (injection risk) | collection count explodes | rejected |
| **Shared collections + `tenantId` field** | logical — must be enforced in every query | one schema, one set of validators and indexes; platform statistics = one aggregation | every index leads with `tenantId`, so each tenant is a contiguous index range | **chosen** |

**How isolation is enforced (defence in depth):**
1. **Session-bound tenant** — the PHP app reads `tenantId` only from the server-side session, never from the request.
2. **Tenant-scoped repository** — every `find/update/delete/aggregate` built by the data-access layer automatically adds `{tenantId: <session tenant>}` (aggregations get it as the first `$match`); inserts overwrite any client-supplied `tenantId`.
3. **Validators** — `tenantId` is `required` and `bsonType: objectId` in every tenant collection.
4. **Tenant-scoped uniqueness** — unique indexes are compound with `tenantId` (`{tenantId:1, sku:1}`), so two companies may use the same SKU but one company cannot duplicate it.
5. **Reference checks** — before saving a reference (e.g. `customerId` on an order) the service verifies the referenced document exists **with the same `tenantId`**, inside the same transaction.

---

## 3. Integrity: relational mechanism → MongoDB mechanism

| Relational (MySQL design, Phase 2) | MongoDB implementation |
|---|---|
| `NOT NULL`, data types | `$jsonSchema` `required` + `bsonType` |
| `CHECK (qty >= 0)`, `ENUM`, ranges | `$jsonSchema` `minimum`, `enum`, `pattern`, `minLength`, `minItems` |
| Cross-column CHECK (`due_date >= invoice_date`) | validator `$expr` |
| Aggregate rule (Σ debit = Σ credit) — needed a trigger in MySQL | validator `$expr: {$eq: [{$sum: "$lines.debit"}, {$sum: "$lines.credit"}]}` — **enforced by the database** |
| `UNIQUE (tenant_id, sku)` | unique compound index `{tenantId:1, sku:1}` |
| Unique-when-present (`barcode`) | unique **partial** index (`partialFilterExpression: {barcode: {$type: "string"}}`) |
| Foreign key | reference + tenant-aware existence check in a transaction; `$lookup` to join |
| Trigger (stock update, audit) | service code inside the same multi-document transaction; audit document written in the transaction |
| Stored procedure | service method using a `ClientSession` transaction (`startTransaction` / `commitTransaction` / `abortTransaction`) |
| View | MongoDB read-only **views** (`db.createView`) and on-demand materialised views (`$merge`) |
| Sequence / AUTO_INCREMENT for document numbers | `counters` collection + atomic `findOneAndUpdate({$inc})` |
| Row expiry job | **TTL indexes** (`expireAfterSeconds`) |

Validation level is `strict` and action `error` for every collection, so invalid inserts **and updates** are rejected.

---

## 4. Collections

Notation: **PK** `_id` (ObjectId unless stated) · **ref→** reference · **[ ]** embedded array · **{ }** embedded document · *snapshot* = copied historical value · *(TTL)* auto-expiring.

### 4.1 Platform (global — no `tenantId`)

**plans** — `code` (unique), `name`, `description`, `priceMonthly` (Decimal128 ≥ 0), `limits {users, employees, warehouses}` (int ≥ 1), `isActive`.

**platformAdmins** — `name`, `email` (unique), `passwordHash`, `isActive`, `lastLoginAt`.

**tenants** — `name`, `slug` (unique company code, pattern), `email`, `phone`, `address {line, city, country}`, `taxNumber`, `status` (`pending|active|suspended|rejected`), `statusReason`, `approvedAt`, `approvedBy` ref→platformAdmins,
`settings { currency, timezone, salesTaxRate, payrollTaxRate, workingDaysPerMonth, prefixes{…}, lowStockAlerts, leaveTypes[ {_id, name, daysPerYear, isPaid} ] }`,
`subscription { planId, planCode, planName, priceMonthly, limits{…}, startDate }`,
`subscriptionHistory [ {planCode, priceMonthly, startDate, endDate, status} ]`.

| Decision | Reason |
|---|---|
| `settings` **embedded** (1:1) | always loaded with the tenant on every request; never queried alone; one read instead of two |
| `leaveTypes` embedded in settings | one-to-few (≈4–10), configuration data, read with settings |
| `subscription` embedded with plan **snapshot** | the price/limits agreed at signing must not change if the plan catalogue changes |
| `subscriptionHistory` embedded | one-to-few (a few changes per year), only read on the tenant's detail page |

### 4.2 Identity & access

**permissions** (global catalogue) — `code` (unique, e.g. `sales.confirm`), `module`, `description`.

**roles** — `tenantId`, `name` (unique per tenant), `description`, `isSystem`, `permissions [ "sales.view", … ]`.
- **M:N roles↔permissions** resolved by an **embedded array of permission codes**: the catalogue is small (35) and static, a role is always loaded with its permissions, and a junction collection would cost an extra query per request. Multikey index on `permissions` lets us find "which roles grant X".

**users** — `tenantId`, `name`, `email` (unique per tenant), `passwordHash`, `phone`, `isOwner`, `status`, `roleIds [ref→roles]`, `employeeId` ref→employees (unique per tenant when present → **1:1**), `lastLoginAt`.
- **M:N users↔roles** as an **array of references**: roles are shared by many users (cannot embed copies — renaming a role would require updating every user), and a user has few roles.

**passwordResets** — `tenantId`, `userId`, `tokenHash` (unique), `expiresAt` *(TTL index → deleted automatically)*, `usedAt`.

**loginAttempts** — `tenantSlug`, `email`, `ip`, `success`, `attemptedAt` *(TTL 15 min)*. The TTL index *is* the throttling window: counting documents = failures in the last 15 minutes.

### 4.3 Human resources

**departments** — `tenantId`, `code` & `name` (unique per tenant), `description`, `managerId` ref→employees, `isActive`.

**employees** — `tenantId`, `code` (unique/tenant), `firstName`, `lastName`, `email` (unique/tenant), `phone`, `nationalId` (unique/tenant, partial), `dateOfBirth`, `gender`, `hireDate`, `terminationDate`, `departmentId` ref, `designation` (string), `managerId` ref→employees (recursive), `employmentType`, `status`,
`salary { basic, allowances, deductions }`,
`salaryHistory [ {basic, allowances, deductions, effectiveFrom, reason, changedBy} ]`,
`leaveAllocations [ {year, leaveTypeId, days} ]`, `bankAccount`, `address`.

| Decision | Reason |
|---|---|
| `departmentId`, `managerId` **referenced** | departments/managers are independent entities shared by many employees |
| `salaryHistory` **embedded** | bounded (a few changes per year), always shown with the employee; the salary update and its history entry are written in **one atomic single-document update** — replaces the MySQL audit trigger |
| `leaveAllocations` embedded | one-to-few per year |

**attendance** — `tenantId`, `employeeId`, `date`, `checkIn`, `checkOut`, `status`, `workedMinutes`, `remarks`. Unique `{tenantId, employeeId, date}`.
- **Referenced, separate collection**: one document per employee per working day is **unbounded** (≈ 260/year/employee), and the main queries are "everyone on date D" and "month M for payroll" — across employees.

**leaveRequests** — `tenantId`, `employeeId`, `employeeName` *(snapshot)*, `leaveTypeId`, `leaveTypeName` *(snapshot)*, `startDate`, `endDate`, `days`, `reason`, `status`, `review {by, at, comment}`.
- Separate: workflow documents queried by status ("pending approvals") across all employees.

**payrollRuns** — `tenantId`, `period {year, month}` (unique per tenant), `status`, `totals {gross, deductions, net}`, `journalEntryId`, `paymentJournalEntryId`, `processedBy`, `approvedBy`, `approvedAt`, `paidAt`,
`payslips [ {employeeId, employeeCode, employeeName, department, basic, allowances, deductions, workingDays, paidDays, unpaidLeaveDays, leaveDeduction, tax, gross, net} ]`.
- **Payslips embedded**: created, approved and paid **together** as one unit; immutable **snapshot** of salaries; bounded by head-count (10,000 employees × ~0.5 KB ≈ 5 MB < 16 MB, so the largest plan fits). *Alternative considered:* separate `payslips` collection (needed only if a company exceeded ~30,000 employees, or for very frequent single-payslip queries — "my payslips" is served by a multikey index on `payslips.employeeId`).

**performanceReviews** — `tenantId`, `employeeId`, `reviewerId`, `period {start, end}`, `rating` (1–5), `goals`, `strengths`, `improvements`, `comments`, `status`.

### 4.4 Inventory

**categories** — `tenantId`, `name` (unique/tenant), `parentId`, `ancestors [ids]`, `path` ("Electronics/Phones").
- **Tree pattern**: parent reference + **array of ancestors** — "all products under Electronics, at any depth" is one indexed query (`{ancestors: id}`) instead of a recursive walk. `$graphLookup` is shown as the alternative.

**warehouses** — `tenantId`, `code`, `name` (unique/tenant), `address`, `managerId`, `isActive`.

**products** — `tenantId`, `sku` (unique/tenant), `barcode` (unique/tenant, partial), `name`, `description`, `categoryId` ref, `unit`, `salePrice`, `avgCost` (moving average), `reorderLevel`, `isActive`,
`stock [ {warehouseId, qty} ]` (qty ≥ 0), `totalQty`.

| Decision | Reason |
|---|---|
| **stock per warehouse embedded** in the product (the M:N product↔warehouse with attribute `qty`) | bounded by the number of warehouses (≤ 50 on the largest plan); the availability check and the decrement are **one atomic conditional update**: `updateOne({_id, stock: {$elemMatch: {warehouseId: w, qty: {$gte: q}}}}, {$inc: {"stock.$.qty": -q, totalQty: -q}})` — if it matches nothing, stock was insufficient (no race condition, no negative stock) |
| *Alternative:* separate `stockLevels` collection | needed only for thousands of warehouses; would require a transaction for every product + stock read |

**stockMovements** — `tenantId`, `productId`, `warehouseId`, `type` (`opening|purchase_receipt|sale|transfer_in|transfer_out|adjustment_in|adjustment_out`), `qty` (> 0), `qtyChange` (signed), `unitCost`, `reason`, `ref {type, id, number}`, `createdBy`, `createdAt`.
- **Separate, append-only**: unbounded (the largest collection), audited history, queried by product, by date range and by type. *Alternative considered:* a **time-series collection** — rejected because it does not support the unique/secondary-index patterns and per-document updates needed elsewhere, and documents here are queried by product more than by time.

**stockTransfers** — `tenantId`, `number`, `fromWarehouseId`, `toWarehouseId` (≠ from, `$expr`), `date`, `status`, `items [ {productId, sku, name, qty} ]`, `completedBy`, `completedAt`.

### 4.5 Sales

**customers** — `tenantId`, `code` (unique/tenant), `name`, `email` (unique/tenant, partial), `phone`, `address {…}`, `taxNumber`, `creditLimit`, `isActive`.

**salesOrders** — `tenantId`, `number` (unique/tenant), `customer {_id, code, name}` *(reference + snapshot)*, `warehouseId`, `orderDate`, `status` (`draft|confirmed|delivered|cancelled`), `taxRate`,
`items [ {productId, sku, name, qty, unitPrice, discountPct, lineTotal, unitCost} ]`,
`totals {subtotal, tax, total, cost}`,
`invoice { number, date, dueDate, subtotal, tax, total, status, journalEntryId, payments [ {number, date, amount, method, reference, accountId, journalEntryId} ], amountPaid, balance }`,
`createdBy`, `confirmedBy`, `confirmedAt`.

| Decision | Reason |
|---|---|
| `items` embedded | one-to-few, never queried without the order, written with the order; **unit price snapshot** |
| `customer` = reference **+ snapshot** of code/name | lists show the name without a `$lookup`; the `_id` keeps the relationship for balances and history |
| **invoice embedded (1:1)** | an invoice exists only for its order, is shown with it and must be created atomically with the order's confirmation |
| payments embedded in the invoice | one-to-few (typically 1–3 instalments); the overpayment check and the push happen in **one conditional update** (`{"invoice.balance": {$gte: amount}}`) |
| `invoice.number` unique per tenant | partial unique index (only documents that have an invoice) |

### 4.6 Procurement

**suppliers** — like customers; `paymentTermsDays` (0–365).

**purchaseRequests** — `tenantId`, `number`, `requestedBy`, `departmentId`, `date`, `requiredBy`, `justification`, `status`, `items [ {productId, sku, name, qty, estUnitCost} ]`, `review {…}`.

**purchaseOrders** — `tenantId`, `number`, `supplier {_id, code, name}` (ref + snapshot), `purchaseRequestId`, `warehouseId`, `orderDate`, `expectedDate`, `taxRate`, `status` (`draft|approved|partially_received|received|cancelled`),
`items [ {productId, sku, name, qtyOrdered, qtyReceived, unitCost, lineTotal} ]`, `totals {…}`,
`receipts [ {number, date, receivedBy, journalEntryId, lines [ {productId, qty, unitCost} ]} ]`.
- Goods receipts **embedded** (one-to-few per PO); `qtyReceived` on each line makes the "cannot receive more than ordered" rule a single conditional update.

**supplierInvoices** — `tenantId`, `purchaseOrderId`, `supplier {_id, name}` *(snapshot)*, `invoiceNumber` (unique per tenant + supplier), `date`, `dueDate`, `subtotal`, `tax`, `total`, `status`, `journalEntryId`, `payments [ {…} ]`, `amountPaid`, `balance`.
- **Separate** from the PO: a PO can be billed by several invoices and invoices are queried on their own (payables ageing).

### 4.7 Finance

**accounts** — `tenantId`, `code` (unique/tenant), `name`, `type` (`asset|liability|equity|revenue|expense`), `parentId`, `isGroup`, `systemKey` (unique/tenant, partial: `AR`, `AP`, `CASH`, …), `isActive`.

**journalEntries** — `tenantId`, `number` (unique/tenant), `date`, `description`, `source {type, id, number}`, `status` (`posted|void`), `lines [ {accountId, accountCode, accountName, debit, credit, memo} ]` (≥ 2), `totals {debit, credit}`, `party` (income/expense payee), `createdBy`, `postedAt`.
- **Lines embedded**: an entry is meaningless without its lines; they are written together; embedding makes the **balance rule enforceable by the validator** on one document (in MySQL this needed a trigger plus a procedure).
- Income and expense records are journal entries with `source.type` `income|expense` (no separate collection).

### 4.8 Cross-cutting

**counters** — `_id: "<tenantId>:SO"`, `seq`. `findOneAndUpdate({$inc: {seq: 1}}, {upsert: true})` gives gap-free-under-commit document numbers per tenant (SO-000001…).

**notifications** — `tenantId`, `userId`, `type`, `title`, `message`, `link`, `isRead`, `createdAt` *(TTL 180 days)*.

**activityLogs** — `tenantId` (nullable for platform events), `actor {type, id, name}`, `action`, `entity {type, id}`, `description`, `ip`, `userAgent`, `createdAt`.

**auditLogs** — `tenantId`, `collection`, `documentId`, `action`, `before`, `after`, `changedBy`, `createdAt` — written **inside the same transaction** as the change it records, so an aborted change leaves no audit entry.

**backups** — `adminId`, `scope`, `tenantId`, `file`, `sizeBytes`, `status`, `createdAt`.

**Total: 32 collections** (+ 5 read-only views, + the `rpt_daily_sales` reporting collection built by `$merge`).

---

## 5. Read-only views (`db.createView`)

| View | Pipeline (summary) |
|---|---|
| `vw_inventory_overview` | products → `$unwind stock` → `$lookup` warehouse → value = qty × avgCost, `lowStock` flag |
| `vw_invoice_balances` | salesOrders with invoice → project number, customer, total, paid, balance, `ageDays`, ageing bucket |
| `vw_monthly_sales` | confirmed orders → `$group` by tenant + year-month |
| `vw_trial_balance` | journalEntries → `$unwind lines` → `$group` by tenant + account |
| `vw_employee_overview` | employees → `$lookup` department & manager |

Views do not store data; the application always adds `{$match: {tenantId}}` first.

---

## 6. Index design (summary — full list in `mongodb/02_indexes.js`)

Rules: (1) every tenant index starts with `tenantId`; (2) **Equality → Sort → Range** order; (3) unique indexes express business keys; (4) partial indexes for optional unique fields; (5) TTL for expiring data; (6) a text index for product search; (7) indexes are justified by a query in `05_queries.js`/`06_aggregations.js` and measured in `07_performance.js`.

| Collection | Index | Purpose |
|---|---|---|
| tenants | `{slug:1}` unique | sign-in by company code |
| users | `{tenantId:1, email:1}` unique; `{tenantId:1, employeeId:1}` unique partial | login; 1:1 link |
| products | `{tenantId:1, sku:1}` unique; `{tenantId:1, barcode:1}` unique partial; `{tenantId:1, categoryId:1}`; text `{name, sku, description}` | lookups, search |
| stockMovements | `{tenantId:1, productId:1, createdAt:-1}`; `{tenantId:1, createdAt:-1, type:1}` | product history; period reports |
| attendance | `{tenantId:1, employeeId:1, date:1}` unique; `{tenantId:1, date:1, status:1}` | one/day; daily board |
| salesOrders | `{tenantId:1, number:1}` unique; `{tenantId:1, status:1, orderDate:-1}`; `{tenantId:1, "customer._id":1, orderDate:-1}`; `{tenantId:1, "invoice.number":1}` unique partial | lists, customer history, invoices |
| journalEntries | `{tenantId:1, number:1}` unique; `{tenantId:1, date:-1}`; `{tenantId:1, "lines.accountId":1, date:1}` (multikey) | ledger, statements |
| loginAttempts | `{attemptedAt:1}` TTL 900 s; `{email:1, tenantSlug:1}` | throttling |
| passwordResets | `{expiresAt:1}` TTL 0; `{tokenHash:1}` unique | reset flow |

---

## 7. Transactions

Multi-document transactions (replica set `rs0`, `readConcern: snapshot`, `writeConcern: majority`) are used for every operation that changes more than one document:

| Operation | Documents changed atomically |
|---|---|
| Register company | tenant, roles, accounts, departments, warehouses, user, counters |
| Confirm sales order | product stock (conditional `$inc` per line), stock movements, sales order (status + invoice), journal entry, counters, audit log |
| Record customer payment | sales order invoice (conditional push), journal entry |
| Receive goods | purchase order (lines + receipt + status), products (stock + moving-average cost), stock movements, journal entry |
| Transfer stock | 2 × product stock updates per line, movements, transfer |
| Approve / pay payroll | payroll run, journal entry |

On any error the transaction is aborted and **no** document is changed (verified by tests).
