<?php /** @var string $content */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?= \App\Core\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body class="bg-white">
<nav class="navbar navbar-expand-lg landing-nav sticky-top">
    <div class="container">
        <a class="navbar-brand d-flex align-items-center gap-2 fw-bold" href="<?= e(url('/')) ?>">
            <span class="brand-mark"><i class="bi bi-hexagon-fill"></i></span> EnterpriseHub
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav" aria-label="Menu">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="nav">
            <ul class="navbar-nav mx-auto">
                <li class="nav-item"><a class="nav-link" href="#modules">Modules</a></li>
                <li class="nav-item"><a class="nav-link" href="#security">Security</a></li>
                <li class="nav-item"><a class="nav-link" href="#pricing">Pricing</a></li>
            </ul>
            <div class="d-flex gap-2">
                <a class="btn btn-light" href="<?= e(url('/login')) ?>">Sign in</a>
                <a class="btn btn-primary" href="<?= e(url('/register')) ?>">Register company</a>
            </div>
        </div>
    </div>
</nav>
<?= $content ?>
<footer class="border-top py-4">
    <div class="container d-flex flex-wrap justify-content-between gap-2 small text-muted">
        <span>&copy; <?= date('Y') ?> EnterpriseHub — Multi-tenant ERP</span>
        <span><a href="<?= e(url('/platform/login')) ?>" class="text-muted">Platform administration</a></span>
    </div>
</footer>
<?= \App\Core\View::partial('scripts', []) ?>
</body>
</html>
