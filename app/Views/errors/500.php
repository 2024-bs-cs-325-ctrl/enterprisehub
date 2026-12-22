<?php /** @var string $message */ ?>
<div class="error-page">
    <div>
        <i class="bi bi-bug fs-1 text-primary"></i>
        <div class="code text-primary mt-2">500</div>
        <h1 class="h3 mt-3">Something went wrong</h1>
        <p class="text-muted mb-4"><?= e($message ?: "An unexpected error occurred. It has been logged; please try again.") ?></p>
        <a class="btn btn-primary" href="<?= e(url('/')) ?>"><i class="bi bi-house me-1"></i>Go to home page</a>
    </div>
</div>
