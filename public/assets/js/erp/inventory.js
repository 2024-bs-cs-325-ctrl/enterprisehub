/* Phase 8 — inventory: products, categories (tree), warehouses, stock movements, adjustments, transfers, valuation */
(function () {
    'use strict';
    const { h, fmt } = EH;
    const MOVES = ['opening', 'purchase_receipt', 'sale', 'transfer_in', 'transfer_out', 'adjustment_in', 'adjustment_out'];
    const productOptions = EH.lookupOptions('products', (p) => `${p.sku} — ${p.name}`);

    function productFields(create) {
        return [
            { name: 'sku', label: 'SKU', required: true, col: 'col-md-4' },
            { name: 'barcode', label: 'Barcode', col: 'col-md-4' },
            { name: 'unit', label: 'Unit', required: true, col: 'col-md-4', placeholder: 'pcs' },
            { name: 'name', label: 'Name', required: true, col: 'col-md-8' },
            { name: 'category_id', label: 'Category', type: 'select', col: 'col-md-4', options: EH.lookupOptions('categories') },
            { name: 'sale_price', label: 'Sale price', type: 'number', step: '0.01', min: 0, required: true, col: 'col-md-4' },
            { name: 'reorder_level', label: 'Reorder level', type: 'number', min: 0, required: true, col: 'col-md-4' },
            { name: 'is_active', label: 'Active (can be sold and purchased)', type: 'switch', col: 'col-md-4' },
            { name: 'description', label: 'Description', type: 'textarea', rows: 2 },
            create ? { type: 'custom', name: 'opening', label: 'Opening stock (optional — posted to Inventory / Owner\'s capital)', render: () => {
                const l = EH.lines({ name: 'opening', min: 0, rows: [], columns: [
                    { key: 'warehouse_id', label: 'Warehouse', type: 'select', options: EH.lookupOptions('warehouses') },
                    { key: 'qty', label: 'Quantity', type: 'number', min: 1, width: '130px' },
                    { key: 'unit_cost', label: 'Unit cost', type: 'number', step: '0.01', min: 0, width: '150px' }] });
                return { el: l.el, get: () => l.get().filter((r) => r.warehouse_id || r.qty) };
            } } : null,
        ];
    }

    // ================================================================ products
    EH.page('products', (app) => {
        const f = EH.filterBar([
            { name: 'search', type: 'search', placeholder: 'SKU, name or barcode' },
            { name: 'category', type: 'select', placeholder: 'Any category', options: EH.lookupOptions('categories') },
            { name: 'warehouse', type: 'select', placeholder: 'All warehouses', options: EH.lookupOptions('warehouses') },
            { name: 'active', type: 'select', placeholder: 'Active & inactive', options: [['1', 'Active'], ['0', 'Inactive']] },
            { name: 'low', type: 'select', placeholder: 'Any stock level', options: [['1', 'At or below reorder level']] }]);
        const box = h('div');
        app.append(EH.header('Products', 'Catalogue with stock per warehouse and moving-average cost.',
            EH.btn('Adjust stock', { cls: 'btn-light', icon: 'bi-sliders', perm: 'inventory.adjust', onclick: () => adjust().then((r) => r && t.reload()) }),
            EH.btn('New product', { icon: 'bi-plus-lg', perm: 'inventory.manage', onclick: async () => {
                const r = await EH.modalForm({ title: 'New product', size: 'xl', fields: productFields(true), values: { unit: 'pcs', reorder_level: 10, is_active: true },
                    submit: (b) => EH.post('/api/inventory/products', b) });
                if (r) { EH.forget('products'); EH.go('/inventory/products/' + r.data.id); }
            } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/inventory/products', filters: f, sort: 'sku', dir: 'asc', columns: [
            { label: 'SKU', sort: 'sku', render: (r) => EH.link(r.sku, '/inventory/products/' + r.id) },
            { label: 'Product', sort: 'name', render: (r) => [h('div', { class: 'fw-semibold', text: r.name }), h('div', { class: 'small text-muted', text: r.category || 'Uncategorised' })] },
            { label: 'Price', sort: 'price', class: 'text-end', render: (r) => EH.money(r.salePrice) },
            { label: 'Avg. cost', sort: 'cost', class: 'text-end', render: (r) => EH.money(r.avgCost) },
            { label: 'On hand', sort: 'qty', class: 'text-end', render: (r) => h('span', { class: r.low ? 'text-danger fw-semibold' : '' }, `${fmt.number(r.qty)} ${r.unit}`,
                r.low ? h('i', { class: 'bi bi-exclamation-triangle ms-1', title: `At or below reorder level ${r.reorderLevel}` }) : null) },
            { label: 'Status', render: (r) => EH.status(r.isActive ? 'active' : 'inactive') }] });
    });

    function adjust(productId) {
        return EH.modalForm({ title: 'Stock adjustment', intro: 'Counts, damage and losses. A decrease is valued at average cost and posted to Inventory loss; an increase to Inventory.',
            values: { product_id: productId, direction: 'out', reason: 'count' },
            fields: [{ name: 'product_id', label: 'Product', type: 'select', required: true, options: productOptions },
                { name: 'warehouse_id', label: 'Warehouse', type: 'select', required: true, options: EH.lookupOptions('warehouses'), col: 'col-md-6' },
                { name: 'direction', label: 'Direction', type: 'select', required: true, options: [['in', 'Increase (+)'], ['out', 'Decrease (−)']], col: 'col-md-6' },
                { name: 'qty', label: 'Quantity', type: 'number', min: 1, required: true, col: 'col-md-4' },
                { name: 'reason', label: 'Reason', type: 'select', required: true, options: ['count', 'damaged', 'expired', 'lost', 'found', 'other'], col: 'col-md-4' },
                { name: 'unit_cost', label: 'Unit cost (increase only)', type: 'number', step: '0.01', min: 0, col: 'col-md-4', help: 'Blank = current average cost' },
                { name: 'notes', label: 'Notes' }],
            submit: (b) => EH.post('/api/inventory/adjustments', b) });
    }

    EH.page('product', async (app, ctx) => {
        const d = (await EH.get('/api/inventory/products/' + ctx.id)).data;
        const p = d.product;
        const value = EH.num(p.totalQty) * EH.num(p.avgCost);
        app.append(EH.header(`${p.name}`, `${p.sku} · ${d.category || 'Uncategorised'}${p.barcode ? ' · ' + p.barcode : ''}`,
            EH.btn('All products', { cls: 'btn-light', icon: 'bi-arrow-left', href: '/inventory/products' }),
            EH.btn('Adjust', { cls: 'btn-light', icon: 'bi-sliders', perm: 'inventory.adjust', onclick: async () => { if (await adjust(p.id)) location.reload(); } }),
            EH.btn('Edit', { icon: 'bi-pencil', perm: 'inventory.manage', onclick: async () => {
                if (await EH.modalForm({ title: 'Edit product', size: 'xl', fields: productFields(false),
                    values: { sku: p.sku, barcode: p.barcode, unit: p.unit, name: p.name, category_id: p.categoryId, sale_price: p.salePrice, reorder_level: p.reorderLevel,
                              is_active: p.isActive, description: p.description }, submit: (b) => EH.put('/api/inventory/products/' + p.id, b) })) location.reload();
            } })));
        app.append(EH.stats([
            { label: 'On hand', value: `${fmt.number(p.totalQty)} ${p.unit}`, icon: 'bi-box-seam', tone: p.totalQty <= p.reorderLevel ? 'danger' : 'success', hint: `Reorder level ${p.reorderLevel}` },
            { label: 'Sale price', value: EH.cur(p.salePrice), icon: 'bi-tag' },
            { label: 'Average cost', value: EH.cur(p.avgCost), icon: 'bi-calculator', tone: 'info' },
            { label: 'Stock value', value: EH.cur(value.toFixed(2)), icon: 'bi-cash-stack', tone: 'warning' }]));
        app.append(h('div', { class: 'row g-3' },
            h('div', { class: 'col-lg-5' }, EH.card('Stock by warehouse', EH.simpleTable([{ label: 'Warehouse', render: (r) => `${r.code} ${r.warehouse}` },
                { label: 'Quantity', class: 'text-end', render: (r) => fmt.number(r.qty) }], d.stock, 'No stock.')),
                d.monthlySales.length ? EH.card('Units sold per month', h('div', { class: 'card-body' }, EH.chartBox({ type: 'bar', title: 'Units sold per month',
                    labels: d.monthlySales.map((m) => m.id), series: [{ label: 'Units sold', data: d.monthlySales.map((m) => m.qty) }], money: false }, 220))) : null),
            h('div', { class: 'col-lg-7' }, EH.card('Latest movements', EH.simpleTable(movementCols(false), d.movements, 'No movements.'),
                EH.btn('All', { cls: 'btn-light', size: 'sm', href: '/inventory/movements' })))));
    });

    const movementCols = (withProduct) => [
        { label: 'When', render: (r) => fmt.dateTime(r.createdAt), class: 'text-nowrap' },
        withProduct ? { label: 'Product', render: (r) => r.product ? EH.link(`${r.product.sku} ${r.product.name}`, '/inventory/products/' + r.product.id) : '—' } : null,
        { label: 'Warehouse', key: 'warehouse' },
        { label: 'Type', render: (r) => [h('span', { class: 'small', text: EH.label(r.type) }), r.reason ? h('div', { class: 'tiny text-muted', text: r.reason }) : null] },
        { label: 'Qty', class: 'text-end', render: (r) => h('span', { class: r.qtyChange < 0 ? 'text-danger' : 'text-success', text: (r.qtyChange > 0 ? '+' : '') + fmt.number(r.qtyChange) }) },
        { label: 'Unit cost', class: 'text-end', render: (r) => EH.money(r.unitCost) },
        { label: 'Reference', render: (r) => r.ref?.number || '—' }].filter(Boolean);

    // =============================================================== movements
    EH.page('movements', (app) => {
        const f = EH.filterBar([{ name: 'product', type: 'select', placeholder: 'All products', options: productOptions },
            { name: 'warehouse', type: 'select', placeholder: 'All warehouses', options: EH.lookupOptions('warehouses') },
            { name: 'type', type: 'select', placeholder: 'Any type', options: MOVES }, { name: 'from', type: 'date', label: 'From' }, { name: 'to', type: 'date', label: 'To' }]);
        const box = h('div');
        app.append(EH.header('Stock movements', 'Every change to stock, with its source document. Movements are never edited or deleted.',
            EH.btn('Adjust stock', { icon: 'bi-sliders', perm: 'inventory.adjust', onclick: async () => { if (await adjust()) t.reload(); } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/inventory/movements', filters: f, sort: 'date', columns: movementCols(true) });
    });

    // =============================================================== transfers
    EH.page('transfers', (app) => {
        const f = EH.filterBar([{ name: 'search', type: 'search', placeholder: 'Number or notes' }]);
        const box = h('div');
        app.append(EH.header('Stock transfers', 'Move stock between warehouses. Total quantity and value are unchanged.',
            EH.btn('New transfer', { icon: 'bi-plus-lg', perm: 'inventory.transfer', onclick: async () => {
                const lines = EH.lines({ name: 'items', columns: [{ key: 'product_id', label: 'Product', type: 'select', options: productOptions },
                    { key: 'qty', label: 'Quantity', type: 'number', min: 1, width: '140px' }] });
                if (await EH.modalForm({ title: 'Transfer stock', size: 'lg', values: { date: EH.today() }, fields: [
                    { name: 'from_warehouse_id', label: 'From', type: 'select', required: true, options: EH.lookupOptions('warehouses'), col: 'col-md-4' },
                    { name: 'to_warehouse_id', label: 'To', type: 'select', required: true, options: EH.lookupOptions('warehouses'), col: 'col-md-4' },
                    { name: 'date', label: 'Date', type: 'date', required: true, col: 'col-md-4' },
                    { type: 'custom', name: 'items', label: 'Items', render: () => lines },
                    { name: 'notes', label: 'Notes' }], submit: (b) => EH.post('/api/inventory/transfers', b) })) t.reload();
            } })), h('div', { class: 'card' }, f, box));
        const t = EH.table(box, { url: '/api/inventory/transfers', filters: f, sort: 'date', columns: [
            { label: 'Number', sort: 'number', key: 'number' }, { label: 'Date', sort: 'date', render: (r) => fmt.date(r.date) },
            { label: 'From → to', render: (r) => `${r.from} → ${r.to}` },
            { label: 'Items', render: (r) => h('span', { class: 'small', text: r.items.map((i) => `${i.sku} × ${i.qty}`).join(', ') }) },
            { label: 'Units', class: 'text-end', key: 'units' }, { label: 'Notes', key: 'notes' }, { label: 'Status', render: (r) => EH.status(r.status) }] });
    });

    // ============================================================== categories
    EH.page('categories', (app) => {
        const box = h('div');
        const manage = EH.can('inventory.manage');
        app.append(EH.header('Categories', 'A tree of categories (stored with ancestors and a materialised path). Renaming or moving updates the whole subtree.',
            EH.btn('New category', { icon: 'bi-plus-lg', perm: 'inventory.manage', onclick: () => edit(null) })), h('div', { class: 'card' }, box));
        const t = EH.table(box, { url: '/api/inventory/categories', columns: [
            { label: 'Category', render: (r) => h('span', { style: `padding-left:${r.depth * 1.5}rem` }, r.depth ? h('i', { class: 'bi bi-arrow-return-right text-muted me-1' }) : null, h('span', { class: r.depth ? '' : 'fw-semibold', text: r.name })) },
            { label: 'Path', render: (r) => h('code', { class: 'small', text: r.path }) },
            { label: 'Products', class: 'text-end', key: 'products' },
            manage ? { label: '', class: 'text-end text-nowrap', render: (r) => [h('button', { class: 'btn btn-sm btn-light me-1', text: 'Edit', onclick: () => edit(r) }),
                h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', onclick: async (e) => {
                    if (await EH.run(e.currentTarget, 'DELETE', '/api/inventory/categories/' + r.id, {}, `Delete ${r.path}?`)) { EH.forget('categories'); t.reload(); } } })] } : null].filter(Boolean) });
        async function edit(c) {
            if (await EH.modalForm({ title: c ? `Edit ${c.name}` : 'New category', values: c ? { name: c.name, parent_id: c.parentId, description: c.description } : {},
                fields: [{ name: 'name', label: 'Name', required: true, help: 'Cannot contain "/".' }, { name: 'parent_id', label: 'Parent', type: 'select', placeholder: '— top level —', options: EH.lookupOptions('categories') },
                    { name: 'description', label: 'Description' }],
                submit: (b) => c ? EH.put('/api/inventory/categories/' + c.id, b) : EH.post('/api/inventory/categories', b) })) { EH.forget('categories'); t.reload(); }
        }
    });

    // ============================================================== warehouses
    EH.page('warehouses', (app) => {
        const box = h('div');
        app.append(EH.header('Warehouses', 'Stock locations. The number of warehouses is limited by your plan.',
            EH.btn('New warehouse', { icon: 'bi-plus-lg', perm: 'inventory.manage', onclick: () => edit(null) })), h('div', { class: 'card' }, box));
        const t = EH.table(box, { url: '/api/inventory/warehouses', columns: [
            { label: 'Code', render: (r) => h('code', { text: r.code }) }, { label: 'Name', key: 'name' }, { label: 'Address', key: 'address' }, { label: 'Manager', key: 'manager' },
            { label: 'Products', class: 'text-end', key: 'products' }, { label: 'Units', class: 'text-end', render: (r) => fmt.number(r.units) },
            { label: 'Value', class: 'text-end', render: (r) => EH.money(r.value) }, { label: 'Status', render: (r) => EH.status(r.isActive ? 'active' : 'inactive') },
            EH.can('inventory.manage') ? { label: '', class: 'text-end', render: (r) => h('button', { class: 'btn btn-sm btn-light', text: 'Edit', onclick: () => edit(r) }) } : null].filter(Boolean) });
        async function edit(w) {
            if (await EH.modalForm({ title: w ? `Edit ${w.name}` : 'New warehouse',
                values: w ? { code: w.code, name: w.name, address: w.address, manager_id: w.managerId, is_active: w.isActive } : { is_active: true },
                fields: [{ name: 'code', label: 'Code', required: true, col: 'col-md-4' }, { name: 'name', label: 'Name', required: true, col: 'col-md-8' },
                    { name: 'address', label: 'Address' }, { name: 'manager_id', label: 'Manager', type: 'select', options: EH.lookupOptions('employees') },
                    { name: 'is_active', label: 'Active', type: 'switch', help: 'A warehouse that holds stock cannot be deactivated.' }],
                submit: (b) => w ? EH.put('/api/inventory/warehouses/' + w.id, b) : EH.post('/api/inventory/warehouses', b) })) { EH.forget('warehouses'); t.reload(); }
        }
    });

    // =============================================================== valuation
    EH.page('valuation', async (app) => {
        const v = (await EH.get('/api/inventory/valuation')).data;
        const total = v.total[0] || { units: 0, value: 0 };
        const diff = EH.num(total.value) - EH.num(v.ledgerBalance);
        app.append(EH.header('Stock valuation', 'Quantity × moving-average cost, reconciled with the Inventory account in the general ledger.'),
            EH.stats([{ label: 'Stock value', value: EH.cur(EH.num(total.value).toFixed(2)), icon: 'bi-cash-stack' },
                { label: 'Units on hand', value: fmt.number(total.units), icon: 'bi-box-seam', tone: 'info' },
                { label: 'Inventory account (GL)', value: EH.cur(v.ledgerBalance), icon: 'bi-journal-bookmark', tone: 'success' },
                { label: 'Difference', value: EH.cur(diff.toFixed(2)), icon: Math.abs(diff) < 100 ? 'bi-check2-circle' : 'bi-exclamation-triangle', tone: Math.abs(diff) < 100 ? 'success' : 'danger',
                  hint: Math.abs(diff) < 100 ? 'Rounding of average cost only' : 'Investigate unposted stock changes' }]),
            h('div', { class: 'row g-3' },
                h('div', { class: 'col-lg-6' }, EH.card('Value by warehouse', h('div', { class: 'card-body' }, EH.chartBox({ type: 'bar', title: 'Value by warehouse',
                    labels: v.byWarehouse.map((w) => w.warehouse), series: [{ label: 'Value', data: v.byWarehouse.map((w) => w.value) }], horizontal: true }, 240)),
                    EH.simpleTable([{ label: 'Warehouse', key: 'warehouse' }, { label: 'Units', class: 'text-end', render: (r) => fmt.number(r.units) },
                        { label: 'Value', class: 'text-end', render: (r) => EH.money(r.value) }], v.byWarehouse))),
                h('div', { class: 'col-lg-6' }, EH.card('Value by category', EH.simpleTable([{ label: 'Category', key: 'category' },
                    { label: 'Units', class: 'text-end', render: (r) => fmt.number(r.units) }, { label: 'Value', class: 'text-end', render: (r) => EH.money(r.value) },
                    { label: 'Share', class: 'text-end', render: (r) => (EH.num(r.value) * 100 / (EH.num(total.value) || 1)).toFixed(1) + ' %' }], v.byCategory)))));
    });
})();
