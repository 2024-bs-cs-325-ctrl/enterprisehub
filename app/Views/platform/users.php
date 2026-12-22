<?php /** @var array $companies @var string $company */ ?>
<div class="page-header">
    <div><h1>Users</h1><p class="subtitle">User accounts of all companies. Password hashes are never shown.</p></div>
</div>
<div class="card">
    <form class="card-body border-bottom d-flex flex-wrap gap-2 filter-bar" id="filters" role="search">
        <input type="search" name="search" class="form-control" style="max-width:280px" placeholder="Search name or e-mail" aria-label="Search">
        <select name="company" class="form-select" style="max-width:240px" aria-label="Company">
            <option value="">All companies</option>
            <?php foreach ($companies as $c): ?><option value="<?= e($c['id']) ?>"<?= $company === $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <select name="status" class="form-select" style="max-width:160px" aria-label="Status">
            <option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option>
        </select>
    </form>
    <div id="users-table"></div>
</div>
