// EnterpriseHub — browser smoke test for the module pages (Phases 6–11).
// Drives headless Chrome over the DevTools protocol (no npm packages: uses the Node runtime inside mongosh).
// For every page: loads it signed in, waits for the API calls, and fails on JS exceptions, console errors,
// CSP violations, failed requests (4xx/5xx) or an error state rendered in #app. It also opens the main
// "New …" dialogs to check that the forms build.
//
//   mongosh --nodb --quiet tests/browser/ui_smoke.js
//   env: EH_BASE (default http://127.0.0.1:8090), EH_CHROME (path to chrome.exe), EH_COMPANY / EH_EMAIL / EH_PASSWORD
//
const { spawn } = require('child_process');
const os = require('os'); const path = require('path'); const fs = require('fs');

const BASE = process.env.EH_BASE || 'http://127.0.0.1:8090';
const CHROME = process.env.EH_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const LOGIN = { company_code: process.env.EH_COMPANY || 'nimbus', email: process.env.EH_EMAIL || 'admin@nimbus.test', password: process.env.EH_PASSWORD || 'Demo@12345' };
const PORT = 9333 + Math.floor(Math.random() * 500);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'eh-chrome-'));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profile}`, '--no-first-run', '--disable-gpu', '--window-size=1400,1000', 'about:blank'], { stdio: 'ignore' });

async function main() {
    let ver;
    for (let i = 0; i < 50 && !ver; i++) { try { ver = await (await fetch(`http://127.0.0.1:${PORT}/json/version`)).json(); } catch (e) { await sleep(200); } }
    if (!ver) throw new Error('Chrome did not start');
    const target = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' })).json();
    const ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
    let id = 0; const pending = {}; let events = [];
    ws.onmessage = (m) => {
        const msg = JSON.parse(m.data);
        if (msg.id && pending[msg.id]) { pending[msg.id](msg); delete pending[msg.id]; return; }
        if (msg.method) events.push(msg);
    };
    const send = (method, params = {}) => new Promise((r) => { const i = ++id; pending[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
    const evaluate = async (expr) => { const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true }); return r.result?.result?.value; };
    await send('Runtime.enable'); await send('Log.enable'); await send('Page.enable'); await send('Network.enable');

    async function load(url, wait = 2500) {
        events = [];
        await send('Page.navigate', { url: BASE + url });
        await sleep(wait);
        // wait for in-flight API calls to finish (max 8 s)
        for (let i = 0; i < 16; i++) {
            const busy = await evaluate(`!!document.querySelector('.bi-hourglass-split')`);
            if (!busy) break; await sleep(500);
        }
        return problems();
    }
    function problems() {
        const out = [];
        const failed = new Set();
        for (const e of events) {
            if (e.method === 'Runtime.exceptionThrown') out.push('exception: ' + (e.params.exceptionDetails.exception?.description || e.params.exceptionDetails.text).split('\n').slice(0, 2).join(' '));
            if (e.method === 'Runtime.consoleAPICalled' && e.params.type === 'error') out.push('console: ' + e.params.args.map((a) => a.value ?? a.description).join(' ').slice(0, 300));
            if (e.method === 'Log.entryAdded' && ['error'].includes(e.params.entry.level) && !/favicon/.test(e.params.entry.url || '')) out.push('log: ' + e.params.entry.text.slice(0, 300));
            if (e.method === 'Network.responseReceived' && e.params.response.status >= 400 && !/favicon/.test(e.params.response.url)) failed.add(`${e.params.response.status} ${e.params.response.url.replace(BASE, '')}`);
        }
        failed.forEach((f) => out.push('http: ' + f));
        return out;
    }

    // ---- sign in through the real form API (CSRF from the login page)
    await load('/login', 1500);
    const login = await evaluate(`fetch('${BASE}/api/auth/login', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
        'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(${JSON.stringify(LOGIN)}) }).then((r) => r.status)`);
    if (login !== 200) throw new Error('login failed: ' + login);

    const firstId = async (api) => evaluate(`fetch('${BASE}${api}', { headers: { Accept: 'application/json' } }).then((r) => r.json()).then((j) => (j.data[0] || {}).id || '')`);
    const ids = { emp: await firstId('/api/hr/employees'), run: await firstId('/api/hr/payroll'), prod: await firstId('/api/inventory/products'), so: await firstId('/api/sales/orders'),
                  po: await firstId('/api/procurement/orders'), acc: await firstId('/api/lookups/accounts') };
    const pages = ['/dashboard', '/admin/users', '/admin/roles', '/admin/settings', '/admin/activity', '/admin/activity#audit', '/profile', '/notifications',
        '/hr/employees', `/hr/employees/${ids.emp}`, `/hr/employees/${ids.emp}#salary`, '/hr/departments', '/hr/attendance', '/hr/attendance#summary', '/hr/leave', '/hr/payroll', `/hr/payroll/${ids.run}`, '/hr/reviews',
        '/me', '/me#payslips', '/inventory/products', `/inventory/products/${ids.prod}`, '/inventory/categories', '/inventory/warehouses', '/inventory/movements', '/inventory/transfers', '/inventory/valuation',
        '/sales/customers', '/sales/orders', `/sales/orders/${ids.so}`, `/sales/orders/${ids.so}/print`, '/sales/invoices',
        '/procurement/suppliers', '/procurement/requests', '/procurement/orders', `/procurement/orders/${ids.po}`, `/procurement/orders/${ids.po}/print`, '/procurement/invoices',
        '/finance/accounts', `/finance/accounts/${ids.acc}`, '/finance/journals', '/finance/statements', '/finance/statements#pl', '/finance/statements#bs',
        '/reports', '/reports#inventory', '/reports#hr', '/reports#finance', '/reports#purchasing', '/reports#receivables'];

    const results = [];
    const only = process.env.EH_ONLY ? new RegExp(process.env.EH_ONLY) : null;   // e.g. EH_ONLY=print to run a subset
    for (const p of pages.filter((x) => !only || only.test(x))) {
        const errs = await load(p);
        const state = await evaluate(`(() => { const a = document.getElementById('app') || document.getElementById('doc') || document.querySelector('main');
            const err = [...document.querySelectorAll('.empty-state')].filter((e) => e.querySelector('.bi-exclamation-triangle, .bi-question-circle')).map((e) => e.textContent.trim());
            return { text: (a ? a.innerText : '').slice(0, 120), len: (a ? a.innerText : '').length, err, charts: document.querySelectorAll('canvas').length, rows: document.querySelectorAll('tbody tr').length }; })()`);
        if (state.err.length) errs.push('rendered error: ' + state.err.join(' | '));
        if (state.len < 40) errs.push('page looks empty: ' + state.text);
        results.push([p, errs, state]);
    }

    // ---- dialogs: click a button by its text and check a modal with a form opens without errors
    const dialogs = [['/sales/orders', 'New order'], ['/procurement/orders', 'New PO'], ['/hr/employees', 'New employee'], ['/inventory/products', 'New product'],
        ['/inventory/products', 'Adjust stock'], ['/inventory/transfers', 'New transfer'], ['/finance/journals', 'Manual journal'], ['/finance/accounts', 'Expense'],
        ['/procurement/requests', 'New request'], ['/admin/users', 'New user'], ['/admin/roles', 'New role'], ['/hr/payroll', 'Run payroll'], ['/hr/reviews', 'New review'],
        ['/sales/customers', 'New customer'], ['/procurement/suppliers', 'New supplier'], ['/me', 'Apply for leave']];
    for (const [p, text] of dialogs.filter(([x, t]) => !only || only.test(x + ' ' + t))) {
        await load(p, 1500);
        events = [];
        const clicked = await evaluate(`(() => { const b = [...document.querySelectorAll('button')].find((x) => x.textContent.trim() === ${JSON.stringify(text)}); if (!b) return false; b.click(); return true; })()`);
        await sleep(1800);
        const errs = problems();
        const modal = await evaluate(`(() => { const m = document.querySelector('.modal.show'); return m ? { inputs: m.querySelectorAll('input,select,textarea').length, options: m.querySelectorAll('option').length } : null; })()`);
        if (!clicked) errs.push('button not found');
        else if (!modal) errs.push('no modal opened');
        results.push([`${p} → "${text}"`, errs, modal || {}]);
    }

    let fails = 0;
    for (const [p, errs, st] of results) {
        if (errs.length) fails++;
        print(`${errs.length ? 'FAIL' : 'PASS'}  ${p}  ${JSON.stringify(st)}`);
        errs.forEach((e) => print('        ' + e));
    }
    print(`\n${results.length - fails} passed, ${fails} failed, ${results.length} total`);
    ws.close();
    return fails;
}

main().then((f) => { chrome.kill(); process.exitCode = f ? 1 : 0; }).catch((e) => { print('ERROR ' + e.message); chrome.kill(); process.exitCode = 2; });
