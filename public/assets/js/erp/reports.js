/* Phase 11 — reports: one tab per report (KPIs, charts, tables), a shared period, CSV export per table.
   Every chart has its table below it (the accessible, exportable view of the same numbers). */
(function () {
    'use strict';
    const { h } = EH;
    const REPORTS = [
        ['sales', 'Sales', ['sales.view', 'reports.view']], ['receivables', 'Receivables', ['sales.view', 'finance.view']], ['inventory', 'Inventory', ['inventory.view']],
        ['purchasing', 'Purchasing', ['procurement.view']], ['hr', 'HR & payroll', ['hr.employees.view']], ['finance', 'Finance', ['finance.view']]];
    const MONEY_HINT = /revenue|profit|value|amount|cost|balance|spend|gross|net|payable|receivable|expense|average order|outstanding|paid|cash|overdue|due/i;

    EH.page('reports', (app, ctx) => {
        const y = ctx.today.slice(0, 4);
        const from = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: `${y}-01-01`, 'aria-label': 'From' });
        const to = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:170px', value: ctx.today, 'aria-label': 'To' });
        const loaders = [];
        const apply = h('button', { type: 'button', class: 'btn btn-sm btn-primary', text: 'Apply', onclick: () => loaders.forEach((l) => l()) });
        app.append(EH.header('Reports', 'Built with aggregation pipelines ($facet, $setWindowFields, $bucket, $lookup) over the live data.'),
            h('div', { class: 'card mb-3' }, h('div', { class: 'filter-bar d-flex gap-2 p-3 align-items-center flex-wrap' }, h('span', { class: 'small text-muted', text: 'Period' }), from, to, apply,
                ['This year', 'Last 90 days', 'This month'].map((label, i) => h('button', { type: 'button', class: 'btn btn-sm btn-light', text: label, onclick: () => {
                    const d = new Date(ctx.today);
                    from.value = i === 0 ? `${y}-01-01` : i === 1 ? new Date(d.getTime() - 89 * 864e5).toISOString().slice(0, 10) : ctx.today.slice(0, 8) + '01';
                    to.value = ctx.today; apply.click(); } })))),
            EH.tabs(REPORTS.filter(([, , perms]) => EH.can(...perms)).map(([id, label]) => ({ id, label, render: (pane) => {
                const load = async () => {
                    pane.replaceChildren(EH.empty('Loading…', 'bi-hourglass-split'));
                    const d = (await EH.get('/api/reports/' + id, { from: from.value, to: to.value })).data;
                    pane.replaceChildren(render(id, d));
                };
                loaders.push(() => { if (pane.isConnected) load(); });
                return load();
            } }))));
    });

    function fmtKpi(k, v) {
        if (typeof v === 'number' && !MONEY_HINT.test(k)) return EH.fmt.number(v);
        if (v !== null && v !== '' && !isNaN(Number(v)) && MONEY_HINT.test(k)) return EH.cur(v);
        return String(v ?? '—');
    }

    function render(id, d) {
        const out = h('div');
        out.appendChild(EH.stats(Object.entries(d.kpis).map(([k, v]) => ({ label: k, value: fmtKpi(k, v), col: 'col-sm-6 col-xl' }))));
        const charts = Object.values(d.charts || {});
        if (charts.length) {
            out.appendChild(h('div', { class: 'row g-3 mb-3' }, charts.map((c) => h('div', { class: charts.length === 1 || c.type !== 'doughnut' ? 'col-xl-8' : 'col-xl-4' },
                EH.card(c.title, h('div', { class: 'card-body' }, EH.chartBox({ type: c.type, title: c.title, labels: c.labels, series: c.series, money: !/unit|employee|order|count|days|headcount|attendance/i.test(c.title) }, 300)))))));
        }
        const canExport = EH.can('reports.export');
        for (const [key, t] of Object.entries(d.tables || {})) {
            const csv = canExport ? h('a', { class: 'btn btn-sm btn-light', href: EH.url(`/api/reports/${id}?format=csv&table=${key}&from=${d.from}&to=${d.to}`), download: '' },
                h('i', { class: 'bi bi-filetype-csv me-1' }), 'CSV') : null;
            out.appendChild(EH.card(EH.label(key).replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, (c) => c.toUpperCase()),
                EH.simpleTable(t.columns.map((c) => ({ label: c.label, class: isNum(t.rows, c.key) ? 'text-end' : '', render: (r) => cell(c, r[c.key]) })), t.rows, 'No data in this period.'), csv));
        }
        return out;
    }
    const isNum = (rows, key) => rows.length > 0 && rows.every((r) => r[key] === null || r[key] === undefined || (r[key] !== '' && !isNaN(Number(r[key]))));
    function cell(c, v) {
        if (v === null || v === undefined || v === '') return '—';
        if (Array.isArray(v)) return v.join(', ');
        if (!isNaN(Number(v)) && typeof v === 'string' && v.includes('.') && !/%/.test(c.label)) return EH.money(v);
        if (typeof v === 'number') return EH.fmt.number(v);
        return String(v);
    }
})();
