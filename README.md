# EnterpriseHub

A multi-tenant ERP for small and medium companies, built for an Advanced DBMS project on **MongoDB 9** (replica set), **PHP 8** (MVC, no framework), **Bootstrap 5** and **Chart.js**. The earlier MySQL implementation is kept as the alternative design.

Modules: platform administration, company administration, HR and payroll, inventory, sales, procurement, double-entry finance, reports, notifications.

## Quick start

```powershell
powershell -ExecutionPolicy Bypass -File mongodb\start-server.ps1   # mongod as replica set rs0
php database/install.php --demo                                     # collections, validators, views, indexes, demo data
php -S 127.0.0.1:8090 -t public dev/router.php                      # or serve /public with Apache
```

Open http://127.0.0.1:8090 and log in with company code `nimbus`, `admin@nimbus.test`, password `Demo@12345`. The super administrator signs in at `/platform/login` as `admin@enterprisehub.local` with `Admin@12345`. These are demo passwords; change them before any real use.

## Repository layout

| Path | Contents |
|---|---|
| `app/` | Core (router, DB, session, validation), controllers, services, views, config |
| `public/` | front controller, CSS, JS (`crud.js` + one script per module) |
| `routes/` | `web.php`, `api.php` (145 JSON endpoints) |
| `mongodb/` | numbered mongosh scripts: 01 collections + validators + views, 02 indexes, 03 seed, 04 CRUD, 05 queries, 06 aggregations, 07 performance, 08 tests, 09 security |
| `database/` | installer and the MySQL alternative design (`schema.sql`, …) |
| `tests/` | API suites (PHP), headless-browser UI test, SQL constraint tests |
| `docs/` | report and documentation |

## Documentation

* [Final report](docs/FINAL-REPORT.md)
* [Installation](docs/INSTALL.md) · [Testing](docs/TESTING.md) · [API](docs/API.md)
* [Demo script](docs/DEMO-SCRIPT.md) · [Viva notes](docs/VIVA-NOTES.md)
* MongoDB design:
  * [proposal](docs/mongodb/01-proposal-and-requirements.md)
  * [design](docs/mongodb/02-database-design.md)
  * [performance](docs/mongodb/03-performance-results.md)
  * [application port](docs/mongodb/04-application-port.md)
  * [super admin](docs/mongodb/05-phase5-super-admin.md)
  * [modules](docs/mongodb/06-phases-6-11-modules.md)
  * [security](docs/mongodb/07-security-hardening.md)

## Test results (2026-12-22)

| Suite | Result |
|---|---|
| Database tests | 104/104 |
| Auth and tenancy API | 55/55 |
| Platform API | 73/73 |
| ERP API | 95/95 |
| Browser UI | 66/66 |
| MongoDB authentication | 20/20 |
