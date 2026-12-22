/* Subscription plans CRUD: /api/platform/plans */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const modalEl = document.getElementById('plan-modal');
    const modal = new bootstrap.Modal(modalEl);
    const form = document.getElementById('plan-form');
    let editing = null;

    const table = EH.table(document.getElementById('plans-table'), {
        url: '/api/platform/plans', empty: 'No plans yet.',
        columns: [
            { label: 'Plan', render: (r) => [h('div', { class: 'fw-semibold', text: r.name }), h('code', { class: 'small', text: r.code })] },
            { label: 'Description', render: (r) => h('span', { class: 'small text-muted', text: r.description || '—' }) },
            { label: 'Monthly price', class: 'text-end', render: (r) => fmt.money(r.priceMonthly) },
            { label: 'Users', class: 'text-end', render: (r) => fmt.number(r.limits.users) },
            { label: 'Employees', class: 'text-end', render: (r) => fmt.number(r.limits.employees) },
            { label: 'Warehouses', class: 'text-end', render: (r) => fmt.number(r.limits.warehouses) },
            { label: 'Companies', class: 'text-end', render: (r) => `${r.activeCompanies} / ${r.companies}` },
            { label: 'Offered', render: (r) => EH.badge(r.isActive ? 'active' : 'inactive') },
            { label: '', class: 'text-end text-nowrap', render: (r) => [
                h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => open(r) }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', disabled: r.companies > 0,
                              title: r.companies > 0 ? 'Companies are subscribed to this plan' : null, onclick: (e) => remove(r, e.currentTarget) }),
            ] },
        ],
    });

    function open(plan) {
        editing = plan;
        form.reset(); EH.clearErrors(form);
        document.getElementById('plan-modal-title').textContent = plan ? `Edit ${plan.name}` : 'New plan';
        form.elements.code.disabled = !!plan;
        if (plan) {
            form.elements.code.value = plan.code; form.elements.name.value = plan.name;
            form.elements.description.value = plan.description || ''; form.elements.price_monthly.value = plan.priceMonthly;
            form.elements.max_users.value = plan.limits.users; form.elements.max_employees.value = plan.limits.employees;
            form.elements.max_warehouses.value = plan.limits.warehouses; form.elements.is_active.checked = !!plan.isActive;
        } else {
            form.elements.is_active.checked = true;
        }
        modal.show();
    }

    async function remove(plan, btn) {
        if (!(await EH.confirm(`Delete the ${plan.name} plan?`, { okText: 'Delete' }))) return;
        if (await EH.action(btn, 'DELETE', '/api/platform/plans/' + encodeURIComponent(plan.id))) table.reload();
    }

    document.getElementById('plan-new').addEventListener('click', () => open(null));
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        EH.clearErrors(form);
        const body = EH.formData(form);
        body.is_active = form.elements.is_active.checked;
        const btn = form.querySelector('[type=submit]');
        EH.setLoading(btn, true);
        try {
            const res = editing ? await EH.put('/api/platform/plans/' + encodeURIComponent(editing.id), body) : await EH.post('/api/platform/plans', body);
            modal.hide(); EH.toast(res.message); table.reload();
        } catch (e) {
            if (e.errors) EH.showErrors(form, e.errors);
            EH.formAlert(form, e.message, e.status === 422 ? 'warning' : 'danger');
        } finally {
            EH.setLoading(btn, false);
        }
    });
})();
