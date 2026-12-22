/* Company detail: lifecycle actions and plan change */
(function () {
    'use strict';
    const box = document.getElementById('company-actions');
    if (!box) return;
    const id = box.dataset.id; const name = box.dataset.name;
    const base = '/api/platform/companies/' + encodeURIComponent(id);

    const ASK = {
        approve:    { confirm: `Approve "${name}"? Its users will be able to sign in and the owner is e-mailed.`, ok: 'Approve', cls: 'btn-success' },
        reactivate: { confirm: `Reactivate "${name}"? Its users will be able to sign in again.`, ok: 'Reactivate', cls: 'btn-success' },
        reject:     { reason: `Reject the registration of "${name}"? The reason is e-mailed to the owner.`, ok: 'Reject', cls: 'btn-secondary' },
        suspend:    { reason: `Suspend "${name}"? All of its users are signed out immediately and cannot sign in.`, ok: 'Suspend', cls: 'btn-danger' },
        delete:     { confirm: `Permanently delete "${name}" and all its data? This cannot be undone.`, ok: 'Delete', cls: 'btn-danger' },
    };

    box.addEventListener('click', async (ev) => {
        const btn = ev.target.closest('[data-action]');
        if (!btn) return;
        const action = btn.dataset.action; const a = ASK[action];
        let body = {};
        if (a.reason) {
            const reason = await EH.prompt(a.reason, { title: btn.textContent.trim(), okText: a.ok, okClass: a.cls });
            if (reason === null) return;
            body = { reason };
        } else if (!(await EH.confirm(a.confirm, { okText: a.ok, okClass: a.cls }))) {
            return;
        }
        const res = action === 'delete' ? await EH.action(btn, 'DELETE', base) : await EH.action(btn, 'POST', `${base}/${action}`, body);
        if (res) setTimeout(() => { window.location.href = action === 'delete' ? EH.url('/platform/companies') : window.location.href; }, 700);
    });

    const form = document.getElementById('plan-form');
    if (form) form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const plan = form.elements.plan.value;
        const label = form.elements.plan.selectedOptions[0].textContent;
        if (!(await EH.confirm(`Move "${name}" to the ${label} plan? The new price applies from today.`, { okText: 'Change plan', okClass: 'btn-primary' }))) return;
        if (await EH.action(form.querySelector('button'), 'POST', `${base}/plan`, { plan })) setTimeout(() => window.location.reload(), 700);
    });
})();
