<?php /** @var array $admin */ ?>
<div class="page-header">
    <div>
        <h1>Platform overview</h1>
        <p class="subtitle">Signed in as <?= e($admin['name']) ?></p>
    </div>
    <a class="btn btn-primary" href="<?= e(url('/platform/companies?status=pending')) ?>"><i class="bi bi-hourglass-split me-1"></i>Review registrations</a>
</div>

<div id="stats-error" class="alert alert-danger d-none"></div>

<div class="row g-3 mb-4">
    <?php foreach ([
        ['total', 'Companies', 'bi-buildings', 'primary'],
        ['active', 'Active', 'bi-check-circle', 'success'],
        ['pending', 'Awaiting approval', 'bi-hourglass-split', 'warning'],
        ['suspended', 'Suspended', 'bi-slash-circle', 'danger'],
        ['users', 'Users', 'bi-people', 'info'],
        ['mrr', 'Monthly recurring revenue', 'bi-cash-stack', 'success'],
    ] as [$key, $label, $icon, $t]): ?>
        <div class="col-sm-6 col-xl-2">
            <div class="card stat-card h-100"><div class="card-body d-flex justify-content-between align-items-center">
                <div><div class="stat-label"><?= e($label) ?></div><div class="stat-value mt-1" data-stat="<?= e($key) ?>">…</div></div>
                <div class="stat-icon bg-soft-<?= e($t) ?>"><i class="bi <?= e($icon) ?>"></i></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-8"><div class="card h-100">
        <div class="card-header">Registrations, last 12 months</div>
        <div class="card-body"><div class="chart-box"><canvas id="chart-registrations" aria-label="Registrations per month" role="img"></canvas></div></div>
    </div></div>
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header">Subscriptions by plan</div>
        <div class="card-body"><div class="chart-box"><canvas id="chart-plans" aria-label="Companies per plan" role="img"></canvas></div></div>
    </div></div>
</div>

<div class="row g-3">
    <div class="col-lg-7"><div class="card h-100">
        <div class="card-header d-flex justify-content-between"><span>Awaiting approval</span><a href="<?= e(url('/platform/companies?status=pending')) ?>" class="small">All registrations</a></div>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>Company</th><th>Code</th><th>Plan</th><th>Country</th><th>Registered</th></tr></thead>
            <tbody id="pending-rows"><tr><td colspan="5" class="text-muted">Loading…</td></tr></tbody>
        </table></div>
    </div></div>
    <div class="col-lg-5"><div class="card h-100">
        <div class="card-header">Sign-ins, last 30 days <span class="text-muted small" data-stat="activeUsers30d"></span></div>
        <div class="card-body"><div class="chart-box"><canvas id="chart-logins" aria-label="Sign-ins per day" role="img"></canvas></div></div>
    </div></div>
</div>
