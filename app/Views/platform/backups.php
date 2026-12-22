<?php /** @var array $companies */ ?>
<div class="page-header">
    <div><h1>Backups</h1><p class="subtitle">Stored outside the web root in storage/backups; downloads require a platform administrator session.</p></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h6 class="fw-semibold"><i class="bi bi-database-down me-1"></i>Full database backup</h6>
        <p class="text-muted small">A <code>mongodump</code> archive (gzip) of every collection. Restore with
            <code>mongorestore --archive=FILE --gzip --drop</code>.</p>
        <button class="btn btn-primary" id="backup-full">Create full backup</button>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h6 class="fw-semibold"><i class="bi bi-building-down me-1"></i>One company</h6>
        <p class="text-muted small">Every document of one company as gzip'd Extended JSON lines (types such as ObjectId, Decimal128 and dates preserved).</p>
        <div class="d-flex gap-2">
            <select class="form-select" id="backup-company" aria-label="Company">
                <option value="">Choose a company…</option>
                <?php foreach ($companies as $c): ?><option value="<?= e($c['id']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-outline-primary text-nowrap" id="backup-tenant">Export company</button>
        </div>
    </div></div></div>
</div>
<div class="card"><div class="card-header">Backup history</div><div id="backups-table"></div></div>
