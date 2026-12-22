# EnterpriseHub — Porting the PHP Application to MongoDB

The PHP application kept these unchanged:

- architecture: front controller, router, middleware
- security: sessions, CSRF, RBAC, throttling, output escaping
- UI

Only the data layer was replaced. MySQL/PDO is now MongoDB, accessed through the `mongodb` PHP extension's low-level API (Manager, Query, BulkWrite, Command, Session). No Composer library is used.

## 1. Data-access layer

| Component | MySQL version | MongoDB version |
|---|---|---|
| `App\Core\Database` | PDO wrapper: `fetch`, `run`, `insert`, savepoint transactions, `CALL` | `find`, `findOne`, `count`, `aggregate`, `distinct`, `insertOne/Many`, `updateOne/Many`, `deleteOne/Many`, `findOneAndUpdate`, `nextNumber`, `transaction()` |
| Transactions | `START TRANSACTION`; nested calls via SAVEPOINT | Session plus `startTransaction`: snapshot read concern, majority write concern. Nested calls join the outer transaction. Retries on `TransientTransactionError` and on `UnknownTransactionCommitResult`. |
| Errors | `PDOException` plus MySQL codes 1062, 1451, 4025, 45000 | `App\Core\DbException`: code **11000** duplicate key (`index()` returns the index name), **121** validator rejection, **112** write conflict |
| Value helpers | — | `id()` parses ObjectIds safely (invalid → null). `money()`/`cents()` convert between Decimal128 and integer cents exactly. `date()`/`day()` for dates. `contains()` builds an escaped case-insensitive regex. `plain()` converts BSON to view/JSON values. |
| `TenantContext` | `int tenant_id` | `ObjectId` tenantId, taken from the server session only |
| `TenantScopedRepository` | Adds `WHERE t.tenant_id = ?` | `scoped()` merges `{tenantId: <session tenant>}` into every filter, where the session value always wins. `create()` forces tenantId. Whitelisted search, filter and sort fields. |
| `Validator` `exists`/`unique` | `information_schema` lookup for a `tenant_id` column | Platform collections are listed explicitly; every other collection is tenant-scoped. ObjectId parsing; non-scalar values never reach a query. |
| Registration | `CALL sp_register_tenant` (stored procedure with its own transaction) | `RegistrationService` and `TenantProvisioner` in **one multi-document transaction**: tenant (settings plus plan snapshot), 7 roles with embedded permission codes, 29 accounts, department, warehouse, owner. A duplicate company code fails on `uq_slug`, and the whole unit rolls back. |
| Login throttling | `login_attempts` plus a time-window query | `loginAttempts` plus a **TTL index**, so old attempts delete themselves |
| Password reset | `SELECT … FOR UPDATE` | `findOneAndUpdate({tokenHash, usedAt: null, expiresAt > now}, {$set: {usedAt}})`: an atomic single-use claim |
| Roles and permissions | `user_roles` → `role_permissions` → `permissions` (3 joins) | `users.roleIds` → `roles.permissions[]`: one query, no joins |
| Dashboard figures | Sub-select `COUNT(*)` per table | `count()`, i.e. `$match` + `$count`, on tenant-leading indexes |
| Platform overview | Join tenants → subscriptions → plans | The plan name is a snapshot inside `tenants.subscription`, so no join is needed |

The JSON API keeps its shape. Ids are now 24-character hex strings instead of integers. User fields use the stored camelCase names (`isOwner`, `employeeId`, `lastLoginAt`).

## 2. Security changes specific to MongoDB

- **NoSQL operator injection.**
  - The attack: a JSON body such as `{"email": {"$ne": null}}` would match any user if passed straight into a filter.
  - Defence 1: every input passes through `Validator::make()`, whose type rules (`email`, `string`, `slug`) reject arrays.
  - Defence 2: `exists`/`unique` refuse non-scalar values.
  - Defence 3: `Database::id()` accepts only 24-hex strings.
  - Search text is regex-escaped (`preg_quote`) before it reaches `$regex`.
  - Covered by tests 15–16 of the API suite.
- **Tenant isolation** works as before. The tenant comes only from the session; a forged `tenant_id`/`tenantId` in the query string or an `X-Tenant-Id` header is ignored (test 27). Every tenant index starts with `tenantId`, so this condition is also what makes queries fast.
- **Connection settings** live in `app/Config/database.local.php`: outside the web root, written by the installer, git-ignored.
- **Development server:** binds to `127.0.0.1` only. Enabling MongoDB authentication with a least-privilege application user is listed under remaining work.

## 3. Installation

```
powershell -ExecutionPolicy Bypass -File mongodb\start-server.ps1      # mongod as replica set rs0
php database/install.php --demo [--scale=5]                            # validators, indexes, data, config
```

- Without `--demo`, only reference data is loaded: plans, permissions and the platform administrator.
- The old MySQL installer is kept as `database/install-mysql.php`, for the relational alternative used in the comparison. It writes its credentials to a separate file, `database.mysql.local.php`, which the application does not read.

**Apache:** `C:\xamppp\php\php.ini` loads `extension=mongodb`. Apache must be restarted once (XAMPP Control Panel → Apache → Stop/Start) before `http://localhost/enterprisehub` can use it. Without Apache, the app runs on PHP's built-in server:

```
php -S 127.0.0.1:8090 -t public dev/router.php
```

## 4. Tests

| Suite | Command | Result (2026-12-22) |
|---|---|---|
| Database: validators, unique indexes, transactions, isolation, consistency, performance | `mongosh … mongodb/08_tests.js` | **104 / 104** |
| HTTP integration: auth, registration, isolation, RBAC, CSRF, lock-out, reset, suspension, XSS, NoSQL injection | `php tests/api/auth_tenancy_test.php http://127.0.0.1:8090` | **55 / 55** |
| Page smoke test with seeded companies | admin, employee and platform dashboards | all 200, no PHP warnings |

The API suite is the earlier 52 tests plus 3 new ones:

- NoSQL operator injection in the e-mail/password fields;
- NoSQL operator injection in the company code;
- a rejected duplicate registration leaves no second company behind.

Set-up and clean-up use the application's own `Database` class.
