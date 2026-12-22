/* Phase 9 — sales: customers, sales orders (draft → confirmed → delivered | cancelled), invoices, payments, receivables ageing */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const METHODS = [['bank_transfer', 'Bank transfer'], ['cash', 'Cash'], ['cheque', 'Cheque'], ['card', 'Card']];

    // ================================================================ customers
    function customerForm(c) {
        return EH.modalForm({ title: c ? `Edit ${c.name}` : 'New customer', size: 'lg',
            values: c ? { code: c.code, name: c.name, email: c.email, phone: c.phone, address_line: c.address?.line, city: c.address?.city, country: c.address?.country,
                          tax_number: c.taxNumber, credit_limit: c.creditLimit, is_active: c.isActive } : { is_active: true, country: 'Pakistan', credit_limit: '0' },
            fields: [{ name: 'code', label: 'Code', col: 'col-md-3', placeholder: 'auto (C-0001)' }, { name: 'name', label: 'Name', required: true, col: 'col-md-9' },
                { name: 'email', label: 'E-mail', type: 'email', col: 'col-md-6' }, { name: 'phone', label: 'Phone', col: 'col-md-6' },
                { name: 'address_line', label: 'Address', col: 'col-md-6' }, { name: 'city', label: 'City', col: 'col-md-3' }, { name: 'country', label: 'Country', col: 'col-md-3' },
                { name: 'tax_number', label: 'Tax number', col: 'col-md-6' },
                { name: 'credit_limit', label: 'Credit limit', type: 'number', step: '0.01', min: 0, col: 'col-md-6', help: '0 = no credit limit check' },
                { name: 'is_active', label: 'Active', type: 'switch' }],
            submit: (b) => c ? EH.put('/api/sales/customers/' + c.id, b) : EH.post('/api/sales/customers', b) });
    }

    EH.page('customers', (app) => {
        const manage = EH.can('sales.manage');
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Name, code, e-mail, phone' }, { name: 'city', type: 'text', placeholder: 'City' },
            { name: 'active', type: 'select', placeholder: 'Active & inactive', options: [['1', 'Active'], ['0', 'Inactive']] }]);
        const box = h('div');
        app.append(EH.header('Customers', 'Open balance and order count are computed live with $lookup on the orders.',
            EH.btn('New customer', { icon: 'bi-plus-lg', perm: 'sales.manage', onclick: async () => { if (await customerForm(null)) { EH.forget('customers'); t.reload(); } } })),
            h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/sales/customers', filters: f, sort: 'name', dir: 'asc', columns: [
            { label: 'Code', sort: 'code', render: (r) => h('code', { text: r.code }) },
            { label: 'Customer', sort: 'name', render: (r) => [h('a', { href: '#', class: 'fw-semibold', text: r.name, onclick: (e) => { e.preventDefault(); detail(r.id); } }),
                h('div', { class: 'small text-muted', text: [r.address?.city, r.email].filter(Boolean).join(' · ') })] },
            { label: 'Credit limit', sort: 'limit', class: 'text-end', render: (r) => EH.num(r.creditLimit) ? EH.money(r.creditLimit) : 'none' },
            { label: 'Orders', class: 'text-end', key: 'orders' },
            { label: 'Open balance', class: 'text-end', render: (r) => h('span', { class: EH.num(r.balance) > 0 ? 'fw-semibold' : 'text-muted', text: EH.money(r.balance) }) },
            { label: 'Last order', render: (r) => fmt.date(r.lastOrder) },
            { label: 'Status', render: (r) => EH.status(r.isActive ? 'active' : 'inactive') },
            manage ? { label: '', class: 'text-end text-nowrap', render: (r) => [h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: async () => { if (await customerForm(r)) t.reload(); } }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', onclick: async (e) => {
                    if (await EH.run(e.currentTarget, 'DELETE', '/api/sales/customers/' + r.id, {}, `Delete ${r.name}? A customer with orders is deactivated instead.`)) { EH.forget('customers'); t.reload(); } } })] } : null].filter(Boolean) });

        async function detail(id) {
            const d = (await EH.get('/api/sales/customers/' + id)).data;
            const c = d.customer;
            EH.modal({ title: c.name, size: 'lg', body: [
                EH.dl([['Code', c.code], ['E-mail', c.email], ['Phone', c.phone], ['Address', [c.address?.line, c.address?.city, c.address?.country].filter(Boolean).join(', ')],
                    ['Tax number', c.taxNumber], ['Credit limit', EH.num(c.creditLimit) ? EH.cur(c.creditLimit) : 'none'], ['Outstanding', EH.cur(d.outstanding)]]),
                h('h6', { class: 'mt-3', text: 'Latest orders' }),
                EH.simpleTable([{ label: 'Order', render: (o) => EH.link(o.number, '/sales/orders/' + o.id) }, { label: 'Date', render: (o) => fmt.date(o.orderDate) },
                    { label: 'Total', class: 'text-end', render: (o) => EH.money(o.totals.total) }, { label: 'Invoice', render: (o) => o.invoice?.number || '—' },
                    { label: 'Balance', class: 'text-end', render: (o) => o.invoice ? EH.money(o.invoice.balance) : '—' }, { label: 'Status', render: (o) => EH.status(o.status) }], d.orders, 'No orders yet.')] });
        }
    });

    // =================================================================== orders
    async function orderEditor(order) {
        const products = await EH.lookup('products');
        const byId = Object.fromEntries(products.map((p) => [p.id, p]));
        const rate = order ? EH.num(order.taxRate) : EH.ctx.salesTaxRate;
        let warehouse = order ? order.warehouseId : '';
        const stockIn = (p) => p ? (warehouse ? (p.stock.find((s) => s.warehouseId === warehouse)?.qty ?? 0) : p.totalQty) : '';
        const lines = EH.lines({ name: 'items', rows: order ? order.items.map((i) => ({ product_id: i.productId, qty: i.qty, discount_pct: i.discountPct })) : [],
            columns: [
                { key: 'product_id', label: 'Product', type: 'select', options: () => products.map((p) => [p.id, `${p.sku} — ${p.name}`]),
                  onSelect: (v, tr) => { const p = byId[v]; tr.querySelector('[data-key=price]').textContent = p ? EH.money(p.salePrice) : '';
                      tr.querySelector('[data-key=stock]').textContent = p ? `${stockIn(p)} ${p.unit}` : ''; } },
                { key: 'price', label: 'Unit price', type: 'static', width: '120px' },
                { key: 'stock', label: 'In stock', type: 'static', width: '110px' },
                { key: 'qty', label: 'Quantity', type: 'number', min: 1, width: '110px' },
                { key: 'discount_pct', label: 'Discount %', type: 'number', min: 0, step: '0.01', width: '110px', value: '0' }],
            totals: (rows) => {
                let sub = 0;
                rows.forEach((r) => { const p = byId[r.product_id]; if (p) sub += Math.round(EH.num(r.qty) * EH.num(p.salePrice) * 100 * (100 - EH.num(r.discount_pct)) / 100); });
                const tax = Math.round(sub * rate / 100);
                return h('div', { class: 'text-end small' }, `Subtotal ${EH.money(sub / 100)} · Sales tax ${rate}% ${EH.money(tax / 100)} · `, h('strong', { text: 'Total ' + EH.cur((sub + tax) / 100) }));
            } });
        const canConfirm = EH.can('sales.confirm');
        return EH.modalForm({ title: order ? `Edit draft ${order.number}` : 'New sales order', size: 'xl',
            intro: 'Prices are taken from the product at the time of the order (snapshot). Confirming issues stock, posts the journal and creates the invoice.',
            values: order ? { customer_id: order.customer.id, warehouse_id: order.warehouseId, order_date: order.orderDate.slice(0, 10), notes: order.notes } : { order_date: EH.today() },
            fields: [
                { name: 'customer_id', label: 'Customer', type: 'select', required: true, options: EH.lookupOptions('customers'), col: 'col-md-5' },
                { name: 'warehouse_id', label: 'Ship from warehouse', type: 'select', required: true, options: EH.lookupOptions('warehouses'), col: 'col-md-4',
                  onchange: (v) => { warehouse = v; lines.tbody.querySelectorAll('tr').forEach((tr) => { const s = tr.querySelector('select'); if (s && s.value) s.dispatchEvent(new Event('change')); }); } },
                { name: 'order_date', label: 'Order date', type: 'date', required: true, col: 'col-md-3', max: EH.today() },
                { type: 'custom', name: 'items', label: 'Lines', render: () => lines },
                { name: 'notes', label: 'Notes', type: 'textarea', rows: 2 },
                !order && canConfirm ? { name: 'confirm', label: 'Confirm immediately and issue the invoice', type: 'switch' } : null],
            submit: (b) => { b.items = b.items.map((r) => ({ product_id: r.product_id, qty: r.qty, discount_pct: r.discount_pct || 0 })); return order ? EH.put('/api/sales/orders/' + order.id, b) : EH.post('/api/sales/orders', b); } });
    }

    EH.page('orders', (app) => {
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Order, invoice or customer' },
            { name: 'status', type: 'select', placeholder: 'Any status', options: ['draft', 'confirmed', 'delivered', 'cancelled'] },
            { name: 'customer', type: 'select', placeholder: 'All customers', options: EH.lookupOptions('customers') },
            { name: 'from', type: 'date', label: 'From' }, { name: 'to', type: 'date', label: 'To' }]);
        const box = h('div');
        app.append(EH.header('Sales orders', 'Draft → confirmed (stock issued, invoice issued) → delivered. Cancelling a confirmed order reverses everything.',
            EH.btn('New order', { icon: 'bi-plus-lg', perm: 'sales.manage', onclick: async () => { const r = await orderEditor(null); if (r) EH.go('/sales/orders/' + r.data.id); } })),
            h('div', { class: 'card' }, f, box));
        EH.table(box, { url: '/api/sales/orders', filters: f, sort: 'date', columns: [
            { label: 'Order', sort: 'number', render: (r) => EH.link(r.number, '/sales/orders/' + r.id) },
            { label: 'Date', sort: 'date', render: (r) => fmt.date(r.orderDate) },
            { label: 'Customer', render: (r) => r.customer.name },
            { label: 'Lines', class: 'text-end', key: 'lines' },
            { label: 'Total', sort: 'total', class: 'text-end', render: (r) => EH.money(r.totals.total) },
            { label: 'Invoice', render: (r) => r.invoice?.number ? [h('div', { text: r.invoice.number }), h('div', { class: 'tiny text-muted', text: EH.num(r.invoice.balance) > 0 ? 'due ' + EH.money(r.invoice.balance) : r.invoice.status === 'void' ? 'void' : 'paid' })] : '—' },
            { label: 'Status', sort: 'status', render: (r) => EH.status(r.status) }] });
    });

    function paymentForm(id, balance, url) {
        return EH.modalForm({ title: 'Record payment', intro: `Open balance ${EH.cur(balance)}.`, values: { amount: balance, method: 'bank_transfer', date: EH.today() },
            fields: [{ name: 'amount', label: 'Amount', type: 'number', step: '0.01', min: '0.01', required: true, col: 'col-md-6' },
                { name: 'method', label: 'Method', type: 'select', required: true, options: METHODS, col: 'col-md-6' },
                { name: 'date', label: 'Date', type: 'date', required: true, col: 'col-md-6', max: EH.today() }, { name: 'reference', label: 'Reference', col: 'col-md-6' }],
            submitText: 'Record payment', submit: (b) => EH.post(url || `/api/sales/orders/${id}/payments`, b) });
    }

    EH.page('order', async (app, ctx) => {
        const d = (await EH.get('/api/sales/orders/' + ctx.id)).data;
        const o = d.order;
        const inv = o.invoice;
        const balance = inv ? EH.num(inv.balance) : 0;
        app.append(EH.header(`Sales order ${o.number}`, `${o.customer.name} · ${fmt.date(o.orderDate)} · from ${d.warehouse?.name || ''}`,
            EH.btn('Orders', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/sales/orders' }),
            inv ? EH.btn('Print invoice', { cls: 'btn-light', icon: 'bi-printer', href: `/sales/orders/${o.id}/print` }) : null,
            o.status === 'draft' ? EH.btn('Edit', { cls: 'btn-light', icon: 'bi-pencil', perm: 'sales.manage', onclick: async () => { if (await orderEditor(o)) location.reload(); } }) : null,
            o.status === 'draft' ? EH.btn('Delete', { cls: 'btn-outline-danger', icon: 'bi-trash', perm: 'sales.manage', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'DELETE', '/api/sales/orders/' + o.id, {}, 'Delete this draft?')) EH.go('/sales/orders'); } }) : null,
            o.status === 'draft' ? EH.btn('Confirm & invoice', { icon: 'bi-check2-circle', perm: 'sales.confirm', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'POST', `/api/sales/orders/${o.id}/confirm`, {}, 'Confirm the order? Stock is issued, the invoice is created and the sale is posted to the ledger.', 'Confirm')) location.reload(); } }) : null,
            o.status === 'confirmed' ? EH.btn('Mark delivered', { cls: 'btn-light', icon: 'bi-truck', perm: 'sales.manage', onclick: async (e) => {
                if (await EH.run(e.currentTarget, 'POST', `/api/sales/orders/${o.id}/deliver`, {})) location.reload(); } }) : null,
            inv && inv.status === 'issued' && balance > 0 ? EH.btn('Record payment', { cls: 'btn-success', icon: 'bi-cash', perm: 'sales.payments', onclick: async () => {
                if (await paymentForm(o.id, inv.balance)) location.reload(); } }) : null,
            ['draft', 'confirmed'].includes(o.status) ? EH.btn('Cancel order', { cls: 'btn-outline-danger', icon: 'bi-x-circle', perm: 'sales.manage', onclick: async () => {
                const reason = await EH.prompt(o.status === 'draft' ? 'Cancel this draft?' : 'Cancel the order? Stock is returned, the invoice is voided and the journal reversed. Orders with payments cannot be cancelled.',
                    { title: 'Cancel order', okText: 'Cancel order', okClass: 'btn-danger' });
                if (reason !== null && await EH.action(null, 'POST', `/api/sales/orders/${o.id}/cancel`, { reason })) location.reload(); } }) : null));

        const showCost = o.totals.cost !== undefined && o.status !== 'draft';
        app.append(h('div', { class: 'row g-3' },
            h('div', { class: 'col-lg-8' }, EH.card('Lines', EH.simpleTable([
                { label: 'Product', render: (r) => [h('div', { text: r.name }), h('code', { class: 'tiny', text: r.sku })] },
                { label: 'Qty', class: 'text-end', key: 'qty' }, { label: 'Unit price', class: 'text-end', render: (r) => EH.money(r.unitPrice) },
                { label: 'Disc. %', class: 'text-end', render: (r) => r.discountPct || '—' },
                showCost ? { label: 'Unit cost', class: 'text-end text-muted', render: (r) => r.unitCost ? EH.money(r.unitCost) : '—' } : null,
                { label: 'Line total', class: 'text-end', render: (r) => EH.money(r.lineTotal) }].filter(Boolean), o.items)),
                o.notes ? EH.card('Notes', h('div', { class: 'card-body small', text: o.notes })) : null,
                inv && inv.payments.length ? EH.card('Payments', EH.simpleTable([{ label: 'Receipt', key: 'number' }, { label: 'Date', render: (p) => fmt.date(p.date) },
                    { label: 'Method', render: (p) => EH.label(p.method) }, { label: 'Reference', key: 'reference' }, { label: 'Amount', class: 'text-end', render: (p) => EH.money(p.amount) }], inv.payments)) : null),
            h('div', { class: 'col-lg-4' },
                EH.card('Summary', h('div', { class: 'card-body' }, EH.dl([['Status', EH.status(o.status)], ['Subtotal', EH.money(o.totals.subtotal)], [`Sales tax (${o.taxRate}%)`, EH.money(o.totals.tax)],
                    ['Total', h('strong', { text: EH.cur(o.totals.total) })], showCost ? ['Cost of goods', EH.money(o.totals.cost)] : null,
                    showCost ? ['Gross margin', EH.money((EH.num(o.totals.subtotal) - EH.num(o.totals.cost)).toFixed(2))] : null,
                    ['Created by', d.createdByName], ['Confirmed by', d.confirmedByName]]))),
                inv ? EH.card('Invoice ' + inv.number, h('div', { class: 'card-body' }, EH.dl([['Status', EH.status(inv.status === 'issued' && balance === 0 ? 'paid' : inv.status)],
                    ['Date', fmt.date(inv.date)], ['Due', fmt.date(inv.dueDate)], ['Paid', EH.money(inv.amountPaid)], ['Balance', h('strong', { text: EH.cur(inv.balance) })]]))) : null,
                EH.card('Customer', h('div', { class: 'card-body' }, EH.dl([['Name', o.customer.name], ['Code', o.customer.code], ['E-mail', d.customer?.email], ['Phone', d.customer?.phone]]))))));
    });

    // ================================================================= invoices
    EH.page('invoices', async (app) => {
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Invoice, order or customer' },
            { name: 'status', type: 'select', placeholder: 'All invoices', value: 'open', options: [['open', 'Open'], ['overdue', 'Overdue'], ['paid', 'Paid'], ['void', 'Void']] },
            { name: 'customer', type: 'select', placeholder: 'All customers', options: EH.lookupOptions('customers') }]);
        const box = h('div');
        const ageing = h('div', { class: 'card-body' });
        app.append(EH.header('Invoices & receivables', 'Ageing is read from the vw_invoice_balances view (days past due).'),
            EH.card('Receivables ageing', ageing), h('div', { class: 'card' }, f, box));
        const pay = EH.can('sales.payments');
        const t = EH.table(box, { url: '/api/sales/invoices', filters: f, sort: 'due', dir: 'asc', columns: [
            { label: 'Invoice', render: (r) => [EH.link(r.invoice.number, '/sales/orders/' + r.id), h('div', { class: 'tiny text-muted', text: r.number })] },
            { label: 'Customer', render: (r) => r.customer.name },
            { label: 'Date', sort: 'date', render: (r) => fmt.date(r.invoice.date) },
            { label: 'Due', sort: 'due', render: (r) => [fmt.date(r.invoice.dueDate), r.daysOverdue > 0 ? h('div', { class: 'tiny text-danger', text: `${r.daysOverdue} days overdue` }) : null] },
            { label: 'Total', sort: 'total', class: 'text-end', render: (r) => EH.money(r.invoice.total) },
            { label: 'Paid', class: 'text-end', render: (r) => EH.money(r.invoice.amountPaid) },
            { label: 'Balance', sort: 'balance', class: 'text-end fw-semibold', render: (r) => EH.money(r.invoice.balance) },
            { label: '', class: 'text-end text-nowrap', render: (r) => [
                h('a', { class: 'btn btn-sm btn-light me-1', href: EH.url(`/sales/orders/${r.id}/print`), title: 'Print', 'aria-label': 'Print' }, h('i', { class: 'bi bi-printer' })),
                pay && r.invoice.status === 'issued' && EH.num(r.invoice.balance) > 0 ? h('button', { class: 'btn btn-sm btn-success', text: 'Pay',
                    onclick: async () => { if (await paymentForm(r.id, r.invoice.balance)) { t.reload(); loadAgeing(); } } }) : null] }] });

        async function loadAgeing() {
            const rows = (await EH.get('/api/sales/ageing')).data;
            const labels = { current: 'Not yet due', '1-30': '1–30 days', '31-60': '31–60 days', '61-90': '61–90 days', '90+': 'Over 90 days' };
            ageing.replaceChildren(h('div', { class: 'row g-3 align-items-center' },
                h('div', { class: 'col-lg-7' }, EH.chartBox({ type: 'bar', title: 'Receivables by age', labels: rows.map((r) => labels[r.bucket]),
                    series: [{ label: 'Open balance', data: rows.map((r) => r.amount) }] }, 220)),
                h('div', { class: 'col-lg-5' }, EH.simpleTable([{ label: 'Age', render: (r) => labels[r.bucket] }, { label: 'Invoices', class: 'text-end', key: 'invoices' },
                    { label: 'Amount', class: 'text-end', render: (r) => EH.money(r.amount) }], rows))));
        }
        loadAgeing();
    });

    EH.salesPaymentForm = paymentForm;
})();
