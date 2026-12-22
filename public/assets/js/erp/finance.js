/* Phase 11 — finance: chart of accounts, account ledger (running balance), journal entries (manual, reversal),
   income / expense transactions, trial balance, profit & loss, balance sheet */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'];
    const SOURCES = ['manual', 'sale', 'customer_payment', 'goods_receipt', 'supplier_invoice', 'supplier_payment', 'payroll', 'payroll_payment',
                     'stock_adjustment', 'income', 'expense', 'reversal', 'opening'];
    const METHODS = [['bank_transfer', 'Bank transfer'], ['cash', 'Cash'], ['cheque', 'Cheque'], ['card', 'Card']];
    const postable = (type) => () => EH.lookup('accounts').then((a) => a.filter((x) => !x.isGroup && (!type || x.type === type)).map((x) => [x.id, `${x.code} — ${x.name}`]));

    // ================================================================ accounts
    EH.page('accounts', async (app) => {
        const manage = EH.can('finance.manage');
        const list = h('div');
        app.append(EH.header('Chart of accounts', 'Balances are summed from posted journal lines. System accounts (used by automatic postings) cannot be deleted.',
            EH.btn('Income', { cls: 'btn-light', icon: 'bi-plus-circle', perm: 'finance.transactions', onclick: () => txn('income') }),
            EH.btn('Expense', { cls: 'btn-light', icon: 'bi-dash-circle', perm: 'finance.transactions', onclick: () => txn('expense') }),
            EH.btn('New account', { icon: 'bi-plus-lg', perm: 'finance.manage', onclick: () => edit(null) })), list);

        async function load() {
            const rows = (await EH.get('/api/finance/accounts')).data;
            const byParent = {};
            rows.forEach((r) => { (byParent[r.parentId || ''] = byParent[r.parentId || ''] || []).push(r); });
            const ordered = [];
            const walk = (pid, depth) => (byParent[pid] || []).sort((a, b) => a.code.localeCompare(b.code)).forEach((r) => { ordered.push([r, depth]); walk(r.id, depth + 1); });
            walk('', 0);
            list.replaceChildren(EH.card(null, EH.simpleTable([
                { label: 'Code', render: ([r]) => h('code', { text: r.code }) },
                { label: 'Account', render: ([r, d]) => h('span', { style: `padding-left:${d * 1.25}rem`, class: r.isGroup ? 'fw-semibold' : '' },
                    r.isGroup ? r.name : EH.link(r.name, '/finance/accounts/' + r.id), r.systemKey ? h('span', { class: 'badge bg-soft-secondary ms-2 tiny', text: r.systemKey }) : null,
                    r.isActive ? null : h('span', { class: 'badge bg-soft-secondary ms-1', text: 'inactive' })) },
                { label: 'Type', render: ([r]) => EH.label(r.type) },
                { label: 'Balance', class: 'text-end', render: ([r]) => h('span', { class: r.isGroup ? 'fw-semibold' : '', text: EH.money(r.balance) }) },
                manage ? { label: '', class: 'text-end text-nowrap', render: ([r]) => [h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => edit(r) }),
                    r.systemKey ? null : h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', onclick: async (e) => {
                        if (await EH.run(e.currentTarget, 'DELETE', '/api/finance/accounts/' + r.id, {}, `Delete ${r.code} ${r.name}? Accounts with postings or sub-accounts cannot be deleted.`)) { EH.forget('accounts'); load(); } } })] } : null,
            ].filter(Boolean), ordered)));
        }
        async function edit(a) {
            if (await EH.modalForm({ title: a ? `Edit ${a.code} ${a.name}` : 'New account',
                values: a ? { code: a.code, name: a.name, type: a.type, parent_id: a.parentId, is_group: a.isGroup, is_active: a.isActive, description: a.description } : { is_active: true },
                fields: [{ name: 'code', label: 'Code', required: true, col: 'col-md-4', placeholder: '5400' }, { name: 'name', label: 'Name', required: true, col: 'col-md-8' },
                    { name: 'type', label: 'Type', type: 'select', required: true, options: TYPES, col: 'col-md-6' },
                    { name: 'parent_id', label: 'Parent (group)', type: 'select', col: 'col-md-6', options: () => EH.lookup('accounts').then(() => EH.get('/api/finance/accounts')).then((r) => r.data.filter((x) => x.isGroup).map((x) => [x.id, `${x.code} — ${x.name}`])) },
                    { name: 'description', label: 'Description' },
                    { name: 'is_group', label: 'Group account (holds sub-accounts, no postings)', type: 'switch', col: 'col-md-6' }, { name: 'is_active', label: 'Active', type: 'switch', col: 'col-md-6' }],
                submit: (b) => a ? EH.put('/api/finance/accounts/' + a.id, b) : EH.post('/api/finance/accounts', b) })) { EH.forget('accounts'); load(); }
        }
        async function txn(kind) {
            if (await EH.modalForm({ title: kind === 'income' ? 'Record income' : 'Record expense',
                intro: kind === 'income' ? 'Cash or bank is debited and the revenue account credited.' : 'The expense account is debited and cash or bank credited.',
                values: { method: 'bank_transfer', date: EH.today() },
                fields: [{ name: 'account_id', label: kind === 'income' ? 'Revenue account' : 'Expense account', type: 'select', required: true, options: postable(kind === 'income' ? 'revenue' : 'expense') },
                    { name: 'amount', label: 'Amount', type: 'number', step: '0.01', min: '0.01', required: true, col: 'col-md-6' },
                    { name: 'method', label: 'Paid / received by', type: 'select', required: true, options: METHODS, col: 'col-md-6' },
                    { name: 'date', label: 'Date', type: 'date', required: true, col: 'col-md-6', max: EH.today() }, { name: 'party', label: kind === 'income' ? 'Received from' : 'Paid to', col: 'col-md-6' },
                    { name: 'description', label: 'Description', required: true }, { name: 'reference', label: 'Reference' }],
                submit: (b) => EH.post('/api/finance/transactions/' + kind, b) })) load();
        }
        EH.financeTxn = txn;
        load();
    });

    // ================================================================== ledger
    EH.page('ledger', async (app, ctx) => {
        const from = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', 'aria-label': 'From' });
        const to = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', 'aria-label': 'To' });
        const out = h('div');
        const head = h('div');
        app.append(head, EH.card(null, h('div', {}, h('div', { class: 'filter-bar d-flex gap-2 p-3 border-bottom align-items-center' }, h('span', { class: 'small text-muted', text: 'Period' }), from, to), out)));
        async function load(first) {
            const d = (await EH.get('/api/finance/accounts/' + ctx.id + '/ledger', first ? null : { from: from.value, to: to.value })).data;
            from.value = d.from; to.value = d.to;
            head.replaceChildren(EH.header(`${d.account.code} ${d.account.name}`, `${EH.label(d.account.type)} account · general ledger with running balance ($setWindowFields)`,
                EH.btn('Chart of accounts', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/finance/accounts' })),
                EH.stats([{ label: `Opening ${fmt.date(d.from)}`, value: EH.cur(d.opening), icon: 'bi-skip-start' }, { label: 'Entries', value: d.rows.length, icon: 'bi-list-ol', tone: 'info' },
                    { label: `Closing ${fmt.date(d.to)}`, value: EH.cur(d.closing), icon: 'bi-skip-end', tone: 'success' }]));
            out.replaceChildren(EH.simpleTable([{ label: 'Date', render: (r) => fmt.date(r.date) }, { label: 'Entry', render: (r) => h('a', { href: '#', text: r.number, onclick: (e) => { e.preventDefault(); journal(r.id); } }) },
                { label: 'Description', render: (r) => [h('div', { text: r.description }), r.party ? h('div', { class: 'tiny text-muted', text: r.party }) : null] },
                { label: 'Source', render: (r) => h('span', { class: 'small', text: EH.label(r.source?.type) }) },
                { label: 'Debit', class: 'text-end', render: (r) => EH.num(r.debit) ? EH.money(r.debit) : '' }, { label: 'Credit', class: 'text-end', render: (r) => EH.num(r.credit) ? EH.money(r.credit) : '' },
                { label: 'Balance', class: 'text-end fw-semibold', render: (r) => EH.money(r.balance) }], d.rows, 'No postings in this period.'));
        }
        from.addEventListener('change', () => load()); to.addEventListener('change', () => load());
        load(true);
    });

    // ================================================================ journals
    async function journal(id, onChange) {
        const d = (await EH.get('/api/finance/journals/' + id)).data;
        const j = d.entry;
        const canReverse = EH.can('finance.manage') && j.status === 'posted' && !d.reversedBy && j.source?.type !== 'reversal';
        const m = EH.modal({ title: `Journal ${j.number}`, size: 'lg', body: [
            EH.dl([['Date', fmt.date(j.date)], ['Description', j.description], ['Source', `${EH.label(j.source?.type)}${j.source?.number ? ' · ' + j.source.number : ''}`], ['Party', j.party],
                ['Status', EH.status(d.reversedBy ? 'reversed' : j.status)], ['Posted by', d.createdByName]]),
            h('hr'),
            EH.simpleTable([{ label: 'Account', render: (l) => `${l.accountCode} ${l.accountName}` }, { label: 'Memo', key: 'memo' },
                { label: 'Debit', class: 'text-end', render: (l) => EH.num(l.debit) ? EH.money(l.debit) : '' }, { label: 'Credit', class: 'text-end', render: (l) => EH.num(l.credit) ? EH.money(l.credit) : '' }], j.lines),
            h('div', { class: 'text-end small mt-2 fw-semibold', text: `Totals ${EH.money(j.totals.debit)} / ${EH.money(j.totals.credit)}` })],
            footer: [canReverse ? h('button', { class: 'btn btn-outline-danger', text: 'Reverse entry', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'POST', `/api/finance/journals/${j.id}/reverse`, {}, 'Post a reversing entry dated today? The original stays in the books.', 'Reverse')) { m.hide(); if (onChange) onChange(); } } }) : null,
                h('button', { class: 'btn btn-light', 'data-bs-dismiss': 'modal', text: 'Close' })].filter(Boolean) });
    }

    EH.page('journals', (app) => {
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Number, description, party' },
            { name: 'source', type: 'select', placeholder: 'Any source', options: SOURCES },
            { name: 'account', type: 'select', placeholder: 'Any account', options: postable(null) },
            { name: 'from', type: 'date', label: 'From' }, { name: 'to', type: 'date', label: 'To' }]);
        const box = h('div');
        app.append(EH.header('Journal entries', 'Double-entry: every entry balances (enforced by the $jsonSchema validator too). Posted entries are corrected by reversal, never edited.',
            EH.btn('Manual journal', { icon: 'bi-plus-lg', perm: 'finance.manage', onclick: async () => {
                const lines = EH.lines({ name: 'lines', min: 2, rows: [{}, {}], columns: [
                    { key: 'account_id', label: 'Account', type: 'select', options: postable(null) },
                    { key: 'debit', label: 'Debit', type: 'number', step: '0.01', min: 0, width: '140px' }, { key: 'credit', label: 'Credit', type: 'number', step: '0.01', min: 0, width: '140px' },
                    { key: 'memo', label: 'Memo', width: '200px' }],
                    totals: (rows) => { const dr = rows.reduce((a, r) => a + Math.round(EH.num(r.debit) * 100), 0); const cr = rows.reduce((a, r) => a + Math.round(EH.num(r.credit) * 100), 0);
                        return h('div', { class: `text-end small fw-semibold ${dr === cr && dr > 0 ? 'text-success' : 'text-danger'}`, text: `Debits ${EH.money(dr / 100)} · Credits ${EH.money(cr / 100)}${dr === cr ? '' : ' · difference ' + EH.money(Math.abs(dr - cr) / 100)}` }); } });
                if (await EH.modalForm({ title: 'Manual journal entry', size: 'xl', values: { date: EH.today() }, fields: [
                    { name: 'date', label: 'Date', type: 'date', required: true, col: 'col-md-3', max: EH.today() }, { name: 'description', label: 'Description', required: true, col: 'col-md-6' },
                    { name: 'reference', label: 'Reference', col: 'col-md-3' }, { type: 'custom', name: 'lines', label: 'Lines', render: () => lines }],
                    submit: (b) => EH.post('/api/finance/journals', b) })) t.reload();
            } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/finance/journals', filters: f, sort: 'date', columns: [
            { label: 'Number', sort: 'number', render: (r) => h('a', { href: '#', text: r.number, onclick: (e) => { e.preventDefault(); journal(r.id, () => t.reload()); } }) },
            { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) },
            { label: 'Description', render: (r) => [h('div', { text: r.description }), r.party ? h('div', { class: 'tiny text-muted', text: r.party }) : null] },
            { label: 'Source', render: (r) => [h('div', { class: 'small', text: EH.label(r.source?.type) }), r.source?.number ? h('div', { class: 'tiny text-muted', text: r.source.number }) : null] },
            { label: 'Lines', class: 'text-end', key: 'lines' },
            { label: 'Amount', sort: 'amount', class: 'text-end', render: (r) => EH.money(r.totals.debit) }] });
    });

    // ============================================================== statements
    EH.page('statements', (app) => {
        app.append(EH.header('Financial statements', 'Computed on demand from the journal with aggregation pipelines.'), EH.tabs([
            { id: 'tb', label: 'Trial balance', render: (p) => {
                const asOf = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: EH.today(), 'aria-label': 'As of' });
                const out = h('div');
                async function load() {
                    const d = (await EH.get('/api/finance/trial-balance', { as_of: asOf.value })).data;
                    out.replaceChildren(h('div', { class: `alert ${d.balanced ? 'alert-success' : 'alert-danger'} m-3 py-2 small` }, d.balanced ? 'Debits equal credits — the ledger balances.' : 'The trial balance does not balance!'),
                        EH.simpleTable([{ label: 'Code', render: (r) => h('code', { text: r.code }) }, { label: 'Account', render: (r) => EH.link(r.name, '/finance/accounts/' + r.id) },
                            { label: 'Type', render: (r) => EH.label(r.type) }, { label: 'Debit', class: 'text-end', render: (r) => EH.num(r.debit) ? EH.money(r.debit) : '' },
                            { label: 'Credit', class: 'text-end', render: (r) => EH.num(r.credit) ? EH.money(r.credit) : '' }], d.rows),
                        h('div', { class: 'd-flex justify-content-end gap-4 p-3 border-top fw-semibold' }, h('span', { text: 'Total debit ' + EH.money(d.totalDebit) }), h('span', { text: 'Total credit ' + EH.money(d.totalCredit) })));
                }
                asOf.addEventListener('change', load);
                p.append(EH.card(null, h('div', {}, h('div', { class: 'filter-bar d-flex gap-2 p-3 border-bottom align-items-center' }, h('span', { class: 'small text-muted', text: 'As of' }), asOf), out)));
                load();
            } },
            { id: 'pl', label: 'Profit & loss', render: (p) => {
                const from = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: EH.today().slice(0, 4) + '-01-01', 'aria-label': 'From' });
                const to = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: EH.today(), 'aria-label': 'To' });
                const out = h('div', { class: 'card-body' });
                async function load() {
                    const d = (await EH.get('/api/finance/profit-loss', { from: from.value, to: to.value })).data;
                    const section = (title, rows, total) => [h('tr', { class: 'table-light' }, h('th', { colspan: 2, text: title })),
                        ...rows.map((r) => h('tr', {}, h('td', { class: 'ps-4' }, `${r.code} ${r.name}`), h('td', { class: 'text-end', text: EH.money(r.amount) }))),
                        h('tr', { class: 'fw-semibold' }, h('td', { text: 'Total ' + title.toLowerCase() }), h('td', { class: 'text-end', text: EH.money(total) }))];
                    out.replaceChildren(h('table', { class: 'table table-sm mb-0', style: 'max-width:720px' }, h('tbody', {},
                        section('Revenue', d.revenue, d.totalRevenue), section('Expenses', d.expenses, d.totalExpenses),
                        h('tr', {}, h('td', { text: 'Gross profit (revenue − cost of goods sold)' }), h('td', { class: 'text-end', text: EH.money(d.grossProfit) })),
                        h('tr', { class: 'fs-6 fw-bold' }, h('td', { text: EH.num(d.netProfit) >= 0 ? 'Net profit' : 'Net loss' }), h('td', { class: `text-end ${EH.num(d.netProfit) >= 0 ? 'text-success' : 'text-danger'}`, text: EH.cur(d.netProfit) })))));
                }
                from.addEventListener('change', load); to.addEventListener('change', load);
                p.append(EH.card(null, h('div', {}, h('div', { class: 'filter-bar d-flex gap-2 p-3 border-bottom align-items-center' }, h('span', { class: 'small text-muted', text: 'Period' }), from, to), out)));
                load();
            } },
            { id: 'bs', label: 'Balance sheet', render: (p) => {
                const asOf = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: EH.today(), 'aria-label': 'As of' });
                const out = h('div', { class: 'card-body' });
                async function load() {
                    const d = (await EH.get('/api/finance/balance-sheet', { as_of: asOf.value })).data;
                    const block = (title, rows, total) => h('div', { class: 'mb-3' }, h('h6', { text: title }),
                        EH.simpleTable([{ label: 'Account', render: (r) => `${r.code} ${r.name}`.trim() }, { label: 'Amount', class: 'text-end', render: (r) => EH.money(r.amount) }], rows),
                        h('div', { class: 'd-flex justify-content-between fw-semibold border-top pt-1' }, h('span', { text: 'Total ' + title.toLowerCase() }), h('span', { text: EH.money(total) })));
                    out.replaceChildren(h('div', { class: `alert ${d.balanced ? 'alert-success' : 'alert-danger'} py-2 small` },
                        `Assets ${EH.cur(d.totalAssets)} ${d.balanced ? '=' : '≠'} liabilities + equity ${EH.cur(d.totalLiabilitiesEquity)}`),
                        h('div', { class: 'row g-4' }, h('div', { class: 'col-lg-6' }, block('Assets', d.assets, d.totalAssets)),
                            h('div', { class: 'col-lg-6' }, block('Liabilities', d.liabilities, d.totalLiabilities), block('Equity', d.equity, d.totalEquity))));
                }
                asOf.addEventListener('change', load);
                p.append(EH.card(null, h('div', {}, h('div', { class: 'filter-bar d-flex gap-2 p-3 border-bottom align-items-center' }, h('span', { class: 'small text-muted', text: 'As of' }), asOf), out)));
                load();
            } }]));
    });
})();
