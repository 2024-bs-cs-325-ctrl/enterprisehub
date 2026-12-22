<div class="auth-card">
    <span class="badge bg-soft-primary mb-3"><i class="bi bi-shield-lock me-1"></i>Platform administration</span>
    <h1 class="mb-1">Super administrator sign-in</h1>
    <p class="text-muted mb-4">For EnterpriseHub platform staff only. Company users sign in <a href="<?= e(url('/login')) ?>">here</a>.</p>

    <form data-api="/api/platform/auth/login" novalidate>
        <div data-form-alert class="d-none"></div>
        <div class="mb-3">
            <label class="form-label" for="email">E-mail</label>
            <input class="form-control" id="email" name="email" type="email" required maxlength="150" autocomplete="username">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password">Password</label>
            <div class="input-group">
                <input class="form-control" id="password" name="password" type="password" required maxlength="255" autocomplete="current-password">
                <button class="btn btn-light" type="button" data-toggle-password aria-label="Show password"><i class="bi bi-eye"></i></button>
            </div>
        </div>
        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-box-arrow-in-right me-1"></i>Sign in</button>
    </form>
</div>
