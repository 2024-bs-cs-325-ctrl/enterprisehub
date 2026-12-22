<?php
/** @var array $tenant @var array $user @var array $roles @var array $usage @var array $grouped @var array $activity */
$plan = $tenant['plan'] ?? null;
$limit = fn(string $k) => $plan ? (int)$plan["max_$k"] : 0;
$pct = fn(int $used, int $max) => $max > 0 ? min(100, (int)round($used * 100 / $max)) : 0;
$modules = ['admin' => 'Administration', 'hr' => 'Human resources', 'inventory' => 'Inventory', 'sales' => 'Sales',
            'procurement' => 'Procurement', 'finance' => 'Finance', 'reports' => 'Reports'];
?>
<div class="page-header">
    <div>
        <h1>Welcome, <?= e(explode(' ', $user['name'])[0]) ?></h1>
        <p class="subtitle"><?= e($tenant['name']) ?> · signed in as <?= e(implode(', ', array_column($roles, 'name')) ?: 'no role') ?></p>
    </div>
</div>
<div id="dash-live" class="mb-2"></div>

<div class="row g-3 mb-4">
    <?php foreach ([
        ['users', 'Active users', 'bi-person-check', 'primary', (int)$usage['users'], $limit('users')],
        ['employees', 'Employees', 'bi-people', 'success', (int)$usage['employees'], $limit('employees')],
        ['warehouses', 'Warehouses', 'bi-buildings', 'warning', (int)$usage['warehouses'], $limit('warehouses')],
    ] as [$key, $label, $icon, $tone, $used, $max]): ?>
        <div class="col-md-4">
            <div class="card stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-label"><?= e($label) ?></div>
                            <div class="stat-value mt-1"><?= e($used) ?> <small class="fs-6 text-muted fw-normal">/ <?= e(number_format($max)) ?></small></div>
                        </div>
                        <div class="stat-icon bg-soft-<?= e($tone) ?>"><i class="bi <?= e($icon) ?>"></i></div>
                    </div>
                    <div class="progress mt-3" style="height:6px" role="progressbar" aria-label="<?= e($label) ?> usage"
                         aria-valuenow="<?= $pct($used, $max) ?>" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar bg-<?= e($tone) ?>" style="width: <?= $pct($used, $max) ?>%"></div>
                    </div>
                    <small class="text-muted">Plan limit (<?= e($plan['name'] ?? '—') ?>)</small>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between">
                <span><i class="bi bi-key me-2"></i>Your access</span>
                <span class="text-muted small"><?= e(array_sum(array_map('count', $grouped))) ?> permissions</span>
            </div>
            <div class="card-body">
                <?php if (!$grouped): ?>
                    <div class="empty-state"><i class="bi bi-person-lock"></i>Your role has self-service access only.</div>
                <?php endif; ?>
                <?php foreach ($grouped as $module => $perms): ?>
                    <div class="mb-3">
                        <div class="fw-semibold small mb-1"><?= e($modules[$module] ?? ucfirst($module)) ?></div>
                        <?php foreach ($perms as $p): ?>
                            <span class="perm-chip" title="<?= e($p['description']) ?>"><?= e($p['code']) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card mb-3">
            <div class="card-header"><i class="bi bi-building me-2"></i>Company</div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-5 text-muted fw-normal">Company code</dt><dd class="col-7"><code><?= e($tenant['slug']) ?></code></dd>
                    <dt class="col-5 text-muted fw-normal">Plan</dt><dd class="col-7"><?= e($plan['name'] ?? '—') ?> (since <?= e($plan['start_date'] ?? '—') ?>)</dd>
                    <dt class="col-5 text-muted fw-normal">Currency</dt><dd class="col-7"><?= e($tenant['settings']['currency'] ?? '—') ?></dd>
                    <dt class="col-5 text-muted fw-normal">Chart of accounts</dt><dd class="col-7"><?= e($usage['accounts']) ?> accounts</dd>
                    <dt class="col-5 text-muted fw-normal">Roles</dt><dd class="col-7 mb-0"><?= e($usage['roles']) ?> roles</dd>
                </dl>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Recent activity</div>
            <ul class="list-group list-group-flush small">
                <?php foreach ($activity as $a): ?>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span><?= e($a['description']) ?></span>
                        <span class="text-muted text-nowrap"><?= e(date('d M H:i', strtotime($a['created_at']))) ?></span>
                    </li>
                <?php endforeach; ?>
                <?php if (!$activity): ?><li class="list-group-item text-muted">No activity yet.</li><?php endif; ?>
            </ul>
        </div>
    </div>
</div>
