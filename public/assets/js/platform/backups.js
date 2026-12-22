/* Backups: list, create (full / one company), download, delete */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const table = EH.table(document.getElementById('backups-table'), {
        url: '/api/platform/backups', empty: 'No backups yet.',
        columns: [
            { label: 'Created', class: 'text-nowrap small', render: (r) => fmt.dateTime(r.createdAt) },
            { label: 'Scope', render: (r) => r.scope === 'full' ? 'Full database' : (r.companyName || 'company') },
            { label: 'File', render: (r) => h('code', { class: 'small', text: r.fileName }) },
            { label: 'Size', class: 'text-end', render: (r) => fmt.bytes(r.sizeBytes) },
            { label: 'Status', render: (r) => [EH.badge(r.status), r.message ? h('div', { class: 'small text-muted', text: r.message }) : null] },
            { label: 'By', key: 'adminName' },
            { label: '', class: 'text-end text-nowrap', render: (r) => [
                r.available ? h('a', { class: 'btn btn-sm btn-light me-1', href: EH.url(`/platform/backups/${encodeURIComponent(r.id)}/download`) }, h('i', { class: 'bi bi-download me-1' }), 'Download') : null,
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', onclick: async (e) => {
                    const btn = e.currentTarget;
                    if (!(await EH.confirm(`Delete ${r.fileName}?`, { okText: 'Delete' }))) return;
                    if (await EH.action(btn, 'DELETE', '/api/platform/backups/' + encodeURIComponent(r.id))) table.reload();
                } }),
            ] },
        ],
    });

    document.getElementById('backup-full').addEventListener('click', async (e) => {
        if (await EH.action(e.currentTarget, 'POST', '/api/platform/backups', { scope: 'full' })) table.reload();
    });
    document.getElementById('backup-tenant').addEventListener('click', async (e) => {
        const tenant = document.getElementById('backup-company').value;
        if (!tenant) { EH.toast('Choose the company to export.', 'warning'); return; }
        if (await EH.action(e.currentTarget, 'POST', '/api/platform/backups', { scope: 'tenant', tenant_id: tenant })) table.reload();
    });
})();
