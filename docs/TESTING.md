# Testing EnterpriseHub

All suites run against a live server and database. Test companies are created during a run and deleted again at the end, even when a run fails.

| Suite | Command | What it checks | Result (2026-12-22) |
|---|---|---|---|
| Database tests | `mongosh "<ehAdmin URI>" mongodb/08_tests.js` (the URI is in `%USERPROFILE%\mongodb\credentials.txt`; without auth: `mongodb://127.0.0.1:27017/enterprisehub?replicaSet=rs0`) | `$jsonSchema` validators (valid and invalid documents), unique indexes, transactions (commit/abort), views, aggregation results, tenant isolation of every index | **104 / 104** |
| Auth + tenancy API | `php tests/api/auth_tenancy_test.php [base-url]` | registration, approval, login, lockout, CSRF, sessions, password reset, cross-tenant access attempts | **55 / 55** |
| Platform API | `php tests/api/platform_test.php` | super-admin companies, plans, limits, backups, platform reports | **73 / 73** |
| ERP API (phases 6–11) | `php tests/api/erp_test.php` | every business workflow in a freshly registered premium company, plus ledger invariants (trial balance, balance sheet, Inventory GL = stock value) | **95 / 95** |
| Browser UI | `mongosh --nodb --quiet tests/browser/ui_smoke.js` | headless Chrome: 50 pages and 16 dialogs; fails on JS exceptions, console or CSP errors, HTTP ≥ 400 or rendered error messages | **66 / 66** |
| MongoDB authentication | `powershell -ExecutionPolicy Bypass -File mongodb\security\verify-auth.ps1` | 21 privilege checks on a temporary auth-enabled instance | **21 / 21** |
| Index performance | `mongosh … mongodb/07_performance.js` | `explain('executionStats')` with and without each index | see [mongodb/03-performance-results.md](mongodb/03-performance-results.md) |

The API suites use `http://localhost/enterprisehub` by default. To test another address, pass the base URL as the first argument, for example `php tests/api/erp_test.php http://127.0.0.1:8090`. The browser test reads `EH_BASE` (default `http://127.0.0.1:8090`), and also `EH_CHROME`, `EH_COMPANY`, `EH_EMAIL`, `EH_PASSWORD`, and `EH_ONLY` (a regex that selects pages).

## Defects the tests found (all fixed)

| Found by | Defect | Fix |
|---|---|---|
| erp_test | Payroll generation returned 500 | a PHP array with gaps in its keys became a BSON object inside `$in`; re-indexed with `array_values` |
| erp_test | CSV export returned 500 on PHP 8.4 | `fputcsv` escape argument passed explicitly |
| erp_test | Inventory GL ≠ stock value | moving-average cost stored with 4 decimals; demo script now journals the stock it creates |
| erp_test | Dashboard low-stock count too high | counted per product instead of per warehouse row |
| ui_smoke | Every page had broken assets under the built-in server on Windows | `dirname('/index.php')` returns `\` on Windows; it is normalised in `base_path()` |
| ui_smoke | Printable documents threw a JS error | missing helper defined in `print.js` |
| verify-auth | The app user could read other databases | the `backup` role moved to a separate backup user |
| 08_tests | (earlier phases) see `docs/mongodb/04-application-port.md` | |
