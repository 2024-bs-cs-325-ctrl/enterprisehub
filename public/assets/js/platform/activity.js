/* Platform-wide activity log: GET /api/platform/activity */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const ACTOR = { user: 'bg-soft-info', platform_admin: 'bg-soft-primary', system: 'bg-soft-secondary' };
    EH.table(document.getElementById('activity-table'), {
        url: '/api/platform/activity', filters: document.getElementById('filters'), sort: 'date', dir: 'desc',
        empty: 'No activity matches these filters.',
        columns: [
            { label: 'When', sort: 'date', class: 'text-nowrap small', render: (r) => fmt.dateTime(r.createdAt) },
            { label: 'Company', render: (r) => r.tenantId ? (r.company || 'deleted company') : h('span', { class: 'text-muted', text: 'platform' }) },
            { label: 'Actor', render: (r) => [h('span', { class: `badge ${ACTOR[r.actor?.type] || 'bg-soft-secondary'} me-1`, text: (r.actor?.type || '').replace('_', ' ') }), r.actor?.name || ''] },
            { label: 'Event', sort: 'action', render: (r) => h('code', { class: 'small', text: r.action }) },
            { label: 'Description', render: (r) => h('span', { class: 'small', text: r.description }) },
            { label: 'IP', class: 'small text-muted', key: 'ip' },
        ],
    });
})();
