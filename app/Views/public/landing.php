<?php /** @var array $plans */ ?>
<section class="hero">
    <div class="container">
        <div class="row align-items-center g-5">
            <div class="col-lg-7">
                <span class="badge bg-soft-primary mb-3">Multi-tenant ERP · HR · Inventory · Sales · Procurement · Finance</span>
                <h1 class="mb-3">Run your whole company on <span class="gradient-text">one connected platform</span>.</h1>
                <p class="lead mb-4">EnterpriseHub gives every company its own secure workspace — people, stock, customers,
                    suppliers and the books — all updated together in real time.</p>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary btn-lg" href="<?= e(url('/register')) ?>"><i class="bi bi-building-add me-1"></i>Register your company</a>
                    <a class="btn btn-light btn-lg" href="<?= e(url('/login')) ?>">Sign in</a>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <span class="stat-icon bg-soft-success rounded-3 p-2"><i class="bi bi-arrow-repeat"></i></span>
                        <strong>One sale, five updates — in one transaction</strong>
                    </div>
                    <ol class="small text-muted mb-0 ps-3">
                        <li class="mb-1">Stock is checked and locked in the warehouse</li>
                        <li class="mb-1">A stock movement is written; on-hand quantity updates</li>
                        <li class="mb-1">The invoice is issued to the customer</li>
                        <li class="mb-1">Revenue, receivable and tax are posted</li>
                        <li>Cost of goods sold and inventory are posted — books stay balanced</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="section" id="modules">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="section-title">Every core business function</h2>
            <p class="text-muted">Integrated modules that share one database and one source of truth.</p>
        </div>
        <div class="row g-4">
            <?php foreach ([
                ['bi-people', 'primary', 'Human resources', 'Employees, departments, attendance, leave approvals, payroll with salary history, and performance reviews.'],
                ['bi-box-seam', 'success', 'Inventory', 'Products, categories, multiple warehouses, transfers, adjustments, low-stock alerts and valuation.'],
                ['bi-cart-check', 'info', 'Sales', 'Customers, sales orders, invoices as PDF, payment tracking and customer balances.'],
                ['bi-truck', 'warning', 'Procurement', 'Suppliers, purchase requests, purchase orders, goods receipts, supplier invoices and payments.'],
                ['bi-journal-text', 'danger', 'Finance & accounting', 'Chart of accounts, double-entry journals, ledger, receivables, payables, P&L and balance sheet.'],
                ['bi-graph-up-arrow', 'secondary', 'Reports & analytics', 'Live dashboards, monthly revenue, expenses and profit, with CSV export.'],
            ] as [$icon, $tone, $name, $desc]): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="card feature-card">
                        <div class="icon bg-soft-<?= e($tone) ?>"><i class="bi <?= e($icon) ?>"></i></div>
                        <h5><?= e($name) ?></h5>
                        <p class="text-muted mb-0"><?= e($desc) ?></p>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section bg-light" id="security">
    <div class="container">
        <div class="row g-5 align-items-center">
            <div class="col-lg-5">
                <h2 class="section-title">Your data stays yours</h2>
                <p class="text-muted">Companies share the platform, never their data. Isolation is enforced in three independent layers.</p>
            </div>
            <div class="col-lg-7">
                <div class="row g-3">
                    <?php foreach ([
                        ['bi-person-badge', 'Session-bound company', 'Your company is identified from your secure server session — never from anything the browser sends.'],
                        ['bi-diagram-2', 'Database-enforced', 'Schema validators and company-scoped unique indexes in MongoDB reject inconsistent or duplicate data.'],
                        ['bi-key', 'Role-based access', 'Granular permissions per role, CSRF protection, hashed passwords and a full audit trail.'],
                        ['bi-arrow-counterclockwise', 'All-or-nothing transactions', 'Multi-step operations commit completely or roll back completely.'],
                    ] as [$icon, $name, $desc]): ?>
                        <div class="col-sm-6">
                            <div class="card p-3 h-100">
                                <i class="bi <?= e($icon) ?> fs-4 text-primary mb-2"></i>
                                <strong><?= e($name) ?></strong>
                                <small class="text-muted"><?= e($desc) ?></small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="section" id="pricing">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="section-title">Simple plans</h2>
            <p class="text-muted">Start free; upgrade as your team grows.</p>
        </div>
        <div class="row g-4 justify-content-center">
            <?php foreach ($plans as $i => $p): $featured = $p['code'] === 'premium'; ?>
                <div class="col-md-6 col-lg-3">
                    <div class="card plan-card<?= $featured ? ' featured' : '' ?>">
                        <?php if ($featured): ?><span class="badge bg-primary align-self-start mb-2">Most popular</span><?php endif; ?>
                        <h5 class="mb-1"><?= e($p['name']) ?></h5>
                        <p class="text-muted small"><?= e($p['description']) ?></p>
                        <div class="plan-price mb-3">$<?= e(number_format((float)$p['price_monthly'], 0)) ?><small class="fs-6 text-muted fw-normal">/month</small></div>
                        <ul class="list-unstyled small mb-4">
                            <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i><?= e(number_format((int)$p['max_users'])) ?> users</li>
                            <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i><?= e(number_format((int)$p['max_employees'])) ?> employees</li>
                            <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i><?= e(number_format((int)$p['max_warehouses'])) ?> warehouses</li>
                            <li><i class="bi bi-check2 text-success me-1"></i>All modules included</li>
                        </ul>
                        <a class="btn <?= $featured ? 'btn-primary' : 'btn-outline-primary' ?> w-100 mt-auto"
                           href="<?= e(url('/register?plan=' . rawurlencode($p['code']))) ?>">Choose <?= e($p['name']) ?></a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
