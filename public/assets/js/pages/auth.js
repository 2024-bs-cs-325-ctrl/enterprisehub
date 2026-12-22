/* Auth pages: remember company code, derive company code from name. */
(function () {
    'use strict';
    const KEY = 'eh.company_code';

    // login / forgot: prefill and remember the company code (not sensitive)
    document.querySelectorAll('input[name="company_code"][data-remember]').forEach((input) => {
        if (!input.value) input.value = localStorage.getItem(KEY) || '';
        input.form?.addEventListener('eh:success', () => localStorage.setItem(KEY, input.value.trim().toLowerCase()));
        if (input.value) input.form?.querySelector('input[name="email"]')?.focus();
    });

    // register: suggest a company code from the company name until the user edits it
    const name = document.querySelector('[data-slug-source]');
    const slug = document.querySelector('[data-slug-target]');
    if (name && slug) {
        let touched = false;
        slug.addEventListener('input', () => { touched = true; });
        name.addEventListener('input', () => {
            if (touched) return;
            slug.value = name.value.toLowerCase().normalize('NFKD').replace(/[^\w\s-]/g, '')
                .trim().replace(/[\s_]+/g, '-').replace(/-+/g, '-').slice(0, 60).replace(/^-|-$/g, '');
        });
        slug.form?.addEventListener('eh:success', () => localStorage.setItem(KEY, slug.value));
    }
})();
