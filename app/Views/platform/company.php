<?php /** @var array $d @var array $plans */
$c = $d['company']; $sub = $c['subscription']; $limits = $sub['limits'] ?? [];
$tone = ['active' => 'success', 'pending' => 'warning', 'suspended' => 'danger', 'rejected' => 'secondary'];
$addr = implode(', ', array_filter([$c['address']['line'] ?? null, $c['address']['city'] ?? null, $c['address']['country'] ?? null]));
$fmtDate = fn(?string $v) => $v ? date('d M Y', strtotime($v)) : '—';
$actions = $d['actions']; ?>
<div class="page-header">
    <div>
        <a href="<?= e(url('/platform/companies')) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Companies</a>
        <h1 class="mt-1"><?= e($c['name']) ?>
            <span class="badge badge-status bg-soft-<?= e($tone[$c['status']] ?? 'secondary') ?> fs-6 align-middle"><?= e($c['status']) ?></span></h1>
        <p class="subtitle">Company code <code><?= e($c['slug']) ?></code> · registered <?= e($fmtDate($c['createdAt'])) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2" id="company-actions" data-id="<?= e($c['id']) ?>" data-name="<?= e($c['name']) ?>">
        <?php if (in_array('approve', $actions, true)): ?><button class="btn btn-success" data-action="approve"><i class="bi bi-check-lg me-1"></i>Approve</button><?php endif; ?>
        <?php if (in_array('reject', $actions, true)): ?><button class="btn btn-outline-secondary" data-action="reject">Reject</button><?php endif; ?>
        <?php if (in_array('reactivate', $actions, true)): ?><button class="btn btn-success" data-action="reactivate">Reactivate</button><?php endif; ?>
        <?php if (in_array('suspend', $actions, true)): ?><button class="btn btn-outline-danger" data-action="suspend"><i class="bi bi-slash-circle me-1"></i>Suspend</button><?php endif; ?>
        <?php if (in_array('delete', $actions, true)): ?><button class="btn btn-danger" data-action="delete"><i class="bi bi-trash me-1"></i>Delete</button><?php endif; ?>
    </div>
</div>

<?php if (!empty($c['statusReason'])): ?>
    <div class="alert alert-<?= $c['status'] === 'suspended' ? 'danger' : 'secondary' ?>"><strong>Reason:</strong> <?= e($c['statusReason']) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header">Company</div>
        <div class="card-body"><dl class="row mb-0 small">
            <dt class="col-5">E-mail</dt><dd class="col-7"><?= e($c['email']) ?></dd>
            <dt class="col-5">Phone</dt><dd class="col-7"><?= e($c['phone'] ?? '—') ?></dd>
            <dt class="col-5">Address</dt><dd class="col-7"><?= e($addr ?: '—') ?></dd>
            <dt class="col-5">Tax number</dt><dd class="col-7"><?= e($c['taxNumber'] ?? '—') ?></dd>
            <dt class="col-5">Currency</dt><dd class="col-7"><?= e($c['settings']['currency']) ?></dd>
            <dt class="col-5">Approved</dt><dd class="col-7"><?= e($fmtDate($c['approvedAt'] ?? null)) ?><?= $d['approvedByName'] ? ' by ' . e($d['approvedByName']) : '' ?></dd>
        </dl></div>
    </div></div>
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header">Owner</div>
        <div class="card-body small">
            <?php if ($d['owner']): $o = $d['owner']; ?>
                <div class="fw-semibold"><?= e($o['name']) ?></div>
                <div><?= e($o['email']) ?></div>
                <div class="text-muted"><?= e($o['phone'] ?? '') ?></div>
                <div class="mt-2">Status: <span class="badge badge-status bg-soft-<?= $o['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e($o['status']) ?></span></div>
                <div class="text-muted mt-1">Last sign-in: <?= e(!empty($o['lastLoginAt']) ? date('d M Y H:i', strtotime($o['lastLoginAt'])) : 'never') ?></div>
                <a class="d-inline-block mt-2" href="<?= e(url('/platform/users?company=' . $c['id'])) ?>">All users of this company</a>
            <?php else: ?><div class="text-muted">No owner account.</div><?php endif; ?>
        </div>
    </div></div>
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">Subscription
            <?php if (in_array('change-plan', $actions, true)): ?>
                <form class="d-flex gap-1" id="plan-form">
                    <select name="plan" class="form-select form-select-sm" aria-label="New plan">
                        <?php foreach ($plans as $p): ?><option value="<?= e($p['code']) ?>"<?= $p['code'] === $sub['planCode'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn btn-sm btn-outline-primary">Change</button>
                </form>
            <?php endif; ?>
        </div>
        <div class="card-body small">
            <div class="fw-semibold fs-6"><?= e($sub['planName'] ?? $sub['planCode']) ?></div>
            <div class="text-muted mb-2"><?= e($c['settings']['currency']) ?> <?= e(number_format((float)$sub['priceMonthly'], 2)) ?> / month since <?= e($fmtDate($sub['startDate'])) ?></div>
            <?php foreach (['users' => 'Active users', 'employees' => 'Employees', 'warehouses' => 'Warehouses'] as $k => $label):
                $used = (int)$d['usage'][$k]; $max = (int)($limits[$k] ?? 0); $pct = $max ? min(100, (int)round($used * 100 / $max)) : 0; ?>
                <div class="d-flex justify-content-between"><span><?= e($label) ?></span><span><?= e($used) ?> / <?= e($max ?: '—') ?></span></div>
                <div class="progress usage-bar mb-2" role="progressbar" aria-label="<?= e($label) ?> usage" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar <?= $pct >= 90 ? 'bg-danger' : ($pct >= 70 ? 'bg-warning' : '') ?>" style="width: <?= $pct ?>%"></div></div>
            <?php endforeach; ?>
        </div>
    </div></div>
</div>

<div class="row g-3">
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header">Data volume</div>
        <ul class="list-group list-group-flush small">
            <?php foreach (['products' => 'Products', 'customers' => 'Customers', 'orders' => 'Sales orders', 'journal' => 'Journal entries'] as $k => $label): ?>
                <li class="list-group-item d-flex justify-content-between"><span><?= e($label) ?></span><span class="fw-semibold"><?= e(number_format((int)$d['usage'][$k])) ?></span></li>
            <?php endforeach; ?>
        </ul>
        <div class="card-header border-top">Subscription history</div>
        <ul class="list-group list-group-flush small">
            <?php foreach (array_reverse($c['subscriptionHistory'] ?? []) as $h): ?>
                <li class="list-group-item d-flex justify-content-between">
                    <span><?= e($h['planCode']) ?> · <?= e(number_format((float)($h['priceMonthly'] ?? 0), 2)) ?></span>
                    <span class="text-muted"><?= e($fmtDate($h['startDate'])) ?> – <?= e(!empty($h['endDate']) ? $fmtDate($h['endDate']) : 'now') ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div></div>
    <div class="col-lg-8"><div class="card h-100">
        <div class="card-header d-flex justify-content-between"><span>Recent activity</span><a class="small" href="<?= e(url('/platform/activity')) ?>">Full log</a></div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>When</th><th>Who</th><th>Event</th></tr></thead>
            <tbody>
            <?php foreach ($d['activity'] as $a): ?>
                <tr><td class="text-nowrap text-muted small"><?= e(date('d M Y H:i', strtotime($a['createdAt']))) ?></td>
                    <td class="small"><?= e($a['actor']['name'] ?? $a['actor']['type'] ?? '—') ?></td>
                    <td class="small"><?= e($a['description']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$d['activity']): ?><tr><td colspan="3"><div class="empty-state"><i class="bi bi-journal"></i>No activity yet.</div></td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div></div>
</div>
