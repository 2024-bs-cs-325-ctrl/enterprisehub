<?php /** @var array $plans @var string $status */ ?>
<div class="page-header">
    <div><h1>Companies</h1><p class="subtitle">Registrations, subscriptions and account status of every company</p></div>
</div>
<div class="card">
    <form class="card-body border-bottom d-flex flex-wrap gap-2 filter-bar" id="filters" role="search">
        <input type="search" name="search" class="form-control" style="max-width:280px" placeholder="Search name, code or e-mail" aria-label="Search">
        <select name="status" class="form-select" style="max-width:180px" aria-label="Status">
            <option value="">All statuses</option>
            <?php foreach (['pending' => 'Awaiting approval', 'active' => 'Active', 'suspended' => 'Suspended', 'rejected' => 'Rejected'] as $v => $l): ?>
                <option value="<?= e($v) ?>"<?= $status === $v ? ' selected' : '' ?>><?= e($l) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="plan" class="form-select" style="max-width:180px" aria-label="Plan">
            <option value="">All plans</option>
            <?php foreach ($plans as $p): ?><option value="<?= e($p['code']) ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
        </select>
    </form>
    <div id="companies-table"></div>
</div>
