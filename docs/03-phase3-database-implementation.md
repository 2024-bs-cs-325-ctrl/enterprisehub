# EnterpriseHub — Phase 3: Database Implementation & Validation

## Files
| File | Purpose |
|---|---|
| `database/schema.sql` | 53 tables, 141 foreign keys (composite tenant-aware), 55 named CHECK constraints (+2 automatic JSON checks), UNIQUE keys, generated columns |
| `database/indexes.sql` | 26 additional composite / covering performance indexes (all tenant-leading) |
| `database/install.php` | CLI installer: runs SQL files in order, creates least-privilege app account, writes `app/Config/database.local.php` |
| `database/tools/data_dictionary.php` | Generates `docs/data-dictionary.md` from `INFORMATION_SCHEMA` |
| `docs/data-dictionary.md` | Generated column-level data dictionary (53 tables) |
| `tests/sql/schema_constraints_test.php` | 43 database-level integrity and isolation tests |
| `.gitignore` | Keeps `database.local.php` and `storage/` out of version control |

## Validation environment
Validated on **MariaDB 10.11.16**: first on a separate test instance (port 3307), then installed and re-tested on the live XAMPP server (`C:\xamppp`, port 3306). All 43 tests pass on both.

Note: the XAMPP server runs with a non-strict global `sql_mode`. The application (and the test script) therefore set a strict `sql_mode` per connection, so data errors are raised instead of silently downgraded to warnings.

## Results
- Schema: 53 tables, 141 FKs, 242 indexes in total — loads without errors or warnings.
- Application account `enterprisehub_app`: may SELECT/INSERT/UPDATE/DELETE/EXECUTE on `enterprisehub` only. Verified: `DROP TABLE` denied, `CREATE TABLE` denied, `SELECT mysql.user` denied.
- Constraint tests: **43 / 43 passed.**

| Area | Tests | What is proven |
|---|---|---|
| Tenant isolation (composite FKs) | 6 | Cross-tenant references (order→customer, user→role, forged tenant_id, journal→account, stock→product) are rejected by the DBMS |
| Tenant-scoped uniqueness | 4 | Same SKU/e-mail allowed across tenants, rejected within one tenant |
| One active subscription | 3 | Generated column + UNIQUE acts as a partial unique index |
| CHECK constraints | 17 | Negative stock, one-sided journal lines, posted-without-date, same-warehouse transfer, time/date ranges, salary, rating, adjustment reason, slug format, tax %, backup scope, JSON validity |
| Business uniqueness | 4 | One attendance row/day, 1:1 user↔employee |
| Generated columns | 5 | `worked_minutes`, `line_total`, `quantity_change`, `net_pay` computed; direct writes refused |
| Referential actions | 3 | RESTRICT on customer with orders; CASCADE from order to lines |
| Atomicity | 1 | Failed multi-statement unit leaves no partial rows |

## Re-running
The installer and tests read the root password from the `MYSQL_PWD` environment variable (so it never appears on the command line):
```
set MYSQL_PWD=<root password>
C:\xamppp\php\php.exe database\install.php
C:\xamppp\php\php.exe tests\sql\schema_constraints_test.php 127.0.0.1 3306 root
```
`install.php` drops and re-creates only the `enterprisehub` database and generates a new random app-account password on each run.
