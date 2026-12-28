<?php
require_once __DIR__ . '/includes/layout.php';
require_login();

$modules = [
    'components' => ['Components', 'bi-cpu'],
    'suppliers' => ['Suppliers', 'bi-truck'],
    'pcb_models' => ['PCB Models & Versions', 'bi-layers'],
    'bom' => ['BOM', 'bi-list-check'],
    'inventory' => ['Inventory', 'bi-box-seam'],
    'material_inward' => ['Material Inward', 'bi-box-arrow-in-down'],
    'material_outward' => ['Material Outward', 'bi-box-arrow-up-right'],
    'rejected_materials' => ['Rejected Materials', 'bi-exclamation-triangle'],
    'settings' => ['Settings', 'bi-sliders'],
];

$moduleKey = (string) ($_GET['module'] ?? '');
if (!isset($modules[$moduleKey])) {
    http_response_code(404);
    redirect('dashboard/index.php');
}
[$moduleTitle, $moduleIcon] = $modules[$moduleKey];
render_layout_start($moduleTitle, $moduleKey);
?>
<div class="page-heading">
    <div><h1><?= e($moduleTitle) ?></h1><p>Module status</p></div>
</div>
<section class="panel empty-state" aria-live="polite">
    <span class="coming-soon-mark mb-0"><i class="bi <?= e($moduleIcon) ?>"></i></span>
    <div><strong>Coming Soon</strong><span>This module is not implemented yet. No operational records are available here.</span></div>
</section>
<?php render_layout_end(); ?>
