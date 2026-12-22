<?php /** @var ?string $notice */ ?>
<div class="auth-card">
    <h1 class="mb-1">Welcome back</h1>
    <p class="text-muted mb-4">Sign in to your company workspace.</p>

    <?php if ($notice): ?>
        <div class="alert alert-info py-2"><i class="bi bi-info-circle me-1"></i><?= e($notice) ?></div>
    <?php endif; ?>

    <form data-api="/api/auth/login" novalidate>
        <div data-form-alert class="d-none"></div>
        <div class="mb-3">
            <label class="form-label" for="company_code">Company code</label>
            <input class="form-control" id="company_code" name="company_code" required maxlength="60"
                   autocomplete="organization" placeholder="e.g. acme-traders" data-remember>
            <div class="form-text">The code your company chose at registration.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="email">E-mail</label>
            <input class="form-control" id="email" name="email" type="email" required maxlength="150" autocomplete="username">
        </div>
        <div class="mb-2">
            <div class="d-flex justify-content-between">
                <label class="form-label" for="password">Password</label>
                <a class="small" href="<?= e(url('/forgot-password')) ?>">Forgot password?</a>
            </div>
            <div class="input-group">
                <input class="form-control" id="password" name="password" type="password" required maxlength="255" autocomplete="current-password">
                <button class="btn btn-light" type="button" data-toggle-password aria-label="Show password"><i class="bi bi-eye"></i></button>
            </div>
        </div>
        <button class="btn btn-primary w-100 mt-3" type="submit"><i class="bi bi-box-arrow-in-right me-1"></i>Sign in</button>
    </form>

    <p class="text-center text-muted mt-4 mb-1">New to EnterpriseHub? <a href="<?= e(url('/register')) ?>">Register your company</a></p>
    <p class="text-center small"><a class="text-muted" href="<?= e(url('/platform/login')) ?>"><i class="bi bi-shield-lock me-1"></i>Platform administrator sign-in</a></p>
</div>
