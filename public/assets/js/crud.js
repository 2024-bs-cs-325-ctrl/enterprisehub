/* EnterpriseHub module framework (loaded after app.js and table.js)
   EH.ctx            page context from <script type="application/json" id="page-data">
   EH.can(...p)      true if the user holds any of the permissions (UI only: the API enforces them again)
   EH.page(k, fn)    register the renderer of a page; the one matching #app[data-page] runs on load
   EH.header / EH.card / EH.btn / EH.stats / EH.dl / EH.tabs / EH.filterBar / EH.modal
   EH.lookup(type)   cached GET /api/lookups/{type}
   EH.modalForm()    modal form built from field specs; shows server validation errors per field
   EH.lines()        line-item editor (inputs named items.0.qty … so server errors land on the cell)
   EH.chart()        Chart.js wrapper using the validated categorical palette in fixed order
*/
(function () {
    'use strict';
    const EH = window.EH;
    const h = EH.h;

    const dataEl = document.getElementById('page-data');
    EH.ctx = dataEl ? JSON.parse(dataEl.textContent) : {};
    EH.can = (...p) => p.some((x) => (EH.ctx.perms || []).includes(x));
    EH.cur = (v) => EH.fmt.money(v, EH.ctx.currency);
    EH.money = (v) => EH.fmt.money(v);
    EH.enc = encodeURIComponent;
    EH.go = (path) => { window.location.href = EH.url(path); };
    EH.label = (s) => String(s || '').replace(/_/g, ' ');
    EH.month = (y, m) => new Date(y, m - 1, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });

    // statuses used by the ERP modules → badge tone
    const TONE = {
        draft: 'secondary', submitted: 'warning', approved: 'info', rejected: 'danger', cancelled: 'secondary', ordered: 'primary',
        confirmed: 'primary', delivered: 'success', issued: 'primary', paid: 'success', void: 'secondary', open: 'warning', overdue: 'danger',
        partially_received: 'info', received: 'success', processed: 'warning', posted: 'success', reversed: 'secondary',
        present: 'success', late: 'warning', absent: 'danger', half_day: 'info', on_leave: 'primary', acknowledged: 'success',
        active: 'success', inactive: 'secondary', terminated: 'secondary', on_probation: 'warning', completed: 'success', pending: 'warning',
    };
    EH.status = (s) => h('span', { class: `badge badge-status bg-soft-${TONE[s] || 'secondary'}`, text: EH.label(s) || '—' });

    // ------------------------------------------------------------------ pages
    const pages = {};
    EH.page = (name, fn) => { pages[name] = fn; };
    window.addEventListener('DOMContentLoaded', async () => {
        const app = document.getElementById('app');
        if (!app) return;
        const fn = pages[app.dataset.page];
        app.replaceChildren();
        if (!fn) { app.appendChild(EH.empty('This page is not available.', 'bi-question-circle')); return; }
        try { await fn(app, EH.ctx); } catch (e) {
            console.error(e);
            app.replaceChildren(EH.empty(e.message || 'Something went wrong.', 'bi-exclamation-triangle'));
        }
    });

    // ----------------------------------------------------------------- layout
    EH.empty = (text, icon = 'bi-inbox') => h('div', { class: 'empty-state' }, h('i', { class: `bi ${icon}` }), text);
    EH.header = (title, subtitle, ...actions) => h('div', { class: 'page-header' },
        h('div', {}, h('h1', { text: title }), subtitle ? h('p', { class: 'subtitle', text: subtitle }) : null),
        h('div', { class: 'd-flex gap-2 flex-wrap' }, actions.flat().filter(Boolean)));
    EH.card = (title, body, ...actions) => h('div', { class: 'card mb-3' },
        title ? h('div', { class: 'card-header d-flex justify-content-between align-items-center gap-2 flex-wrap' },
            h('h2', { class: 'h6 mb-0', text: title }), h('div', { class: 'd-flex gap-2' }, actions.flat().filter(Boolean))) : null,
        body);
    EH.btn = (text, { icon, cls = 'btn-primary', perm, onclick, title, disabled, href, size } = {}) => {
        if (perm && !EH.can(...[].concat(perm))) return null;
        const kids = [icon ? h('i', { class: `bi ${icon}${text ? ' me-1' : ''}` }) : null, text];
        const c = `btn ${cls}${size ? ' btn-' + size : ''}`;
        return href ? h('a', { class: c, href: EH.url(href), title }, kids) : h('button', { type: 'button', class: c, onclick, title, disabled }, kids);
    };
    EH.link = (text, path) => h('a', { href: EH.url(path), text });
    EH.stats = (items) => h('div', { class: 'row g-3 mb-3' }, items.filter(Boolean).map((s) => h('div', { class: s.col || 'col-sm-6 col-xl-3' },
        h('div', { class: 'card stat-card h-100' }, h('div', { class: 'card-body' },
            h('div', { class: 'd-flex justify-content-between align-items-start' },
                h('div', {}, h('div', { class: 'stat-label', text: s.label }), h('div', { class: 'stat-value mt-1', text: s.value }),
                    s.hint ? h('div', { class: 'small text-muted mt-1', text: s.hint }) : null),
                s.icon ? h('div', { class: `stat-icon bg-soft-${s.tone || 'primary'}` }, h('i', { class: `bi ${s.icon}` })) : null))))));
    EH.dl = (pairs) => h('dl', { class: 'row mb-0 small' }, pairs.filter(Boolean).flatMap(([k, v]) => [
        h('dt', { class: 'col-5 text-muted fw-normal', text: k }),
        h('dd', { class: 'col-7', }, v instanceof Node || Array.isArray(v) ? v : (v === null || v === undefined || v === '' ? '—' : String(v)))]));

    /** tabs: [{ id, label, render(container) }] — each tab renders once, on first show */
    EH.tabs = (tabs, active) => {
        const nav = h('ul', { class: 'nav nav-tabs mb-3', role: 'tablist' });
        const body = h('div');
        const done = {};
        function show(t) {
            nav.querySelectorAll('.nav-link').forEach((a) => a.classList.toggle('active', a.dataset.id === t.id));
            body.querySelectorAll(':scope > [data-tab]').forEach((p) => p.classList.toggle('d-none', p.dataset.tab !== t.id));
            if (!done[t.id]) {
                done[t.id] = true;
                const pane = h('div', { dataset: { tab: t.id } });
                body.appendChild(pane);
                Promise.resolve(t.render(pane)).catch((e) => pane.replaceChildren(EH.empty(e.message, 'bi-exclamation-triangle')));
            }
            if (history.replaceState) history.replaceState(null, '', '#' + t.id);
        }
        for (const t of tabs.filter(Boolean)) {
            nav.appendChild(h('li', { class: 'nav-item' }, h('button', { type: 'button', class: 'nav-link', dataset: { id: t.id }, text: t.label, onclick: () => show(t) })));
        }
        const list = tabs.filter(Boolean);
        const first = list.find((t) => t.id === (location.hash.slice(1) || active)) || list[0];
        setTimeout(() => first && show(first));
        return h('div', {}, nav, body);
    };

    /** filter bar for EH.table: [{ name, type: search|select|date|month|status, options, placeholder, value, label }] */
    EH.filterBar = (fields) => h('form', { class: 'filter-bar d-flex flex-wrap gap-2 p-3 border-bottom', onsubmit: (e) => e.preventDefault() },
        fields.filter(Boolean).map((f) => {
            if (f.type === 'select') {
                const sel = h('select', { name: f.name, class: 'form-select form-select-sm', style: 'max-width:220px', 'aria-label': f.label || f.name },
                    h('option', { value: '', text: f.placeholder || 'All' }));
                Promise.resolve(typeof f.options === 'function' ? f.options() : f.options).then((opts) => {
                    for (const o of opts || []) sel.appendChild(opt(o, f.value));
                });
                return sel;
            }
            return h('input', { name: f.name, type: f.type === 'search' ? 'search' : (f.type || 'text'), value: f.value,
                class: 'form-control form-control-sm', style: f.type === 'search' ? 'max-width:260px' : 'max-width:170px',
                placeholder: f.placeholder || (f.type === 'search' ? 'Search…' : ''), 'aria-label': f.label || f.placeholder || f.name, title: f.label });
        }));

    function opt(o, selected) {
        const [value, text] = Array.isArray(o) ? o : (typeof o === 'object' ? [o.value ?? o.id, o.label ?? o.name] : [o, EH.label(o)]);
        return h('option', { value, text, selected: String(value) === String(selected ?? '') });
    }

    // ---------------------------------------------------------------- lookups
    const cache = {};
    EH.lookup = (type) => (cache[type] = cache[type] || EH.api('GET', '/api/lookups/' + type).then((r) => r.data));
    EH.lookupOptions = (type, label) => () => EH.lookup(type).then((rows) => rows.map((r) => [r.id, label ? label(r) : (r.code ? `${r.code} — ${r.name}` : (r.path || r.name))]));
    EH.forget = (type) => { delete cache[type]; };

    // ------------------------------------------------------------------ modal
    EH.modal = ({ title, body, size = '', footer = [], onHidden }) => {
        const close = h('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal', 'aria-label': 'Close' });
        const el = h('div', { class: 'modal fade', tabindex: -1 },
            h('div', { class: `modal-dialog modal-dialog-centered modal-dialog-scrollable ${size ? 'modal-' + size : ''}` }, h('div', { class: 'modal-content' },
                h('div', { class: 'modal-header' }, h('h5', { class: 'modal-title', text: title }), close),
                h('div', { class: 'modal-body' }, body),
                footer.length ? h('div', { class: 'modal-footer' }, footer.filter(Boolean)) : null)));
        document.body.appendChild(el);
        const m = new bootstrap.Modal(el);
        el.addEventListener('hidden.bs.modal', () => { el.remove(); if (onHidden) onHidden(); });
        m.show();
        return { el, hide: () => m.hide() };
    };

    // ------------------------------------------------------------------ forms
    /**
     * Field spec: { name, label, type = text|email|number|date|time|month|password|textarea|select|switch|hidden|custom,
     *   required, options (array | () => Promise<array>), col = 'col-12', step, min, max, placeholder, help, rows, disabled,
     *   value, render(values) → { el, get() } for type custom }
     */
    EH.buildForm = (fields, values = {}) => {
        const customs = [];
        const loads = [];
        const alert = h('div', { class: 'd-none', dataset: { formAlert: '1' } });
        const row = h('div', { class: 'row g-3' });
        for (const f of fields.filter(Boolean)) {
            const id = 'f-' + Math.random().toString(36).slice(2, 9);
            const v = values[f.name] ?? f.value ?? '';
            const label = f.label ? h('label', { class: 'form-label', for: id, text: f.label + (f.required ? ' *' : '') }) : null;
            let input;
            if (f.type === 'hidden') { row.appendChild(h('input', { type: 'hidden', name: f.name, value: v })); continue; }
            if (f.type === 'custom') {
                const c = f.render(values);
                customs.push([f.name, c]);
                row.appendChild(h('div', { class: f.col || 'col-12' }, label, c.el));
                continue;
            }
            if (f.type === 'heading') { row.appendChild(h('div', { class: 'col-12' }, h('h6', { class: 'mb-0 mt-2 text-muted', text: f.label }))); continue; }
            if (f.type === 'switch') {
                row.appendChild(h('div', { class: f.col || 'col-12' }, h('div', { class: 'form-check form-switch' },
                    h('input', { class: 'form-check-input', type: 'checkbox', id, name: f.name, checked: !!(values[f.name] ?? f.value), disabled: f.disabled }),
                    h('label', { class: 'form-check-label', for: id, text: f.label }))));
                continue;
            }
            if (f.type === 'select') {
                input = h('select', { class: 'form-select', id, name: f.name, disabled: f.disabled, multiple: f.multiple });
                if (!f.multiple) input.appendChild(h('option', { value: '', text: f.placeholder || (f.required ? 'Choose…' : '—') }));
                loads.push(Promise.resolve(typeof f.options === 'function' ? f.options() : f.options).then((opts) => {
                    const sel = f.multiple ? (Array.isArray(v) ? v.map(String) : []) : [String(v)];
                    for (const o of opts || []) { const op = opt(o); op.selected = sel.includes(op.value); input.appendChild(op); }
                    if (f.onchange) f.onchange(input.value, input.form);
                }));
                if (f.onchange) input.addEventListener('change', () => f.onchange(input.value, input.form));
            } else if (f.type === 'textarea') {
                input = h('textarea', { class: 'form-control', id, name: f.name, rows: f.rows || 3, maxlength: f.max, placeholder: f.placeholder, disabled: f.disabled });
                input.value = v;
            } else {
                input = h('input', { class: 'form-control', id, name: f.name, type: f.type || 'text', value: v, step: f.step, min: f.min, max: f.max,
                    placeholder: f.placeholder, disabled: f.disabled, autocomplete: f.type === 'password' ? 'new-password' : null });
                if (f.onchange) input.addEventListener('input', () => f.onchange(input.value, input.form));
            }
            row.appendChild(h('div', { class: f.col || 'col-12' }, label, input, f.help ? h('div', { class: 'form-text', text: f.help }) : null));
        }
        const form = h('form', { novalidate: true }, alert, row);
        form.collect = () => {
            const body = EH.formData(form);
            for (const [name, c] of customs) body[name] = c.get();
            return body;
        };
        form.ready = Promise.all(loads);
        return form;
    };

    /** show an API error on a form: field errors next to inputs, the rest in the alert */
    EH.formError = (form, e) => {
        EH.clearErrors(form);
        if (e.errors) EH.showErrors(form, e.errors);
        const unplaced = Object.entries(e.errors || {}).filter(([k]) => !form.querySelector(`[name="${CSS.escape(k)}"]`)).map(([, v]) => v[0]);
        const msg = unplaced.length ? unplaced.join(' ') : e.message;
        EH.formAlert(form, msg, e.status === 422 ? 'warning' : 'danger');
    };

    /**
     * EH.modalForm({ title, fields, values, size, submitText, submit: async (body) => response, intro })
     * → Promise<response|null>; resolves with the API response once saved (toast shown), null when dismissed.
     */
    EH.modalForm = (o) => new Promise((resolve) => {
        const form = EH.buildForm(o.fields, o.values || {});
        let result = null;
        const save = h('button', { type: 'submit', class: `btn ${o.submitClass || 'btn-primary'}`, text: o.submitText || 'Save' });
        form.appendChild(h('button', { type: 'submit', class: 'd-none', tabindex: -1, 'aria-hidden': 'true' }));
        const m = EH.modal({ title: o.title, size: o.size, body: [o.intro ? h('p', { class: 'text-muted small', text: o.intro }) : null, form].filter(Boolean),
            footer: [h('button', { type: 'button', class: 'btn btn-light', 'data-bs-dismiss': 'modal', text: 'Cancel' }), save],
            onHidden: () => resolve(result) });
        async function submit(ev) {
            if (ev) ev.preventDefault();
            EH.clearErrors(form);
            EH.setLoading(save, true);
            try {
                result = await o.submit(form.collect(), form);
                if (result && result.message) EH.toast(result.message);
                m.hide();
            } catch (e) {
                EH.formError(form, e);
            } finally {
                EH.setLoading(save, false);
            }
        }
        form.addEventListener('submit', submit);
        save.addEventListener('click', submit);
    });

    /** confirm + run: EH.run(button, 'POST', path, body, confirmText) → response|null */
    EH.run = async (button, method, path, body, confirmText, okText) => {
        if (confirmText && !(await EH.confirm(confirmText, { okText: okText || 'Confirm', okClass: 'btn-primary' }))) return null;
        return EH.action(button, method, path, body || {});
    };

    // ------------------------------------------------------- line-item editor
    /**
     * EH.lines({ name: 'items', columns: [{ key, label, type: select|number|text, options, width, step, min, value }],
     *            rows: [...], min: 1, totals(rows) → Node, onChange(rows) })
     */
    EH.lines = (o) => {
        const tbody = h('tbody');
        const foot = h('div', { class: 'mt-2' });
        const cols = o.columns;
        let optionCache = {};
        Promise.all(cols.map(async (c) => { if (c.options) optionCache[c.key] = await (typeof c.options === 'function' ? c.options() : c.options); }))
            .then(() => { (o.rows && o.rows.length ? o.rows : [{}]).forEach(add); changed(); });

        function cell(c, i, v) {
            const name = `${o.name}.${i}.${c.key}`;
            if (c.type === 'select') {
                const s = h('select', { class: 'form-select form-select-sm', name, 'aria-label': c.label },
                    h('option', { value: '', text: 'Choose…' }), (optionCache[c.key] || []).map((x) => opt(x, v)));
                s.addEventListener('change', () => { if (c.onSelect) c.onSelect(s.value, s.closest('tr')); changed(); });
                return s;
            }
            if (c.type === 'static') return h('span', { class: 'small text-muted', dataset: { key: c.key }, text: v ?? '' });
            const inp = h('input', { class: 'form-control form-control-sm', name, type: c.type || 'text', step: c.step, min: c.min, value: v ?? c.value ?? '', 'aria-label': c.label });
            inp.addEventListener('input', changed);
            return inp;
        }
        function renumber() {
            [...tbody.rows].forEach((tr, i) => tr.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace(/\.\d+\./, `.${i}.`); }));
        }
        function add(r = {}) {
            const i = tbody.rows.length;
            const tr = h('tr', {}, cols.map((c) => h('td', { style: c.width ? `width:${c.width}` : null }, cell(c, i, r[c.key]))),
                h('td', { class: 'text-end' }, h('button', { type: 'button', class: 'btn btn-sm btn-link text-danger', 'aria-label': 'Remove line',
                    onclick: () => { if (tbody.rows.length > (o.min ?? 1)) { tr.remove(); renumber(); changed(); } } }, h('i', { class: 'bi bi-x-lg' }))));
            tbody.appendChild(tr);
            cols.forEach((c) => { if (c.onSelect && r[c.key]) c.onSelect(String(r[c.key]), tr); });
            return tr;
        }
        function get() {
            return [...tbody.rows].map((tr) => {
                const row = {};
                cols.forEach((c) => { const el = tr.querySelector(`[name$=".${c.key}"]`); if (el) row[c.key] = el.value; });
                return row;
            });
        }
        function changed() {
            const rows = get();
            if (o.totals) foot.replaceChildren(o.totals(rows) || '');
            if (o.onChange) o.onChange(rows);
        }
        const el = h('div', {},
            h('div', { class: 'table-responsive' }, h('table', { class: 'table table-sm align-middle mb-1 lines-table' },
                h('thead', {}, h('tr', {}, cols.map((c) => h('th', { class: 'small text-muted fw-normal', text: c.label })), h('th'))), tbody)),
            h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', onclick: () => { add(); changed(); } }, h('i', { class: 'bi bi-plus-lg me-1' }), 'Add line'),
            h('input', { type: 'hidden', name: o.name, disabled: true }),       // anchor for the summary error
            foot);
        return { el, get, changed, tbody };
    };

    // ----------------------------------------------------------------- charts
    // Validated categorical palette (light surface), assigned in fixed order — never cycled.
    EH.palette = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];
    const charts = new WeakMap();
    /** spec: { type: bar|line|doughnut, title, labels, series: [{ label, data, type? }], money?: bool, horizontal? } */
    EH.chart = (canvas, spec) => {
        if (!window.Chart) return null;
        if (charts.get(canvas)) charts.get(canvas).destroy();
        const doughnut = spec.type === 'doughnut' || spec.type === 'pie';
        const fmtV = (v) => spec.money === false ? EH.fmt.number(v) : EH.fmt.money(v);
        const datasets = spec.series.map((s, i) => {
            const type = s.type || spec.type;
            const color = doughnut ? spec.labels.map((_, j) => EH.palette[j] || '#9aa0a6') : EH.palette[i] || '#9aa0a6';
            return {
                label: s.label, data: s.data.map(Number), type,
                backgroundColor: type === 'line' ? color : color, borderColor: doughnut ? '#ffffff' : color,
                borderWidth: doughnut ? 2 : (type === 'line' ? 2 : 0), borderRadius: type === 'bar' ? 4 : 0, borderSkipped: 'start',
                maxBarThickness: 28, categoryPercentage: 0.7, barPercentage: 0.9,
                pointRadius: type === 'line' ? (s.data.length > 40 ? 0 : 3) : 0, pointHoverRadius: 5, tension: 0.25, fill: false,
                order: type === 'line' ? 0 : 1,
            };
        });
        const many = datasets.length >= 2 || doughnut;
        const c = new Chart(canvas, {
            type: doughnut ? 'doughnut' : (spec.type === 'line' ? 'line' : 'bar'),
            data: { labels: spec.labels, datasets },
            options: {
                responsive: true, maintainAspectRatio: false, indexAxis: spec.horizontal ? 'y' : 'x',
                interaction: { mode: doughnut ? 'nearest' : 'index', intersect: doughnut },
                plugins: {
                    legend: { display: many, position: doughnut ? 'right' : 'top', align: 'start', labels: { boxWidth: 10, boxHeight: 10, color: '#495057' } },
                    tooltip: { callbacks: { label: (ctx) => ` ${ctx.dataset.label && !doughnut ? ctx.dataset.label + ': ' : (doughnut ? ctx.label + ': ' : '')}${fmtV(ctx.raw)}` } },
                },
                scales: doughnut ? {} : {
                    x: { grid: { display: false }, ticks: { color: '#6c757d', maxRotation: 0, autoSkip: true } },
                    y: { grid: { color: 'rgba(0,0,0,.06)' }, border: { display: false }, beginAtZero: true,
                         ticks: { color: '#6c757d', callback: (v) => Intl.NumberFormat(undefined, { notation: 'compact' }).format(v) } },
                },
            },
        });
        charts.set(canvas, c);
        return c;
    };
    EH.chartBox = (spec, height = 280) => {
        const canvas = h('canvas', { role: 'img', 'aria-label': spec.title });
        const box = h('div', { class: 'chart-box', style: `height:${height}px` }, canvas);
        setTimeout(() => EH.chart(canvas, spec));
        return box;
    };

    /** simple static table from rows: cols [{ label, key | render, class }] */
    EH.simpleTable = (cols, rows, emptyText) => h('div', { class: 'table-responsive' }, h('table', { class: 'table table-sm table-hover align-middle mb-0' },
        h('thead', {}, h('tr', {}, cols.map((c) => h('th', { class: c.class, text: c.label })))),
        h('tbody', {}, rows.length ? rows.map((r) => h('tr', {}, cols.map((c) => {
            const v = c.render ? c.render(r) : r[c.key];
            return h('td', { class: c.class }, v instanceof Node || Array.isArray(v) ? v : (v === null || v === undefined || v === '' ? '—' : String(v)));
        }))) : h('tr', {}, h('td', { colspan: cols.length, class: 'text-muted text-center py-4', text: emptyText || 'Nothing to show.' })))));

    EH.num = (v) => Number(v || 0);
    EH.today = () => EH.ctx.today;
})();
