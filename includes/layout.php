<?php
require_once __DIR__ . '/bootstrap.php';

function render_layout_start(string $title, string $active): void
{
    $user = current_user() ?? [];
    $sections = [
        'WORKSPACE' => [
            ['dashboard', 'Dashboard', 'dashboard/index.php', 'bi-grid-1x2'],
        ],
        'PEOPLE' => [
            ['users', 'User Management', 'users/index.php', 'bi-people'],
        ],
        'OPERATIONS' => [
            ['components', 'Components', 'components/index.php', 'bi-cpu'],
            ['suppliers', 'Suppliers', 'suppliers/index.php', 'bi-truck'],
            ['customers', 'Customers', 'customers/index.php', 'bi-person-lines-fill'],
            ['pcb_models', 'PCB Models & Versions', 'pcb_versions/index.php', 'bi-layers'],
            ['bom', 'BOM', 'bom/index.php', 'bi-list-check'],
            ['inventory', 'INVENTORY', 'inventory/index.php?tab=pcb', 'bi-box-seam'],
            ['material_inward', 'Material Inward', 'material_inward/index.php', 'bi-box-arrow-in-down'],
            ['pcb_inward', 'PCB Inward', 'pcb_inward/index.php', 'bi-box-arrow-in-down-left'],
            ['material_outward', 'Material Outward', 'material_outward/index.php', 'bi-box-arrow-up-right'],
            ['pcb_dispatch', 'PCB Dispatch', 'dispatch/index.php', 'bi-truck-flatbed'],
            ['rejected_materials', 'Rejected Materials', 'quality_control/rejected_materials.php', 'bi-exclamation-triangle'],
            ['rejected_pcbs', 'Rejected PCBs', 'quality_control/rejected_pcbs.php', 'bi-exclamation-diamond'],
            ['manufacturing', 'Production Orders', 'manufacturing/index.php', 'bi-gear'],
            ['production_material_issue', 'Production Material Issue', 'manufacturing/material_issue.php', 'bi-box-arrow-up-right'],
            ['material_disposition', 'Material Returns & Rejections', 'manufacturing/material_disposition.php', 'bi-arrow-return-left'],
            ['quality_control', 'Quality Control', 'quality_control/documents.php', 'bi-clipboard2-check'],
            ['record_documents', 'Record Documents', 'documents/records.php', 'bi-paperclip'],
            ['document_library', 'Work Instructions & SOPs', 'documents/library.php', 'bi-file-earmark-text'],
            ['reports', 'Reports', 'reports/index.php', 'bi-bar-chart'],
            ['traceability', 'Traceability Search', 'traceability/index.php', 'bi-diagram-3'],
        ],
        'SYSTEM' => [
            ['activity_logs', 'Activity Logs', 'activity_logs/index.php', 'bi-journal-text'],
            ['database_migrations', 'Database Migrations', 'database/migrate.php', 'bi-database-gear'],
        ],
    ];

    $flash = consume_flash();
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($title) ?> | PCB Operations</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        <link href="<?= e(APP_BASE) ?>/assets/css/app.css" rel="stylesheet">
    </head>
    <body>
    <div class="app-shell" id="appShell">
        <aside class="sidebar" id="appSidebar" aria-label="Main navigation">
            <a class="brand" href="<?= e(APP_BASE) ?>/dashboard/index.php">
                <span class="brand-mark"><i class="bi bi-cpu-fill"></i></span>
                <span><span class="brand-name d-block">PCB OPERATIONS</span><span class="brand-caption">Manufacturing system</span></span>
            </a>
            <?php foreach ($sections as $section => $links): ?>
                <?php if ($section === 'PEOPLE' && ($user['role'] ?? '') !== 'admin') { continue; } ?>
                <?php if ($section === 'SYSTEM' && ($user['role'] ?? '') !== 'admin') { continue; } ?>
                <div class="nav-section"><?= e($section) ?></div>
                <nav class="sidebar-nav">
                    <?php foreach ($links as [$key, $label, $href, $icon]): ?>
                        <a class="sidebar-link<?= $active === $key ? ' active' : '' ?>" href="<?= e(APP_BASE . '/' . $href) ?>">
                            <i class="bi <?= e($icon) ?>"></i><span><?= e($label) ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endforeach; ?>
            <div class="sidebar-bottom">
                <form method="post" action="<?= e(APP_BASE) ?>/logout.php">
                    <?= csrf_field() ?>
                    <button class="sidebar-logout" type="submit"><i class="bi bi-box-arrow-left"></i><span>Logout</span></button>
                </form>
            </div>
        </aside>
        <button class="sidebar-backdrop" id="sidebarBackdrop" type="button" aria-label="Close navigation"></button>
        <div class="workspace">
            <header class="topbar">
                <div class="d-flex align-items-center gap-3">
                    <button class="mobile-toggle" id="sidebarToggle" type="button" aria-label="Open navigation" aria-expanded="false"><i class="bi bi-list"></i></button>
                    <div><div class="topbar-kicker">PCB Manufacturing</div><div class="topbar-title"><?= e($title) ?></div></div>
                </div>
                <div class="topbar-right">
                    <div class="user-chip">
                        <span class="user-avatar"><i class="bi bi-person-fill"></i></span>
                        <span><span class="user-name d-block"><?= e($user['name'] ?? '') ?></span><span class="user-role d-block"><?= e($user['role'] ?? '') ?></span></span>
                    </div>
                </div>
            </header>
            <main class="page-content">
                <?php if ($flash !== null): ?>
                    <?php $flashType = in_array($flash['type'] ?? '', ['success', 'danger', 'warning', 'info'], true) ? $flash['type'] : 'info'; ?>
                    <div class="alert alert-<?= e($flashType) ?> alert-dismissible fade show" role="alert">
                        <?= e($flash['message'] ?? '') ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
    <?php
}

function render_layout_end(): void
{
    ?>
            </main>
        </div>
    </div>
    <script>
        const shell = document.getElementById('appShell');
        const toggle = document.getElementById('sidebarToggle');
        const backdrop = document.getElementById('sidebarBackdrop');
        const closeNavigation = () => {
            shell.classList.remove('sidebar-open');
            toggle?.setAttribute('aria-expanded', 'false');
        };
        toggle?.addEventListener('click', () => {
            const open = shell.classList.toggle('sidebar-open');
            toggle.setAttribute('aria-expanded', String(open));
        });
        backdrop?.addEventListener('click', closeNavigation);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeNavigation();
        });
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    </body>
    </html>
    <?php
}
