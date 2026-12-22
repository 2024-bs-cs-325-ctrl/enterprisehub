/* Platform overview: KPIs + charts from GET /api/platform/stats */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const set = (k, v) => document.querySelectorAll(`[data-stat="${k}"]`).forEach((el) => { el.textContent = v; });

    function chart(id, type, labels, data, extra = {}) {
        const el = document.getElementById(id);
        if (!el || !window.Chart) return;
        new Chart(el, {
            type,
            data: { labels, datasets: [{ data, label: extra.label || '', backgroundColor: extra.colors || '#4f46e5', borderColor: '#4f46e5', tension: .3, fill: false }] },
            options: { maintainAspectRatio: false, plugins: { legend: { display: type === 'doughnut', position: 'bottom' } },
                       scales: type === 'doughnut' ? {} : { y: { beginAtZero: true, ticks: { precision: 0 } } } },
        });
    }

    EH.get('/api/platform/stats').then(({ data: s }) => {
        for (const k of ['total', 'active', 'pending', 'suspended', 'users']) set(k, fmt.number(s.counts[k]));
        set('mrr', fmt.money(s.mrr));
        set('activeUsers30d', `· ${fmt.number(s.counts.activeUsers30d)} active users`);

        const months = s.registrations.labels.map((m) => new Date(m + '-01T00:00:00').toLocaleDateString(undefined, { month: 'short', year: '2-digit' }));
        chart('chart-registrations', 'bar', months, s.registrations.values, { label: 'Registrations' });
        chart('chart-plans', 'doughnut', s.plans.map((p) => p.plan), s.plans.map((p) => p.companies),
              { colors: ['#4f46e5', '#059669', '#d97706', '#2563eb', '#dc2626', '#64748b'] });
        chart('chart-logins', 'line', s.logins.labels.map((d) => d.slice(5)), s.logins.values, { label: 'Sign-ins' });

        const body = document.getElementById('pending-rows');
        body.replaceChildren(...(s.pending.length ? s.pending.map((t) => h('tr', {},
            h('td', {}, h('a', { href: EH.url('/platform/companies/' + t.id), class: 'fw-semibold', text: t.name })),
            h('td', {}, h('code', { text: t.slug })),
            h('td', { text: t.subscription?.planName || '—' }),
            h('td', { text: t.address?.country || '—' }),
            h('td', { class: 'text-muted', text: fmt.date(t.createdAt) }))) :
            [h('tr', {}, h('td', { colspan: 5 }, h('div', { class: 'empty-state' }, h('i', { class: 'bi bi-check2-all' }), 'No registrations are waiting.')))]));
    }).catch((e) => {
        const box = document.getElementById('stats-error');
        box.textContent = e.message; box.classList.remove('d-none');
    });
})();
