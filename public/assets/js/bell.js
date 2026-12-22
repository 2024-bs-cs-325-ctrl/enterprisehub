/* Topbar notification bell: unread count + latest six, refreshed every 60 s and when opened. */
(function () {
    'use strict';
    const root = document.getElementById('notif-bell');
    if (!root || !window.EH) return;
    const badge = root.querySelector('[data-count]');
    const list = root.querySelector('[data-list]');

    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }
    function ago(v) {
        const d = new Date(String(v).replace(' ', 'T'));
        const s = Math.max(0, (Date.now() - d.getTime()) / 1000);
        if (s < 60) return 'just now';
        if (s < 3600) return Math.floor(s / 60) + ' min ago';
        if (s < 86400) return Math.floor(s / 3600) + ' h ago';
        return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short' });
    }

    async function refresh() {
        try {
            const res = await EH.api('GET', '/api/notifications/count');
            const n = res.data.unread || 0;
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.classList.toggle('d-none', n === 0);
            list.replaceChildren();
            if (!res.data.latest.length) { list.appendChild(el('div', 'text-muted small p-3', 'No notifications yet.')); return; }
            for (const x of res.data.latest) {
                const a = el('a', 'notif-item' + (x.isRead ? '' : ' unread'));
                a.href = EH.url(x.link || '/notifications');
                a.appendChild(el('div', 'fw-semibold small', x.title));
                a.appendChild(el('div', 'small text-muted', x.message));
                a.appendChild(el('div', 'tiny text-muted', ago(x.createdAt)));
                a.addEventListener('click', () => { if (!x.isRead) EH.api('POST', `/api/notifications/${x.id}/read`, {}).catch(() => {}); });
                list.appendChild(a);
            }
        } catch (e) { /* signed out or offline: keep the last state */ }
    }

    root.querySelector('[data-read-all]').addEventListener('click', async () => {
        try { await EH.api('POST', '/api/notifications/read-all', {}); refresh(); } catch (e) { EH.toast(e.message, 'danger'); }
    });
    root.addEventListener('show.bs.dropdown', refresh);
    refresh();
    setInterval(() => { if (!document.hidden) refresh(); }, 60000);
})();
