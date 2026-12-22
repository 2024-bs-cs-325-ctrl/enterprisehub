/* Phase 7 — human resources: employees, departments, attendance, leave, payroll, performance reviews */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const empName = (e) => e ? `${e.firstName || ''} ${e.lastName || ''}`.trim() || e.name : '—';
    const TYPES = ['full_time', 'part_time', 'contract', 'intern'];

    function employeeFields(create) {
        return [
            { type: 'heading', label: 'Personal' },
            { name: 'first_name', label: 'First name', required: true, col: 'col-md-4' },
            { name: 'last_name', label: 'Last name', required: true, col: 'col-md-4' },
            { name: 'gender', label: 'Gender', type: 'select', required: true, col: 'col-md-4', options: ['male', 'female', 'other'] },
            { name: 'email', label: 'E-mail', type: 'email', required: true, col: 'col-md-4' },
            { name: 'phone', label: 'Phone', col: 'col-md-4' },
            { name: 'date_of_birth', label: 'Date of birth', type: 'date', required: true, col: 'col-md-4' },
            { name: 'national_id', label: 'National ID (CNIC)', col: 'col-md-4' },
            { name: 'address_line', label: 'Address', col: 'col-md-4' },
            { name: 'city', label: 'City', col: 'col-md-4' },
            { type: 'heading', label: 'Employment' },
            { name: 'code', label: 'Employee code', col: 'col-md-3', placeholder: 'auto (EMP-0001)' },
            { name: 'hire_date', label: 'Hire date', type: 'date', required: true, col: 'col-md-3' },
            { name: 'employment_type', label: 'Type', type: 'select', required: true, col: 'col-md-3', options: TYPES },
            { name: 'designation', label: 'Designation', col: 'col-md-3' },
            { name: 'department_id', label: 'Department', type: 'select', col: 'col-md-4', options: EH.lookupOptions('departments') },
            { name: 'manager_id', label: 'Reports to', type: 'select', col: 'col-md-4', options: EH.lookupOptions('employees') },
            { name: 'bank_account', label: 'Bank account (IBAN)', col: 'col-md-4' },
            create ? { type: 'heading', label: 'Monthly salary' } : null,
            create ? { name: 'basic', label: 'Basic', type: 'number', step: '0.01', min: 0, required: true, col: 'col-md-4' } : null,
            create ? { name: 'allowances', label: 'Allowances', type: 'number', step: '0.01', min: 0, col: 'col-md-4', value: '0' } : null,
            create ? { name: 'deductions', label: 'Fixed deductions', type: 'number', step: '0.01', min: 0, col: 'col-md-4', value: '0' } : null,
        ];
    }
    const empValues = (e) => ({ first_name: e.firstName, last_name: e.lastName, gender: e.gender, email: e.email, phone: e.phone,
        date_of_birth: (e.dateOfBirth || '').slice(0, 10), national_id: e.nationalId, address_line: e.address?.line, city: e.address?.city,
        code: e.code, hire_date: (e.hireDate || '').slice(0, 10), employment_type: e.employmentType, designation: e.designation,
        department_id: e.departmentId, manager_id: e.managerId, bank_account: e.bankAccount });

    // =============================================================== employees
    EH.page('employees', (app) => {
        const f = EH.filterBar([
            { name: 'search', type: 'search', placeholder: 'Name, code, e-mail, designation' },
            { name: 'department', type: 'select', placeholder: 'Any department', options: EH.lookupOptions('departments') },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['active', 'on_probation', 'terminated'] },
            { name: 'type', type: 'select', placeholder: 'Any type', options: TYPES }]);
        const box = h('div');
        app.append(EH.header('Employees', 'Staff records, salaries and reporting lines.',
            EH.btn('New employee', { icon: 'bi-person-plus', perm: 'hr.employees.manage', onclick: async () => {
                const r = await EH.modalForm({ title: 'New employee', size: 'xl', fields: employeeFields(true), values: { employment_type: 'full_time', hire_date: EH.today() },
                    submit: (b) => EH.post('/api/hr/employees', b) });
                if (r) { EH.forget('employees'); EH.go('/hr/employees/' + r.data.id); }
            } })), h('div', { class: 'card' }, f, box));
        EH.table(box, { url: '/api/hr/employees', filters: f, sort: 'code', dir: 'asc', columns: [
            { label: 'Code', sort: 'code', render: (r) => EH.link(r.code, '/hr/employees/' + r.id) },
            { label: 'Name', sort: 'name', render: (r) => [h('div', { class: 'fw-semibold', text: empName(r) }), h('div', { class: 'small text-muted', text: r.email })] },
            { label: 'Department', key: 'department' },
            { label: 'Designation', key: 'designation' },
            { label: 'Hired', sort: 'hired', render: (r) => fmt.date(r.hireDate) },
            { label: 'Monthly gross', sort: 'salary', class: 'text-end', render: (r) => EH.money(r.monthlyGross) },
            { label: 'Status', sort: 'status', render: (r) => EH.status(r.status) }] });
    });

    EH.page('employee', async (app, ctx) => {
        const d = (await EH.get('/api/hr/employees/' + ctx.id)).data;
        const e = d.employee;
        const manage = EH.can('hr.employees.manage') && e.status !== 'terminated';
        const s = e.salary;
        const gross = EH.num(s.basic) + EH.num(s.allowances);
        app.append(EH.header(`${empName(e)} (${e.code})`, `${e.designation || 'No designation'} · ${d.department || 'No department'}`,
            EH.btn('All employees', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/hr/employees' }),
            manage ? EH.btn('Edit', { cls: 'btn-light', icon: 'bi-pencil', onclick: async () => {
                if (await EH.modalForm({ title: 'Edit employee', size: 'xl', fields: employeeFields(false), values: empValues(e), submit: (b) => EH.put('/api/hr/employees/' + e.id, b) })) location.reload();
            } }) : null,
            manage ? EH.btn('Change salary', { cls: 'btn-light', icon: 'bi-cash', onclick: async () => {
                if (await EH.modalForm({ title: 'Change salary', values: { basic: s.basic, allowances: s.allowances, deductions: s.deductions, effective_from: EH.today() },
                    fields: [{ name: 'basic', label: 'Basic', type: 'number', step: '0.01', required: true, col: 'col-md-4' },
                        { name: 'allowances', label: 'Allowances', type: 'number', step: '0.01', required: true, col: 'col-md-4' },
                        { name: 'deductions', label: 'Deductions', type: 'number', step: '0.01', required: true, col: 'col-md-4' },
                        { name: 'effective_from', label: 'Effective from', type: 'date', required: true, col: 'col-md-6' },
                        { name: 'reason', label: 'Reason', required: true, col: 'col-md-6', placeholder: 'Annual increment' }],
                    submit: (b) => EH.post(`/api/hr/employees/${e.id}/salary`, b) })) location.reload();
            } }) : null,
            manage ? EH.btn('Terminate', { cls: 'btn-outline-danger', icon: 'bi-person-x', onclick: async () => {
                if (await EH.modalForm({ title: `Terminate ${empName(e)}`, submitText: 'Terminate', submitClass: 'btn-danger',
                    intro: 'The employee keeps their history and is paid up to the last working day. Their user account is deactivated.',
                    values: { termination_date: EH.today() },
                    fields: [{ name: 'termination_date', label: 'Last working day', type: 'date', required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }],
                    submit: (b) => EH.post(`/api/hr/employees/${e.id}/terminate`, b) })) location.reload();
            } }) : null));

        app.append(EH.stats([
            { label: 'Status', value: EH.label(e.status), icon: 'bi-person-badge', tone: e.status === 'active' ? 'success' : 'secondary' },
            { label: 'Monthly gross', value: EH.cur(gross), icon: 'bi-cash-stack', tone: 'primary' },
            { label: 'Hired', value: fmt.date(e.hireDate), icon: 'bi-calendar-event', tone: 'info' },
            { label: 'Direct reports', value: d.directReports.length, icon: 'bi-diagram-3', tone: 'warning' }]));

        app.append(EH.tabs([
            { id: 'profile', label: 'Profile', render: (p) => p.append(h('div', { class: 'row g-3' },
                h('div', { class: 'col-lg-6' }, EH.card('Personal', h('div', { class: 'card-body' }, EH.dl([
                    ['E-mail', e.email], ['Phone', e.phone], ['Gender', e.gender], ['Date of birth', fmt.date(e.dateOfBirth)], ['National ID', e.nationalId],
                    ['Address', [e.address?.line, e.address?.city, e.address?.country].filter(Boolean).join(', ')], ['Bank account', e.bankAccount]])))),
                h('div', { class: 'col-lg-6' }, EH.card('Employment', h('div', { class: 'card-body' }, EH.dl([
                    ['Type', EH.label(e.employmentType)], ['Department', d.department], ['Reports to', d.manager ? EH.link(empName(d.manager), '/hr/employees/' + d.manager.id) : '—'],
                    ['User account', d.user ? `${d.user.email} (${d.user.status})` : 'none'], ['Terminated', e.terminationDate ? fmt.date(e.terminationDate) : '—']]))),
                    d.directReports.length ? EH.card('Direct reports', EH.simpleTable([{ label: 'Code', render: (r) => EH.link(r.code, '/hr/employees/' + r.id) },
                        { label: 'Name', render: empName }, { label: 'Designation', key: 'designation' }], d.directReports)) : null))) },
            { id: 'salary', label: 'Salary history', render: (p) => p.append(EH.card(null, EH.simpleTable([
                { label: 'Effective from', render: (r) => fmt.date(r.effectiveFrom) }, { label: 'Basic', class: 'text-end', render: (r) => EH.money(r.basic) },
                { label: 'Allowances', class: 'text-end', render: (r) => EH.money(r.allowances) }, { label: 'Deductions', class: 'text-end', render: (r) => EH.money(r.deductions) },
                { label: 'Reason', key: 'reason' }], [...(e.salaryHistory || [])].reverse()))) },
            { id: 'leave', label: 'Leave balance', render: async (p) => {
                const b = (await EH.get(`/api/hr/employees/${e.id}/balances`)).data;
                p.append(EH.card(`Leave balance ${new Date().getFullYear()}`, EH.simpleTable([{ label: 'Type', key: 'name' }, { label: 'Paid', render: (r) => r.isPaid ? 'yes' : 'no' },
                    { label: 'Allocated', class: 'text-end', key: 'allocated' }, { label: 'Used', class: 'text-end', key: 'used' }, { label: 'Pending', class: 'text-end', key: 'pending' },
                    { label: 'Available', class: 'text-end', render: (r) => r.available ?? '—' }], b)));
            } },
            { id: 'attendance', label: 'Attendance', render: (p) => { const box = h('div'); p.append(h('div', { class: 'card' }, box));
                EH.table(box, { url: '/api/hr/attendance', filters: hiddenFilter({ employee: e.id }), sort: 'date', columns: attendanceCols(false) }); } },
        ]));
    });

    function hiddenFilter(values) {
        const f = h('form', { class: 'd-none' }, Object.entries(values).map(([k, v]) => h('input', { type: 'hidden', name: k, value: v })));
        document.body.appendChild(f);
        return f;
    }
    const attendanceCols = (withEmployee) => [
        { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) },
        withEmployee ? { label: 'Employee', render: (r) => r.employee ? `${r.employee.code} ${r.employee.name}` : '—' } : null,
        { label: 'Status', sort: 'status', render: (r) => EH.status(r.status) },
        { label: 'In', render: (r) => r.checkIn || '—' }, { label: 'Out', render: (r) => r.checkOut || '—' },
        { label: 'Worked', class: 'text-end', render: (r) => r.workedMinutes ? `${Math.floor(r.workedMinutes / 60)} h ${r.workedMinutes % 60} m` : '—' },
        { label: 'Remarks', key: 'remarks' }].filter(Boolean);

    // ============================================================= departments
    EH.page('departments', (app) => {
        const box = h('div');
        const manage = EH.can('hr.departments.manage');
        app.append(EH.header('Departments', 'Organisational units with an optional manager.',
            EH.btn('New department', { icon: 'bi-plus-lg', perm: 'hr.departments.manage', onclick: () => edit(null) })), h('div', { class: 'card' }, box));
        const t = EH.table(box, { url: '/api/hr/departments', columns: [
            { label: 'Code', render: (r) => h('code', { text: r.code }) }, { label: 'Name', key: 'name' }, { label: 'Manager', key: 'manager' },
            { label: 'Employees', class: 'text-end', key: 'employees' }, { label: 'Status', render: (r) => EH.status(r.isActive ? 'active' : 'inactive') },
            manage ? { label: '', class: 'text-end text-nowrap', render: (r) => [h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => edit(r) }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', disabled: r.employees > 0, title: r.employees > 0 ? 'Move its employees first' : null,
                    onclick: async (e) => { if (await EH.run(e.currentTarget, 'DELETE', '/api/hr/departments/' + r.id, {}, `Delete ${r.name}?`)) { EH.forget('departments'); t.reload(); } } })] } : null].filter(Boolean) });
        async function edit(d) {
            if (await EH.modalForm({ title: d ? `Edit ${d.name}` : 'New department',
                values: d ? { code: d.code, name: d.name, description: d.description, manager_id: d.managerId, is_active: d.isActive } : { is_active: true },
                fields: [{ name: 'code', label: 'Code', required: true, col: 'col-md-4', placeholder: 'OPS' }, { name: 'name', label: 'Name', required: true, col: 'col-md-8' },
                    { name: 'description', label: 'Description' }, { name: 'manager_id', label: 'Manager', type: 'select', options: EH.lookupOptions('employees') },
                    { name: 'is_active', label: 'Active', type: 'switch' }],
                submit: (b) => d ? EH.put('/api/hr/departments/' + d.id, b) : EH.post('/api/hr/departments', b) })) { EH.forget('departments'); t.reload(); }
        }
    });

    // ============================================================== attendance
    EH.page('attendance', (app) => {
        const canMark = EH.can('hr.attendance.manage');
        app.append(EH.header('Attendance', 'Daily attendance register and monthly summary.'), EH.tabs([
            canMark ? { id: 'day', label: 'Daily register', render: (p) => dayRegister(p) } : null,
            { id: 'records', label: 'Records', render: (p) => {
                const f = EH.filterBar([{ name: 'employee', type: 'select', placeholder: 'All employees', options: EH.lookupOptions('employees') },
                    { name: 'status', type: 'select', placeholder: 'Any status', options: ['present', 'late', 'half_day', 'absent', 'on_leave'] },
                    { name: 'from', type: 'date', label: 'From' }, { name: 'to', type: 'date', label: 'To' }]);
                const box = h('div'); p.append(h('div', { class: 'card' }, f, box));
                EH.table(box, { url: '/api/hr/attendance', filters: f, sort: 'date', columns: attendanceCols(true) });
            } },
            { id: 'summary', label: 'Monthly summary', render: (p) => {
                const month = h('input', { type: 'month', class: 'form-control form-control-sm', style: 'max-width:180px', value: EH.today().slice(0, 7), 'aria-label': 'Month' });
                const out = h('div');
                async function load() {
                    const rows = (await EH.get('/api/hr/attendance/summary', { month: month.value })).data;
                    out.replaceChildren(EH.simpleTable([{ label: 'Employee', render: (r) => `${r.employee.code} ${r.employee.name}` },
                        { label: 'Present', class: 'text-end', key: 'present' }, { label: 'Late', class: 'text-end', key: 'late' }, { label: 'Half day', class: 'text-end', key: 'halfDay' },
                        { label: 'Absent', class: 'text-end', key: 'absent' }, { label: 'On leave', class: 'text-end', key: 'onLeave' }, { label: 'Hours', class: 'text-end', key: 'hours' },
                        { label: 'Attendance %', class: 'text-end', key: 'attendanceRate' }], rows, 'No attendance recorded in this month.'));
                }
                month.addEventListener('change', load);
                p.append(EH.card('Summary', h('div', {}, h('div', { class: 'p-3 border-bottom' }, month), out)));
                load();
            } }]));
    });

    function dayRegister(p) {
        const date = h('input', { type: 'date', class: 'form-control form-control-sm', style: 'max-width:180px', value: EH.today(), max: EH.today(), 'aria-label': 'Date' });
        const form = h('form', { novalidate: true });
        const save = h('button', { type: 'submit', class: 'btn btn-primary btn-sm', text: 'Save register' });
        async function load() {
            const rows = (await EH.get('/api/hr/attendance/day', { date: date.value })).data;
            const statuses = ['present', 'late', 'half_day', 'absent', 'on_leave'];
            form.replaceChildren(h('div', { class: 'd-none', dataset: { formAlert: '1' } }), h('div', { class: 'table-responsive' }, h('table', { class: 'table table-sm align-middle mb-0' },
                h('thead', {}, h('tr', {}, ['Employee', 'Status', 'Check-in', 'Check-out', 'Remarks'].map((x) => h('th', { text: x })))),
                h('tbody', {}, rows.map((r, i) => { const rec = r.record || {};
                    return h('tr', {}, h('td', {}, h('input', { type: 'hidden', name: `records.${i}.employee_id`, value: r.id }), `${r.code} ${r.name}`),
                        h('td', {}, h('select', { class: 'form-select form-select-sm', name: `records.${i}.status` }, h('option', { value: '', text: '— not recorded —' }),
                            statuses.map((s) => h('option', { value: s, text: EH.label(s), selected: rec.status === s })))),
                        h('td', {}, h('input', { type: 'time', class: 'form-control form-control-sm', name: `records.${i}.check_in`, value: rec.checkIn || '' })),
                        h('td', {}, h('input', { type: 'time', class: 'form-control form-control-sm', name: `records.${i}.check_out`, value: rec.checkOut || '' })),
                        h('td', {}, h('input', { class: 'form-control form-control-sm', name: `records.${i}.remarks`, value: rec.remarks || '', maxlength: 255 })));
                })))), h('div', { class: 'p-3' }, save));
        }
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault(); EH.clearErrors(form);
            const records = [];
            form.querySelectorAll('tbody tr').forEach((tr, i) => {
                const g = (k) => tr.querySelector(`[name="records.${i}.${k}"]`).value;
                if (g('status')) records.push({ employee_id: g('employee_id'), status: g('status'), check_in: g('check_in') || null, check_out: g('check_out') || null, remarks: g('remarks') || null });
            });
            if (!records.length) { EH.toast('Choose a status for at least one employee.', 'warning'); return; }
            EH.setLoading(save, true);
            try { EH.toast((await EH.post('/api/hr/attendance', { date: date.value, records })).message); load(); }
            catch (e) { EH.formError(form, e); } finally { EH.setLoading(save, false); }
        });
        date.addEventListener('change', load);
        p.append(EH.card('Register', h('div', {}, h('div', { class: 'p-3 border-bottom d-flex gap-2 align-items-center' }, h('span', { class: 'small text-muted', text: 'Date' }), date), form)));
        load();
    }

    // =================================================================== leave
    EH.page('leave', (app, ctx) => {
        const approve = EH.can('hr.leave.approve');
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Employee or reason' },
            { name: 'status', type: 'select', placeholder: 'Any status', value: 'pending', options: ['pending', 'approved', 'rejected', 'cancelled'] },
            { name: 'type', type: 'select', placeholder: 'Any type', options: ctx.leaveTypes.map((l) => [l.id, l.name]) },
            { name: 'employee', type: 'select', placeholder: 'All employees', options: EH.lookupOptions('employees') }]);
        const box = h('div');
        app.append(EH.header('Leave requests', 'Approve or reject leave. Balances are checked when a request is made.',
            EH.btn('Record leave', { icon: 'bi-plus-lg', perm: 'hr.leave.approve', onclick: async () => {
                if (await EH.modalForm({ title: 'Record leave for an employee', fields: [
                    { name: 'employee_id', label: 'Employee', type: 'select', required: true, options: EH.lookupOptions('employees') },
                    { name: 'leave_type_id', label: 'Leave type', type: 'select', required: true, options: ctx.leaveTypes.map((l) => [l.id, l.name]) },
                    { name: 'start_date', label: 'From', type: 'date', required: true, col: 'col-6' }, { name: 'end_date', label: 'To', type: 'date', required: true, col: 'col-6' },
                    { name: 'reason', label: 'Reason', type: 'textarea' }], submit: (b) => EH.post('/api/hr/leave', b) })) t.reload();
            } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/hr/leave', filters: f, sort: 'start', columns: [
            { label: 'Employee', render: (r) => r.employeeName },
            { label: 'Type', key: 'leaveTypeName' },
            { label: 'From', sort: 'start', render: (r) => fmt.date(r.startDate) }, { label: 'To', render: (r) => fmt.date(r.endDate) },
            { label: 'Days', class: 'text-end', key: 'days' },
            { label: 'Reason', render: (r) => h('span', { class: 'small', text: r.reason || '—' }) },
            { label: 'Status', sort: 'status', render: (r) => [EH.status(r.status), r.review?.comment ? h('div', { class: 'tiny text-muted', text: r.review.comment }) : null] },
            approve ? { label: '', class: 'text-end text-nowrap', render: (r) => r.status !== 'pending' ? null : [
                h('button', { class: 'btn btn-sm btn-success me-1', text: 'Approve', onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/hr/leave/${r.id}/approve`, {})) t.reload(); } }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Reject', onclick: async () => {
                    const c = await EH.prompt(`Reject ${r.employeeName}'s ${r.leaveTypeName.toLowerCase()}?`, { title: 'Reject leave', okText: 'Reject', okClass: 'btn-danger', label: 'Comment' });
                    if (c !== null && await EH.action(null, 'POST', `/api/hr/leave/${r.id}/reject`, { comment: c })) t.reload(); } })] } : null].filter(Boolean) });
    });

    // ================================================================= payroll
    EH.page('payroll', (app) => {
        const box = h('div');
        app.append(EH.header('Payroll', 'Monthly runs: calculate → approve (accrual journal) → pay (payment journal, payslips released).',
            EH.btn('Run payroll', { icon: 'bi-calculator', perm: 'hr.payroll.manage', onclick: async () => {
                const r = await EH.modalForm({ title: 'Calculate payroll', intro: 'Salaries, unpaid leave and withholding tax are calculated for every employee on the payroll in that month.',
                    values: { month: EH.today().slice(0, 7) }, fields: [{ name: 'month', label: 'Month', type: 'month', required: true }], submit: (b) => EH.post('/api/hr/payroll', b) });
                if (r) EH.go('/hr/payroll/' + r.data.id);
            } })), h('div', { class: 'card' }, box));
        EH.table(box, { url: '/api/hr/payroll', sort: 'period', columns: [
            { label: 'Period', sort: 'period', render: (r) => EH.link(EH.month(r.period.year, r.period.month), '/hr/payroll/' + r.id) },
            { label: 'Employees', class: 'text-end', key: 'employees' },
            { label: 'Gross', class: 'text-end', render: (r) => EH.money(r.totals.gross) },
            { label: 'Deductions', class: 'text-end', render: (r) => EH.money(r.totals.deductions) },
            { label: 'Net pay', class: 'text-end fw-semibold', render: (r) => EH.money(r.totals.net) },
            { label: 'Status', sort: 'status', render: (r) => EH.status(r.status) },
            { label: 'Paid', render: (r) => fmt.date(r.paidAt) }] });
    });

    EH.page('payrollRun', async (app, ctx) => {
        const run = (await EH.get('/api/hr/payroll/' + ctx.id)).data;
        const manage = EH.can('hr.payroll.manage');
        const title = 'Payroll — ' + EH.month(run.period.year, run.period.month);
        app.append(EH.header(title, `Status: ${EH.label(run.status)}`,
            EH.btn('All runs', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/hr/payroll' }),
            manage && run.status === 'processed' ? EH.btn('Delete run', { cls: 'btn-outline-danger', icon: 'bi-trash', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'DELETE', '/api/hr/payroll/' + run.id, {}, 'Delete this unapproved run? You can calculate it again.')) EH.go('/hr/payroll'); } }) : null,
            manage && run.status === 'processed' ? EH.btn('Approve & post', { icon: 'bi-check2-circle', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'POST', `/api/hr/payroll/${run.id}/approve`, {}, 'Approve this payroll? Salary expense and liabilities are posted to the ledger.', 'Approve')) location.reload(); } }) : null,
            manage && run.status === 'approved' ? EH.btn('Pay salaries', { cls: 'btn-success', icon: 'bi-bank', onclick: async () => {
                if (await EH.modalForm({ title: 'Pay salaries', intro: `Net pay ${EH.cur(run.totals.net)} is paid from the bank account; employees are notified and can see their payslips.`,
                    values: { date: EH.today() }, fields: [{ name: 'date', label: 'Payment date', type: 'date', required: true }], submitText: 'Pay',
                    submit: (b) => EH.post(`/api/hr/payroll/${run.id}/pay`, b) })) location.reload(); } }) : null));
        app.append(EH.stats([
            { label: 'Employees', value: run.payslips.length, icon: 'bi-people' },
            { label: 'Gross', value: EH.cur(run.totals.gross), icon: 'bi-cash-stack', tone: 'info' },
            { label: 'Deductions & tax', value: EH.cur(run.totals.deductions), icon: 'bi-dash-circle', tone: 'warning' },
            { label: 'Net pay', value: EH.cur(run.totals.net), icon: 'bi-wallet2', tone: 'success' }]));
        app.append(EH.card('Payslips', EH.simpleTable([
            { label: 'Employee', render: (r) => [h('div', { text: r.employeeName }), h('div', { class: 'tiny text-muted', text: `${r.employeeCode} · ${r.department || ''}` })] },
            { label: 'Basic', class: 'text-end', render: (r) => EH.money(r.basic) }, { label: 'Allowances', class: 'text-end', render: (r) => EH.money(r.allowances) },
            { label: 'Paid days', class: 'text-end', render: (r) => `${r.paidDays}/${r.workingDays}` },
            { label: 'Leave deduction', class: 'text-end', render: (r) => EH.money(r.leaveDeduction) }, { label: 'Deductions', class: 'text-end', render: (r) => EH.money(r.deductions) },
            { label: 'Tax', class: 'text-end', render: (r) => EH.money(r.tax) }, { label: 'Gross', class: 'text-end', render: (r) => EH.money(r.gross) },
            { label: 'Net', class: 'text-end fw-semibold', render: (r) => EH.money(r.net) }], run.payslips)));
    });

    // ================================================================= reviews
    EH.page('reviews', (app) => {
        const manage = EH.can('hr.performance.manage');
        const f = EH.filterBar([{ name: 'employee', type: 'select', placeholder: 'All employees', options: EH.lookupOptions('employees') },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['draft', 'submitted', 'acknowledged'] }]);
        const box = h('div');
        app.append(EH.header('Performance reviews', 'Ratings 1–5 per review period. Employees acknowledge submitted reviews in their workspace.',
            EH.btn('New review', { icon: 'bi-plus-lg', perm: 'hr.performance.manage', onclick: () => edit(null) })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/hr/reviews', filters: f, sort: 'end', columns: [
            { label: 'Employee', render: (r) => r.employee ? `${r.employee.code} ${r.employee.name}` : '—' },
            { label: 'Period', sort: 'end', render: (r) => `${fmt.date(r.period.start)} – ${fmt.date(r.period.end)}` },
            { label: 'Rating', sort: 'rating', render: (r) => h('span', { class: 'text-warning', title: `${r.rating} of 5`, text: '★'.repeat(r.rating) + '☆'.repeat(5 - r.rating) }) },
            { label: 'Reviewer', key: 'reviewer' }, { label: 'Status', render: (r) => EH.status(r.status) },
            { label: '', class: 'text-end', render: (r) => h('button', { class: 'btn btn-sm btn-light', text: manage && r.status === 'draft' ? 'Edit' : 'View', onclick: () => manage && r.status === 'draft' ? edit(r) : view(r) }) }] });
        function view(r) {
            EH.modal({ title: `Review — ${r.employee?.name || ''}`, body: EH.dl([['Period', `${fmt.date(r.period.start)} – ${fmt.date(r.period.end)}`], ['Rating', `${r.rating} / 5`],
                ['Goals', r.goals], ['Strengths', r.strengths], ['To improve', r.improvements], ['Comments', r.comments], ['Status', EH.label(r.status)]]) });
        }
        async function edit(r) {
            const v = r ? { employee_id: r.employeeId, period_start: r.period.start.slice(0, 10), period_end: r.period.end.slice(0, 10), rating: r.rating, goals: r.goals,
                strengths: r.strengths, improvements: r.improvements, comments: r.comments } : { rating: 3 };
            if (await EH.modalForm({ title: r ? 'Edit review' : 'New review', size: 'lg', values: v, fields: [
                { name: 'employee_id', label: 'Employee', type: 'select', required: true, options: EH.lookupOptions('employees'), col: 'col-md-6' },
                { name: 'rating', label: 'Rating (1–5)', type: 'number', min: 1, max: 5, required: true, col: 'col-md-6' },
                { name: 'period_start', label: 'Period from', type: 'date', required: true, col: 'col-md-6' }, { name: 'period_end', label: 'Period to', type: 'date', required: true, col: 'col-md-6' },
                { name: 'goals', label: 'Goals', type: 'textarea', rows: 2 }, { name: 'strengths', label: 'Strengths', type: 'textarea', rows: 2 },
                { name: 'improvements', label: 'Areas to improve', type: 'textarea', rows: 2 }, { name: 'comments', label: 'Comments', type: 'textarea', rows: 2 },
                { name: 'submit', label: 'Submit to the employee now (otherwise saved as a draft)', type: 'switch' }],
                submit: (b) => r ? EH.put('/api/hr/reviews/' + r.id, b) : EH.post('/api/hr/reviews', b) })) t.reload();
        }
    });
})();
