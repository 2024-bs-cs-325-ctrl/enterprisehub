/* EnterpriseHub UI helpers (loaded after app.js)
   EH.h()       build DOM nodes; strings become text nodes (never parsed as HTML)
   EH.fmt       date / money / number formatting
   EH.badge()   status badge
   EH.prompt()  modal asking for a short text (e.g. a reason)
   EH.table()   server-paginated, sortable, searchable table bound to a JSON list API
*/
(function () {
    'use strict';
    const EH = window.EH;

    EH.h = function h(tag, attrs, ...children) {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') el.className = v;
            else if (k === 'text') el.textContent = v;
            else if (k === 'dataset') Object.assign(el.dataset, v);
            else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
            else el.setAttribute(k, v === true ? '' : String(v));
        }
        for (const c of children.flat()) {
            if (c === null || c === undefined || c === false) continue;
            el.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
        }
        return el;
    };
    const h = EH.h;

    // the API sends dates as 'Y-m-d H:i:s' in the server's time zone
    const toDate = (v) => new Date(String(v).replace(' ', 'T'));
    EH.fmt = {
        date: (v) => v ? toDate(v).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '—',
        dateTime: (v) => v ? toDate(v).toLocaleString(undefined, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—',
        money: (v, cur) => (cur ? cur + ' ' : '') + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
        number: (v) => Number(v || 0).toLocaleString(),
        bytes: (v) => {
            if (v === null || v === undefined) return '—';
            const u = ['B', 'KB', 'MB', 'GB']; let i = 0; let n = Number(v);
            while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
            return n.toFixed(i ? 1 : 0) + ' ' + u[i];
        },
    };

    const TONE = { active: 'success', success: 'success', pending: 'warning', suspended: 'danger', failed: 'danger',
                   rejected: 'secondary', inactive: 'secondary', terminated: 'secondary' };
    EH.badge = (status) => h('span', { class: `badge badge-status bg-soft-${TONE[status] || 'secondary'}`, text: status || '—' });

    EH.prompt = function (message, { title = 'Please confirm', okText = 'Confirm', okClass = 'btn-primary', label = 'Reason', required = true, maxLength = 255 } = {}) {
        return new Promise((resolve) => {
            const input = h('textarea', { class: 'form-control', rows: 3, maxlength: maxLength });
            const ok = h('button', { type: 'button', class: `btn ${okClass}`, text: okText });
            const wrap = h('div', { class: 'modal fade', tabindex: -1 },
                h('div', { class: 'modal-dialog modal-dialog-centered' }, h('div', { class: 'modal-content' },
                    h('div', { class: 'modal-header' }, h('h5', { class: 'modal-title', text: title }), h('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal' })),
                    h('div', { class: 'modal-body' }, h('p', { text: message }), h('label', { class: 'form-label', text: label + (required ? ' *' : '') }), input),
                    h('div', { class: 'modal-footer' }, h('button', { type: 'button', class: 'btn btn-light', 'data-bs-dismiss': 'modal', text: 'Cancel' }), ok))));
            document.body.appendChild(wrap);
            const modal = new bootstrap.Modal(wrap);
            let result = null;
            ok.addEventListener('click', () => {
                if (required && !input.value.trim()) { input.classList.add('is-invalid'); input.focus(); return; }
                result = input.value.trim(); modal.hide();
            });
            wrap.addEventListener('shown.bs.modal', () => input.focus());
            wrap.addEventListener('hidden.bs.modal', () => { wrap.remove(); resolve(result); });
            modal.show();
        });
    };

    /**
     * EH.table(root, { url, columns: [{ key, label, sort?, class?, render?(row) }], filters?: HTMLFormElement,
     *                  sort, dir, perPage, empty })
     * render() may return a Node, an array of Nodes, or a value shown as text.
     * The filter form's fields are sent as filter[name]; a field named "search", "from" or "to" is sent as is.
     */
    EH.table = function (root, opt) {
        const state = { page: 1, sort: opt.sort || '', dir: opt.dir || 'desc', perPage: opt.perPage || 20 };
        const thead = h('thead'); const tbody = h('tbody');
        const info = h('div', { class: 'text-muted small' }); const pager = h('ul', { class: 'pagination pagination-sm mb-0' });
        root.replaceChildren(
            h('div', { class: 'table-responsive' }, h('table', { class: 'table table-hover align-middle mb-0' }, thead, tbody)),
            h('div', { class: 'd-flex justify-content-between align-items-center p-3 border-top flex-wrap gap-2' }, info, h('nav', {}, pager)));

        function header() {
            thead.replaceChildren(h('tr', {}, opt.columns.map((c) => {
                if (!c.sort) return h('th', { class: c.class, text: c.label });
                const active = state.sort === c.sort;
                return h('th', { class: (c.class || '') + ' sortable', role: 'button', 'aria-sort': active ? (state.dir === 'asc' ? 'ascending' : 'descending') : null,
                                 onclick: () => { state.dir = active && state.dir === 'asc' ? 'desc' : 'asc'; state.sort = c.sort; state.page = 1; load(); } },
                    c.label, active ? h('i', { class: `bi bi-caret-${state.dir === 'asc' ? 'up' : 'down'}-fill ms-1 small` }) : null);
            })));
        }

        function params() {
            const p = new URLSearchParams({ page: state.page, per_page: state.perPage, dir: state.dir });
            if (state.sort) p.set('sort', state.sort);
            if (opt.filters) {
                for (const [k, v] of new FormData(opt.filters)) {
                    if (v === '') continue;
                    p.set(['search', 'from', 'to'].includes(k) ? k : `filter[${k}]`, v);
                }
            }
            return p;
        }

        function message(text, icon) {
            tbody.replaceChildren(h('tr', {}, h('td', { colspan: opt.columns.length },
                h('div', { class: 'empty-state' }, h('i', { class: `bi ${icon}` }), text))));
        }

        function pageItem(label, page, disabled, active) {
            return h('li', { class: `page-item${disabled ? ' disabled' : ''}${active ? ' active' : ''}` },
                h('button', { type: 'button', class: 'page-link', text: label, onclick: () => { if (!disabled && !active) { state.page = page; load(); } } }));
        }

        let seq = 0;
        async function load() {
            const mine = ++seq;
            header();
            message('Loading…', 'bi-hourglass-split');
            try {
                const res = await EH.api('GET', `${opt.url}?${params()}`);
                if (mine !== seq) return;                        // a newer request superseded this one
                const rows = res.data || []; const m = res.meta || { page: 1, last_page: 1, total: rows.length, per_page: rows.length };
                if (!rows.length) message(opt.empty || 'Nothing to show.', 'bi-inbox');
                else tbody.replaceChildren(...rows.map((r) => h('tr', {}, opt.columns.map((c) => {
                    const v = c.render ? c.render(r, api) : r[c.key];
                    return h('td', { class: c.class }, Array.isArray(v) || v instanceof Node ? v : (v === null || v === undefined || v === '' ? '—' : String(v)));
                }))));
                const from = m.total ? (m.page - 1) * m.per_page + 1 : 0;
                info.textContent = `${from}–${Math.min(m.page * m.per_page, m.total)} of ${EH.fmt.number(m.total)}`;
                const items = [pageItem('‹', m.page - 1, m.page <= 1)];
                const start = Math.max(1, Math.min(m.page - 2, m.last_page - 4));
                for (let i = start; i <= Math.min(m.last_page, start + 4); i++) items.push(pageItem(String(i), i, false, i === m.page));
                items.push(pageItem('›', m.page + 1, m.page >= m.last_page));
                pager.replaceChildren(...items);
                state.page = m.page;
            } catch (e) {
                if (mine === seq) message(e.message, 'bi-exclamation-triangle');
            }
        }

        if (opt.filters) {
            let timer;
            opt.filters.addEventListener('submit', (e) => { e.preventDefault(); state.page = 1; load(); });
            opt.filters.addEventListener('change', () => { state.page = 1; load(); });
            opt.filters.addEventListener('input', (e) => {
                if (e.target.name !== 'search') return;
                clearTimeout(timer); timer = setTimeout(() => { state.page = 1; load(); }, 350);
            });
        }
        const api = { reload: load, state };
        load();
        return api;
    };

    /** Run an API action from a button with loading state + toast; returns the response or null. */
    EH.action = async function (button, method, path, body) {
        EH.setLoading(button, true);
        try {
            const res = await EH.api(method, path, body);
            if (res.message) EH.toast(res.message);
            return res;
        } catch (e) {
            const detail = e.errors ? Object.values(e.errors).flat().join(' ') : '';
            EH.toast(detail || e.message, 'danger');
            return null;
        } finally {
            EH.setLoading(button, false);
        }
    };
})();
