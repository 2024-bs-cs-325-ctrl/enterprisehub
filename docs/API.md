# EnterpriseHub — JSON API reference

Generated from `routes/api.php` (2026-12-22). Base path `/api`. Every response is `{ success, message, data, errors?, meta? }`.

* **Lists** accept `page`, `per_page` (max 100), `sort`, `dir` (asc|desc), `search`, `filter[name]`; date-ranged lists also accept `from` / `to` (YYYY-MM-DD). Only scalar values are accepted, so operator injection such as `filter[status][$ne]=x` is ignored.
* **Writes** need the `X-CSRF-Token` header (from `<meta name="csrf-token">` or the login response).
* **Tenant** is always taken from the session; a `tenant_id` in a request is ignored.
* **Status codes:** 401 not signed in · 403 missing permission · 404 not found *or another company's record* · 409 state conflict (e.g. paying a cancelled order) · 419 CSRF · 422 validation (`errors` keyed by field, line errors as `items.0.qty`).
* **Exports:** `GET /api/reports/{name}?format=csv&table={key}&from=&to=` (needs `reports.export`).

## Public

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/plans` | public |
| POST | `/auth/register` | public |
| POST | `/auth/login` | public |
| POST | `/auth/forgot-password` | public |
| POST | `/auth/reset-password` | public |
| POST | `/platform/auth/login` | public |

## Company users

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/auth/me` | signed in |
| POST | `/auth/logout` | signed in |
| GET | `/lookups/{type}` | signed in |
| GET | `/dashboard` | signed in |

## Phase 6 — company administration

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/users` | users.view, users.manage |
| POST | `/users` | users.manage |
| PUT | `/users/{id}` | users.manage |
| POST | `/users/{id}/status` | users.manage |
| POST | `/users/{id}/password` | users.manage |
| GET | `/roles` | roles.manage, users.view, users.manage |
| GET | `/permissions` | roles.manage |
| POST | `/roles` | roles.manage |
| PUT | `/roles/{id}` | roles.manage |
| DELETE | `/roles/{id}` | roles.manage |
| GET | `/settings` | company.settings |
| PUT | `/settings` | company.settings |
| PUT | `/settings/leave-types` | company.settings |
| GET | `/activity` | audit.view |
| GET | `/audit` | audit.view |
| GET | `/profile` | signed in |
| PUT | `/profile` | signed in |
| POST | `/profile/password` | signed in |
| GET | `/notifications` | signed in |
| GET | `/notifications/count` | signed in |
| POST | `/notifications/read-all` | signed in |
| POST | `/notifications/{id}/read` | signed in |

## Phase 7 — human resources

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/hr/departments` | hr.employees.view, hr.departments.manage |
| POST | `/hr/departments` | hr.departments.manage |
| PUT | `/hr/departments/{id}` | hr.departments.manage |
| DELETE | `/hr/departments/{id}` | hr.departments.manage |
| GET | `/hr/employees` | hr.employees.view |
| POST | `/hr/employees` | hr.employees.manage |
| GET | `/hr/employees/{id}` | hr.employees.view |
| PUT | `/hr/employees/{id}` | hr.employees.manage |
| POST | `/hr/employees/{id}/salary` | hr.employees.manage |
| POST | `/hr/employees/{id}/terminate` | hr.employees.manage |
| GET | `/hr/employees/{id}/balances` | hr.leave.view, hr.employees.view |
| GET | `/hr/attendance` | hr.attendance.view |
| GET | `/hr/attendance/day` | hr.attendance.view, hr.attendance.manage |
| GET | `/hr/attendance/summary` | hr.attendance.view |
| POST | `/hr/attendance` | hr.attendance.manage |
| GET | `/hr/leave` | hr.leave.view |
| POST | `/hr/leave` | hr.leave.approve |
| POST | `/hr/leave/{id}/{action}` | hr.leave.approve |
| GET | `/hr/payroll` | hr.payroll.view |
| POST | `/hr/payroll` | hr.payroll.manage |
| GET | `/hr/payroll/{id}` | hr.payroll.view |
| POST | `/hr/payroll/{id}/{action}` | hr.payroll.manage |
| DELETE | `/hr/payroll/{id}` | hr.payroll.manage |
| GET | `/hr/reviews` | hr.performance.view, hr.performance.manage |
| POST | `/hr/reviews` | hr.performance.manage |
| PUT | `/hr/reviews/{id}` | hr.performance.manage |

## Employee self-service (own records only)

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/me/summary` | signed in |
| GET | `/me/attendance` | signed in |
| POST | `/me/attendance/check-in` | signed in |
| POST | `/me/attendance/check-out` | signed in |
| GET | `/me/leave` | signed in |
| POST | `/me/leave` | signed in |
| POST | `/me/leave/{id}/cancel` | signed in |
| GET | `/me/payslips` | signed in |
| GET | `/me/reviews` | signed in |
| POST | `/me/reviews/{id}/acknowledge` | signed in |

## Phase 8 — inventory

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/inventory/categories` | inventory.view |
| POST | `/inventory/categories` | inventory.manage |
| PUT | `/inventory/categories/{id}` | inventory.manage |
| DELETE | `/inventory/categories/{id}` | inventory.manage |
| GET | `/inventory/warehouses` | inventory.view |
| POST | `/inventory/warehouses` | inventory.manage |
| PUT | `/inventory/warehouses/{id}` | inventory.manage |
| GET | `/inventory/products` | inventory.view, sales.view, procurement.view |
| POST | `/inventory/products` | inventory.manage |
| GET | `/inventory/products/{id}` | inventory.view, sales.view, procurement.view |
| PUT | `/inventory/products/{id}` | inventory.manage |
| GET | `/inventory/movements` | inventory.view |
| POST | `/inventory/adjustments` | inventory.adjust |
| GET | `/inventory/transfers` | inventory.view |
| POST | `/inventory/transfers` | inventory.transfer |
| GET | `/inventory/valuation` | inventory.view |

## Phase 9 — sales

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/sales/customers` | sales.view |
| POST | `/sales/customers` | sales.manage |
| GET | `/sales/customers/{id}` | sales.view |
| PUT | `/sales/customers/{id}` | sales.manage |
| DELETE | `/sales/customers/{id}` | sales.manage |
| GET | `/sales/orders` | sales.view |
| POST | `/sales/orders` | sales.manage |
| GET | `/sales/orders/{id}` | sales.view |
| PUT | `/sales/orders/{id}` | sales.manage |
| DELETE | `/sales/orders/{id}` | sales.manage |
| POST | `/sales/orders/{id}/payments` | sales.payments |
| POST | `/sales/orders/{id}/{action}` | sales.manage, sales.confirm |
| GET | `/sales/invoices` | sales.view, sales.payments |
| GET | `/sales/ageing` | sales.view, finance.view |

## Phase 10 — procurement

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/procurement/suppliers` | procurement.view |
| POST | `/procurement/suppliers` | procurement.manage |
| PUT | `/procurement/suppliers/{id}` | procurement.manage |
| DELETE | `/procurement/suppliers/{id}` | procurement.manage |
| GET | `/procurement/requests` | procurement.view, procurement.request, procurement.approve |
| POST | `/procurement/requests` | procurement.request |
| POST | `/procurement/requests/{id}/{action}` | procurement.request, procurement.approve |
| GET | `/procurement/orders` | procurement.view |
| POST | `/procurement/orders` | procurement.manage |
| GET | `/procurement/orders/{id}` | procurement.view |
| PUT | `/procurement/orders/{id}` | procurement.manage |
| POST | `/procurement/orders/{id}/{action}` | signed in |
| GET | `/procurement/invoices` | procurement.view, procurement.payments |
| POST | `/procurement/invoices/{id}/payments` | procurement.payments |

## Phase 11 — finance

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/finance/accounts` | finance.view |
| POST | `/finance/accounts` | finance.manage |
| PUT | `/finance/accounts/{id}` | finance.manage |
| DELETE | `/finance/accounts/{id}` | finance.manage |
| GET | `/finance/accounts/{id}/ledger` | finance.view |
| GET | `/finance/journals` | finance.view |
| POST | `/finance/journals` | finance.manage |
| GET | `/finance/journals/{id}` | finance.view |
| POST | `/finance/journals/{id}/reverse` | finance.manage |
| POST | `/finance/transactions/{kind}` | finance.transactions |
| GET | `/finance/trial-balance` | finance.view |
| GET | `/finance/profit-loss` | finance.view |
| GET | `/finance/balance-sheet` | finance.view |

## Phase 11 — reports

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/reports/{name}` | reports.view |

## Platform administrators (prefix `/api/platform`, super administrator session)

| Method | Path | Permission (any of) |
|---|---|---|
| GET | `/auth/me` | super administrator |
| POST | `/auth/logout` | super administrator |
| GET | `/stats` | super administrator |
| GET | `/company-options` | super administrator |
| GET | `/companies` | super administrator |
| GET | `/companies/{id}` | super administrator |
| POST | `/companies/{id}/plan` | super administrator |
| POST | `/companies/{id}/{action}` | super administrator |
| DELETE | `/companies/{id}` | super administrator |
| GET | `/plans` | super administrator |
| POST | `/plans` | super administrator |
| PUT | `/plans/{id}` | super administrator |
| DELETE | `/plans/{id}` | super administrator |
| GET | `/users` | super administrator |
| POST | `/users/{id}/status` | super administrator |
| GET | `/activity` | super administrator |
| GET | `/backups` | super administrator |
| POST | `/backups` | super administrator |
| DELETE | `/backups/{id}` | super administrator |
