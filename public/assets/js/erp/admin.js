/* Phase 6 — company administration: users, roles, settings, activity & audit, profile, notifications */
(function () {
    'use strict';
    const { h, fmt } = EH;

    // =================================================================== users
    EH.page('users', (app) => {
        const canManage = EH.can('users.manage');
        const filters = EH.filterBar([
            { name: 'search', type: 'search', placeholder: 'Name or e-mail' },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['active', 'inactive'] },
            { name: 'role', type: 'select', placeholder: 'Any role', options: EH.lookupOptions('roles') },
        ]);
        const box = h('div');
        app.append(EH.header('Users', 'People who can sign in to your company. Each user gets permissions through roles.',
            EH.btn('New user', { icon: 'bi-person-plus', perm: 'users.manage', onclick: () => edit(null) })),
            h('div', { class: 'card' }, filters, box));
        const table = EH.table(box, {
            url: '/api/users', filters, sort: 'name', dir: 'asc', empty: 'No users match.',
            columns: [
                { label: 'Name', sort: 'name', render: (r) => [h('div', { class: 'fw-semibold' }, r.name, r.isOwner ? h('span', { class: 'badge bg-soft-primary ms-2', text: 'owner' }) : null),
                    h('div', { class: 'small text-muted', text: r.email })] },
                { label: 'Roles', render: (r) => (r.roles || []).map((x) => h('span', { class: 'badge bg-light text-dark border me-1', text: x })) },
                { label: 'Employee', render: (r) => r.employee ? `${r.employee.code} ${r.employee.firstName} ${r.employee.lastName}` : '—' },
                { label: 'Last sign-in', sort: 'lastLogin', render: (r) => fmt.dateTime(r.lastLoginAt) },
                { label: 'Status', sort: 'status', render: (r) => EH.status(r.status) },
                canManage ? { label: '', class: 'text-end text-nowrap', render: (r) => [
                    h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => edit(r) }),
                    h('button', { class: 'btn btn-sm btn-light me-1', text: 'Password', onclick: () => password(r) }),
                    r.isOwner || r.id === EH.ctx.userId ? null : h('button', { class: `btn btn-sm ${r.status === 'active' ? 'btn-outline-danger' : 'btn-outline-success'}`,
                        text: r.status === 'active' ? 'Deactivate' : 'Activate',
                        onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/users/${r.id}/status`, { status: r.status === 'active' ? 'inactive' : 'active' },
                            r.status === 'active' ? `Deactivate ${r.name}? They will be signed out and cannot sign in.` : null)) table.reload(); } }),
                ] } : null,
            ].filter(Boolean),
        });

        async function edit(u) {
            const res = await EH.modalForm({
                title: u ? `Edit ${u.name}` : 'New user', size: 'lg',
                values: u ? { name: u.name, email: u.email, phone: u.phone, role_ids: u.roleIds, employee_id: u.employeeId } : {},
                fields: [
                    { name: 'name', label: 'Full name', required: true, col: 'col-md-6' },
                    { name: 'email', label: 'E-mail', type: 'email', required: true, col: 'col-md-6' },
                    { name: 'phone', label: 'Phone', col: 'col-md-6' },
                    u ? null : { name: 'password', label: 'Initial password', type: 'password', required: true, col: 'col-md-6',
                        help: 'At least 8 characters with letters and numbers. Ask the user to change it after signing in.' },
                    { name: 'role_ids', label: 'Roles', type: 'select', multiple: true, required: true, col: 'col-md-6', options: EH.lookupOptions('roles'),
                        help: 'Hold Ctrl (⌘) to choose several.' },
                    { name: 'employee_id', label: 'Linked employee (self-service)', type: 'select', col: 'col-md-6', options: EH.lookupOptions('employees') },
                ],
                submit: (b) => u ? EH.put(`/api/users/${u.id}`, b) : EH.post('/api/users', b),
            });
            if (res) table.reload();
        }
        async function password(u) {
            await EH.modalForm({ title: `Set password for ${u.name}`, fields: [{ name: 'password', label: 'New password', type: 'password', required: true }],
                submit: (b) => EH.post(`/api/users/${u.id}/password`, b) });
        }
    });

    // =================================================================== roles
    EH.page('roles', async (app) => {
        const perms = (await EH.get('/api/permissions')).data;
        const modules = {};
        perms.forEach((p) => { (modules[p.module] = modules[p.module] || []).push(p); });
        const list = h('div');
        app.append(EH.header('Roles & permissions', 'A role is a named set of permissions. System roles can be edited but not deleted.',
            EH.btn('New role', { icon: 'bi-plus-lg', onclick: () => edit(null) })), list);

        async function load() {
            const roles = (await EH.get('/api/roles')).data;
            list.replaceChildren(h('div', { class: 'row g-3' }, roles.map((r) => h('div', { class: 'col-md-6 col-xl-4' },
                h('div', { class: 'card h-100' }, h('div', { class: 'card-body' },
                    h('div', { class: 'd-flex justify-content-between' }, h('h2', { class: 'h6 mb-1', text: r.name }),
                        r.isSystem ? h('span', { class: 'badge bg-soft-secondary', text: 'system' }) : null),
                    h('p', { class: 'small text-muted', text: r.description || '—' }),
                    h('div', { class: 'small mb-2' }, `${r.permissions.includes('*') ? 'All' : r.permissions.length} permission(s) · ${r.users} user(s)`),
                    h('div', { class: 'd-flex gap-2' },
                        h('button', { class: 'btn btn-sm btn-light', text: 'Edit', onclick: () => edit(r) }),
                        r.isSystem ? null : h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', disabled: r.users > 0,
                            title: r.users > 0 ? 'Users still have this role' : null,
                            onclick: async (e) => { if (await EH.run(e.currentTarget, 'DELETE', `/api/roles/${r.id}`, {}, `Delete the role ${r.name}?`)) load(); } }))))))));
        }
        async function edit(r) {
            const all = r && r.permissions.includes('*');
            const res = await EH.modalForm({
                title: r ? `Edit role: ${r.name}` : 'New role', size: 'lg',
                intro: all ? 'This role holds every permission (*). Choosing permissions below replaces that.' : null,
                values: r ? { name: r.name, description: r.description } : {},
                fields: [
                    { name: 'name', label: 'Name', required: true, col: 'col-md-5' },
                    { name: 'description', label: 'Description', col: 'col-md-7' },
                    { type: 'custom', name: 'permissions', label: 'Permissions', render: () => {
                        const boxes = [];
                        const el = h('div', { class: 'row g-3' }, Object.entries(modules).map(([mod, ps]) => h('div', { class: 'col-md-6' },
                            h('div', { class: 'fw-semibold text-capitalize small mb-1', text: mod }),
                            ps.map((p) => { const id = 'p-' + p.code.replace(/\W/g, '-');
                                const cb = h('input', { class: 'form-check-input', type: 'checkbox', id, value: p.code, checked: !!(r && (all || r.permissions.includes(p.code))) });
                                boxes.push(cb);
                                return h('div', { class: 'form-check small' }, cb, h('label', { class: 'form-check-label', for: id }, h('code', { text: p.code }), ' ', p.description)); }))));
                        return { el, get: () => boxes.filter((b) => b.checked).map((b) => b.value) };
                    } },
                ],
                submit: (b) => r ? EH.put(`/api/roles/${r.id}`, b) : EH.post('/api/roles', b),
            });
            if (res) load();
        }
        load();
    });

    // ================================================================ settings
    EH.page('settings', async (app) => {
        const t = (await EH.get('/api/settings')).data;
        const s = t.settings;
        const form = EH.buildForm([
            { type: 'heading', label: 'Company' },
            { name: 'name', label: 'Company name', required: true, col: 'col-md-6' },
            { name: 'email', label: 'E-mail', type: 'email', required: true, col: 'col-md-6' },
            { name: 'phone', label: 'Phone', col: 'col-md-4' },
            { name: 'tax_number', label: 'Tax number (NTN)', col: 'col-md-4' },
            { name: 'address_line', label: 'Address', col: 'col-md-4' },
            { name: 'city', label: 'City', col: 'col-md-4' },
            { name: 'country', label: 'Country', col: 'col-md-4' },
            { type: 'heading', label: 'Business rules' },
            { name: 'currency', label: 'Currency (ISO code)', required: true, col: 'col-md-4', max: 3 },
            { name: 'timezone', label: 'Time zone', col: 'col-md-4', placeholder: 'Asia/Karachi' },
            { name: 'sales_tax_rate', label: 'Sales tax %', type: 'number', step: '0.01', min: 0, required: true, col: 'col-md-4' },
            { name: 'payroll_tax_rate', label: 'Payroll tax % (withheld)', type: 'number', step: '0.01', min: 0, required: true, col: 'col-md-4' },
            { name: 'working_days_per_month', label: 'Working days per month', type: 'number', min: 1, max: 31, required: true, col: 'col-md-4' },
            { name: 'low_stock_alerts', label: 'Notify inventory managers when stock reaches the reorder level', type: 'switch' },
        ], { name: t.name, email: t.email, phone: t.phone, tax_number: t.taxNumber, address_line: t.address?.line, city: t.address?.city, country: t.address?.country,
             currency: s.currency, timezone: s.timezone, sales_tax_rate: s.salesTaxRate, payroll_tax_rate: s.payrollTaxRate,
             working_days_per_month: s.workingDaysPerMonth, low_stock_alerts: s.lowStockAlerts });
        const save = h('button', { type: 'submit', class: 'btn btn-primary mt-3', text: 'Save settings' });
        form.appendChild(save);
        form.addEventListener('submit', async (e) => {
            e.preventDefault(); EH.clearErrors(form); EH.setLoading(save, true);
            try { EH.toast((await EH.put('/api/settings', form.collect())).message); } catch (err) { EH.formError(form, err); } finally { EH.setLoading(save, false); }
        });

        const lt = EH.lines({ name: 'leave_types', min: 1, rows: s.leaveTypes.map((l) => ({ id: l.id, name: l.name, days_per_year: l.daysPerYear, is_paid: l.isPaid ? '1' : '0' })),
            columns: [
                { key: 'name', label: 'Leave type' },
                { key: 'days_per_year', label: 'Days per year', type: 'number', min: 0, width: '140px' },
                { key: 'is_paid', label: 'Pay', type: 'select', options: [['1', 'Paid'], ['0', 'Unpaid']], width: '140px' },
                { key: 'id', label: '', type: 'hidden', width: '1px' },
            ] });
        const ltForm = h('form', { novalidate: true }, h('div', { class: 'd-none', dataset: { formAlert: '1' } }), lt.el);
        const ltSave = h('button', { type: 'submit', class: 'btn btn-primary mt-3', text: 'Save leave types' });
        ltForm.appendChild(ltSave);
        ltForm.addEventListener('submit', async (e) => {
            e.preventDefault(); EH.clearErrors(ltForm); EH.setLoading(ltSave, true);
            try { EH.toast((await EH.put('/api/settings/leave-types', { leave_types: lt.get().map((r) => ({ ...r, is_paid: r.is_paid === '1', id: r.id || null })) })).message); }
            catch (err) { EH.formError(ltForm, err); } finally { EH.setLoading(ltSave, false); }
        });
        const sub = t.subscription || {};
        app.append(EH.header('Company settings', `Company code: ${t.slug} · status ${t.status}`),
            h('div', { class: 'row g-3' },
                h('div', { class: 'col-xl-8' }, EH.card('General', h('div', { class: 'card-body' }, form)),
                    EH.card('Leave types', h('div', { class: 'card-body' }, h('p', { class: 'small text-muted', text: 'Annual allocation per employee. A type used by leave requests cannot be removed.' }), ltForm))),
                h('div', { class: 'col-xl-4' }, EH.card('Subscription', h('div', { class: 'card-body' }, EH.dl([
                    ['Plan', sub.planName], ['Price / month', fmt.money(sub.priceMonthly)], ['Max users', sub.limits?.users], ['Max employees', sub.limits?.employees],
                    ['Max warehouses', sub.limits?.warehouses], ['Since', fmt.date(sub.startDate)]]),
                    h('p', { class: 'small text-muted mt-3 mb-0', text: 'Plan changes are made by the platform administrator.' }))))));
    });

    // ================================================== activity & audit trail
    EH.page('activity', (app) => {
        app.append(EH.header('Activity & audit trail', 'What happened in your company, and which fields changed.'),
            EH.tabs([
                { id: 'activity', label: 'Activity log', render: (pane) => {
                    const f = EH.filterBar([
                        { name: 'search', type: 'search', placeholder: 'Description or person' },
                        { name: 'action', type: 'select', placeholder: 'Any module', options: [['auth', 'Sign-in'], ['user', 'Users'], ['role', 'Roles'], ['settings', 'Settings'],
                            ['employee', 'Employees'], ['hr', 'HR'], ['leave', 'Leave'], ['payroll', 'Payroll'], ['product', 'Products'], ['stock', 'Stock'], ['sales', 'Sales'],
                            ['customer', 'Customers'], ['procurement', 'Procurement'], ['finance', 'Finance'], ['journal', 'Journals'], ['report', 'Reports'], ['access', 'Access denied']] },
                        { name: 'from', type: 'date', label: 'From' }, { name: 'to', type: 'date', label: 'To' }]);
                    const box = h('div'); pane.append(h('div', { class: 'card' }, f, box));
                    EH.table(box, { url: '/api/activity', filters: f, sort: 'date', columns: [
                        { label: 'When', sort: 'date', render: (r) => fmt.dateTime(r.createdAt), class: 'text-nowrap' },
                        { label: 'Who', render: (r) => r.actor?.name || 'System' },
                        { label: 'Action', sort: 'action', render: (r) => h('code', { class: 'small', text: r.action }) },
                        { label: 'Description', key: 'description' },
                        { label: 'IP', render: (r) => h('span', { class: 'small text-muted', text: r.ip || '' }) }] });
                } },
                { id: 'audit', label: 'Field-level audit', render: (pane) => {
                    const f = EH.filterBar([{ name: 'collection', type: 'select', placeholder: 'Any record type',
                        options: ['employees', 'products', 'customers', 'suppliers', 'users', 'roles', 'tenants', 'accounts'] }]);
                    const box = h('div'); pane.append(h('div', { class: 'card' }, f, box));
                    const show = (o) => o ? Object.entries(o).map(([k, v]) => h('div', { class: 'small' }, h('span', { class: 'text-muted', text: k + ': ' }),
                        typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v))) : '—';
                    EH.table(box, { url: '/api/audit', filters: f, sort: 'date', columns: [
                        { label: 'When', sort: 'date', render: (r) => fmt.dateTime(r.createdAt), class: 'text-nowrap' },
                        { label: 'By', render: (r) => r.changedByName || '—' },
                        { label: 'Record', render: (r) => [h('div', { text: r.collection }), h('code', { class: 'tiny', text: r.documentId })] },
                        { label: 'Action', render: (r) => EH.status(r.action) },
                        { label: 'Before', render: (r) => show(r.before) },
                        { label: 'After', render: (r) => show(r.after) }] });
                } },
            ]));
    });

    // ================================================================= profile
    EH.page('profile', async (app) => {
        const p = (await EH.get('/api/profile')).data;
        const form = EH.buildForm([
            { name: 'name', label: 'Full name', required: true, col: 'col-md-6' },
            { name: 'phone', label: 'Phone', col: 'col-md-6' },
        ], { name: p.user.name, phone: p.user.phone });
        const save = h('button', { type: 'submit', class: 'btn btn-primary mt-3', text: 'Save profile' });
        form.appendChild(save);
        form.addEventListener('submit', async (e) => {
            e.preventDefault(); EH.clearErrors(form); EH.setLoading(save, true);
            try { EH.toast((await EH.put('/api/profile', form.collect())).message); } catch (err) { EH.formError(form, err); } finally { EH.setLoading(save, false); }
        });
        const pw = EH.buildForm([
            { name: 'current_password', label: 'Current password', type: 'password', required: true },
            { name: 'password', label: 'New password', type: 'password', required: true, col: 'col-md-6' },
            { name: 'password_confirmation', label: 'Repeat new password', type: 'password', required: true, col: 'col-md-6' },
        ]);
        const pwSave = h('button', { type: 'submit', class: 'btn btn-primary mt-3', text: 'Change password' });
        pw.appendChild(pwSave);
        pw.addEventListener('submit', async (e) => {
            e.preventDefault(); EH.clearErrors(pw); EH.setLoading(pwSave, true);
            try { EH.toast((await EH.post('/api/profile/password', pw.collect())).message); pw.reset(); } catch (err) { EH.formError(pw, err); } finally { EH.setLoading(pwSave, false); }
        });
        const e = p.employee;
        app.append(EH.header('My profile', p.user.email),
            h('div', { class: 'row g-3' },
                h('div', { class: 'col-lg-7' }, EH.card('Account', h('div', { class: 'card-body' }, form)), EH.card('Password', h('div', { class: 'card-body' }, pw))),
                h('div', { class: 'col-lg-5' },
                    EH.card('Access', h('div', { class: 'card-body' }, EH.dl([['Roles', p.roles.map((r) => r.name).join(', ')], ['Permissions', p.permissions.length],
                        ['Last sign-in', fmt.dateTime(p.user.lastLoginAt)], ['Member since', fmt.date(p.user.createdAt)]]))),
                    e ? EH.card('Employee record', h('div', { class: 'card-body' }, EH.dl([['Code', e.code], ['Name', `${e.firstName} ${e.lastName}`], ['Designation', e.designation],
                        ['Department', e.department], ['Type', EH.label(e.employmentType)], ['Hired', fmt.date(e.hireDate)]]))) : null)));
    });

    // =========================================================== notifications
    EH.page('notifications', (app) => {
        const f = EH.filterBar([{ name: 'unread', type: 'select', placeholder: 'All', options: [['1', 'Unread only']] }]);
        const box = h('div');
        app.append(EH.header('Notifications', 'Approvals, payslips, stock alerts and other events addressed to you.',
            EH.btn('Mark all read', { cls: 'btn-light', icon: 'bi-check2-all', onclick: async (e) => { if (await EH.action(e.currentTarget, 'POST', '/api/notifications/read-all', {})) t.reload(); } })),
            h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/notifications', filters: f, sort: 'date', empty: 'No notifications.', columns: [
            { label: '', render: (r) => r.isRead ? '' : h('span', { class: 'badge bg-primary', text: 'new' }) },
            { label: 'When', sort: 'date', class: 'text-nowrap', render: (r) => fmt.dateTime(r.createdAt) },
            { label: 'Notification', render: (r) => [h('div', { class: 'fw-semibold', text: r.title }), h('div', { class: 'small text-muted', text: r.message })] },
            { label: '', class: 'text-end text-nowrap', render: (r) => [
                r.link ? h('a', { class: 'btn btn-sm btn-light me-1', href: EH.url(r.link), text: 'Open',
                    onclick: () => { if (!r.isRead) EH.post(`/api/notifications/${r.id}/read`).catch(() => {}); } }) : null,
                r.isRead ? null : h('button', { class: 'btn btn-sm btn-light', text: 'Mark read', onclick: async (e) => { if (await EH.action(e.currentTarget, 'POST', `/api/notifications/${r.id}/read`, {})) t.reload(); } })] }] });
    });
})();
