<?php
/**
 * NOT FOUND - Content File (moop_not_found_page(), lib/functions_display.php)
 *
 * Variables (extracted from $data by render_display_page):
 * - $site
 * - $message  plain text, RAW -- escaped here; '' for the generic wording
 * - $moved    ['label', 'path'] when the address is an old SIMRbase tool (moop_moved_old_tool()), else null
 */
?>
<div class="container mt-5" style="max-width: 640px;">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h4 mb-3"><i class="fa fa-search me-2 text-muted"></i><?= t('Not found') ?></h1>
            <?php if (!empty($moved)): ?>
            <p class="mb-3"><?= t('This address was a tool on the old version of this site. It has a new home:') ?></p>
            <a class="btn btn-moop-teal text-white mb-3" href="<?= htmlspecialchars(moop_url($moved['path'])) ?>">
                <i class="fa fa-arrow-right me-1"></i><?= ['BLAST' => t('Open BLAST'), 'Primer Maker' => t('Open Primer Maker'),
                    'Retrieve Sequences' => t('Open Retrieve Sequences')][$moved['label']] ?? t('Open') ?>
            </a>
            <p class="text-muted small mb-3"><?= t('Please update your bookmark.') ?></p>
            <?php else: ?>
            <p class="mb-3"><?= ($message ?? '') !== '' ? htmlspecialchars($message) : t('There is nothing to open at this address. The link may be old, or the page may have moved.') ?></p>
            <?php include __DIR__ . '/not_found_access_hint.php'; ?>
            <?php endif; ?>
            <a class="btn <?= empty($moved) ? 'btn-moop-teal text-white' : 'btn-outline-secondary' ?>" href="<?= htmlspecialchars(moop_url_base()) ?>/">
                <i class="fa fa-home me-1"></i><?= t('Home') . "\n" ?>
            </a>
        </div>
    </div>
</div>
