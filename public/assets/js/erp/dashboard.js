/* Dashboard: live KPIs from GET /api/dashboard. The API returns only the sections the user may see
   (sales, receivables, inventory, HR, procurement, finance), so the tiles follow the user's permissions. */
(function () {
    'use strict';
    const root = document.getElementById('dash-live');
    if (!root) return;
    const { h } = EH;

    EH.api('GET', '/api/dashboard').then((res) => {
        const d = res.data;
        const cur = (v) => EH.fmt.money(v, d.currency);
        const tiles = [];
        const links = [];
        if (d.sales) {
            const delta = EH.num(d.sales.lastRevenue) ? (EH.num(d.sales.revenue) - EH.num(d.sales.lastRevenue)) * 100 / EH.num(d.sales.lastRevenue) : null;
            tiles.push({ label: 'Revenue this month', value: cur(d.sales.revenue), icon: 'bi-graph-up-arrow', tone: 'primary',
                hint: `${d.sales.orders} orders${delta === null ? '' : ` · ${delta >= 0 ? '+' : ''}${delta.toFixed(1)}% vs last month (full)`}` });
        }
        if (d.receivables) tiles.push({ label: 'Receivables', value: cur(d.receivables.open), icon: 'bi-receipt', tone: 'warning', hint: `${cur(d.receivables.overdue)} overdue` });
        if (d.procurement) tiles.push({ label: 'Payables', value: cur(d.procurement.payables), icon: 'bi-truck', tone: 'danger', hint: `${cur(d.procurement.dueSoon)} due in 14 days` });
        if (d.finance) tiles.push({ label: 'Cash & bank', value: cur(d.finance.cash), icon: 'bi-bank', tone: 'success' });
        if (d.inventory) tiles.push({ label: 'Stock value', value: cur(d.inventory.value), icon: 'bi-box-seam', tone: 'info', hint: `${d.inventory.low} of ${d.inventory.products} products at reorder level` });
        if (d.hr) tiles.push({ label: 'Present today', value: `${d.hr.presentToday} / ${d.hr.employees}`, icon: 'bi-people', tone: 'secondary', hint: `${d.hr.pendingLeave} leave request(s) pending` });

        if (d.sales && d.sales.drafts) links.push(['/sales/orders', `${d.sales.drafts} draft sales order(s)`]);
        if (d.procurement && d.procurement.toApprove) links.push(['/procurement/requests', `${d.procurement.toApprove} purchase request(s) to approve`]);
        if (d.procurement && d.procurement.toReceive) links.push(['/procurement/orders', `${d.procurement.toReceive} purchase order(s) awaiting goods`]);
        if (d.hr && d.hr.pendingLeave) links.push(['/hr/leave', `${d.hr.pendingLeave} leave request(s) to decide`]);
        if (d.inventory && d.inventory.low) links.push(['/inventory/products', `${d.inventory.low} product(s) to reorder`]);

        if (!tiles.length) return;
        root.append(EH.stats(tiles.map((t) => ({ ...t, col: 'col-sm-6 col-xl-4' }))));
        const row = h('div', { class: 'row g-3 mb-4' });
        if (d.trend && d.trend.length) {
            row.appendChild(h('div', { class: links.length ? 'col-xl-8' : 'col-12' }, EH.card('Revenue — last 30 days', h('div', { class: 'card-body' },
                EH.chartBox({ type: 'bar', title: 'Daily revenue, last 30 days', labels: d.trend.map((t) => t.id.slice(5)), series: [{ label: 'Revenue', data: d.trend.map((t) => t.revenue) }] }, 240)))));
        }
        if (links.length) {
            row.appendChild(h('div', { class: 'col-xl-4' }, EH.card('Needs attention', h('div', { class: 'list-group list-group-flush' },
                links.map(([url, text]) => h('a', { class: 'list-group-item list-group-item-action d-flex justify-content-between align-items-center', href: EH.url(url) },
                    text, h('i', { class: 'bi bi-chevron-right text-muted' })))))));
        }
        root.appendChild(row);
    }).catch(() => { /* the static dashboard below still works */ });
})();
