<?php /** @var array $companies */ ?>
<div class="page-header">
    <div><h1>Activity log</h1><p class="subtitle">Audit trail of sign-ins, approvals, plan changes and business events across the platform</p></div>
</div>
<div class="card">
    <form class="card-body border-bottom d-flex flex-wrap gap-2 filter-bar" id="filters" role="search">
        <input type="search" name="search" class="form-control" style="max-width:240px" placeholder="Search description" aria-label="Search">
        <select name="company" class="form-select" style="max-width:220px" aria-label="Company">
            <option value="">All companies</option><option value="platform">Platform only</option>
            <?php foreach ($companies as $c): ?><option value="<?= e($c['id']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <select name="actor" class="form-select" style="max-width:170px" aria-label="Actor">
            <option value="">All actors</option><option value="user">Company users</option><option value="platform_admin">Platform admins</option><option value="system">System</option>
        </select>
        <select name="action" class="form-select" style="max-width:170px" aria-label="Event type">
            <option value="">All events</option><option value="auth.">Sign-in / out</option><option value="tenant.">Company status</option>
            <option value="user.">Users</option><option value="backup.">Backups</option><option value="plan.">Plans</option>
        </select>
        <input type="date" name="from" class="form-control" style="max-width:160px" aria-label="From">
        <input type="date" name="to" class="form-control" style="max-width:160px" aria-label="To">
    </form>
    <div id="activity-table"></div>
</div>
