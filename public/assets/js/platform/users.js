/* Users of all companies: GET /api/platform/users, POST /users/{id}/status */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const table = EH.table(document.getElementById('users-table'), {
        url: '/api/platform/users', filters: document.getElementById('filters'), sort: 'name', dir: 'asc',
        empty: 'No users match these filters.',
        columns: [
            { label: 'Name', sort: 'name', render: (r) => [h('span', { class: 'fw-semibold', text: r.name }), r.isOwner ? h('span', { class: 'badge bg-soft-primary ms-1', text: 'owner' }) : null] },
            { label: 'E-mail', sort: 'email', key: 'email' },
            { label: 'Company', render: (r) => r.company ? [h('span', { text: r.company }), ' ', EH.badge(r.companyStatus)] : '—' },
            { label: 'Roles', render: (r) => h('span', { class: 'small', text: (r.roles || []).join(', ') || '—' }) },
            { label: 'Status', sort: 'status', render: (r) => EH.badge(r.status) },
            { label: 'Last sign-in', sort: 'lastLogin', class: 'text-nowrap', render: (r) => r.lastLoginAt ? fmt.dateTime(r.lastLoginAt) : 'never' },
            { label: '', class: 'text-end', render: (r) => {
                const next = r.status === 'active' ? 'inactive' : 'active';
                return h('button', { class: `btn btn-sm ${next === 'inactive' ? 'btn-outline-danger' : 'btn-outline-success'}`, text: next === 'inactive' ? 'Deactivate' : 'Activate',
                    onclick: async (e) => {
                        const btn = e.currentTarget;
                        if (!(await EH.confirm(`${next === 'inactive' ? 'Deactivate' : 'Activate'} ${r.name} (${r.email})?`, { okText: btn.textContent }))) return;
                        if (await EH.action(btn, 'POST', `/api/platform/users/${encodeURIComponent(r.id)}/status`, { status: next })) table.reload();
                    } });
            } },
        ],
    });
})();
