# EnterpriseHub — Project Proposal & Requirements Analysis

**Course:** Advanced Database Management Systems — PBL + CCP (MongoDB-Based Complex Database Solution)
**Instructor:** M. Waleed Ashraf
**Project:** EnterpriseHub — a multi-tenant Enterprise Resource Planning (ERP) platform on MongoDB
**Stack:** MongoDB Community Server 9.0 (single-node replica set), mongosh, MongoDB Compass, PHP 8.5 + official MongoDB PHP driver, Bootstrap 5, Chart.js, Draw.io, Git/GitHub

---

## 1. Problem definition

Small and medium companies run HR, stock, sales, purchasing and accounting in separate spreadsheets or disconnected tools. The same fact (a sale) must be typed into several places, stock figures drift from reality, and the books rarely balance. Buying and hosting a separate ERP per company is too expensive.

**EnterpriseHub** is a Software-as-a-Service ERP in which **many independent companies (tenants) share one MongoDB deployment**, while each company sees only its own data. One business event updates every affected area at once: confirming a sales order reduces stock, issues an invoice and posts balanced accounting entries in a single atomic transaction.

### Why this is a *complex* database problem (CCP characteristics)

| Challenge | Why it is non-trivial |
|---|---|
| Multi-tenancy | Many companies in shared collections; isolation must hold in every query, index and uniqueness rule (e.g. SKU is unique *per company*, not globally). |
| Data modelling | ~30 entity types with 1:1, 1:N, M:N and hierarchical relationships; each must be embedded or referenced based on cardinality, growth, access pattern and atomicity. |
| Integrity without foreign keys | MongoDB has no foreign keys or triggers. Integrity is rebuilt from `$jsonSchema` validators, `$expr` rules, unique/partial indexes, transactions and application-level reference checks. |
| Financial correctness | Double-entry journals must always balance (Σ debit = Σ credit), enforced by the database validator. |
| Concurrency | Two clerks selling the last unit must not drive stock negative: conditional atomic updates + transactions. |
| Reporting | Monthly revenue, P&L, balance sheet, stock valuation, payroll and ageing reports require multi-stage aggregation pipelines with `$lookup`, `$unwind`, `$group`, `$facet`, `$bucket`, window functions. |
| Performance | High-volume collections (stock movements, attendance, orders) need compound indexes designed with the Equality–Sort–Range rule, verified with `explain("executionStats")`. |
| Data lifecycle | Login attempts and reset tokens must expire automatically (TTL indexes); history must be kept immutably (append-only ledgers). |

---

## 2. Stakeholders and users

| Actor | Needs |
|---|---|
| **Super Administrator** (platform staff) | Approve/suspend companies, manage subscription plans, platform statistics, activity monitoring, backups. Must *not* see companies' business data. |
| **Company Administrator** | Company profile and settings, users, roles and permissions, all modules, analytics. |
| **Employees / functional roles** (HR Manager, Accountant, Sales Officer, Store Keeper, Purchase Officer, Employee) | Only the modules their role allows; self-service (profile, attendance, leave, payslips). |

---

## 3. Functional requirements

| # | Module | Requirements |
|---|---|---|
| FR-1 | Platform | Company self-registration (pending → approved/rejected), suspension/reactivation, subscription plans with limits, platform statistics, activity log, backup. |
| FR-2 | Identity & access | Sign-in with company code + e-mail + password; forgot/reset password; roles with permission sets; users with one or more roles; account lockout after repeated failures. |
| FR-3 | HR | Departments (with manager), employees (with reporting manager, salary, salary history), attendance (one record per employee per day), leave types, leave allocations, leave requests and approval, monthly payroll with payslips, performance reviews. |
| FR-4 | Inventory | Category tree, products (SKU, barcode, prices, reorder level, average cost), multiple warehouses, stock per warehouse, stock in/out (adjustments), transfers, low-stock alerts, append-only movement history, inventory valuation. |
| FR-5 | Sales | Customers with credit limit, sales orders with lines and discounts, confirmation (stock issue + invoice + journal), invoice PDF, payments, customer balances, sales analytics. |
| FR-6 | Procurement | Suppliers, purchase requests, purchase orders, goods receipts (partial), supplier invoices and payments, purchase history. |
| FR-7 | Finance | Chart of accounts (tree), manual journals, income/expense, general ledger, receivables, payables, trial balance, profit & loss, balance sheet. |
| FR-8 | Reports | Dashboards and reports built with aggregation pipelines; CSV export. |
| FR-9 | Cross-cutting | Notifications, activity log, audit trail of sensitive changes. |

## 4. Non-functional requirements

| # | Requirement | Measure |
|---|---|---|
| NFR-1 | Tenant isolation | No API call can read or change another company's documents (verified by tests). |
| NFR-2 | Integrity | Invalid, incomplete or duplicate documents are rejected by the database (validators + unique indexes), not only by the UI. |
| NFR-3 | Atomicity | Multi-document business operations commit fully or not at all (transactions on a replica set). |
| NFR-4 | Performance | Key queries use indexes (IXSCAN, `totalDocsExamined ≈ nReturned`), verified with `explain()` on a large sample dataset. |
| NFR-5 | Security | Hashed passwords, CSRF protection, server-side session tenant, input validation, output escaping, least-privilege database user. |
| NFR-6 | Auditability | Who changed what and when, for financial and salary changes. |
| NFR-7 | Recoverability | `mongodump`/`mongorestore` backup and restore procedure. |

---

## 5. Entities, relationships and constraints

### 5.1 Entities
Platform: **Plan, Tenant, PlatformAdmin** · Identity: **Permission, Role, User, PasswordReset, LoginAttempt** · HR: **Department, Employee, Attendance, LeaveRequest, PayrollRun/Payslip, PerformanceReview** · Inventory: **Category, Product, Warehouse, StockMovement, StockTransfer** · Sales: **Customer, SalesOrder (+Invoice, Payment)** · Procurement: **Supplier, PurchaseRequest, PurchaseOrder (+GoodsReceipt), SupplierInvoice (+Payment)** · Finance: **Account, JournalEntry (+Lines)** · Cross-cutting: **Counter, Notification, ActivityLog, AuditLog, BackupLog**.

### 5.2 Relationships

| Relationship | Cardinality | Example |
|---|---|---|
| Tenant – Settings | 1:1 | each company has exactly one settings object |
| User – Employee | 1:1 (optional) | an employee may have a login |
| SalesOrder – Invoice | 1:1 | a confirmed order has one invoice |
| Tenant – everything | 1:N | every business document belongs to one company |
| Department – Employees | 1:N | |
| Customer – SalesOrders | 1:N | |
| SalesOrder – Lines | 1:N (bounded) | |
| Invoice – Payments | 1:N (bounded) | |
| JournalEntry – Lines | 1:N (bounded, ≥ 2) | |
| User – Roles | M:N | a user may hold several roles |
| Role – Permissions | M:N | |
| Product – Warehouses | M:N (with quantity) | stock per warehouse |
| Employee – Employee (manager) | recursive 1:N | org chart |
| Category – Category | recursive tree | |
| Account – Account | recursive tree | chart of accounts |

### 5.3 Constraints (business rules)

| # | Constraint |
|---|---|
| C-1 | Company code: unique, lowercase letters/digits/dashes, 3–60 chars. |
| C-2 | Unique **per company**: user e-mail, employee code, SKU, barcode (when present), customer/supplier code, order/invoice/PO numbers, account code. |
| C-3 | One attendance record per employee per day. |
| C-4 | Stock quantity per warehouse can never be negative. |
| C-5 | A journal entry has ≥ 2 lines; each line is debit **or** credit (> 0); Σ debit = Σ credit. |
| C-6 | Amounts and quantities ≥ 0 (quantities on lines > 0); percentages 0–100; rating 1–5. |
| C-7 | Date order: due ≥ issue, leave end ≥ start, check-out > check-in. |
| C-8 | Enumerations: statuses (draft → confirmed …), account types, movement types. |
| C-9 | Every tenant document carries `tenantId`; references must point to documents of the same tenant. |
| C-10 | Payments cannot exceed the outstanding balance; goods received cannot exceed quantity ordered. |
| C-11 | Login attempts and reset tokens expire automatically. |

---

## 6. Scope mapping to the course briefs

| Brief requirement | Where it is delivered |
|---|---|
| Problem selection & requirements | this document |
| Data modelling + embed/reference justification + alternatives | `02-database-design.md`, `design/enterprisehub-model.drawio` |
| Collections + sample data | `mongodb/01_collections.js`, `mongodb/03_seed.js` |
| CRUD | `mongodb/04_crud.js` and the PHP application |
| Advanced queries | `mongodb/05_queries.js` |
| Aggregation reports | `mongodb/06_aggregations.js`, reports module |
| Schema validation & integrity | `mongodb/01_collections.js` (`$jsonSchema` + `$expr`) |
| Indexes & `explain()` comparison | `mongodb/02_indexes.js`, `mongodb/07_performance.js`, `docs/mongodb/03-performance-results.md` |
| Testing (duplicates, invalid data, missing fields, performance) | `mongodb/08_tests.js`, application test suites |
| Report, GitHub, demonstration | `docs/mongodb/final-report.md`, repository, demo script |
