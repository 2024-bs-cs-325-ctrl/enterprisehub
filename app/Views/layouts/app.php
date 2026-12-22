<?php
/** @var string $content */
use App\Core\TenantContext;

$isPlatform = TenantContext::isPlatformAdmin();
$nav = (require APP_PATH . '/Config/navigation.php')[$isPlatform ? 'platform' : 'tenant'];
$path = \App\Core\Request::capture()->path();
$person = $isPlatform ? TenantContext::admin() : TenantContext::user();
$initials = implode('', array_map(fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/', trim($person['name'] ?? '?')), 0, 2)));
$tenant = TenantContext::tenant();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?= \App\Core\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body data-authenticated="1" data-login-url="<?= $isPlatform ? '/platform/login' : '/login' ?>">
<div class="app-shell">
    <aside class="sidebar">
        <a class="sidebar-brand" href="<?= e(url($isPlatform ? '/platform' : '/dashboard')) ?>">
            <span class="brand-mark"><i class="bi bi-hexagon-fill"></i></span> EnterpriseHub
        </a>
        <div class="sidebar-tenant">
            <?php if ($isPlatform): ?>
                <div class="name"><i class="bi bi-shield-check me-1"></i>Platform administration</div>
                <div class="meta">Super Administrator</div>
            <?php else: ?>
                <div class="name text-truncate"><?= e($tenant['name']) ?></div>
                <div class="meta">Code: <?= e($tenant['slug']) ?> · <?= e($tenant['plan']['name'] ?? 'No plan') ?></div>
            <?php endif; ?>
        </div>
        <nav class="sidebar-nav">
            <?php foreach ($nav as $section):
                $items = array_filter($section['items'], fn($i) => $i['perm'] === null || TenantContext::canAny(...(array)$i['perm']));
                if (!$items) continue; ?>
                <div class="sidebar-section"><?= e($section['section']) ?></div>
                <?php foreach ($items as $item):
                    $active = $path === $item['url'] || ($item['url'] !== '/platform' && $item['url'] !== '/dashboard' && str_starts_with($path, $item['url'] . '/')); ?>
                    <a class="sidebar-link<?= $active ? ' active' : '' ?>" href="<?= e(url($item['url'])) ?>">
                        <i class="bi <?= e($item['icon']) ?>"></i><span><?= e($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">EnterpriseHub ERP · v1.0</div>
    </aside>
    <div class="sidebar-backdrop"></div>

    <div class="main">
        <header class="topbar">
            <button class="btn btn-light d-lg-none" data-sidebar-toggle aria-label="Toggle navigation"><i class="bi bi-list"></i></button>
            <h1 class="page-title"><?= e($title ?? '') ?></h1>
            <div class="ms-auto d-flex align-items-center gap-3">
                <?php if (!$isPlatform): ?>
                <div class="dropdown" id="notif-bell">
                    <button class="btn btn-light position-relative" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications">
                        <i class="bi bi-bell"></i>
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none" data-count></span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end shadow-sm notif-menu p-0">
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <strong>Notifications</strong>
                            <button class="btn btn-link btn-sm p-0" data-read-all>Mark all read</button>
                        </div>
                        <div data-list><div class="text-muted small p-3">Loading…</div></div>
                        <a class="d-block text-center small py-2 border-top" href="<?= e(url('/notifications')) ?>">View all</a>
                    </div>
                </div>
                <?php endif; ?>
                <div class="dropdown">
                    <button class="btn btn-link p-0 d-flex align-items-center gap-2 text-body" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="avatar"><?= e($initials) ?></span>
                        <span class="d-none d-md-block text-start lh-sm">
                            <span class="fw-semibold d-block"><?= e($person['name']) ?></span>
                            <small class="text-muted"><?= e($isPlatform ? 'Super Administrator' : implode(', ', array_column(TenantContext::roles(), 'name'))) ?></small>
                        </span>
                        <i class="bi bi-chevron-down small text-muted"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                        <li><h6 class="dropdown-header"><?= e($person['email']) ?></h6></li>
                        <?php if (!$isPlatform): ?>
                        <li><a class="dropdown-item" href="<?= e(url('/profile')) ?>"><i class="bi bi-person me-2"></i>My profile</a></li>
                        <li><a class="dropdown-item" href="<?= e(url('/me')) ?>"><i class="bi bi-person-workspace me-2"></i>My workspace</a></li>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger" href="#" data-logout="<?= $isPlatform ? '/api/platform/auth/logout' : '/api/auth/logout' ?>">
                            <i class="bi bi-box-arrow-right me-2"></i>Sign out</a></li>
                    </ul>
                </div>
            </div>
        </header>
        <main class="content">
            <?= $content ?>
        </main>
    </div>
</div>
<?= \App\Core\View::partial('scripts', ['scripts' => array_merge($scripts ?? [], $isPlatform ? [] : ['bell.js']), 'charts' => $charts ?? false]) ?>
</body>
</html>
