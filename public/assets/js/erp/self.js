/* Employee self-service ("My workspace"): check-in/out, own attendance, leave, payslips, reviews.
   Every call goes to /api/me/*, which only ever reads the signed-in user's linked employee record. */
(function () {
    'use strict';
    const { h, fmt } = EH;

    EH.page('me', async (app, ctx) => {
        let s;
        try { s = (await EH.get('/api/me/summary')).data; } catch (e) {
            app.append(EH.header('My workspace'), EH.card(null, EH.empty(e.status === 404 || e.status === 409 ? 'Your user account is not linked to an employee record. Ask HR to link it.' : e.message, 'bi-person-x')));
            return;
        }
        const today = s.today;
        const clock = h('div', { class: 'd-flex gap-2 align-items-center flex-wrap' },
            today ? h('span', { class: 'small text-muted' }, `Today: in ${today.checkIn || '—'}`, today.checkOut ? ` · out ${today.checkOut}` : '', ' ', EH.status(today.status)) : h('span', { class: 'small text-muted', text: 'Not checked in today.' }),
            !today ? EH.btn('Check in', { icon: 'bi-box-arrow-in-right', cls: 'btn-success', onclick: async (e) => { if (await EH.action(e.currentTarget, 'POST', '/api/me/attendance/check-in', {})) location.reload(); } }) : null,
            today && today.checkIn && !today.checkOut ? EH.btn('Check out', { icon: 'bi-box-arrow-right', cls: 'btn-outline-primary', onclick: async (e) => { if (await EH.action(e.currentTarget, 'POST', '/api/me/attendance/check-out', {})) location.reload(); } }) : null);

        app.append(EH.header(`Hello, ${s.employee.name.split(' ')[0]}`, `${s.employee.code} · ${s.employee.designation || ''} · joined ${fmt.date(s.employee.hireDate)}`, clock));
        app.append(EH.stats(s.leave.filter((l) => l.isPaid).slice(0, 3).map((l, i) => ({ label: l.name + ' available', value: `${l.available ?? '—'} / ${l.allocated}`,
            icon: 'bi-calendar2-check', tone: ['primary', 'success', 'info'][i] })).concat([{ label: 'Pending requests', value: s.pendingLeave, icon: 'bi-hourglass-split', tone: 'warning' }])));

        app.append(EH.tabs([
            { id: 'leave', label: 'My leave', render: (p) => {
                const box = h('div');
                p.append(h('div', { class: 'card' }, h('div', { class: 'p-3 border-bottom' }, EH.btn('Apply for leave', { icon: 'bi-plus-lg', onclick: async () => {
                    if (await EH.modalForm({ title: 'Apply for leave', fields: [
                        { name: 'leave_type_id', label: 'Leave type', type: 'select', required: true, options: ctx.leaveTypes.map((l) => [l.id, l.name + (l.isPaid ? '' : ' (unpaid)')]) },
                        { name: 'start_date', label: 'From', type: 'date', required: true, col: 'col-6' }, { name: 'end_date', label: 'To', type: 'date', required: true, col: 'col-6' },
                        { name: 'reason', label: 'Reason', type: 'textarea', required: true }], submit: (b) => EH.post('/api/me/leave', b) })) location.reload();
                } })), box));
                const t = EH.table(box, { url: '/api/me/leave', sort: 'start', empty: 'No leave requests yet.', columns: [
                    { label: 'Type', key: 'leaveTypeName' }, { label: 'From', sort: 'start', render: (r) => fmt.date(r.startDate) }, { label: 'To', render: (r) => fmt.date(r.endDate) },
                    { label: 'Days', class: 'text-end', key: 'days' }, { label: 'Reason', key: 'reason' },
                    { label: 'Status', render: (r) => [EH.status(r.status), r.review?.comment ? h('div', { class: 'tiny text-muted', text: r.review.comment }) : null] },
                    { label: '', class: 'text-end', render: (r) => r.status === 'pending' ? h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Cancel',
                        onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/me/leave/${r.id}/cancel`, {}, 'Cancel this leave request?')) t.reload(); } }) : null }] });
            } },
            { id: 'attendance', label: 'My attendance', render: (p) => { const box = h('div'); p.append(h('div', { class: 'card' }, box));
                EH.table(box, { url: '/api/me/attendance', sort: 'date', empty: 'No attendance recorded.', columns: [
                    { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) }, { label: 'Status', render: (r) => EH.status(r.status) },
                    { label: 'In', render: (r) => r.checkIn || '—' }, { label: 'Out', render: (r) => r.checkOut || '—' },
                    { label: 'Worked', class: 'text-end', render: (r) => r.workedMinutes ? `${Math.floor(r.workedMinutes / 60)} h ${r.workedMinutes % 60} m` : '—' }] }); } },
            { id: 'payslips', label: 'Payslips', render: (p) => { const box = h('div'); p.append(h('div', { class: 'card' }, box));
                EH.table(box, { url: '/api/me/payslips', empty: 'No payslips yet. They appear once a payroll has been paid.', columns: [
                    { label: 'Month', render: (r) => EH.month(r.period.year, r.period.month) }, { label: 'Gross', class: 'text-end', render: (r) => EH.money(r.slip.gross) },
                    { label: 'Tax', class: 'text-end', render: (r) => EH.money(r.slip.tax) }, { label: 'Net pay', class: 'text-end fw-semibold', render: (r) => EH.cur(r.slip.net) },
                    { label: 'Paid', render: (r) => fmt.date(r.paidAt) },
                    { label: '', class: 'text-end', render: (r) => h('button', { class: 'btn btn-sm btn-light', text: 'View', onclick: () => payslip(r) }) }] }); } },
            { id: 'reviews', label: 'Reviews', render: (p) => { const box = h('div'); p.append(h('div', { class: 'card' }, box));
                const t = EH.table(box, { url: '/api/me/reviews', empty: 'No reviews yet.', columns: [
                    { label: 'Period', render: (r) => `${fmt.date(r.period.start)} – ${fmt.date(r.period.end)}` },
                    { label: 'Rating', render: (r) => h('span', { class: 'text-warning', text: '★'.repeat(r.rating) + '☆'.repeat(5 - r.rating) }) },
                    { label: 'Reviewer', key: 'reviewer' }, { label: 'Status', render: (r) => EH.status(r.status) },
                    { label: '', class: 'text-end text-nowrap', render: (r) => [
                        h('button', { class: 'btn btn-sm btn-light me-1', text: 'Read', onclick: () => EH.modal({ title: 'Performance review', body: EH.dl([
                            ['Rating', `${r.rating} / 5`], ['Goals', r.goals], ['Strengths', r.strengths], ['To improve', r.improvements], ['Comments', r.comments]]) }) }),
                        r.status === 'submitted' ? h('button', { class: 'btn btn-sm btn-primary', text: 'Acknowledge',
                            onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/me/reviews/${r.id}/acknowledge`, {})) t.reload(); } }) : null] }] }); } },
        ]));

        function payslip(r) {
            const x = r.slip;
            EH.modal({ title: `Payslip — ${EH.month(r.period.year, r.period.month)}`, body: [
                EH.dl([['Employee', `${x.employeeName} (${x.employeeCode})`], ['Department', x.department], ['Paid days', `${x.paidDays} of ${x.workingDays}`]]),
                h('hr'), EH.simpleTable([{ label: 'Item', key: 'k' }, { label: 'Amount', class: 'text-end', key: 'v' }], [
                    { k: 'Basic salary', v: EH.money(x.basic) }, { k: 'Allowances', v: EH.money(x.allowances) }, { k: 'Gross', v: EH.money(x.gross) },
                    { k: `Unpaid leave (${x.unpaidLeaveDays} days)`, v: '− ' + EH.money(x.leaveDeduction) }, { k: 'Fixed deductions', v: '− ' + EH.money(x.deductions) },
                    { k: 'Income tax withheld', v: '− ' + EH.money(x.tax) }, { k: 'Net pay', v: EH.cur(x.net) }])] });
        }
    });
})();
