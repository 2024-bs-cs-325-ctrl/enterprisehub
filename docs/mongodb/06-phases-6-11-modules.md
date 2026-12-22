# EnterpriseHub — Phases 6–11: business modules

Phases 6–11 add the company-side modules on top of the MongoDB data layer:
- company administration
- HR
- inventory
- sales
- procurement
- finance
- reports
- notifications

Each module has a JSON API (`app/Controllers/Api/Erp/*`), business services (`app/Services/Erp/*`) and server-rendered page shells with one script per module (`public/assets/js/erp/*`).

## 1. Files

| Area | Files |
|---|---|
| Services | `Ledger.php` (posting engine), `Stock.php` (issue/receive, moving average), `Sales.php`, `Procurement.php`, `Hr.php`, `Notifier.php`, `Audit.php` |
| API controllers | `AdminController`, `LookupController`, `HrController`, `SelfController`, `InventoryController`, `SalesController`, `ProcurementController`, `FinanceController`, `ReportController`, shared trait `Concerns` |
| Core additions | `ListQuery::scoped()/range()`, `Validator::rows()` (line items), `Unique::guard()` (duplicate-key → field error) |
| Pages | `Web/ErpPageController.php` (one registry of 36 pages + 2 printable documents), `Views/erp/page.php`, `Views/erp/print.php`, `Config/navigation.php` |
| Front end | `crud.js` (forms, modals, line editor, tabs, charts), `bell.js` (notifications), `erp/{admin,hr,self,inventory,sales,procurement,finance,reports,dashboard,print}.js` |
| Tests | `tests/api/erp_test.php` (95 checks), `tests/browser/ui_smoke.js` (66 checks in headless Chrome) |
| Routes | `routes/api.php` (145 endpoints, see `docs/API.md`), `routes/web.php` |

## 2. Features by phase

**Phase 6 — company administration.**
- Users:
  - create, edit, deactivate, set password
  - the plan's user limit is checked inside a transaction
  - the owner cannot be deactivated, and nobody can deactivate themselves
- Roles: CRUD with a permission matrix; system roles cannot be deleted, and neither can roles that are in use.
- Company settings: tax rates, currency, working days, low-stock alerts.
- Leave types: a leave type that is in use cannot be removed.
- Profile and password change.
- Activity log, plus a field-level audit trail that records changed keys only.
- Notifications, with a bell in the topbar.

**Phase 7 — HR.**
- Departments.
- Employees:
  - codes generated as EMP-0001, EMP-0002, …
  - reporting-loop check with `$graphLookup`
  - salary history; termination
- Attendance: daily register (upsert, one record per employee and day) and a monthly summary.
- Leave:
  - working-day count (Mon–Sat)
  - overlap and balance checks
  - approve/reject, with notifications
  - nobody can decide their own request
- Payroll:
  - calculate: unpaid leave, withholding tax, net ≥ 0
  - approve: accrual journal
  - pay: payment journal; employees are notified
- Performance reviews; the employee acknowledges them.
- Self-service "My workspace": check-in/out, leave, payslips, reviews.

**Phase 8 — inventory.**
- Category tree: ancestors and materialised path; renaming or moving rewrites the subtree with a pipeline update; a category cannot be moved under its own child.
- Warehouses: plan limit; a warehouse holding stock cannot be deactivated.
- Products, with opening stock that is journalled.
- Stock movements ledger.
- Adjustments: valued at average cost, posted to Inventory loss.
- Transfers: total stock is unchanged.
- Valuation reconciled with the Inventory GL account.

**Phase 9 — sales.**
- Customers: soft delete when referenced.
- Orders with snapshot prices.
- Confirm runs in one transaction:
  - credit-limit check
  - conditional stock issue (`$elemMatch qty ≥ q`)
  - journal (AR / Sales + Tax; COGS / Inventory)
  - embedded invoice due in 30 days
- Deliver.
- Cancel: restock, void the invoice, reverse the journal. Refused once a payment exists.
- Payments: guarded so the balance can never go negative.
- Ageing report from the view `vw_invoice_balances`.
- Printable invoice.

**Phase 10 — procurement.**
- Suppliers with payment terms.
- Purchase requests, with segregation of duties: the requester cannot approve.
- Purchase orders: created from an approved request or directly, then approved.
- Partial goods receipts:
  - Inventory / GRNI
  - moving-average cost
  - over-receipt refused
- Supplier invoice for the received but uninvoiced value: GRNI + input tax / AP; due date from the supplier's terms.
- Payments.
- Printable purchase order.

**Phase 11 — finance and reports.**
- Chart of accounts with balances.
- Manual journals: balanced and one-sided lines, validated by both PHP and `$jsonSchema`.
- Reversal, allowed once.
- Income and expense transactions.
- Account ledger with a running balance (`$setWindowFields`).
- Trial balance, P&L and balance sheet.
- Six reports (sales, receivables, inventory, purchasing, HR, finance):
  - KPIs, Chart.js charts and tables
  - built with `$facet`, `$setWindowFields` (cumulative and 3-month moving average), `$bucket` (order-size distribution) and `$lookup`
  - CSV export: UTF-8 BOM and formula-injection guard
- Dashboard KPIs, shown according to each user's permissions.

## 3. Database changes in these phases

* **No new collections.** The 34 collections and 5 views from `01_collections.js` already modelled these modules.
* **Behaviour fixed while testing:**
  * Moving-average cost is now stored with **4 decimals** (it was rounded to cents), so Σ qty × avgCost stays within rounding of the Inventory account.
  * `04_crud.js` now journals the stock it creates (opening stock and the count gain). It used to leave the Inventory account PKR 3,025,000 below the stock value.
* `09_security.js` adds the role `ehApp` and the users `ehAdmin`, `enterprisehub_app` and `enterprisehub_backup` (see `07-security-hardening.md`).

## 4. Tests and results (2026-12-22)

| Suite | Result |
|---|---|
| `tests/api/erp_test.php`: workflows in a freshly registered company that is deleted afterwards (company admin, HR, leave, payroll, inventory, sales, procurement, finance, reports, notifications, isolation, CSRF, injection) | **95 / 95** |
| Ledger invariants after the workflows: trial balance balances, balance sheet balances, Inventory GL = Σ qty × avg cost | included above |
| `tests/browser/ui_smoke.js`: every page and 16 "New …" dialogs in headless Chrome; fails on JS exceptions, console or CSP errors, HTTP ≥ 400 or a rendered error | **66 / 66** |
| `mongodb/security/verify-auth.ps1` | **20 / 20** |
| Regression: `platform_test.php` 73/73, `auth_tenancy_test.php` 55/55, `mongodb/08_tests.js` 104/104 | all pass |

**Bugs found by these tests and fixed:**
- Payroll crashed with a 500 because the `$in` list was a PHP array with gaps in its keys, which BSON encodes as an object.
- CSV export crashed (PHP 8.4 `fputcsv` escape deprecation).
- The average cost was rounded to cents.
- Report table columns used the key `_id` after it had been renamed to `id`.
- The dashboard counted low-stock warehouse rows instead of products.
- On Windows the base path was wrong (`dirname('/index.php')` returns `\`), so assets did not load under the built-in server.
- The printable documents missed a helper function.
