<?php /** @var string $message */ ?>
<div class="error-page">
    <div>
        <i class="bi bi-compass fs-1 text-primary"></i>
        <div class="code text-primary mt-2">404</div>
        <h1 class="h3 mt-3">Page not found</h1>
        <p class="text-muted mb-4"><?= e($message ?: "The page you're looking for doesn't exist or has moved.") ?></p>
        <a class="btn btn-primary" href="<?= e(url('/')) ?>"><i class="bi bi-house me-1"></i>Go to home page</a>
    </div>
</div>
