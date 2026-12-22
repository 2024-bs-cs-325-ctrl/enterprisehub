<div class="auth-card">
    <a href="<?= e(url('/login')) ?>" class="small"><i class="bi bi-arrow-left me-1"></i>Back to sign in</a>
    <h1 class="mt-3 mb-1">Forgot your password?</h1>
    <p class="text-muted mb-4">Enter your company code and e-mail. If they match an active account, we'll send you a reset link valid for 30 minutes.</p>

    <form data-api="/api/auth/forgot-password" novalidate data-reset>
        <div data-form-alert class="d-none"></div>
        <div class="mb-3">
            <label class="form-label" for="company_code">Company code</label>
            <input class="form-control" id="company_code" name="company_code" required maxlength="60" data-remember>
        </div>
        <div class="mb-3">
            <label class="form-label" for="email">E-mail</label>
            <input class="form-control" id="email" name="email" type="email" required maxlength="150" autocomplete="email">
        </div>
        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-envelope me-1"></i>Send reset link</button>
    </form>
</div>
