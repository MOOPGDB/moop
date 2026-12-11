<?php
/**
 * Rosetta Stone ID Translator -- content file (controller: tools/crosswalk.php).
 * Variables: $organism, $organisms, $sources [name => label], $source_groups (lib: moop_crosswalk_source_groups),
 *            $ids_text, $into, $result (null before
 *            a search), $too_many, $tool_title, $always [source names], $source_about [name => url],
 *            $max_ids, $max_rows, $bulk_turnstile_key ('' = no human check on the whole-list file)
 */
$self = moop_url_base() . '/tools/crosswalk.php';
$a = function (array $l): string {   // one id, linked when it has somewhere to go
    $id = htmlspecialchars($l['id']);
    if ($l['url'] === '') return $id;
    return '<a href="' . htmlspecialchars($l['url']) . '"' . ($l['external'] ? ' target="_blank" rel="noopener"' : '') . '>' . $id . '</a>';
};
$src_cell = function (string $s) use ($sources, $source_about): string {
    $label = '<span title="' . htmlspecialchars($sources[$s] ?? $s) . '">' . htmlspecialchars($s) . '</span>';
    $about = $source_about[$s] ?? '';
    return $about !== '' && preg_match('#^https://#', $about) ? '<a href="' . htmlspecialchars($about) . '" target="_blank" rel="noopener" title="' . htmlspecialchars($sources[$s] ?? $s) . '">' . htmlspecialchars($s) . '</a>' : $label;
};
?>
<div class="container py-3">
  <div class="card shadow-sm mb-4">
    <div class="card-header text-white d-flex align-items-center gap-2 tool-header">
      <?= page_title(t_plain($tool_title)) ?>
      <?= help_modal_trigger('crosswalk-help', '', 'How the Rosetta Stone ID Translator works') ?>
      <?= page_purpose('Translate IDs between the transcriptomes, gene sets, ESTs and arrays of one species, to the same gene in each.', '', false, false) ?>
    </div>
    <?= tool_page_blurb('crosswalk') ?>
  </div>
  <?php
  echo help_modal('crosswalk-help', 'How the Rosetta Stone ID Translator works', [[
      'heading' => '',
      'cards'   => [
          ['label' => 'Within one species', 'text' => 'Every source here is the organism you chose. The translator finds the same gene under its other names in that species. It never links genes of different species: for those, see Orthologs in related species on a gene page.'],
          ['label' => 'What you can paste', 'text' => 'IDs of any kind, one or many: transcripts from older transcriptomes, ESTs, microarray probes, gene models, GenBank accessions. Upper or lower case both work.'],
          ['label' => 'How an ID is translated', 'text' => 'The sequences of every source were aligned to this species\' reference genome. An ID maps to a reference gene when its alignment overlaps one of that gene\'s exons (on the same strand, where the source has one) by at least 100 bases, or matches an exon exactly. IDs that reach the same reference gene are treated as the same gene.'],
          ['label' => 'Microarray probes, older IDs', 'text' => 'Probes are too short for that: they map where they align at 95% identity or better and touch an exon. For some species, a few older IDs that do not align at all keep an earlier mapping onto a transcriptome.'],
          ['label' => 'What the table shows', 'text' => 'For each ID: the source it comes from, its reference gene with that gene\'s transcripts and description, and the IDs of the same gene in the sources you ticked. Nothing ticked: just the reference genes.'],
          ['label' => 'See alignments', 'text' => 'Under a reference gene: opens the genome browser at that gene, with the alignments of the From and To IDs shown as tracks. Use it to check a translation, for example whether both IDs cover the same exons. It appears where those alignments are in the genome browser.'],
          ['label' => 'Links', 'text' => 'IDs of genes on this site open their gene page. IDs from NCBI and WormBase ParaSite open there. Other IDs are plain text: their old websites no longer answer.'],
      ],
  ]], ['intro' => 'One gene, many names, one species: paste IDs and see what each is called in the other sources of that species.']);
  // The downloads' columns (lib/crosswalk.php moop_crosswalk_pairs_tsv), from the table's and the whole-list card's headers.
  echo help_modal('crosswalk-download-help', 'What is in the download', [[
      'heading' => '',
      'cards'   => [
          ['label' => 'your_id, from_source', 'text' => 'The ID as you typed it, and the source it comes from.'],
          ['label' => 'to_source, to_id', 'text' => 'An ID of the same gene in a source you ticked. These columns are left out when nothing is ticked.'],
          ['label' => 'mapped_through', 'text' => 'The reference genes that both IDs map to. For Schmidtea mediterranea these are S3 genes on haplotype 1 (h1…) and haplotype 2 (h2…): the ID says which.'],
          ['label' => 'description', 'text' => 'This site\'s description of the first of those genes.'],
          ['label' => 'note', 'text' => 'Another name for your ID (a spelling, a gene name or a clone name), a locus or contig name that stands for several IDs, or why an ID reaches no gene.'],
      ],
  ]], ['intro' => 'One row for each pair of IDs: an ID you typed, and an ID of the same gene in a source you ticked. An ID with several matches takes several rows.']);
  ?>

  <?php if (!$organism): ?>
    <div class="alert alert-light border"><?= t('The Rosetta Stone ID Translator is not set up on this site yet.') ?></div>
  <?php else: ?>

  <form method="get" action="<?= htmlspecialchars($self) ?>" id="crosswalkForm">
    <?php if (count($organisms) > 1): ?>
      <div class="mb-3" style="max-width:24rem;">
        <label class="form-label fw-semibold" for="cwOrganism"><?= t('Organism') ?></label>
        <select class="form-select" name="organism" id="cwOrganism" data-reload>
          <?php foreach ($organisms as $o): ?>
            <option value="<?= htmlspecialchars($o) ?>"<?= $o === $organism ? ' selected' : '' ?>><?= htmlspecialchars(str_replace('_', ' ', $o)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php else: ?>
      <input type="hidden" name="organism" value="<?= htmlspecialchars($organism) ?>">
    <?php endif; ?>

    <div class="card mb-3 shadow-sm">
      <div class="card-header py-2 d-flex align-items-center gap-2 tool-header">
        <span class="step-badge me-2">1</span><span class="fw-semibold" style="font-size:0.9rem;"><?= t('IDs to translate') ?></span>
      </div>
      <div class="card-body">
        <label class="visually-hidden" for="cwIds"><?= t('IDs to translate') ?></label>
        <textarea class="form-control font-monospace<?= !empty($ids_missing) ? ' is-invalid' : '' ?>" name="ids" id="cwIds" rows="5" style="max-width:40rem;"
                  aria-describedby="cwIdsEmpty"
                  placeholder="<?= t('One or more IDs, separated by spaces, commas or new lines') ?>"><?= htmlspecialchars($ids_text) ?></textarea>
        <div class="invalid-feedback" id="cwIdsEmpty" role="alert"><?= t('Type or paste at least one ID to translate.') ?></div>
        <?= moop_example_chips_html($examples, '#cwIds', false, t_plain('Try one gene under different IDs:')) ?>
        <div class="small text-muted mt-1"><?= t('Up to %d IDs at a time.', $max_ids) ?></div>
      </div>
    </div>

    <div class="card mb-3 shadow-sm">
      <div class="card-header py-2 d-flex align-items-center gap-2 tool-header">
        <span class="step-badge me-2">2</span><span class="fw-semibold" style="font-size:0.9rem;"><?= t('Translate into (optional)') ?></span>
      </div>
      <div class="card-body">
        <div class="small text-muted mb-2"><?= t('Tick the sources whose IDs you want for the same gene. Tick none to see just the reference genes.') ?></div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <label class="visually-hidden" for="cwFilter"><?= t('Find a source') ?></label>
          <input type="search" class="form-control form-control-sm" id="cwFilter" style="max-width:20rem;" placeholder="<?= t('Find a source: lab, author, name') ?>">
          <button type="button" class="btn btn-sm btn-outline-secondary" id="cwNone"><?= t('Clear all') ?></button>
        </div>
        <div class="small mb-2" id="cwPicked" aria-live="polite"></div>
        <div id="cwSources">
          <?php foreach ($source_groups as $g):
              $ticked = count(array_intersect(array_keys($g['sources']), $into)); $gid = 'cwg_' . md5($g['key']); ?>
            <details class="cw-group border rounded mb-2"<?= $ticked ? ' open' : '' ?>>
              <summary class="px-2 py-1 d-flex align-items-center gap-2">
                <input class="form-check-input m-0 cw-group-box" type="checkbox" id="<?= $gid ?>" aria-label="<?= htmlspecialchars(t_plain('Tick every source in %s', t_plain($g['label']))) ?>">
                <span class="fw-semibold"><?= htmlspecialchars(t_plain($g['label'])) ?></span>
                <span class="small text-muted cw-group-count" data-total="<?= count($g['sources']) ?>"><?= t('%d of %d ticked', $ticked, count($g['sources'])) ?></span>
              </summary>
              <div class="px-3 pb-2 pt-1" style="columns: 2 24rem;">
                <?php foreach ($g['sources'] as $name => $label): $hid = 'cw_' . md5($name); ?>
                  <div class="form-check cw-source" style="break-inside:avoid;">
                    <input class="form-check-input" type="checkbox" name="into[]" id="<?= $hid ?>" value="<?= htmlspecialchars($name) ?>"<?= in_array($name, $into, true) ? ' checked' : '' ?>>
                    <label class="form-check-label small" for="<?= $hid ?>"><?= htmlspecialchars($label) ?><?php if ($label !== $name): ?> <span class="text-muted font-monospace">(<?= htmlspecialchars($name) ?>)</span><?php endif; ?></label>
                  </div>
                <?php endforeach; ?>
              </div>
            </details>
          <?php endforeach; ?>
        </div>
        <div class="small text-muted" id="cwNoMatch" hidden><?= t('No source matches.') ?></div>
      </div>
    </div>

    <button type="submit" class="btn btn-moop-teal"><i class="fa fa-exchange-alt me-1"></i><?= t('Translate') ?></button>
  </form>

  <?php /* The whole-list file: tools/crosswalk_bulk.php, sent by js/crosswalk.js with the IDs and ticks above. */ ?>
  <details class="card shadow-sm mt-3" id="cwBulk">
    <summary class="card-header py-2 tool-header" style="cursor:pointer;">
      <span class="fw-semibold"><i class="fa fa-file-download me-1"></i><?= t('More than %d IDs? Get the whole list as a file', $max_ids) ?></span>
      <?= help_modal_trigger('crosswalk-download-help', '', 'What is in the download') ?>
    </summary>
    <div class="card-body">
      <p class="small mb-2"><?= t('Translate a list of any size, up to a whole transcriptome, into the sources ticked in step 2. The IDs come from the box in step 1, or from a text file with one ID per line.') ?></p>
      <p class="small text-muted mb-2"><?= t('A large list takes a while: about a minute for 40,000 IDs. The file has one row per ID, reference gene and mapped ID, so it is long. It is meant for a spreadsheet or a script, not for reading.') ?></p>
      <p class="small text-muted mb-3"><?= t('IDs that reach no gene are listed too, each with the reason.') ?></p>
      <div class="mb-3" style="max-width:30rem;">
        <label class="form-label small fw-semibold" for="cwBulkFile"><?= t('File of IDs (optional)') ?></label>
        <input class="form-control form-control-sm" type="file" id="cwBulkFile" accept=".txt,.tsv,.csv,text/plain">
        <div class="form-text"><?= t('Up to 2 MB. Leave empty to use the box in step 1.') ?></div>
      </div>
      <?php if ($bulk_turnstile_key !== ''): ?>
        <div id="cwBulkCheck" class="mb-2" data-sitekey="<?= htmlspecialchars($bulk_turnstile_key) ?>"></div>
      <?php endif; ?>
      <button type="button" class="btn btn-moop-teal" id="cwBulkGo" data-url="<?= htmlspecialchars(moop_url('tools/crosswalk_bulk.php')) ?>"><i class="fa fa-download me-1"></i><?= t('Make the file') ?></button>
      <div class="small mt-2" id="cwBulkStatus" role="status" aria-live="polite"></div>
      <noscript><div class="small text-danger mt-2"><?= t('This needs JavaScript.') ?></div></noscript>
    </div>
  </details>

  <?php if ($result !== null): ?>
  <div class="card shadow-sm mt-4">
    <div class="card-header py-2 tool-header d-flex flex-wrap align-items-center gap-2">
      <span class="fw-semibold"><?= count($result['rows']) === 1 ? t('1 row') : t('%d rows', count($result['rows'])) ?></span>
      <?php if ($result['rows']): ?>
        <a class="btn btn-sm btn-light ms-auto" id="cwDownload" href="<?= htmlspecialchars(moop_url('tools/crosswalk.php') . '?' . http_build_query(['organism' => $organism, 'ids' => $ids_text, 'into' => $into, 'download' => 'tsv'])) ?>"><i class="fa fa-download me-1"></i><?= t('Download TSV') ?></a>
        <?= help_modal_trigger('crosswalk-download-help', '', 'What is in the download') ?>
      <?php endif; ?>
    </div>
    <div class="card-body">
      <?php if ($too_many): ?>
        <div class="alert alert-warning py-2"><?= t('Only the first %d IDs were translated.', $max_ids) ?></div>
      <?php endif; ?>
      <?php if ($result['capped']): ?>
        <div class="alert alert-warning py-2"><?= t('Showing the first %d rows. Tick fewer sources or paste fewer IDs to see the rest.', $max_rows) ?></div>
      <?php endif; ?>
      <?php if ($result['not_found']): ?>
        <div class="alert alert-light border py-2 small">
          <div class="mb-1"><?= t('These IDs do not reach a gene (point at the ⓘ to see why):') ?></div>
          <?php foreach ($result['not_found'] as $__nf): ?>
          <div><span class="font-monospace me-2"><?= htmlspecialchars($__nf) ?></span><?= moop_crosswalk_no_gene_html($organism, $not_found_why[mb_strtolower($__nf)] ?? null) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if (!empty($result['aliases'])): ?>
        <div class="alert alert-light border py-2 small" id="cwAliases">
          <div class="mb-1"><?= t('Some IDs you typed are other names, translated through the ID they name:') ?></div>
          <?php foreach ($result['aliases'] as $__typed => $__list): foreach ($__list as $__al):
              $__m = fn($s) => '<span class="font-monospace">' . htmlspecialchars((string) $s) . '</span>';
              $__ng = $__al['genes'] ? (int) reset($__al['genes']) : 0;
              $__gs = $__al['genes'] ? (string) key($__al['genes']) : '';
              // The source of the ids it leads to: another data set means it only LINKS to them
              // (SMU unigenes -> Dresden v4); the same source means it is another name for them.
              $__to = '';
              foreach ($result['rows'] as $__r) if (($__r['typed'] ?? '') === $__typed) { $__to = (string) $__r['query_source']; break; }
              $__ids = array_slice($__al['ids'], 0, 3);
              $__more = count($__al['ids']) - count($__ids); ?>
          <div>
          <?php if ($__to !== '' && $__to !== $__al['source']): ?>
            <?= $__more > 0
                ? t_markup('%s (%s) is linked to %s and %s more IDs in %s.', $__m($__typed), htmlspecialchars($__al['source']), implode(', ', array_map($__m, $__ids)), (string) $__more, htmlspecialchars($__to))
                : t_markup('%s (%s) is linked to %s in %s.', $__m($__typed), htmlspecialchars($__al['source']), implode(', ', array_map($__m, $__ids)), htmlspecialchars($__to)) ?>
          <?php elseif ($__al['kind'] === 'synonym'): ?>
            <?= t_markup('%s is another name for %s (%s).', $__m($__typed), $__m($__al['ids'][0] ?? ''), htmlspecialchars($__al['source'])) ?>
          <?php elseif ($__ng === 1): ?>
            <?= t_markup('%s is a group name in %s (a locus, or a contig with its probes): %s IDs, all on 1 gene of %s. Each ID has its own row.', $__m($__typed), htmlspecialchars($__al['source']), (string) count($__al['ids']), htmlspecialchars($__gs)) ?>
          <?php else: ?>
            <?= t_markup('%s is a group name in %s (a locus, or a contig with its probes): %s IDs on %s genes of %s. Each ID has its own row; they are not one gene.', $__m($__typed), htmlspecialchars($__al['source']), (string) count($__al['ids']), (string) $__ng, htmlspecialchars($__gs)) ?>
          <?php endif; ?>
          </div>
          <?php endforeach; endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($result['rows']): ?>
      <div class="table-responsive">
        <table class="table table-sm table-striped align-middle" id="cwResults" style="width:100%">
          <thead><tr>
            <th><?= t('From source') ?></th><th><?= t('From ID') ?></th><th><?= t('Reference gene') ?></th>
            <th><?= t('Reference transcripts') ?></th>
            <?php foreach ($always as $s): ?><th><?= htmlspecialchars($s) ?></th><?php endforeach; ?>
            <th><?= t('Description') ?></th>
            <?php if ($into): ?><th><?= t('To source') ?></th><th><?= t('To ID') ?></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php foreach ($result['rows'] as $__i => $r): ?>
            <tr>
              <td class="small"><?= $src_cell($r['query_source']) ?></td>
              <td class="font-monospace small"><?= $a($r['query_link']) ?><?php if (($r['typed_as'] ?? '') !== ''): ?><div class="text-muted"><?= t('typed as %s', $r['typed']) ?></div><?php endif; ?></td>
              <td class="font-monospace small"><?= $a($r['ref_link']) ?><?php if (($browser_links[$__i] ?? '') !== ''): ?>
                <div><a class="text-nowrap" href="<?= htmlspecialchars($browser_links[$__i]) ?>" target="_blank" rel="noopener" title="<?= t('Open the genome browser at this gene, with the alignments of the From and To IDs shown') ?>"><i class="fa fa-map-marker-alt"></i> <?= t('see alignments') ?></a></div><?php endif; ?>
                <?php /* The two sources link these genes to different ZFIN records (moop_crosswalk_zfin_flags()). */
                // Once per reference gene and ZFIN pair: every Ensembl transcript of that gene would repeat it.
                foreach ($r['zfin'] ?? [] as $__z):
                  $__zk = $r['ref_id'] . "\t" . $r['hub'] . "\t" . $__z['gene'] . "\t" . $__z['zdb'] . "\t" . implode(',', $__z['hub_zdb']);
                  if (isset($__zseen[$__zk])) continue;
                  $__zseen[$__zk] = true;
                  $__rec = fn(string $name, string $zdb) => ($name !== '' ? htmlspecialchars($name) . ' ' : '')
                      . '(<a href="https://zfin.org/' . rawurlencode($zdb) . '" target="_blank" rel="noopener">' . htmlspecialchars($zdb) . '</a>)'; ?>
                <div class="moop-callout-attention cw-zfin-note rounded px-2 py-1 mt-1">
                  <i class="fa fa-exclamation-triangle"></i>
                  <?= t_markup('ZFIN does not match: %s is linked to ZFIN gene %s, but %s is linked to a different ZFIN gene, %s. Check ZFIN before treating them as the same gene.',
                        htmlspecialchars($__z['gene']), $__rec($__z['name'], $__z['zdb']), htmlspecialchars($__z['ref_id']),
                        implode(' / ', array_map(fn($zz) => $__rec($__z['hub_name'], $zz), $__z['hub_zdb']))) ?>
                </div>
                <?php endforeach; ?></td>
              <td class="font-monospace small"><?= implode(' ', array_map($a, $r['transcripts'])) ?></td>
              <?php foreach ($always as $s): ?><td class="font-monospace small"><?= implode(' ', array_map($a, $r['always'][$s] ?? [])) ?></td><?php endforeach; ?>
              <td class="small"><?= htmlspecialchars($r['description']) ?></td>
              <?php if ($into): ?>
                <?php if ($r['mapped']): ?>
                <td class="small"><?= $src_cell($r['mapped_source']) ?></td>
                <td class="font-monospace small"><?= $a($r['mapped']) ?></td>
                <?php else: /* the gene has no ID in any ticked source: say so, not a blank (the download's note says the same). Two cells: DataTables refuses a colspan in the body. */ ?>
                <td class="small text-muted">&mdash;</td>
                <td class="small text-muted"><?= t('None of the chosen sources has an ID on this gene.') ?></td>
                <?php endif; ?>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php endif; ?>
</div>
