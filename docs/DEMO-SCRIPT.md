# Demonstration script (about 15 minutes)

**Before you start:**
- Start MongoDB with `mongodb\start-server.ps1`.
- Serve the app: Apache, or `php -S 127.0.0.1:8090 -t public dev/router.php`.
- Have the demo data loaded: `php database/install.php --demo`.
- Open a mongosh window on `enterprisehub` as the admin: `mongosh "<ehAdmin URI from %USERPROFILE%\mongodb\credentials.txt>"`.

| # | Time | Show | Say / point out |
|---|---|---|---|
| 1 | 1 min | `docs/FINAL-REPORT.md` §1–2 | The problem, the multi-tenant model, 34 collections and 5 views |
| 2 | 2 min | `/platform/login`: admin@enterprisehub.local / Admin@12345. Companies list, then approve **Karachi Foods** | Registration already created the company (roles, chart of accounts, a department and a warehouse) as *pending*; approval is one conditional update (`status: pending` to `active`), so two admins cannot both act on it. The owner is notified and can now sign in |
| 3 | 1 min | Log in as `nimbus` / admin@nimbus.test / Demo@12345 to see the dashboard | KPIs and charts come from one `$facet` aggregation; widgets depend on permissions |
| 4 | 3 min | **Sales:** create an order for 2 products, then Confirm, then open the order (invoice tab), then Record payment, then Print | Confirm is one transaction: the credit limit is checked, stock is issued with the conditional `$elemMatch` decrement, a journal is posted, and the invoice is embedded |
| 5 | 1 min | **Inventory:** that product's stock card, then Valuation | The movement ledger and the moving-average cost; valuation equals the Inventory GL account |
| 6 | 2 min | **Procurement:** approved PO, then Receive part, then Supplier invoice | Partial receipts; over-receipt is refused; GRNI accounting |
| 7 | 1 min | **Finance:** trial balance and balance sheet | Both balance, because every module posts double entries |
| 8 | 1 min | **HR:** generate payroll, then approve | Unpaid leave and tax; the accrual journal |
| 9 | 1 min | Log in as `employee@nimbus.test`: My workspace, check-in, apply for leave. Then as `hr@`: approve it, and the bell shows the notification | RBAC: the employee sees only self-service |
| 10 | 2 min | mongosh: `db.journalEntries.insertOne({... debit 100, credit 90 ...})` is rejected. Then `db.salesOrders.find({...}).explain('executionStats')` | The validator enforces Σ Dr = Σ Cr; the IXSCAN plan examines 20 keys, against a 44k collection scan |
| 11 | 1 min | Run `php tests/api/erp_test.php http://127.0.0.1:8090` (or show the last output) | 95/95, with the ledger invariants checked automatically |

**Backup slides, if asked:**
- ESR table: `docs/mongodb/03-performance-results.md` E9
- auth hardening: `mongodb\security\verify-auth.ps1`, 21/21
- tenant isolation: change `/api/...` IDs to another company's IDs and get 404

**Ready-made mongosh snippets:**

```js
use enterprisehub
const t = db.tenants.findOne({slug:'nimbus'})._id
// validator rejects an unbalanced journal: copy a real one and unbalance it
const j = db.journalEntries.findOne({tenantId:t}); delete j._id; j.number = 'DEMO-UNBALANCED'
j.lines[0].debit = NumberDecimal('999999')
db.journalEntries.insertOne(j)      // MongoServerError: Document failed validation
// index use
db.salesOrders.find({tenantId:t, status:'confirmed'}).sort({orderDate:-1}).limit(20).explain('executionStats').executionStats
```
