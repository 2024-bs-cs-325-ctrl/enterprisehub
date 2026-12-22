<?php
/** @var array $ctx  page context for the module script (no secrets: ids, permissions, settings) */
?>
<script type="application/json" id="page-data"><?= json_encode($ctx, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<div id="app" data-page="<?= e($ctx['page']) ?>">
    <div class="empty-state"><i class="bi bi-hourglass-split"></i>Loading…</div>
</div>
<noscript><div class="alert alert-warning">This page needs JavaScript.</div></noscript>
