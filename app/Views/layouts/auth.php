<?php /** @var string $content */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?= \App\Core\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body>
<div class="auth-wrap">
    <aside class="auth-aside">
        <a href="<?= e(url('/')) ?>" class="d-flex align-items-center gap-2 text-white fw-bold fs-5">
            <span class="brand-mark"><i class="bi bi-hexagon-fill"></i></span> EnterpriseHub
        </a>
        <div>
            <h2 class="mb-4">One platform to run your entire company.</h2>
            <div class="feature"><i class="bi bi-shield-lock"></i><div><strong class="text-white">Isolated by design</strong><br>
                <small>Every company's data is separated at the application and the database level.</small></div></div>
            <div class="feature"><i class="bi bi-diagram-3"></i><div><strong class="text-white">Fully integrated</strong><br>
                <small>HR, inventory, sales, procurement and accounting share one source of truth.</small></div></div>
            <div class="feature"><i class="bi bi-journal-check"></i><div><strong class="text-white">Books that always balance</strong><br>
                <small>Every business event posts a balanced double-entry journal automatically.</small></div></div>
        </div>
        <small class="opacity-75">&copy; <?= date('Y') ?> EnterpriseHub</small>
    </aside>
    <main class="auth-main">
        <?= $content ?>
    </main>
</div>
<?= \App\Core\View::partial('scripts', ['scripts' => ['pages/auth.js']]) ?>
</body>
</html>
