<?php /** @var string $message */ ?>
<div class="error-page">
    <div>
        <i class="bi bi-shield-lock fs-1 text-primary"></i>
        <div class="code text-primary mt-2">403</div>
        <h1 class="h3 mt-3">Access denied</h1>
        <p class="text-muted mb-4"><?= e($message ?: "You don't have permission to open this page.") ?></p>
        <a class="btn btn-primary" href="<?= e(url('/')) ?>"><i class="bi bi-house me-1"></i>Go to home page</a>
    </div>
</div>
