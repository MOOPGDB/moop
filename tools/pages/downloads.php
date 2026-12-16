<?php
/**
 * DOWNLOADS - Display Page
 * Rendered by tools/downloads.php via display-template.php.
 * Variables available: $download_tree, $assembly_files, $site, $siteTitle, $page_title,
 *                      $context_organism, $context_assembly, $context_group,
 *                      $display_name, $filter_organisms, $organism_common_names
 */
$filter_organisms      = $filter_organisms ?? [];
$organism_common_names = $organism_common_names ?? [];
$has_context = !empty($context_organism) || !empty($context_assembly)
            || !empty($context_group)    || !empty($filter_organisms);
$clear_url   = moop_url_base() . '/tools/downloads.php';
?>
<div class="container mt-5">

  <div class="card shadow-sm mb-4">
    <div class="card-header text-white d-flex align-items-center gap-2 tool-header">
      <?= page_title('Downloads', 'fas fa-download') ?>
      <?= help_modal_trigger('downloads-help', '', 'How to use Downloads') ?>
        <?= page_purpose('Browse and download genome sequence and annotation files for organisms you have access to.', '', false, false) ?>
    </div>
    <?= tool_page_blurb('downloads') ?>
  </div>

  <?php if ($has_context): ?>
  <div class="alert alert-info d-flex align-items-center py-2 mb-3">
    <i class="fas fa-filter me-2 flex-shrink-0"></i>
    <span class="me-3">
      <?= t('Filtered to:') . "\n" ?>
      <?php
        $parts = [];
        if (!empty($display_name)) {
            $parts[] = '<strong>' . htmlspecialchars($display_name) . '</strong>';
        } elseif (!empty($context_group)) {
            $parts[] = t_markup('group %s', '<strong>' . htmlspecialchars($context_group) . '</strong>');
        } elseif (!empty($filter_organisms)) {
            $n = count($filter_organisms);
            if ($n === 1) {
                $parts[] = '<strong><em>' . htmlspecialchars(str_replace('_', ' ', $filter_organisms[0])) . '</em></strong>';
            } elseif ($n <= 3) {
                $names = array_map(fn($o) => '<em>' . htmlspecialchars(str_replace('_', ' ', $o)) . '</em>', $filter_organisms);
                $parts[] = implode(', ', $names);
            } else {
                $parts[] = '<strong>' . t('%d organisms', $n) . '</strong>';
            }
        } elseif (!empty($context_organism)) {
            $parts[] = '<strong><em>' . htmlspecialchars(str_replace('_', ' ', $context_organism)) . '</em></strong>';
        }
        if (!empty($context_assembly)) $parts[] = t_markup('assembly %s', '<strong>' . htmlspecialchars($context_assembly) . '</strong>');
        if (!empty($context_gene_set)) $parts[] = t_markup('gene set %s', '<strong>' . htmlspecialchars($context_gene_set) . '</strong>');
        echo implode(', ', $parts);
      ?>
    </span>
    <a href="<?= htmlspecialchars($clear_url) ?>" class="btn btn-sm btn-outline-secondary ms-auto flex-shrink-0">
      <i class="fas fa-times me-1"></i><?= t('Clear filter') . "\n" ?>
    </a>
  </div>
  <?php endif; ?>

  <?php if (empty($download_tree)): ?>
    <div class="alert alert-info">
      <i class="fas fa-info-circle me-1"></i>
      <?= (!empty($context_organism)
          ? t('No downloadable files were found for your current access level for %s.', str_replace('_', ' ', $context_organism))
          : t('No downloadable files were found for your current access level.')) . "\n" ?>
    </div>
  <?php else: ?>

  <!-- Controls -->
  <div class="row align-items-center mb-3 g-2">
    <?php if (count($download_tree) > 1): ?>
    <div class="col-md-4 col-lg-3">
      <input type="text" id="organism-filter" class="form-control form-control-sm"
             placeholder="<?= t('Filter organisms…') ?>" autocomplete="off">
    </div>
    <?php endif; ?>
    <div class="col d-flex gap-2 flex-wrap">
      <button id="expand-all-btn" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-chevron-down me-1"></i><?= t('Expand All') . "\n" ?>
      </button>
      <button id="collapse-all-btn" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-chevron-right me-1"></i><?= t('Collapse All') . "\n" ?>
      </button>
      <button id="select-all-btn" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-check-square me-1"></i><?= t('Select All') . "\n" ?>
      </button>
      <button id="deselect-all-btn" class="btn btn-sm btn-outline-secondary">
        <i class="far fa-square me-1"></i><?= t('Deselect All') . "\n" ?>
      </button>
      <button id="download-selected-btn" class="btn btn-sm fw-semibold text-white btn-moop-action" disabled>
        <i class="fas fa-download me-1"></i>Download Selected
        (<span id="selected-count">0</span> <?= t('files') ?><span id="selected-size-label"></span>)
      </button>
    </div>
  </div>

  <?php
  // One file row, used for gene-set files AND assembly-level files (the genome). An
  // assembly-level row has no gene set: its URL omits gene_set, so download_file.php
  // serves it from {organism}/{assembly}/ under has_assembly_access(), and it carries no
  // data-gs-id, so downloads.js cascades it from the assembly checkbox only.
  $render_file_row = function (array $file, string $file_id, string $org_id, string $asm_id,
                               string $gs_id, string $organism, string $assembly, string $gene_set) use ($site) {
      $dl_url = moop_url_base() . '/api/download_file.php'
              . '?organism=' . urlencode($organism)
              . '&assembly=' . urlencode($assembly)
              . ($gene_set !== '' ? '&gene_set=' . urlencode($gene_set) : '')
              . '&filename=' . urlencode($file['name']);
  ?>
                    <div class="d-flex align-items-center py-1 px-2 file-row border-bottom">
                      <input type="checkbox"
                             class="form-check-input me-2 flex-shrink-0 file-checkbox"
                             id="cb-<?= $file_id ?>"
                             data-org-id="<?= $org_id ?>"
                             data-asm-id="<?= $asm_id ?>"
                             <?php if ($gs_id !== ''): ?>data-gs-id="<?= $gs_id ?>"<?php endif; ?>
                             data-download-url="<?= htmlspecialchars($dl_url) ?>"
                             data-organism="<?= htmlspecialchars($organism) ?>"
                             data-assembly="<?= htmlspecialchars($assembly) ?>"
                             data-gene-set="<?= htmlspecialchars($gene_set) ?>"
                             data-filename="<?= htmlspecialchars($file['name']) ?>"
                             data-size="<?= $file['size'] ?>">
                      <a href="<?= htmlspecialchars($dl_url) ?>"
                         class="me-auto text-decoration-none file-link<?= !empty($file['color_class']) ? ' ' . htmlspecialchars($file['color_class']) : '' ?>"
                         download="<?= htmlspecialchars($file['name']) ?>">
                        <i class="fas fa-file me-1 text-muted small"></i><?= htmlspecialchars($file['name']) ?>
                      </a>
                      <span class="badge bg-secondary ms-3 flex-shrink-0">
                        <?= htmlspecialchars($file['size_label']) ?>
                      </span>
                    </div>
  <?php }; ?>

  <!-- Download tree -->
  <div id="download-tree">
    <?php $org_idx = 0; foreach ($download_tree as $organism => $assemblies): $org_idx++; ?>
    <?php
      $org_id          = 'org_' . $org_idx;
      $org_display     = str_replace('_', ' ', $organism);
      $org_common_name = $organism_common_names[$organism] ?? '';
      $show_common     = $org_common_name !== ''
                      && strtolower($org_common_name) !== strtolower($org_display);
    ?>

    <div class="organism-block card mb-2"
         data-organism-name="<?= htmlspecialchars(strtolower($org_display)) ?>"
         data-common-name="<?= htmlspecialchars(strtolower($org_common_name)) ?>">

      <!-- Organism header -->
      <div class="card-header d-flex align-items-center py-2 organism-header"
           style="cursor:pointer;"
           data-collapse-target="#<?= $org_id ?>">
        <input type="checkbox"
               class="form-check-input me-2 flex-shrink-0 org-checkbox"
               id="cb-<?= $org_id ?>"
               data-org-id="<?= $org_id ?>"
               title="<?= t('Select every file in this group') ?>">
        <span class="form-check-label fw-bold me-auto mb-0 user-select-none"
               style="cursor:pointer;">
          <em><?= htmlspecialchars($org_display) ?></em><?php if ($show_common): ?><small class="text-muted fw-normal"> · <?= htmlspecialchars($org_common_name) ?></small><?php endif; ?>
        </span>
        <small class="text-muted me-3 flex-shrink-0">
          <?= count($assemblies) ?> assembl<?= count($assemblies) !== 1 ? 'ies' : 'y' ?>
        </small>
        <i class="fas fa-chevron-down toggle-icon text-muted"></i>
      </div>

      <!-- Assemblies collapse -->
      <div class="collapse" id="<?= $org_id ?>">
        <div class="card-body py-1 px-2">
          <?php $asm_idx = 0; foreach ($assemblies as $assembly => $gene_sets): $asm_idx++; ?>
          <?php $asm_id = $org_id . '_asm_' . $asm_idx;
                $asm_level       = $assembly_files[$organism][$assembly] ?? null;
                $asm_total_files = array_sum(array_column($gene_sets, 'file_count'))
                                 + ($asm_level['file_count'] ?? 0);
          ?>

          <div class="assembly-block mb-1">
            <!-- Assembly header -->
            <div class="d-flex align-items-center px-2 rounded dl-asm-bar"
                 style="cursor:pointer; background:#d97706; color:white; padding-top:2px; padding-bottom:2px;"
                 data-collapse-target="#<?= $asm_id ?>">
              <input type="checkbox"
                     class="form-check-input me-2 flex-shrink-0 asm-checkbox"
                     id="cb-<?= $asm_id ?>"
                     data-org-id="<?= $org_id ?>"
                     data-asm-id="<?= $asm_id ?>"
               title="<?= t('Select every file in this group') ?>">
              <span class="form-check-label fw-semibold me-auto mb-0 user-select-none text-white"
                     style="cursor:pointer;">
                <?= htmlspecialchars($assembly_labels[$organism][$assembly] ?? $assembly) ?>
              </span>
              <small class="me-3 flex-shrink-0" style="opacity:0.8;">
                <?= $asm_total_files ?> file<?= $asm_total_files !== 1 ? 's' : '' ?>
              </small>
              <i class="fas fa-chevron-down toggle-icon text-white"></i>
            </div>

            <!-- Gene sets collapse -->
            <div class="collapse" id="<?= $asm_id ?>">
              <?php if ($asm_level): ?>
              <!-- Assembly-level files (the genome FASTA) — shared by every gene set below -->
              <div class="ps-3">
                <div class="ps-2 pt-1">
                  <div class="small text-muted px-2"><?= t('Assembly files · shared by all gene sets') ?></div>
                  <?php foreach ($asm_level['files'] as $fi => $file) {
                      $render_file_row($file, $asm_id . '_af' . $fi, $org_id, $asm_id, '', $organism, $assembly, '');
                  } ?>
                </div>
              </div>
              <?php endif; ?>
              <?php $gs_idx = 0; foreach ($gene_sets as $gene_set => $asm_data): $gs_idx++; ?>
              <?php $gs_id = $asm_id . '_gs_' . $gs_idx; ?>
              <div class="ps-3">
                <!-- Gene set header -->
                <div class="d-flex align-items-center px-2 rounded gs-header"
                     style="cursor:pointer; background:#e11d48; color:white; padding-top:2px; padding-bottom:2px;"
                     data-collapse-target="#<?= $gs_id ?>">
                  <input type="checkbox"
                         class="form-check-input me-2 flex-shrink-0 gs-checkbox"
                         id="cb-<?= $gs_id ?>"
                         data-org-id="<?= $org_id ?>"
                         data-asm-id="<?= $asm_id ?>"
                         data-gs-id="<?= $gs_id ?>"
               title="<?= t('Select every file in this group') ?>">
                  <span class="form-check-label fw-semibold me-auto mb-0 user-select-none text-white"
                         style="cursor:pointer;">
                    <span class="badge bg-gene-set me-1" style="font-size:0.7rem;"><?= t('Gene Set') ?></span><?= htmlspecialchars($gene_set) ?>
                  </span>
                  <small class="me-3 flex-shrink-0" style="opacity:0.8;">
                    <?= $asm_data['file_count'] ?> file<?= $asm_data['file_count'] !== 1 ? 's' : '' ?>,
                    <?= htmlspecialchars($asm_data['total_label']) ?>
                  </small>
                  <i class="fas fa-chevron-down toggle-icon text-white"></i>
                </div>
                <div class="collapse" id="<?= $gs_id ?>">
                  <div class="ps-2 pt-1">
                    <?php foreach ($asm_data['files'] as $fi => $file) {
                        $render_file_row($file, $gs_id . '_f' . $fi, $org_id, $asm_id, $gs_id, $organism, $assembly, $gene_set);
                    } ?>
                  </div>
                </div><!-- end gene set block -->
              </div>
              <?php endforeach; ?>
            </div><!-- end gene sets collapse -->

          </div><!-- end assembly-block -->
          <?php endforeach; ?>

          <?php if (!empty($older_versions[$organism])): ?>
          <!-- Older versions: download-only archives of replaced gene sets (tools/downloads.php).
               Links only, no checkboxes: they are not current data, and the zip endpoint does
               not serve them. Grey, not the gene-set colour, so they never read as current. -->
          <div class="mt-2 mb-1">
            <div class="small fw-semibold text-muted px-2">
              <i class="fas fa-history me-1"></i><?= t('Older versions — download only') . "\n" ?>
            </div>
            <div class="small text-muted px-2 mb-1">
              <?= t('Replaced gene sets, kept so earlier work can be reproduced. They have no gene pages, search or genome browser tracks on this site. Their coordinates belong to the genome named on each one, which may not be a genome on this site. Read the README first.') . "\n" ?>
            </div>
            <?php foreach ($older_versions[$organism] as $oi => $ov): $ov_id = $org_id . '_old_' . $oi; ?>
            <div class="ps-3 mb-1">
              <div class="d-flex align-items-center px-2 rounded bg-secondary text-white flex-wrap"
                   style="cursor:pointer; padding-top:2px; padding-bottom:2px;"
                   data-collapse-target="#<?= $ov_id ?>">
                <span class="fw-semibold me-auto user-select-none">
                  <span class="badge bg-light text-dark me-1" style="font-size:0.7rem;"><?= t('Older version') ?></span><?= htmlspecialchars($ov['gene_set_label']) ?>
                  <small class="fw-normal" style="opacity:0.85;"> · <?= t('on %s', $ov['genome']) ?></small>
                </span>
                <small class="me-3 flex-shrink-0" style="opacity:0.8;">
                  <?= $ov['file_count'] === 1 ? t('%d file, %s', 1, $ov['total_label'])
                                              : t('%d files, %s', $ov['file_count'], $ov['total_label']) ?>
                </small>
                <i class="fas fa-chevron-down toggle-icon text-white"></i>
              </div>
              <div class="collapse" id="<?= $ov_id ?>">
                <div class="ps-2 pt-1">
                  <?php if ($ov['genome_url'] !== ''): ?>
                  <div class="small px-2 py-1">
                    <?= t('Genome sequence (not included here):') ?>
                    <a href="<?= htmlspecialchars($ov['genome_url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($ov['assembly']) ?> <?= t('at NCBI') ?> <i class="fas fa-external-link-alt small"></i></a>
                  </div>
                  <?php endif; ?>
                  <?php foreach ($ov['files'] as $file):
                      $ov_url = moop_url_base() . '/api/download_file.php'
                              . '?organism=' . urlencode($organism)
                              . '&assembly=' . urlencode($ov['assembly'])
                              . '&gene_set=' . urlencode($ov['gene_set'])
                              . '&older=1'
                              . '&filename=' . urlencode($file['name']);
                  ?>
                  <div class="d-flex align-items-center py-1 px-2 file-row border-bottom">
                    <a href="<?= htmlspecialchars($ov_url) ?>"
                       class="me-auto text-decoration-none file-link ms-4<?= !empty($file['color_class']) ? ' ' . htmlspecialchars($file['color_class']) : '' ?><?= $file['name'] === 'README.txt' ? ' fw-semibold' : '' ?>"
                       download="<?= htmlspecialchars($file['name']) ?>">
                      <i class="fas fa-file me-1 text-muted small"></i><?= htmlspecialchars($file['name']) ?>
                    </a>
                    <span class="badge bg-secondary ms-3 flex-shrink-0"><?= htmlspecialchars($file['size_label']) ?></span>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div><!-- end organism collapse -->

    </div><!-- end organism-block -->
    <?php endforeach; ?>
  </div><!-- end #download-tree -->

  <?php endif; ?>
</div>

<?php
// How-to help, opened by the (i) on the page header. Replaces a hand-rolled data-bs-html
// popover that needed a per-page init (downloads.js, now removed).
echo help_modal(
    'downloads-help',
    'How to use Downloads',
    [[
        'heading' => '',
        'cards'   => [
            ['label' => 'Browse the tree',    'text' => 'Files are organized organism → assembly → gene set. Expand a level to see what is inside.'],
            ['label' => 'Select at any level', 'text' => 'Tick individual files, or the box at an organism, assembly or gene-set level to take everything within it.'],
            ['label' => 'Download as a zip',   'text' => 'With files selected, Download Selected fetches them all at once in a single zip.'],
            ['label' => 'Find things fast',    'text' => 'Expand / Collapse All moves through large trees quickly, and the filter box narrows by organism name.'],
        ],
    ]],
    ['intro' => 'Browse and download genome sequence and annotation files.']
);
?>
