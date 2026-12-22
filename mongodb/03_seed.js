// =============================================================================
// EnterpriseHub — 03_seed.js
// Reference data + realistic, internally consistent sample data.
//
//   mongosh "mongodb://localhost:27017/?replicaSet=rs0" mongodb/03_seed.js
//   EH_SCALE=3 mongosh … mongodb/03_seed.js     (3× more orders/movements)
//   EH_DEMO=0  mongosh … mongodb/03_seed.js     (reference data only)
//
// Consistency guarantees (checked by 08_tests.js):
//   * product.stock[].qty  ==  Σ stockMovements.qtyChange  per product/warehouse
//   * every journal entry balances; trial balance debits == credits
//   * invoice.balance == total − Σ payments ; PO qtyReceived == Σ receipt lines
// A seeded PRNG makes every run produce the same data.
// Removes all existing data from the enterprisehub database first.
// =============================================================================

db = db.getSiblingDB((typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub');
const SCALE = Math.max(0.2, Number((typeof process !== 'undefined' && process.env.EH_SCALE) || 1));
const t0 = Date.now();

// ------------------------------------------------------------------ helpers
let seed = 20261222;
function rnd() {                                   // mulberry32
    seed |= 0; seed = (seed + 0x6D2B79F5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
}
const int = (a, b) => a + Math.floor(rnd() * (b - a + 1));
const pick = (arr) => arr[Math.floor(rnd() * arr.length)];
const chance = (p) => rnd() < p;
const D = (cents) => NumberDecimal((cents / 100).toFixed(2));         // integer cents → Decimal128
const D4 = (v) => NumberDecimal(Number(v).toFixed(4));
const pad = (n, w = 6) => String(n).padStart(w, '0');
const day = (d) => new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate()));
const addDays = (d, n) => new Date(d.getTime() + n * 86400000);
const TODAY = day(new Date());
const PASSWORD = '$2y$12$vGG1pOUbfbArRkLfWJe.gOVLjP62oJG8BDeNSinJ2ubAUGCNguF4W';   // Demo@12345

/** buffered bulk inserts */
const buffers = {};
function queue(coll, doc) {
    (buffers[coll] ||= []).push(doc);
    if (buffers[coll].length >= 2000) flush(coll);
}
function flush(coll) {
    const docs = buffers[coll];
    if (docs && docs.length) { db.getCollection(coll).insertMany(docs, { ordered: true }); buffers[coll] = []; }
}
const flushAll = () => Object.keys(buffers).forEach(flush);

// ---------------------------------------------------------- clean database
print(`Seeding ${db.getName()} (scale ${SCALE}) …`);
db.getCollectionInfos({ type: 'collection' }).forEach((c) => {
    if (!c.name.startsWith('system.')) db.getCollection(c.name).deleteMany({});
});

// ================================================================ REFERENCE
const plans = [
    { code: 'free', name: 'Free', description: 'For trying EnterpriseHub with a small team', price: 0, limits: [3, 10, 1] },
    { code: 'standard', name: 'Standard', description: 'For small businesses running daily operations', price: 4900, limits: [15, 100, 3] },
    { code: 'premium', name: 'Premium', description: 'For growing companies with several locations', price: 14900, limits: [100, 1000, 10] },
    { code: 'enterprise', name: 'Enterprise', description: 'For large organisations with complex operations', price: 49900, limits: [1000, 10000, 50] },
].map((p) => ({
    _id: new ObjectId(), code: p.code, name: p.name, description: p.description, priceMonthly: D(p.price),
    limits: { users: NumberInt(p.limits[0]), employees: NumberInt(p.limits[1]), warehouses: NumberInt(p.limits[2]) },
    isActive: true,
}));
db.plans.insertMany(plans);
const planBy = Object.fromEntries(plans.map((p) => [p.code, p]));

const PERMISSIONS = [
    ['company.settings', 'admin', 'Manage company profile and settings'],
    ['users.view', 'admin', 'View user accounts'],
    ['users.manage', 'admin', 'Create, edit and deactivate user accounts'],
    ['roles.manage', 'admin', 'Manage roles and their permissions'],
    ['audit.view', 'admin', 'View the audit trail and activity log'],
    ['hr.employees.view', 'hr', 'View employees'],
    ['hr.employees.manage', 'hr', 'Create and edit employees, salaries and designations'],
    ['hr.departments.manage', 'hr', 'Manage departments'],
    ['hr.attendance.view', 'hr', 'View attendance records'],
    ['hr.attendance.manage', 'hr', 'Record and correct attendance'],
    ['hr.leave.view', 'hr', 'View all leave requests and balances'],
    ['hr.leave.approve', 'hr', 'Approve or reject leave requests'],
    ['hr.payroll.view', 'hr', 'View payroll runs and payslips'],
    ['hr.payroll.manage', 'hr', 'Calculate, approve and pay payroll'],
    ['hr.performance.view', 'hr', 'View performance reviews'],
    ['hr.performance.manage', 'hr', 'Create and submit performance reviews'],
    ['inventory.view', 'inventory', 'View products, stock levels and movements'],
    ['inventory.manage', 'inventory', 'Manage products, categories and warehouses'],
    ['inventory.adjust', 'inventory', 'Record stock adjustments (stock in / stock out)'],
    ['inventory.transfer', 'inventory', 'Transfer stock between warehouses'],
    ['sales.view', 'sales', 'View customers, orders and invoices'],
    ['sales.manage', 'sales', 'Create and edit customers and draft sales orders'],
    ['sales.confirm', 'sales', 'Confirm sales orders (issues stock and invoices)'],
    ['sales.payments', 'sales', 'Record customer payments'],
    ['procurement.view', 'procurement', 'View suppliers, purchase orders and receipts'],
    ['procurement.request', 'procurement', 'Raise purchase requests'],
    ['procurement.manage', 'procurement', 'Manage suppliers and draft purchase orders'],
    ['procurement.approve', 'procurement', 'Approve purchase requests and purchase orders'],
    ['procurement.receive', 'procurement', 'Receive goods against purchase orders'],
    ['procurement.payments', 'procurement', 'Record supplier invoices and payments'],
    ['finance.view', 'finance', 'View accounts, journals, ledger and statements'],
    ['finance.manage', 'finance', 'Manage chart of accounts and post journal entries'],
    ['finance.transactions', 'finance', 'Record income and expenses'],
    ['reports.view', 'reports', 'View reports and analytics'],
    ['reports.export', 'reports', 'Export reports (CSV / PDF)'],
];
db.permissions.insertMany(PERMISSIONS.map(([code, module, description]) => ({ code, module, description })));
const ALL = PERMISSIONS.map((p) => p[0]);
const mod = (m) => PERMISSIONS.filter((p) => p[1] === m).map((p) => p[0]);

const ROLE_DEFS = [
    ['Company Admin', 'Full access to every module of the company', ALL],
    ['HR Manager', 'Employees, attendance, leave, payroll and performance', [...mod('hr'), 'reports.view', 'users.view']],
    ['Accountant', 'Finance, receivables, payables and financial reports',
        [...mod('finance'), 'sales.view', 'sales.payments', 'procurement.view', 'procurement.payments', 'reports.view', 'reports.export']],
    ['Sales Officer', 'Customers, sales orders and invoices', ['sales.view', 'sales.manage', 'sales.confirm', 'sales.payments', 'inventory.view', 'reports.view']],
    ['Store Keeper', 'Inventory, warehouses and goods receipts', [...mod('inventory'), 'procurement.view', 'procurement.receive']],
    ['Purchase Officer', 'Suppliers, purchase requests and purchase orders',
        ['procurement.view', 'procurement.request', 'procurement.manage', 'procurement.receive', 'inventory.view', 'reports.view']],
    ['Employee', 'Self-service: profile, attendance, leave, payslips', ['procurement.request']],
];

const COA = [   // code, name, type, parentCode, systemKey
    ['1000', 'Assets', 'asset', null, null, true], ['2000', 'Liabilities', 'liability', null, null, true],
    ['3000', 'Equity', 'equity', null, null, true], ['4000', 'Revenue', 'revenue', null, null, true],
    ['5000', 'Expenses', 'expense', null, null, true],
    ['1010', 'Cash on Hand', 'asset', '1000', 'CASH'], ['1020', 'Bank Account', 'asset', '1000', 'BANK'],
    ['1100', 'Accounts Receivable', 'asset', '1000', 'AR'], ['1200', 'Inventory', 'asset', '1000', 'INVENTORY'],
    ['1300', 'Input Sales Tax', 'asset', '1000', 'TAX_RECEIVABLE'],
    ['2010', 'Accounts Payable', 'liability', '2000', 'AP'], ['2050', 'Goods Received Not Invoiced', 'liability', '2000', 'GRNI'],
    ['2100', 'Sales Tax Payable', 'liability', '2000', 'TAX_PAYABLE'], ['2200', 'Salaries Payable', 'liability', '2000', 'SALARY_PAYABLE'],
    ['2210', 'Payroll Tax Payable', 'liability', '2000', 'PAYROLL_TAX'], ['2220', 'Employee Deductions Payable', 'liability', '2000', 'PAYROLL_DEDUCTIONS'],
    ['3010', "Owner's Capital", 'equity', '3000', 'CAPITAL'], ['3100', 'Retained Earnings', 'equity', '3000', 'RETAINED'],
    ['4010', 'Sales Revenue', 'revenue', '4000', 'SALES'], ['4100', 'Other Income', 'revenue', '4000', 'OTHER_INCOME'],
    ['4200', 'Inventory Gain', 'revenue', '4000', 'INV_GAIN'],
    ['5010', 'Cost of Goods Sold', 'expense', '5000', 'COGS'], ['5100', 'Salaries Expense', 'expense', '5000', 'SALARY_EXPENSE'],
    ['5200', 'Rent Expense', 'expense', '5000', 'RENT'], ['5300', 'Utilities Expense', 'expense', '5000', 'UTILITIES'],
    ['5400', 'Office Supplies', 'expense', '5000', null], ['5500', 'Marketing Expense', 'expense', '5000', 'MARKETING'],
    ['5600', 'Inventory Loss', 'expense', '5000', 'INV_LOSS'], ['5900', 'Miscellaneous Expense', 'expense', '5000', null],
];

const admin = { _id: new ObjectId(), name: 'Platform Administrator', email: 'admin@enterprisehub.local',
    passwordHash: '$2y$12$6ONcpAf7H7icQaHr6E4FEOM6vsqcWrdN0YRqhPljG0x4MakvTV3H2', isActive: true, createdAt: new Date() };   // Admin@12345
db.platformAdmins.insertOne(admin);

// ================================================================ COMPANIES
const FIRST = ['Ali', 'Ayesha', 'Bilal', 'Fatima', 'Hamza', 'Hira', 'Imran', 'Iqra', 'Junaid', 'Kiran', 'Maryam', 'Noman', 'Omar', 'Rabia',
    'Saad', 'Sana', 'Taha', 'Usman', 'Zainab', 'Zara', 'Ahmed', 'Mehwish', 'Fahad', 'Nida', 'Haris', 'Amna', 'Danish', 'Saba', 'Waleed', 'Areeba'];
const LAST = ['Khan', 'Ahmed', 'Malik', 'Butt', 'Sheikh', 'Qureshi', 'Siddiqui', 'Chaudhry', 'Raza', 'Hussain', 'Iqbal', 'Mirza', 'Javed', 'Aslam', 'Farooq'];
const CITIES = ['Lahore', 'Karachi', 'Islamabad', 'Faisalabad', 'Multan', 'Peshawar', 'Sialkot', 'Rawalpindi'];

const COMPANIES = [
    { name: 'Nimbus Electronics', slug: 'nimbus', email: 'info@nimbus.test', plan: 'premium', status: 'active', tax: 17,
      employees: 60, products: 120, customers: 150, suppliers: 25, warehouses: ['Lahore Central', 'Karachi Port', 'Islamabad Hub'],
      ordersPerMonth: 380, months: 18, prefix: 'NE',
      catalog: { Electronics: ['Phones', 'Laptops', 'Accessories'], Appliances: ['Kitchen', 'Cooling'], Networking: [] },
      priceRange: [1500, 250000] },
    { name: 'Indus Textiles', slug: 'indus', email: 'contact@indus.test', plan: 'standard', status: 'active', tax: 16,
      employees: 30, products: 60, customers: 70, suppliers: 12, warehouses: ['Faisalabad Mill', 'Lahore Outlet'],
      ordersPerMonth: 140, months: 12, prefix: 'IT',
      catalog: { Fabric: ['Cotton', 'Silk', 'Denim'], Garments: ['Men', 'Women'], Home: [] }, priceRange: [400, 20000] },
    { name: 'Karachi Foods', slug: 'karachi-foods', email: 'hello@kfoods.test', plan: 'free', status: 'pending', tax: 0,
      employees: 0, products: 0, customers: 0, suppliers: 0, warehouses: ['Main Warehouse'], ordersPerMonth: 0, months: 0, prefix: 'KF',
      catalog: {}, priceRange: [100, 1000] },
];

// EH_DEMO=0 → reference data only (plans, permissions, platform admin): a clean production-like install
const DEMO = !((typeof process !== 'undefined' && process.env.EH_DEMO) === '0');
if (DEMO) for (const C of COMPANIES) seedCompany(C);
else print('  EH_DEMO=0: reference data only, no demo companies');
flushAll();

// =============================================================== per tenant
function seedCompany(C) {
    const tid = new ObjectId();
    const tHex = tid.toHexString();
    const plan = planBy[C.plan];
    const start = day(addDays(TODAY, -Math.round(C.months * 30.4) - 5));
    const counters = {};
    const next = (code) => (counters[code] = (counters[code] || 0) + 1);
    const number = (code) => `${code}-${pad(next(code))}`;
    const leaveTypes = [['Annual Leave', 14, true], ['Sick Leave', 10, true], ['Casual Leave', 8, true], ['Unpaid Leave', 0, false]]
        .map(([name, d, paid]) => ({ _id: new ObjectId(), name, daysPerYear: NumberInt(d), isPaid: paid }));

    db.tenants.insertOne({
        _id: tid, name: C.name, slug: C.slug, email: C.email, phone: `+92-42-${int(3000000, 3999999)}`,
        address: { line: `${int(1, 300)} Main Boulevard`, city: pick(CITIES), country: 'Pakistan' }, taxNumber: `NTN-${int(1000000, 9999999)}`,
        status: C.status, statusReason: null,
        approvedAt: C.status === 'active' ? start : null, approvedBy: C.status === 'active' ? admin._id : null,
        settings: { currency: 'PKR', timezone: 'Asia/Karachi', salesTaxRate: NumberInt(C.tax), payrollTaxRate: NumberInt(5),
                    workingDaysPerMonth: NumberInt(26), lowStockAlerts: true,
                    prefixes: { salesOrder: 'SO-', invoice: 'INV-', purchaseOrder: 'PO-', receipt: 'GRN-' }, leaveTypes },
        subscription: { planId: plan._id, planCode: plan.code, planName: plan.name, priceMonthly: plan.priceMonthly, limits: plan.limits, startDate: start },
        subscriptionHistory: [{ planCode: plan.code, priceMonthly: plan.priceMonthly, startDate: start, endDate: null, status: 'active' }],
        createdAt: start, updatedAt: start,
    });

    // roles, accounts, departments, warehouses
    const roles = {};
    for (const [name, description, permissions] of ROLE_DEFS) {
        roles[name] = new ObjectId();
        queue('roles', { _id: roles[name], tenantId: tid, name, description, isSystem: true, permissions, createdAt: start });
    }
    const acc = {}; const accByCode = {};
    for (const [code, name, type, parent, key, isGroup] of COA) {
        const a = { _id: new ObjectId(), tenantId: tid, code, name, type, parentId: parent ? accByCode[parent]._id : null,
                    isGroup: !!isGroup, systemKey: key, isActive: true, createdAt: start };
        accByCode[code] = a; if (key) acc[key] = a;
        queue('accounts', a);
    }
    const warehouses = C.warehouses.map((name, i) => ({ _id: new ObjectId(), tenantId: tid, code: i === 0 ? 'MAIN' : `WH${i + 1}`, name,
        address: `${pick(CITIES)}, Pakistan`, managerId: null, isActive: true, createdAt: start }));

    const deptNames = C.employees ? [['ADMIN', 'Administration'], ['HR', 'Human Resources'], ['FIN', 'Finance'], ['SALES', 'Sales'],
        ['OPS', 'Operations'], ['PROC', 'Procurement']] : [['ADMIN', 'Administration']];
    const departments = deptNames.map(([code, name]) => ({ _id: new ObjectId(), tenantId: tid, code, name, description: null,
        managerId: null, isActive: true, createdAt: start }));

    // ------------------------------------------------------------ journal
    const journal = (date, description, sourceType, lines, ref = {}) => {
        lines = lines.filter((l) => l[1] > 0 || l[2] > 0);
        const dr = lines.reduce((s, l) => s + l[1], 0); const cr = lines.reduce((s, l) => s + l[2], 0);
        if (dr !== cr) throw new Error(`Unbalanced seed journal ${description}: ${dr} != ${cr}`);
        const je = { _id: new ObjectId(), tenantId: tid, number: number('JE'), date, description,
            source: { type: sourceType, id: ref.id || null, number: ref.number || null }, status: 'posted',
            lines: lines.map(([a, d, c, memo]) => ({ accountId: a._id, accountCode: a.code, accountName: a.name, debit: D(d), credit: D(c), memo: memo || null })),
            totals: { debit: D(dr), credit: D(cr) }, party: ref.party || null, createdBy: null, postedAt: date, createdAt: date };
        queue('journalEntries', je);
        return je._id;
    };

    // pending company: provisioned only
    if (C.status !== 'active') {
        const owner = { _id: new ObjectId(), tenantId: tid, name: 'Kashif Owner', email: `owner@${C.slug}.test`, passwordHash: PASSWORD,
            phone: null, isOwner: true, status: 'active', roleIds: [roles['Company Admin']], employeeId: null, createdAt: start };
        queue('users', owner);
        departments.forEach((d) => queue('departments', d));
        warehouses.forEach((w) => queue('warehouses', w));
        queue('activityLogs', { tenantId: tid, actor: { type: 'system', id: null, name: null }, action: 'tenant.registered',
            description: `Company "${C.name}" (${C.slug}) registered; awaiting approval`, createdAt: start });
        flushAll();
        print(`  ${C.name}: pending registration (provisioned only)`);
        return;
    }

    // ------------------------------------------------------------ employees
    const designations = ['Manager', 'Senior Officer', 'Officer', 'Associate', 'Assistant'];
    const employees = [];
    for (let i = 0; i < C.employees; i++) {
        const first = pick(FIRST); const last = pick(LAST);
        const dept = i < departments.length ? departments[i] : pick(departments);
        const hire = addDays(start, -int(30, 1500));
        const basic = int(60, 400) * 100000;                         // PKR 60k–400k, in cents
        const allowances = Math.round(basic * int(5, 25) / 100 / 100) * 100;
        const deductions = chance(0.3) ? int(10, 50) * 10000 : 0;
        const e = { _id: new ObjectId(), tenantId: tid, code: `EMP-${pad(i + 1, 4)}`, firstName: first, lastName: last,
            email: `${first}.${last}.${i + 1}@${C.slug}.test`.toLowerCase(), phone: `+92-3${int(0, 4)}${int(10000000, 99999999)}`,
            nationalId: `${int(10000, 99999)}-${int(1000000, 9999999)}-${int(1, 9)}`,
            dateOfBirth: addDays(hire, -int(22, 55) * 365), gender: chance(0.55) ? 'male' : 'female',
            hireDate: hire, terminationDate: null, departmentId: dept._id,
            designation: i < departments.length ? 'Manager' : pick(designations.slice(1)), managerId: null,
            employmentType: chance(0.85) ? 'full_time' : pick(['part_time', 'contract', 'intern']), status: 'active',
            salary: { basic: D(basic), allowances: D(allowances), deductions: D(deductions) },
            salaryHistory: [{ basic: D(Math.round(basic * 0.9 / 100) * 100), allowances: D(allowances), deductions: D(deductions), effectiveFrom: hire, reason: 'Joining salary', changedBy: null },
                            { basic: D(basic), allowances: D(allowances), deductions: D(deductions), effectiveFrom: addDays(TODAY, -int(60, 300)), reason: 'Annual increment', changedBy: null }],
            leaveAllocations: leaveTypes.filter((l) => l.isPaid).map((l) => ({ year: NumberInt(TODAY.getUTCFullYear()), leaveTypeId: l._id, days: l.daysPerYear })),
            bankAccount: `PK${int(10, 99)}BANK${int(100000000, 999999999)}`, address: { line: `House ${int(1, 900)}`, city: pick(CITIES), country: 'Pakistan' },
            createdAt: hire, _cents: { basic, allowances, deductions } };
        employees.push(e);
    }
    departments.forEach((d, i) => { if (employees[i]) d.managerId = employees[i]._id; });
    employees.forEach((e, i) => { if (i >= departments.length) e.managerId = employees[departments.findIndex((d) => d._id.equals(e.departmentId))]?._id || employees[0]._id; });
    employees.forEach((e, i) => { if (e.managerId && e.managerId.equals(e._id)) e.managerId = i === 0 ? null : employees[0]._id; });
    employees[0].managerId = null;                                   // managing director
    for (let i = 1; i < departments.length; i++) employees[i].managerId = employees[0]._id;   // dept heads report to the MD
    warehouses.forEach((w, i) => { w.managerId = employees[(i + 4) % employees.length]._id; });
    departments.forEach((d) => queue('departments', d));
    warehouses.forEach((w) => queue('warehouses', w));
    employees.forEach((e) => { const { _cents, ...doc } = e; queue('employees', doc); });

    // ------------------------------------------------------------ users
    const userDefs = [['admin', 'Company Admin', true], ['hr', 'HR Manager'], ['accounts', 'Accountant'], ['sales', 'Sales Officer'],
                      ['store', 'Store Keeper'], ['purchase', 'Purchase Officer'], ['employee', 'Employee']];
    const users = {};
    userDefs.forEach(([login, role, owner], i) => {
        const e = employees[i];
        users[login] = { _id: new ObjectId(), tenantId: tid, name: `${e.firstName} ${e.lastName}`, email: `${login}@${C.slug}.test`,
            passwordHash: PASSWORD, phone: e.phone, isOwner: !!owner, status: 'active', roleIds: [roles[role]], employeeId: e._id,
            lastLoginAt: addDays(TODAY, -int(0, 5)), createdAt: start };
        queue('users', users[login]);
    });

    // ------------------------------------------------------------ catalogue
    const categories = []; const leafCats = [];
    for (const [parent, children] of Object.entries(C.catalog)) {
        const p = { _id: new ObjectId(), tenantId: tid, name: parent, parentId: null, ancestors: [], path: parent, description: null, createdAt: start };
        categories.push(p);
        if (!children.length) leafCats.push(p);
        for (const child of children) {
            const c = { _id: new ObjectId(), tenantId: tid, name: `${child}`, parentId: p._id, ancestors: [p._id], path: `${parent}/${child}`, description: null, createdAt: start };
            if (categories.some((x) => x.name === c.name)) c.name = `${parent} ${child}`;
            categories.push(c); leafCats.push(c);
        }
    }
    categories.forEach((c) => queue('categories', c));

    const adjectives = ['Pro', 'Max', 'Lite', 'Plus', 'Prime', 'Ultra', 'Classic', 'Smart', 'Eco', 'Elite'];
    const products = [];
    for (let i = 0; i < C.products; i++) {
        const cat = pick(leafCats);
        const price = int(C.priceRange[0], C.priceRange[1]) * 100;
        const cost = Math.round(price * int(55, 75) / 100);
        products.push({ _id: new ObjectId(), tenantId: tid, sku: `${C.prefix}-${1000 + i}`,
            barcode: chance(0.8) ? `89${int(10000000000, 99999999999)}` : null,
            name: `${cat.name} ${pick(adjectives)} ${100 + i}`, description: `${cat.path} item ${i + 1}`, categoryId: cat._id,
            unit: pick(['pcs', 'pcs', 'box', 'set']), price, cost, reorderLevel: int(10, 40), stock: warehouses.map(() => 0), createdAt: start });
    }

    // stock movement helper: keeps product.stock and avg cost consistent with the ledger
    const move = (p, w, type, qtyN, unitCostCents, date, ref, reason) => {
        const out = ['sale', 'transfer_out', 'adjustment_out'].includes(type);
        if (out && p.stock[w] < qtyN) throw new Error('seed would go negative');
        if (!out && type !== 'transfer_in') {     // receipts change moving-average cost
            const total = p.stock.reduce((a, b) => a + b, 0);
            p.cost = Math.round((p.cost * total + unitCostCents * qtyN) / (total + qtyN));
        }
        p.stock[w] += out ? -qtyN : qtyN;
        queue('stockMovements', { tenantId: tid, productId: p._id, warehouseId: warehouses[w]._id, type, qty: qtyN,
            qtyChange: out ? -qtyN : qtyN, unitCost: D4(unitCostCents / 100), reason: reason || null, ref: ref || null,
            notes: null, createdBy: null, createdAt: date });
    };

    // opening stock + capital
    let openingValue = 0;
    for (const p of products) {
        warehouses.forEach((w, wi) => {
            const q = int(40, 160);
            move(p, wi, 'opening', q, p.cost, start, { type: 'opening', id: null, number: 'OPENING' }, 'opening');
            openingValue += q * p.cost;
        });
    }
    const capital = 50000000 * 100 * (C.employees / 30);          // PKR 50M per 30 employees
    journal(start, 'Opening inventory', 'opening', [[acc.INVENTORY, openingValue, 0], [acc.CAPITAL, 0, openingValue]]);
    journal(start, 'Owner capital introduced', 'opening', [[acc.BANK, capital, 0], [acc.CAPITAL, 0, capital]]);

    // ------------------------------------------------------------ parties
    const customers = Array.from({ length: C.customers }, (_, i) => ({ _id: new ObjectId(), tenantId: tid, code: `C-${pad(i + 1, 4)}`,
        name: `${pick(LAST)} ${pick(['Traders', 'Enterprises', 'Mart', 'Distributors', 'Store', 'Retail', 'Group'])} ${i + 1}`,
        email: `buyer${i + 1}@cust-${C.slug}.test`, phone: `+92-3${int(0, 4)}${int(10000000, 99999999)}`,
        address: { line: `Shop ${int(1, 200)}`, city: pick(CITIES), country: 'Pakistan' }, taxNumber: null,
        creditLimit: D(int(5, 50) * 10000000), isActive: chance(0.95), createdAt: start }));
    customers.forEach((c) => queue('customers', c));
    const suppliers = Array.from({ length: C.suppliers }, (_, i) => ({ _id: new ObjectId(), tenantId: tid, code: `S-${pad(i + 1, 3)}`,
        name: `${pick(LAST)} ${pick(['Industries', 'Imports', 'Manufacturing', 'Supply Co', 'Wholesale'])} ${i + 1}`,
        contactPerson: `${pick(FIRST)} ${pick(LAST)}`, email: `sales${i + 1}@supp-${C.slug}.test`, phone: `+92-21-${int(3000000, 3999999)}`,
        address: { line: `Plot ${int(1, 99)}, Industrial Area`, city: pick(CITIES), country: 'Pakistan' }, taxNumber: `NTN-${int(1000000, 9999999)}`,
        paymentTermsDays: NumberInt(pick([15, 30, 45, 60])), isActive: true, createdAt: start }));
    suppliers.forEach((s) => queue('suppliers', s));

    // ------------------------------------------------------------ month by month
    let soCount = 0, poCount = 0;
    const months = [];
    for (let m = C.months - 1; m >= 0; m--) {
        const first = new Date(Date.UTC(TODAY.getUTCFullYear(), TODAY.getUTCMonth() - m, 1));
        months.push(first);
    }
    for (const monthStart of months) {
        const monthEnd = new Date(Date.UTC(monthStart.getUTCFullYear(), monthStart.getUTCMonth() + 1, 0));
        const lastDay = monthEnd > TODAY ? TODAY : monthEnd;
        const span = Math.max(1, Math.round((lastDay - monthStart) / 86400000));
        const isCurrent = monthEnd >= TODAY;
        const seasonal = 1 + 0.35 * Math.sin((monthStart.getUTCMonth() / 12) * 2 * Math.PI) + 0.02 * months.indexOf(monthStart);

        // --- purchases: replenish low products -------------------------
        for (const s of suppliers) {
            if (!chance(0.6)) continue;
            const w = int(0, warehouses.length - 1);
            const lines = [];
            for (const p of products) if (p.stock[w] < p.reorderLevel * 3 && chance(0.5) && lines.length < 8 && !lines.some((l) => l.p === p))
                lines.push({ p, qty: int(60, 200), unitCost: Math.round(p.cost * int(95, 108) / 100) });
            if (!lines.length) continue;
            const orderDate = addDays(monthStart, int(0, Math.max(0, span - 3)));
            const recent = orderDate > addDays(TODAY, -14);
            const items = lines.map((l) => ({ productId: l.p._id, sku: l.p.sku, name: l.p.name, qtyOrdered: l.qty, qtyReceived: 0,
                unitCost: D(l.unitCost), lineTotal: D(l.qty * l.unitCost) }));
            const subtotal = lines.reduce((a, l) => a + l.qty * l.unitCost, 0);
            const tax = Math.round(subtotal * C.tax / 100);
            const po = { _id: new ObjectId(), tenantId: tid, number: number('PO'), supplier: { _id: s._id, code: s.code, name: s.name },
                purchaseRequestId: null, warehouseId: warehouses[w]._id, orderDate, expectedDate: addDays(orderDate, 7), taxRate: NumberInt(C.tax),
                notes: null, status: 'approved', items, totals: { subtotal: D(subtotal), tax: D(tax), total: D(subtotal + tax) },
                receipts: [], createdBy: users.purchase._id, approvedBy: users.admin._id, approvedAt: orderDate, createdAt: orderDate };
            poCount++;
            if (!recent) {     // receive (sometimes in two parts) + invoice + pay
                const parts = chance(0.25) ? 2 : 1;
                for (let part = 1; part <= parts; part++) {
                    const rDate = addDays(orderDate, int(2, 6) + part);
                    const grnNo = number('GRN'); const rLines = []; let value = 0;
                    lines.forEach((l, li) => {
                        const q = parts === 2 ? (part === 1 ? Math.ceil(l.qty / 2) : l.qty - Math.ceil(l.qty / 2)) : l.qty;
                        if (q <= 0) return;
                        move(l.p, w, 'purchase_receipt', q, l.unitCost, rDate, { type: 'goods_receipt', id: po._id, number: grnNo });
                        po.items[li].qtyReceived += q; value += q * l.unitCost;
                        rLines.push({ productId: l.p._id, qty: q, unitCost: D(l.unitCost) });
                    });
                    const jeId = journal(rDate, `Goods received ${grnNo} (${po.number})`, 'goods_receipt',
                        [[acc.INVENTORY, value, 0], [acc.GRNI, 0, value]], { id: po._id, number: grnNo });
                    po.receipts.push({ number: grnNo, date: rDate, receivedBy: users.store._id, journalEntryId: jeId, lines: rLines });
                }
                po.status = 'received';
                const invDate = addDays(orderDate, int(5, 12));
                const si = { _id: new ObjectId(), tenantId: tid, purchaseOrderId: po._id, supplier: { _id: s._id, name: s.name },
                    invoiceNumber: `${s.code}-INV-${pad(next(`S${s.code}`), 4)}`, date: invDate, dueDate: addDays(invDate, s.paymentTermsDays),
                    subtotal: D(subtotal), tax: D(tax), total: D(subtotal + tax), amountPaid: D(0), balance: D(subtotal + tax),
                    status: 'open', journalEntryId: null, payments: [], createdBy: users.accounts._id, createdAt: invDate };
                si.journalEntryId = journal(invDate, `Supplier invoice ${si.invoiceNumber}`, 'supplier_invoice',
                    [[acc.GRNI, subtotal, 0], [acc.TAX_RECEIVABLE, tax, 0], [acc.AP, 0, subtotal + tax]], { id: si._id, number: si.invoiceNumber, party: s.name });
                const payDate = addDays(si.dueDate, -int(0, 10));
                if (payDate < addDays(TODAY, -3) && chance(0.85)) {
                    const payNo = number('SP');
                    const jeId = journal(payDate, `Payment ${payNo} to ${s.name}`, 'supplier_payment',
                        [[acc.AP, subtotal + tax, 0], [acc.BANK, 0, subtotal + tax]], { id: si._id, number: payNo, party: s.name });
                    si.payments.push({ number: payNo, date: payDate, amount: D(subtotal + tax), method: 'bank_transfer', reference: null, accountId: acc.BANK._id, journalEntryId: jeId });
                    si.amountPaid = D(subtotal + tax); si.balance = D(0);
                }
                queue('supplierInvoices', si);
            }
            queue('purchaseOrders', po);
        }

        // --- sales ------------------------------------------------------
        const nOrders = Math.round(C.ordersPerMonth * SCALE * seasonal * (span / 30));
        for (let k = 0; k < nOrders; k++) {
            const w = int(0, warehouses.length - 1);
            const cust = pick(customers);
            const orderDate = addDays(monthStart, int(0, span - 1));
            const lines = [];
            const nLines = int(1, 4);
            for (let tries = 0; tries < 12 && lines.length < nLines; tries++) {
                const p = pick(products);
                if (lines.some((l) => l.p === p) || p.stock[w] < 1) continue;
                lines.push({ p, qty: Math.min(p.stock[w], int(1, 6)), disc: chance(0.25) ? pick([5, 10, 15]) : 0 });
            }
            if (!lines.length) continue;
            const isDraft = isCurrent && orderDate > addDays(TODAY, -3) && chance(0.5);
            const isCancelled = !isDraft && chance(0.03);
            let subtotal = 0, cost = 0;
            const items = lines.map((l) => {
                const lineTotal = Math.round(l.qty * l.p.price * (1 - l.disc / 100));
                subtotal += lineTotal;
                return { productId: l.p._id, sku: l.p.sku, name: l.p.name, qty: l.qty, unitPrice: D(l.p.price),
                         discountPct: NumberInt(l.disc), lineTotal: D(lineTotal), unitCost: null };
            });
            const tax = Math.round(subtotal * C.tax / 100);
            const so = { _id: new ObjectId(), tenantId: tid, number: number('SO'), customer: { _id: cust._id, code: cust.code, name: cust.name },
                warehouseId: warehouses[w]._id, orderDate, taxRate: NumberInt(C.tax), notes: null,
                status: isDraft ? 'draft' : (isCancelled ? 'cancelled' : (orderDate < addDays(TODAY, -10) ? 'delivered' : 'confirmed')),
                items, totals: { subtotal: D(subtotal), tax: D(tax), total: D(subtotal + tax), cost: D(0) }, invoice: null,
                createdBy: users.sales._id, confirmedBy: null, confirmedAt: null, createdAt: orderDate };
            soCount++;
            if (so.status === 'confirmed' || so.status === 'delivered') {
                const invNo = number('INV');
                lines.forEach((l, li) => {
                    items[li].unitCost = D4(l.p.cost / 100);
                    cost += l.qty * l.p.cost;
                    move(l.p, w, 'sale', l.qty, l.p.cost, orderDate, { type: 'sales_order', id: so._id, number: so.number });
                });
                so.totals.cost = D(cost);
                const total = subtotal + tax;
                const jeId = journal(orderDate, `Sales invoice ${invNo} — ${cust.name}`, 'sale', [
                    [acc.AR, total, 0], [acc.SALES, 0, subtotal], [acc.TAX_PAYABLE, 0, tax],
                    [acc.COGS, cost, 0], [acc.INVENTORY, 0, cost]], { id: so._id, number: invNo, party: cust.name });
                const due = addDays(orderDate, 30);
                const inv = { number: invNo, date: orderDate, dueDate: due, subtotal: D(subtotal), tax: D(tax), total: D(total),
                              amountPaid: D(0), balance: D(total), status: 'issued', journalEntryId: jeId, payments: [] };
                // payments: older invoices mostly paid; some partial; recent ones open
                const age = (TODAY - orderDate) / 86400000;
                let paid = 0;
                const pay = (amount, date) => {
                    if (date > TODAY) date = TODAY;
                    const payNo = number('RCPT');
                    const acct = chance(0.7) ? acc.BANK : acc.CASH;
                    const pj = journal(date, `Receipt ${payNo} from ${cust.name}`, 'customer_payment',
                        [[acct, amount, 0], [acc.AR, 0, amount]], { id: so._id, number: payNo, party: cust.name });
                    inv.payments.push({ number: payNo, date, amount: D(amount), method: acct === acc.BANK ? 'bank_transfer' : 'cash',
                                        reference: null, accountId: acct._id, journalEntryId: pj });
                    paid += amount;
                };
                if (age > 45 ? chance(0.93) : age > 20 ? chance(0.55) : chance(0.15)) {
                    if (chance(0.2)) { const half = Math.round(total / 2); pay(half, addDays(orderDate, int(5, 20)));
                        if (age > 60 && chance(0.8)) pay(total - half, addDays(orderDate, int(25, 50))); }
                    else pay(total, addDays(orderDate, int(3, Math.max(4, Math.min(40, Math.floor(age))))));
                }
                inv.amountPaid = D(paid); inv.balance = D(total - paid);
                so.invoice = inv; so.confirmedBy = users.sales._id; so.confirmedAt = orderDate;
            }
            queue('salesOrders', so);
        }

        // --- monthly expenses --------------------------------------------
        if (!isCurrent || TODAY.getUTCDate() > 5) {
            const expDate = addDays(monthStart, 4);
            [[acc.RENT, int(30, 60) * 10000000 * C.employees / 30, 'Landlord'], [acc.UTILITIES, int(4, 12) * 10000000 * C.employees / 30, 'Utility company'],
             [acc.MARKETING, int(20, 100) * 10000000 * C.employees / 30, 'Media agency']].forEach(([a, amt, partyName]) => {
                journal(expDate, `${a.name} — ${monthStart.toISOString().slice(0, 7)}`, 'expense',
                    [[a, amt, 0], [acc.BANK, 0, amt]], { number: number('EXP'), party: partyName });
            });
        }

        // --- payroll (completed months only) ----------------------------
        if (!isCurrent && months.indexOf(monthStart) >= months.length - 7) {
            const payDate = addDays(monthEnd, 1);
            let gross = 0, ded = 0, net = 0, tax = 0, leaveDed = 0, other = 0;
            const payslips = employees.map((e) => {
                const c = e._cents; const unpaid = chance(0.1) ? int(1, 2) : 0;
                const ld = Math.round(c.basic / 26 * unpaid); const g = c.basic + c.allowances;
                const tx = Math.round(g * 5 / 100); const n = g - c.deductions - ld - tx;
                gross += g; tax += tx; leaveDed += ld; other += c.deductions; net += n;
                return { employeeId: e._id, employeeCode: e.code, employeeName: `${e.firstName} ${e.lastName}`,
                    department: departments.find((d) => d._id.equals(e.departmentId)).name,
                    basic: D(c.basic), allowances: D(c.allowances), deductions: D(c.deductions), workingDays: NumberInt(26),
                    paidDays: 26 - unpaid, unpaidLeaveDays: unpaid, leaveDeduction: D(ld), tax: D(tx), gross: D(g), net: D(n) };
            });
            ded = other + leaveDed + tax;
            const period = `${monthStart.toISOString().slice(0, 7)}`;
            const accrual = journal(monthEnd, `Payroll ${period}`, 'payroll', [[acc.SALARY_EXPENSE, gross - leaveDed, 0],
                [acc.SALARY_PAYABLE, 0, net], [acc.PAYROLL_TAX, 0, tax], [acc.PAYROLL_DEDUCTIONS, 0, other]], { number: `PAYROLL-${period}` });
            const payment = journal(payDate, `Salaries paid ${period}`, 'payroll_payment', [[acc.SALARY_PAYABLE, net, 0], [acc.BANK, 0, net]], { number: `PAYROLL-${period}` });
            queue('payrollRuns', { tenantId: tid, period: { year: NumberInt(monthStart.getUTCFullYear()), month: NumberInt(monthStart.getUTCMonth() + 1) },
                status: 'paid', totals: { gross: D(gross), deductions: D(ded), net: D(net) }, payslips,
                journalEntryId: accrual, paymentJournalEntryId: payment, processedBy: users.hr._id, approvedBy: users.admin._id,
                approvedAt: monthEnd, paidAt: payDate, createdAt: monthEnd });
        }
    }

    // ------------------------------------------------------------ transfers & adjustments
    for (let i = 0; i < 6 && warehouses.length > 1; i++) {
        const date = addDays(TODAY, -int(5, 90)); const from = 0; const to = int(1, warehouses.length - 1);
        const items = [];
        for (const p of products) if (p.stock[from] > 30 && chance(0.05) && items.length < 4) items.push({ p, qty: int(5, 15) });
        if (!items.length) continue;
        const tr = { _id: new ObjectId(), tenantId: tid, number: number('TR'), fromWarehouseId: warehouses[from]._id, toWarehouseId: warehouses[to]._id,
            date, status: 'completed', notes: 'Rebalancing stock', items: items.map((x) => ({ productId: x.p._id, sku: x.p.sku, name: x.p.name, qty: x.qty })),
            createdBy: users.store._id, completedBy: users.store._id, completedAt: date, createdAt: date };
        items.forEach((x) => { move(x.p, from, 'transfer_out', x.qty, x.p.cost, date, { type: 'stock_transfer', id: tr._id, number: tr.number });
                               move(x.p, to, 'transfer_in', x.qty, x.p.cost, date, { type: 'stock_transfer', id: tr._id, number: tr.number }); });
        queue('stockTransfers', tr);
    }
    for (let i = 0; i < 8; i++) {
        const p = pick(products); const w = int(0, warehouses.length - 1); const date = addDays(TODAY, -int(2, 120));
        if (p.stock[w] < 5) continue;
        const q = int(1, 4); const value = q * p.cost; const adjNo = number('ADJ');
        move(p, w, 'adjustment_out', q, p.cost, date, { type: 'stock_adjustment', id: null, number: adjNo }, pick(['damaged', 'expired', 'lost']));
        journal(date, `Stock adjustment ${adjNo} — ${p.sku}`, 'stock_adjustment', [[acc.INV_LOSS, value, 0], [acc.INVENTORY, 0, value]], { number: adjNo });
    }

    // ------------------------------------------------------------ products (final stock)
    // fast movers carry a higher reorder level, so some are at/below it (feeds the low-stock report)
    for (let i = 0; i < Math.max(3, Math.round(products.length * 0.06)); i++) {
        const p = pick(products); p.reorderLevel = Math.min(...p.stock) + int(2, 15);
    }
    for (const p of products) {
        const total = p.stock.reduce((a, b) => a + b, 0);
        queue('products', { _id: p._id, tenantId: tid, sku: p.sku, barcode: p.barcode, name: p.name, description: p.description,
            categoryId: p.categoryId, unit: p.unit, salePrice: D(p.price), avgCost: D4(p.cost / 100), reorderLevel: p.reorderLevel,
            isActive: true, stock: warehouses.map((w, wi) => ({ warehouseId: w._id, qty: p.stock[wi] })), totalQty: total,
            createdAt: p.createdAt, updatedAt: TODAY });
        p.stock.forEach((q, wi) => {
            if (q <= p.reorderLevel) queue('notifications', { tenantId: tid, userId: users.store._id, type: 'low_stock',
                title: `Low stock: ${p.sku}`, message: `${p.name} has ${q} ${p.unit} left in ${warehouses[wi].name} (reorder level ${p.reorderLevel}).`,
                link: '/inventory/products', isRead: false, readAt: null, createdAt: TODAY });
        });
    }

    // ------------------------------------------------------------ attendance (last 45 days)
    for (let d = 45; d >= 1; d--) {
        const date = day(addDays(TODAY, -d)); const dow = date.getUTCDay();
        if (dow === 0 || dow === 6) continue;
        for (const e of employees) {
            const r = rnd();
            const status = r < 0.82 ? 'present' : r < 0.9 ? 'late' : r < 0.95 ? 'on_leave' : r < 0.98 ? 'absent' : 'half_day';
            const inH = status === 'late' ? int(10, 11) : 9; const inM = status === 'late' ? int(0, 45) : int(0, 15);
            const outH = status === 'half_day' ? 13 : int(17, 18); const outM = int(0, 59);
            const hasTimes = !['absent', 'on_leave'].includes(status);
            const ci = `${String(inH).padStart(2, '0')}:${String(inM).padStart(2, '0')}`;
            const co = `${String(outH).padStart(2, '0')}:${String(outM).padStart(2, '0')}`;
            queue('attendance', { tenantId: tid, employeeId: e._id, date, checkIn: hasTimes ? ci : null, checkOut: hasTimes ? co : null, status,
                workedMinutes: hasTimes ? NumberInt((outH * 60 + outM) - (inH * 60 + inM)) : null, remarks: null, recordedBy: users.hr._id, createdAt: date });
        }
    }

    // ------------------------------------------------------------ leave, reviews, purchase requests
    for (let i = 0; i < Math.round(C.employees * 0.6); i++) {
        const e = pick(employees); const lt = pick(leaveTypes); const s = day(addDays(TODAY, int(-120, 30))); const n = int(1, 4);
        const status = s > TODAY ? pick(['pending', 'pending', 'approved']) : pick(['approved', 'approved', 'approved', 'rejected']);
        queue('leaveRequests', { tenantId: tid, employeeId: e._id, employeeName: `${e.firstName} ${e.lastName}`, leaveTypeId: lt._id, leaveTypeName: lt.name,
            startDate: s, endDate: addDays(s, n - 1), days: n, reason: pick(['Family event', 'Medical appointment', 'Personal work', 'Travel']), status,
            review: status === 'pending' ? null : { by: users.hr._id, at: addDays(s, -2), comment: status === 'rejected' ? 'Peak season' : 'Approved' },
            createdAt: addDays(s, -int(3, 10)) });
    }
    employees.slice(0, Math.round(C.employees / 2)).forEach((e) => {
        queue('performanceReviews', { tenantId: tid, employeeId: e._id, reviewerId: users.hr._id,
            period: { start: new Date(Date.UTC(TODAY.getUTCFullYear() - 1, 0, 1)), end: new Date(Date.UTC(TODAY.getUTCFullYear() - 1, 11, 31)) },
            rating: NumberInt(int(2, 5)), goals: 'Meet quarterly targets', strengths: 'Reliable and punctual', improvements: 'Documentation',
            comments: null, status: pick(['submitted', 'acknowledged']), createdAt: addDays(TODAY, -int(10, 60)) });
    });
    for (let i = 0; i < 5; i++) {
        const items = [pick(products), pick(products)].filter((p, j, a) => a.indexOf(p) === j)
            .map((p) => ({ productId: p._id, sku: p.sku, name: p.name, qty: int(10, 50), estUnitCost: D(p.cost) }));
        const date = addDays(TODAY, -int(1, 40));
        queue('purchaseRequests', { tenantId: tid, number: number('PR'), requestedBy: users.employee._id, departmentId: departments[4 % departments.length]._id,
            date, requiredBy: addDays(date, 14), justification: 'Stock replenishment for upcoming orders', status: pick(['submitted', 'approved', 'ordered']),
            items, review: null, createdAt: date });
    }

    // ------------------------------------------------------------ logs & counters
    queue('activityLogs', { tenantId: tid, actor: { type: 'system', id: null, name: null }, action: 'tenant.registered',
        description: `Company "${C.name}" (${C.slug}) registered`, createdAt: start });
    queue('activityLogs', { tenantId: null, actor: { type: 'platform_admin', id: admin._id, name: admin.name }, action: 'tenant.approved',
        description: `Approved company "${C.name}"`, entity: { type: 'tenant', id: tid }, createdAt: start });
    for (const [code, seq] of Object.entries(counters)) {
        if (/^[A-Z]{2,5}$/.test(code)) queue('counters', { _id: `${tHex}:${code}`, seq: NumberInt(seq) });
    }
    flushAll();
    print(`  ${C.name}: ${employees.length} employees, ${products.length} products, ${soCount} sales orders, ${poCount} purchase orders`);
}

// ------------------------------------------------------------------ summary
print('\nDocuments per collection:');
db.getCollectionInfos({ type: 'collection' }).map((c) => c.name).sort().forEach((n) => {
    const c = db.getCollection(n).estimatedDocumentCount();
    if (c) print(`  ${n.padEnd(22)} ${String(c).padStart(8)}`);
});
print(`Seed completed in ${((Date.now() - t0) / 1000).toFixed(1)} s.`);
