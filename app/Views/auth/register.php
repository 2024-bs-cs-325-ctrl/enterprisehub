<?php /** @var array $plans @var string $selected */ ?>
<div class="auth-card wide">
    <h1 class="mb-1">Register your company</h1>
    <p class="text-muted mb-4">Create an isolated workspace for your business. A platform administrator reviews every registration.</p>

    <form data-api="/api/auth/register" novalidate>
        <div data-form-alert class="d-none"></div>

        <h6 class="text-uppercase text-muted small fw-bold mb-3">Company</h6>
        <div class="row g-3 mb-4">
            <div class="col-md-7">
                <label class="form-label" for="company_name">Company name</label>
                <input class="form-control" id="company_name" name="company_name" required maxlength="150" data-slug-source autocomplete="organization">
            </div>
            <div class="col-md-5">
                <label class="form-label" for="company_code">Company code</label>
                <input class="form-control" id="company_code" name="company_code" required minlength="3" maxlength="60"
                       pattern="[a-z0-9][a-z0-9\-]{1,58}[a-z0-9]" data-slug-target placeholder="acme-traders">
                <div class="form-text">Used to sign in. Lowercase letters, numbers, dashes.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="company_email">Company e-mail</label>
                <input class="form-control" id="company_email" name="company_email" type="email" required maxlength="150">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="phone">Phone</label>
                <input class="form-control" id="phone" name="phone" maxlength="30">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="country">Country</label>
                <input class="form-control" id="country" name="country" maxlength="80" value="Pakistan">
            </div>
        </div>

        <h6 class="text-uppercase text-muted small fw-bold mb-3">Plan</h6>
        <div class="row g-2 mb-4">
            <?php foreach ($plans as $p): ?>
                <label class="col-6 col-md-3 plan-select">
                    <input type="radio" class="d-none" name="plan" value="<?= e($p['code']) ?>" <?= $p['code'] === $selected ? 'checked' : '' ?> required>
                    <div class="card h-100 p-3 text-center">
                        <div class="fw-semibold"><?= e($p['name']) ?></div>
                        <div class="fs-5 fw-bold">$<?= e(number_format((float)$p['price_monthly'], 0)) ?><small class="text-muted fw-normal fs-6">/mo</small></div>
                        <small class="text-muted"><?= e(number_format((int)$p['max_users'])) ?> users · <?= e(number_format((int)$p['max_employees'])) ?> employees</small>
                    </div>
                </label>
            <?php endforeach; ?>
        </div>

        <h6 class="text-uppercase text-muted small fw-bold mb-3">Company administrator</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="owner_name">Full name</label>
                <input class="form-control" id="owner_name" name="owner_name" required maxlength="120" autocomplete="name">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="owner_email">E-mail (used to sign in)</label>
                <input class="form-control" id="owner_email" name="owner_email" type="email" required maxlength="150" autocomplete="email">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="password">Password</label>
                <div class="input-group">
                    <input class="form-control" id="password" name="password" type="password" required minlength="8" maxlength="255" autocomplete="new-password">
                    <button class="btn btn-light" type="button" data-toggle-password aria-label="Show password"><i class="bi bi-eye"></i></button>
                </div>
                <div class="form-text">At least 8 characters with a letter and a number.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="password_confirmation">Confirm password</label>
                <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" required maxlength="255" autocomplete="new-password">
            </div>
        </div>

        <button class="btn btn-primary w-100 mt-4" type="submit"><i class="bi bi-building-add me-1"></i>Register company</button>
    </form>
    <p class="text-center text-muted mt-4">Already registered? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
</div>
