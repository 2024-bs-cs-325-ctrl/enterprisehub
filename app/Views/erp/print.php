<?php
/** @var array $ctx  Printable document shell: invoice or purchase order, filled by erp/print.js */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?= \App\Core\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body class="print-body">
<script type="application/json" id="page-data"><?= json_encode($ctx, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<div class="print-toolbar d-print-none">
    <button class="btn btn-primary btn-sm" id="print-btn"><i class="bi bi-printer me-1"></i>Print / Save as PDF</button>
    <button class="btn btn-light btn-sm" id="close-btn">Close</button>
</div>
<div id="doc" class="print-doc"><div class="text-muted p-5 text-center">Loading…</div></div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/table.js')) ?>"></script>
<script src="<?= e(asset('js/erp/print.js')) ?>"></script>
</body>
</html>
