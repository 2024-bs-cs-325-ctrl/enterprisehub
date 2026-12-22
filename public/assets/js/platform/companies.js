/* Companies list: GET /api/platform/companies */
(function () {
    'use strict';
    const { h, fmt } = EH;
    EH.table(document.getElementById('companies-table'), {
        url: '/api/platform/companies', filters: document.getElementById('filters'), sort: 'created', dir: 'desc',
        empty: 'No companies match these filters.',
        columns: [
            { label: 'Company', sort: 'name', render: (r) => [h('a', { href: EH.url('/platform/companies/' + r.id), class: 'fw-semibold', text: r.name }),
                                                              h('div', { class: 'small text-muted', text: r.email })] },
            { label: 'Code', sort: 'code', render: (r) => h('code', { text: r.slug }) },
            { label: 'Plan', sort: 'plan', key: 'plan' },
            { label: 'Country', key: 'country' },
            { label: 'Status', sort: 'status', render: (r) => [EH.badge(r.status), r.statusReason ? h('div', { class: 'small text-muted text-truncate', style: 'max-width:200px', title: r.statusReason, text: r.statusReason }) : null] },
            { label: 'Registered', sort: 'created', class: 'text-nowrap', render: (r) => fmt.date(r.createdAt) },
            { label: '', class: 'text-end', render: (r) => h('a', { href: EH.url('/platform/companies/' + r.id), class: 'btn btn-sm btn-light', text: 'Open' }) },
        ],
    });
})();
