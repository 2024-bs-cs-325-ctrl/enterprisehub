<?php /** @var string $token */ ?>
<div class="auth-card">
    <h1 class="mb-1">Choose a new password</h1>
    <p class="text-muted mb-4">The link can be used once and expires 30 minutes after it was sent.</p>

    <?php if (!preg_match('/^[a-f0-9]{64}$/', $token)): ?>
        <div class="alert alert-danger">This reset link is invalid. Please request a new one.</div>
        <a class="btn btn-primary w-100" href="<?= e(url('/forgot-password')) ?>">Request a new link</a>
    <?php else: ?>
        <form data-api="/api/auth/reset-password" novalidate>
            <div data-form-alert class="d-none"></div>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="mb-3">
                <label class="form-label" for="password">New password</label>
                <div class="input-group">
                    <input class="form-control" id="password" name="password" type="password" required minlength="8" maxlength="255" autocomplete="new-password">
                    <button class="btn btn-light" type="button" data-toggle-password aria-label="Show password"><i class="bi bi-eye"></i></button>
                </div>
                <div class="form-text">At least 8 characters with a letter and a number.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password_confirmation">Confirm new password</label>
                <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" required maxlength="255" autocomplete="new-password">
            </div>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-key me-1"></i>Change password</button>
        </form>
    <?php endif; ?>
</div>
