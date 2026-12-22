/* Phase 10 — procurement: suppliers, purchase requests (with segregation of duties), purchase orders,
   goods receipts (partial), supplier invoices (3-way: ordered / received / invoiced) and payments */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const METHODS = [['bank_transfer', 'Bank transfer'], ['cash', 'Cash'], ['cheque', 'Cheque'], ['card', 'Card']];
    const productOptions = EH.lookupOptions('products', (p) => `${p.sku} — ${p.name}`);

    // ================================================================ suppliers
    EH.page('suppliers', (app) => {
        const manage = EH.can('procurement.manage');
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Name, code, e-mail, contact' },
            { name: 'active', type: 'select', placeholder: 'Active & inactive', options: [['1', 'Active'], ['0', 'Inactive']] }]);
        const box = h('div');
        app.append(EH.header('Suppliers', 'Payment terms set the due date of supplier invoices.',
            EH.btn('New supplier', { icon: 'bi-plus-lg', perm: 'procurement.manage', onclick: () => edit(null) })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/procurement/suppliers', filters: f, sort: 'name', dir: 'asc', columns: [
            { label: 'Code', sort: 'code', render: (r) => h('code', { text: r.code }) },
            { label: 'Supplier', sort: 'name', render: (r) => [h('div', { class: 'fw-semibold', text: r.name }), h('div', { class: 'small text-muted', text: [r.contactPerson, r.email, r.phone].filter(Boolean).join(' · ') })] },
            { label: 'City', render: (r) => r.address?.city },
            { label: 'Terms', class: 'text-end', render: (r) => `${r.paymentTermsDays} days` },
            { label: 'Payable', class: 'text-end', render: (r) => EH.money(r.payable) },
            { label: 'Status', render: (r) => EH.status(r.isActive ? 'active' : 'inactive') },
            manage ? { label: '', class: 'text-end text-nowrap', render: (r) => [h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => edit(r) }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', onclick: async (e) => {
                    if (await EH.run(e.currentTarget, 'DELETE', '/api/procurement/suppliers/' + r.id, {}, `Delete ${r.name}? A supplier with orders is deactivated instead.`)) { EH.forget('suppliers'); t.reload(); } } })] } : null].filter(Boolean) });
        async function edit(s) {
            if (await EH.modalForm({ title: s ? `Edit ${s.name}` : 'New supplier', size: 'lg',
                values: s ? { code: s.code, name: s.name, contact_person: s.contactPerson, email: s.email, phone: s.phone, address_line: s.address?.line, city: s.address?.city,
                              country: s.address?.country, tax_number: s.taxNumber, payment_terms_days: s.paymentTermsDays, is_active: s.isActive } : { payment_terms_days: 30, is_active: true, country: 'Pakistan' },
                fields: [{ name: 'code', label: 'Code', col: 'col-md-3', placeholder: 'auto (S-001)' }, { name: 'name', label: 'Name', required: true, col: 'col-md-9' },
                    { name: 'contact_person', label: 'Contact person', col: 'col-md-4' }, { name: 'email', label: 'E-mail', type: 'email', col: 'col-md-4' }, { name: 'phone', label: 'Phone', col: 'col-md-4' },
                    { name: 'address_line', label: 'Address', col: 'col-md-6' }, { name: 'city', label: 'City', col: 'col-md-3' }, { name: 'country', label: 'Country', col: 'col-md-3' },
                    { name: 'tax_number', label: 'Tax number', col: 'col-md-6' }, { name: 'payment_terms_days', label: 'Payment terms (days)', type: 'number', min: 0, max: 365, required: true, col: 'col-md-6' },
                    { name: 'is_active', label: 'Active', type: 'switch' }],
                submit: (b) => s ? EH.put('/api/procurement/suppliers/' + s.id, b) : EH.post('/api/procurement/suppliers', b) })) { EH.forget('suppliers'); t.reload(); }
        }
    });

    // ========================================================= purchase requests
    EH.page('requests', (app, ctx) => {
        const approver = EH.can('procurement.approve');
        const buyer = EH.can('procurement.manage');
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Number or justification' },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['draft', 'submitted', 'approved', 'rejected', 'ordered', 'cancelled'] }]);
        const box = h('div');
        app.append(EH.header('Purchase requests', 'Anyone with the request permission can ask for goods; another person approves (segregation of duties); a buyer turns it into a purchase order.',
            EH.btn('New request', { icon: 'bi-plus-lg', perm: 'procurement.request', onclick: async () => {
                const lines = EH.lines({ name: 'items', columns: [{ key: 'product_id', label: 'Product', type: 'select', options: productOptions },
                    { key: 'qty', label: 'Quantity', type: 'number', min: 1, width: '140px' }] });
                if (await EH.modalForm({ title: 'New purchase request', size: 'lg', values: { submit: true }, fields: [
                    { name: 'department_id', label: 'Department', type: 'select', options: EH.lookupOptions('departments'), col: 'col-md-6' },
                    { name: 'required_by', label: 'Required by', type: 'date', col: 'col-md-6', min: EH.today() },
                    { name: 'justification', label: 'Justification', type: 'textarea', required: true, rows: 2 },
                    { type: 'custom', name: 'items', label: 'Items', render: () => lines },
                    { name: 'submit', label: 'Submit for approval now', type: 'switch' }], submit: (b) => EH.post('/api/procurement/requests', b) })) t.reload();
            } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/procurement/requests', filters: f, sort: 'date', columns: [
            { label: 'Number', sort: 'number', key: 'number' }, { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) },
            { label: 'Requested by', render: (r) => [h('div', { text: r.requester }), h('div', { class: 'tiny text-muted', text: r.department || '' })] },
            { label: 'Items', render: (r) => h('span', { class: 'small', text: r.items.map((i) => `${i.sku} × ${i.qty}`).join(', ') }) },
            { label: 'Estimate', class: 'text-end', render: (r) => EH.money(r.estimate) },
            { label: 'Required by', render: (r) => fmt.date(r.requiredBy) },
            { label: 'Status', render: (r) => [EH.status(r.status), r.review?.comment ? h('div', { class: 'tiny text-muted', text: r.review.comment }) : null] },
            { label: '', class: 'text-end text-nowrap', render: (r) => {
                const mine = r.requestedBy === ctx.userId;
                return [
                    r.status === 'draft' && mine ? h('button', { class: 'btn btn-sm btn-primary me-1', text: 'Submit', onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/procurement/requests/${r.id}/submit`, {})) t.reload(); } }) : null,
                    r.status === 'submitted' && approver && !mine ? h('button', { class: 'btn btn-sm btn-success me-1', text: 'Approve', onclick: async (e) => { if (await EH.run(e.currentTarget, 'POST', `/api/procurement/requests/${r.id}/approve`, {})) t.reload(); } }) : null,
                    r.status === 'submitted' && approver && !mine ? h('button', { class: 'btn btn-sm btn-outline-danger me-1', text: 'Reject', onclick: async () => {
                        const c = await EH.prompt(`Reject ${r.number}?`, { title: 'Reject request', okText: 'Reject', okClass: 'btn-danger', label: 'Comment' });
                        if (c !== null && await EH.action(null, 'POST', `/api/procurement/requests/${r.id}/reject`, { comment: c })) t.reload(); } }) : null,
                    r.status === 'submitted' && mine ? h('span', { class: 'tiny text-muted me-1', text: 'awaiting another approver' }) : null,
                    r.status === 'approved' && buyer ? h('button', { class: 'btn btn-sm btn-primary', text: 'Create PO', onclick: async () => {
                        const res = await poEditor(null, r); if (res) EH.go('/procurement/orders/' + res.data.id); } }) : null];
            } }] });
    });

    // ========================================================== purchase orders
    async function poEditor(po, pr) {
        const products = await EH.lookup('products');
        const byId = Object.fromEntries(products.map((p) => [p.id, p]));
        const rate = po ? EH.num(po.taxRate) : EH.ctx.salesTaxRate;
        const rows = po ? po.items.map((i) => ({ product_id: i.productId, qty: i.qtyOrdered, unit_cost: i.unitCost }))
            : pr ? pr.items.map((i) => ({ product_id: i.productId, qty: i.qty, unit_cost: Number(i.estUnitCost || byId[i.productId]?.avgCost || 0).toFixed(2) })) : [];
        const lines = EH.lines({ name: 'items', rows, columns: [
            { key: 'product_id', label: 'Product', type: 'select', options: () => products.map((p) => [p.id, `${p.sku} — ${p.name}`]),
              onSelect: (v, tr) => { const c = tr.querySelector('[name$=".unit_cost"]'); if (c && !c.value && byId[v]) c.value = Number(byId[v].avgCost).toFixed(2); } },
            { key: 'qty', label: 'Quantity', type: 'number', min: 1, width: '120px' },
            { key: 'unit_cost', label: 'Unit cost', type: 'number', min: 0, step: '0.01', width: '150px' }],
            totals: (rs) => { const sub = rs.reduce((a, r) => a + Math.round(EH.num(r.qty) * EH.num(r.unit_cost) * 100), 0); const tax = Math.round(sub * rate / 100);
                return h('div', { class: 'text-end small' }, `Subtotal ${EH.money(sub / 100)} · Input tax ${rate}% ${EH.money(tax / 100)} · `, h('strong', { text: 'Total ' + EH.cur((sub + tax) / 100) })); } });
        return EH.modalForm({ title: po ? `Edit ${po.number}` : (pr ? `Purchase order from ${pr.number}` : 'New purchase order'), size: 'xl',
            values: po ? { supplier_id: po.supplier.id, warehouse_id: po.warehouseId, order_date: po.orderDate.slice(0, 10), expected_date: (po.expectedDate || '').slice(0, 10), notes: po.notes }
                : { order_date: EH.today(), purchase_request_id: pr?.id },
            fields: [{ name: 'supplier_id', label: 'Supplier', type: 'select', required: true, options: EH.lookupOptions('suppliers'), col: 'col-md-6' },
                { name: 'warehouse_id', label: 'Deliver to', type: 'select', required: true, options: EH.lookupOptions('warehouses'), col: 'col-md-6' },
                { name: 'order_date', label: 'Order date', type: 'date', required: true, col: 'col-md-6' }, { name: 'expected_date', label: 'Expected delivery', type: 'date', col: 'col-md-6' },
                pr ? { name: 'purchase_request_id', type: 'hidden' } : null,
                { type: 'custom', name: 'items', label: 'Lines', render: () => lines }, { name: 'notes', label: 'Notes', type: 'textarea', rows: 2 }],
            submit: (b) => po ? EH.put('/api/procurement/orders/' + po.id, b) : EH.post('/api/procurement/orders', b) });
    }

    EH.page('pos', (app) => {
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'PO number or supplier' },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['draft', 'approved', 'partially_received', 'received', 'cancelled'] },
            { name: 'supplier', type: 'select', placeholder: 'All suppliers', options: EH.lookupOptions('suppliers') }]);
        const box = h('div');
        app.append(EH.header('Purchase orders', 'Draft → approved → received (in one or more goods receipts) → invoiced → paid.',
            EH.btn('New PO', { icon: 'bi-plus-lg', perm: 'procurement.manage', onclick: async () => { const r = await poEditor(null); if (r) EH.go('/procurement/orders/' + r.data.id); } })),
            h('div', { class: 'card' }, f, box));
        EH.table(box, { url: '/api/procurement/orders', filters: f, sort: 'date', columns: [
            { label: 'PO', sort: 'number', render: (r) => EH.link(r.number, '/procurement/orders/' + r.id) },
            { label: 'Date', sort: 'date', render: (r) => fmt.date(r.orderDate) }, { label: 'Supplier', render: (r) => r.supplier.name },
            { label: 'Warehouse', key: 'warehouse' }, { label: 'Expected', render: (r) => fmt.date(r.expectedDate) },
            { label: 'Total', sort: 'total', class: 'text-end', render: (r) => EH.money(r.totals.total) },
            { label: 'Received', render: (r) => h('div', { class: 'usage-bar', title: `${r.progress}%` }, h('div', { style: `width:${Math.min(100, r.progress)}%` })) },
            { label: 'Status', render: (r) => EH.status(r.status) }] });
    });

    EH.page('po', async (app, ctx) => {
        const d = (await EH.get('/api/procurement/orders/' + ctx.id)).data;
        const po = d.order;
        const open = po.items.filter((i) => i.qtyOrdered > i.qtyReceived);
        app.append(EH.header(`Purchase order ${po.number}`, `${po.supplier.name} · ${fmt.date(po.orderDate)} · deliver to ${d.warehouse?.name || ''}`,
            EH.btn('Orders', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/procurement/orders' }),
            EH.btn('Print', { cls: 'btn-light', icon: 'bi-printer', href: `/procurement/orders/${po.id}/print` }),
            po.status === 'draft' ? EH.btn('Edit', { cls: 'btn-light', icon: 'bi-pencil', perm: 'procurement.manage', onclick: async () => { if (await poEditor(po)) location.reload(); } }) : null,
            po.status === 'draft' ? EH.btn('Approve', { icon: 'bi-check2-circle', perm: 'procurement.approve', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'POST', `/api/procurement/orders/${po.id}/approve`, {}, `Approve ${po.number} for ${EH.cur(po.totals.total)}?`, 'Approve')) location.reload(); } }) : null,
            ['approved', 'partially_received'].includes(po.status) && open.length ? EH.btn('Receive goods', { cls: 'btn-success', icon: 'bi-box-arrow-in-down', perm: 'procurement.receive', onclick: () => receive() }) : null,
            EH.num(d.uninvoiced) > 0 ? EH.btn('Record supplier invoice', { cls: 'btn-light', icon: 'bi-file-earmark-plus', perm: 'procurement.payments', onclick: async () => {
                if (await EH.modalForm({ title: 'Supplier invoice', intro: `Goods received but not yet invoiced: ${EH.cur(d.uninvoiced)} before tax. The invoice moves it from GRNI to Accounts payable.`,
                    values: { date: EH.today() }, fields: [{ name: 'invoice_number', label: 'Supplier\'s invoice number', required: true, col: 'col-md-6' },
                        { name: 'date', label: 'Invoice date', type: 'date', required: true, col: 'col-md-6' }],
                    submit: (b) => EH.post(`/api/procurement/orders/${po.id}/invoice`, b) })) location.reload(); } }) : null,
            ['draft', 'approved'].includes(po.status) && !po.receipts.length ? EH.btn('Cancel', { cls: 'btn-outline-danger', icon: 'bi-x-circle', perm: 'procurement.manage', onclick: async () => {
                const reason = await EH.prompt(`Cancel ${po.number}?`, { title: 'Cancel purchase order', okText: 'Cancel PO', okClass: 'btn-danger' });
                if (reason !== null && await EH.action(null, 'POST', `/api/procurement/orders/${po.id}/cancel`, { reason })) location.reload(); } }) : null));

        async function receive() {
            const form = { lines: open.map((i) => ({ product_id: i.productId, qty: i.qtyOrdered - i.qtyReceived })) };
            if (await EH.modalForm({ title: `Goods receipt for ${po.number}`, size: 'lg', intro: 'Enter the quantities that arrived. Stock and the moving-average cost are updated; Inventory is debited against GRNI.',
                values: { date: EH.today() }, fields: [
                    { name: 'date', label: 'Receipt date', type: 'date', required: true, col: 'col-md-4', max: EH.today() }, { name: 'notes', label: 'Notes', col: 'col-md-8' },
                    { type: 'custom', name: 'lines', label: 'Quantities received', render: () => {
                        const inputs = [];
                        const el = EH.simpleTable([{ label: 'Product', render: (i) => `${i.sku} — ${i.name}` }, { label: 'Ordered', class: 'text-end', key: 'qtyOrdered' },
                            { label: 'Received so far', class: 'text-end', key: 'qtyReceived' },
                            { label: 'Receive now', render: (i) => { const k = open.indexOf(i);
                                const inp = h('input', { type: 'number', min: 0, max: i.qtyOrdered - i.qtyReceived, class: 'form-control form-control-sm', style: 'max-width:120px',
                                    name: `lines.${k}.qty`, value: form.lines[k].qty, 'aria-label': 'Quantity received' });
                                inputs.push([i.productId, inp]); return inp; } }], open);
                        return { el, get: () => inputs.map(([pid, inp]) => ({ product_id: pid, qty: inp.value || 0 })) };
                    } }],
                submitText: 'Record receipt', submit: (b) => EH.post(`/api/procurement/orders/${po.id}/receive`, b) })) location.reload();
        }

        const money = (v) => EH.money(v);
        app.append(h('div', { class: 'row g-3' },
            h('div', { class: 'col-lg-8' },
                EH.card('Lines', EH.simpleTable([{ label: 'Product', render: (r) => [h('div', { text: r.name }), h('code', { class: 'tiny', text: r.sku })] },
                    { label: 'Ordered', class: 'text-end', key: 'qtyOrdered' }, { label: 'Received', class: 'text-end', render: (r) => h('span', { class: r.qtyReceived >= r.qtyOrdered ? 'text-success' : '', text: r.qtyReceived }) },
                    { label: 'Unit cost', class: 'text-end', render: (r) => money(r.unitCost) }, { label: 'Line total', class: 'text-end', render: (r) => money(r.lineTotal) }], po.items)),
                po.receipts.length ? EH.card('Goods receipts', EH.simpleTable([{ label: 'GRN', key: 'number' }, { label: 'Date', render: (r) => fmt.date(r.date) },
                    { label: 'Lines', render: (r) => r.lines.map((l) => `${po.items.find((i) => i.productId === l.productId)?.sku || ''} × ${l.qty}`).join(', ') }], po.receipts)) : null,
                d.invoices.length ? EH.card('Supplier invoices', EH.simpleTable([{ label: 'Invoice', key: 'invoiceNumber' }, { label: 'Date', render: (r) => fmt.date(r.date) },
                    { label: 'Due', render: (r) => fmt.date(r.dueDate) }, { label: 'Total', class: 'text-end', render: (r) => money(r.total) },
                    { label: 'Balance', class: 'text-end', render: (r) => money(r.balance) }], d.invoices), EH.btn('Payables', { cls: 'btn-light', size: 'sm', href: '/procurement/invoices' })) : null),
            h('div', { class: 'col-lg-4' },
                EH.card('Summary', h('div', { class: 'card-body' }, EH.dl([['Status', EH.status(po.status)], ['Subtotal', money(po.totals.subtotal)], [`Input tax (${po.taxRate}%)`, money(po.totals.tax)],
                    ['Total', h('strong', { text: EH.cur(po.totals.total) })], ['Expected', fmt.date(po.expectedDate)], ['Received, not invoiced', money(d.uninvoiced)], ['Approved', fmt.dateTime(po.approvedAt)]]))),
                EH.card('Supplier', h('div', { class: 'card-body' }, EH.dl([['Name', po.supplier.name], ['Contact', d.supplier?.contactPerson], ['E-mail', d.supplier?.email],
                    ['Phone', d.supplier?.phone], ['Terms', `${d.supplier?.paymentTermsDays ?? '?'} days`]]))),
                po.notes ? EH.card('Notes', h('div', { class: 'card-body small', text: po.notes })) : null)));
    });

    // ========================================================= supplier invoices
    EH.page('supplierInvoices', (app) => {
        const pay = EH.can('procurement.payments');
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Invoice number or supplier' },
            { name: 'status', type: 'select', placeholder: 'All', value: 'open', options: [['open', 'Open'], ['overdue', 'Overdue'], ['paid', 'Paid']] },
            { name: 'supplier', type: 'select', placeholder: 'All suppliers', options: EH.lookupOptions('suppliers') }]);
        const box = h('div');
        app.append(EH.header('Supplier invoices', 'Accounts payable: what you owe suppliers, by due date.'), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/procurement/invoices', filters: f, sort: 'due', dir: 'asc', columns: [
            { label: 'Invoice', render: (r) => [h('div', { class: 'fw-semibold', text: r.invoiceNumber }), r.poNumber ? EH.link(r.poNumber, '/procurement/orders/' + r.purchaseOrderId) : null] },
            { label: 'Supplier', render: (r) => r.supplier.name },
            { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) },
            { label: 'Due', sort: 'due', render: (r) => { const late = EH.num(r.balance) > 0 && new Date(r.dueDate.replace(' ', 'T')) < new Date();
                return h('span', { class: late ? 'text-danger' : '', text: fmt.date(r.dueDate) }); } },
            { label: 'Total', class: 'text-end', render: (r) => EH.money(r.total) }, { label: 'Paid', class: 'text-end', render: (r) => EH.money(r.amountPaid) },
            { label: 'Balance', sort: 'balance', class: 'text-end fw-semibold', render: (r) => EH.money(r.balance) },
            pay ? { label: '', class: 'text-end', render: (r) => EH.num(r.balance) > 0 ? h('button', { class: 'btn btn-sm btn-success', text: 'Pay', onclick: async () => {
                if (await EH.modalForm({ title: `Pay ${r.invoiceNumber}`, intro: `${r.supplier.name} · open balance ${EH.cur(r.balance)}`,
                    values: { amount: r.balance, method: 'bank_transfer', date: EH.today() },
                    fields: [{ name: 'amount', label: 'Amount', type: 'number', step: '0.01', required: true, col: 'col-md-6' },
                        { name: 'method', label: 'Method', type: 'select', required: true, options: METHODS, col: 'col-md-6' },
                        { name: 'date', label: 'Date', type: 'date', required: true, col: 'col-md-6', max: EH.today() }, { name: 'reference', label: 'Reference', col: 'col-md-6' }],
                    submitText: 'Pay', submit: (b) => EH.post(`/api/procurement/invoices/${r.id}/payments`, b) })) t.reload(); } }) : null } : null].filter(Boolean) });
    });
})();
