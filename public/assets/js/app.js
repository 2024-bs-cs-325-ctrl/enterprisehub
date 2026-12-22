/* =============================================================================
   EnterpriseHub — core front-end library (no inline scripts: CSP script-src 'self')
   EH.api()      fetch wrapper: JSON, CSRF header, uniform error handling
   EH.toast()    notifications
   EH.confirm()  confirmation dialog (returns Promise<boolean>)
   form[data-api]  declarative AJAX forms with field-level validation errors
   ========================================================================== */
(function () {
    'use strict';

    const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';
    const BASE = meta('base-url');

    class ApiError extends Error {
        constructor(status, message, errors) {
            super(message);
            this.status = status;
            this.errors = errors || null;
        }
    }

    const EH = {
        base: BASE,
        url: (path) => BASE + '/' + String(path).replace(/^\/+/, ''),

        async api(method, path, body) {
            const opts = {
                method,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': meta('csrf-token') },
            };
            if (body !== undefined && method !== 'GET') {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(body);
            }
            let res;
            try {
                res = await fetch(EH.url(path), opts);
            } catch (e) {
                throw new ApiError(0, 'Network error — please check your connection.');
            }
            let json = null;
            try { json = await res.json(); } catch (e) { /* non-JSON */ }
            if (!res.ok || !json || json.success === false) {
                const message = json?.message || `Request failed (${res.status}).`;
                if (res.status === 401 && document.body.dataset.authenticated === '1') {
                    window.location.href = EH.url(document.body.dataset.loginUrl || '/login') + '?expired=1';
                }
                throw new ApiError(res.status, message, json?.errors);
            }
            return json;
        },
        get: (path, params) => EH.api('GET', params ? `${path}?${new URLSearchParams(params)}` : path),
        post: (path, body) => EH.api('POST', path, body ?? {}),
        put: (path, body) => EH.api('PUT', path, body ?? {}),
        del: (path) => EH.api('DELETE', path, {}),

        toast(message, type = 'success') {
            let box = document.getElementById('toast-box');
            if (!box) {
                box = document.createElement('div');
                box.id = 'toast-box';
                box.className = 'toast-container position-fixed top-0 end-0 p-3';
                document.body.appendChild(box);
            }
            const icons = { success: 'bi-check-circle-fill', danger: 'bi-x-circle-fill', warning: 'bi-exclamation-triangle-fill', info: 'bi-info-circle-fill' };
            const el = document.createElement('div');
            el.className = `toast align-items-center border-0 text-bg-${type}`;
            el.setAttribute('role', 'alert');
            el.innerHTML = '<div class="d-flex"><div class="toast-body d-flex gap-2 align-items-start"><i class="bi"></i><span></span></div>' +
                '<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div>';
            el.querySelector('i').classList.add(icons[type] || icons.info);
            el.querySelector('span').textContent = message;           // textContent: XSS-safe
            box.appendChild(el);
            const t = new bootstrap.Toast(el, { delay: 4500 });
            el.addEventListener('hidden.bs.toast', () => el.remove());
            t.show();
        },

        confirm(message, { title = 'Please confirm', okText = 'Confirm', okClass = 'btn-danger' } = {}) {
            return new Promise((resolve) => {
                const wrap = document.createElement('div');
                wrap.className = 'modal fade';
                wrap.tabIndex = -1;
                wrap.innerHTML = `<div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body"><p class="mb-0"></p></div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn ${okClass}" data-ok></button></div></div></div>`;
                wrap.querySelector('.modal-title').textContent = title;
                wrap.querySelector('.modal-body p').textContent = message;
                wrap.querySelector('[data-ok]').textContent = okText;
                document.body.appendChild(wrap);
                const modal = new bootstrap.Modal(wrap);
                let result = false;
                wrap.querySelector('[data-ok]').addEventListener('click', () => { result = true; modal.hide(); });
                wrap.addEventListener('hidden.bs.modal', () => { wrap.remove(); resolve(result); });
                modal.show();
            });
        },

        setLoading(button, loading) {
            if (!button) return;
            if (loading) {
                button.dataset.originalHtml = button.innerHTML;
                button.disabled = true;
                button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Please wait…';
            } else {
                button.disabled = false;
                if (button.dataset.originalHtml) button.innerHTML = button.dataset.originalHtml;
            }
        },

        /** Collect a form into a plain object (checkboxes → booleans, multi → arrays). */
        formData(form) {
            const data = {};
            for (const el of form.elements) {
                if (!el.name || el.disabled || el.type === 'submit' || el.type === 'button') continue;
                if (el.type === 'checkbox') {
                    if (el.name.endsWith('[]')) {
                        const key = el.name.slice(0, -2);
                        data[key] = data[key] || [];
                        if (el.checked) data[key].push(el.value);
                    } else {
                        data[el.name] = el.checked;
                    }
                } else if (el.type === 'radio') {
                    if (el.checked) data[el.name] = el.value;
                } else if (el.multiple) {
                    data[el.name] = [...el.selectedOptions].map((o) => o.value);
                } else {
                    data[el.name] = el.value;
                }
            }
            return data;
        },

        clearErrors(form) {
            form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
            form.querySelectorAll('.invalid-feedback[data-generated]').forEach((el) => el.remove());
            const alert = form.querySelector('[data-form-alert]');
            if (alert) { alert.className = 'd-none'; alert.textContent = ''; }
        },

        showErrors(form, errors) {
            let first = null;
            for (const [field, messages] of Object.entries(errors || {})) {
                const input = form.querySelector(`[name="${CSS.escape(field)}"], [name="${CSS.escape(field)}[]"]`);
                if (!input) continue;
                input.classList.add('is-invalid');
                const fb = document.createElement('div');
                fb.className = 'invalid-feedback';
                fb.dataset.generated = '1';
                fb.textContent = messages[0];
                (input.closest('.input-group') || input).insertAdjacentElement('afterend', fb);
                if (fb.parentElement.classList.contains('input-group')) fb.classList.add('d-block');
                first = first || input;
            }
            first?.focus();
        },

        formAlert(form, message, type) {
            const alert = form.querySelector('[data-form-alert]');
            if (!alert) { EH.toast(message, type); return; }
            alert.className = `alert alert-${type} py-2`;
            alert.textContent = message;
        },
    };

    // ---- declarative AJAX forms: <form data-api="/api/..." [data-method="PUT"]> ----
    document.addEventListener('submit', async (ev) => {
        const form = ev.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.api) return;
        ev.preventDefault();
        EH.clearErrors(form);
        if (!form.checkValidity()) {                     // client-side validation (server re-validates)
            const errors = {};
            for (const el of form.elements) {
                if (el.name && !el.validity.valid) errors[el.name.replace(/\[\]$/, '')] = [el.validationMessage];
            }
            EH.showErrors(form, errors);
            return;
        }
        const button = form.querySelector('[type="submit"]');
        EH.setLoading(button, true);
        form.dispatchEvent(new CustomEvent('eh:before-submit', { detail: { form } }));
        try {
            const res = await EH.api(form.dataset.method || 'POST', form.dataset.api, EH.formData(form));
            form.dispatchEvent(new CustomEvent('eh:success', { detail: res }));
            if (res.data && res.data.redirect) {
                window.location.href = res.data.redirect;
                return;                                  // keep the spinner while navigating
            }
            if (res.message) EH.formAlert(form, res.message, 'success');
            if (form.dataset.reset !== undefined) form.reset();
        } catch (err) {
            if (err.status === 422) EH.showErrors(form, err.errors);
            EH.formAlert(form, err.message, err.status === 422 ? 'warning' : 'danger');
            form.dispatchEvent(new CustomEvent('eh:error', { detail: err }));
        }
        EH.setLoading(button, false);
    });

    // ---- [data-logout="/api/auth/logout"] ----
    document.addEventListener('click', async (ev) => {
        const btn = ev.target.closest('[data-logout]');
        if (!btn) return;
        ev.preventDefault();
        try {
            const res = await EH.post(btn.dataset.logout);
            window.location.href = res.data.redirect;
        } catch (e) {
            window.location.href = EH.url('/login');
        }
    });

    // ---- show / hide password ----
    document.addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-toggle-password]');
        if (!btn) return;
        const input = btn.closest('.input-group')?.querySelector('input');
        if (!input) return;
        input.type = input.type === 'password' ? 'text' : 'password';
        btn.querySelector('i')?.classList.toggle('bi-eye');
        btn.querySelector('i')?.classList.toggle('bi-eye-slash');
    });

    // ---- mobile sidebar ----
    document.addEventListener('click', (ev) => {
        if (ev.target.closest('[data-sidebar-toggle]')) {
            document.querySelector('.sidebar')?.classList.toggle('show');
        } else if (ev.target.classList.contains('sidebar-backdrop')) {
            document.querySelector('.sidebar')?.classList.remove('show');
        }
    });

    window.EH = EH;
    window.ApiError = ApiError;
})();
