<?php
/**
 * PARENT DISPLAY PAGE - Content Only
 * 
 * This file contains ONLY the page content.
 * All HTML structure (<!DOCTYPE>, <html>, <head>, <body>, <footer>) 
 * is handled by layout.php
 * 
 * Available Variables (passed from parent.php main controller):
 * - $organism_name: Current organism
 * - $uniquename: Feature uniquename to display
 * - $config: ConfigManager instance
 * - All other variables extracted from $data array
 * 
 * This is the core display logic for parent features.
 */

// NOTE: All necessary data loaded and validated in parent.php (main controller file)
// This file assumes all variables are already set and valid
?>

<div class="page_container">

    <!-- Section navigation — sidebar (wide) / jump-to bar (narrow). TOC is
         built at runtime by js/modules/parent-nav.js from the sections below. -->
    <div class="pnav-jumpbar">
      <button class="pnav-jb-btn" id="pnavJbBtn" type="button" aria-expanded="false" aria-controls="pnavJbDd">
        <svg viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M2 4h12v1.6H2zM2 7.2h12v1.6H2zM2 10.4h8V12H2z"/></svg>
        <?= t('Jump to') . "\n" ?>
        <svg class="pnav-jb-chev" viewBox="0 0 16 16" aria-hidden="true"><path d="M4 6l4 4 4-4" stroke="currentColor" stroke-width="1.6" fill="none"/></svg>
      </button>
      <?php /* Matches the first sidebar entry, which is the feature's own ID — see the
               note on #pnav-overview. The JS overwrites this on scroll; it only has to be
               right before the first scrollspy tick. */ ?>
      <span class="pnav-jb-current" id="pnavJbCurrent"><?= htmlspecialchars($feature_uniquename) ?></span>
      <div class="pnav-jb-dd" id="pnavJbDd"></div>
    </div>

    <div class="pnav-layout">
      <aside class="pnav-side" aria-label="<?= t('Jump to') ?>">
        <div class="pnav-side-head">
          <span class="pnav-side-title"><?= t('Jump to') ?></span>
          <button class="pnav-toggle" id="pnavToggle" type="button" aria-label="<?= t('Collapse navigation') ?>" aria-expanded="true" title="<?= t('Collapse (content goes full width)') ?>">
            <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="M10 3L5 8l5 5" stroke="currentColor" stroke-width="1.6" fill="none"/></svg>
          </button>
        </div>
        <div class="pnav-scroll" id="pnavToc"></div>
      </aside>

      <div class="pnav-main">

    <!-- Feature Header and Tools Row -->
    <?php /* The nav lists this row by the feature's own ID and type, exactly as it lists
             the child transcripts below it, rather than by the generic word "Overview".
             The sidebar is a map of the page's features; naming the first entry after the
             section instead of the feature made the parent the one row that did not say
             what it was. */ ?>
    <div class="row gy-3 mb-3" id="pnav-overview"
         data-nav-label="<?= htmlspecialchars($feature_uniquename) ?>"
         data-nav-tag="<?= htmlspecialchars($type) ?>">
      <!-- Feature Header Column -->
      <div class="col-lg-8">
        <div class="feature-header shadow h-100">
            <?php
            // Computed here, above both the copy payload and the heading below, so the two
            // cannot disagree about what this gene is called.
            // The symbol is shown separately, before the title; it never doubles as the title.
            // ($name here used to be the fallback, but it was never passed to this file.)
            $gene_symbol = $gene_symbol ?? '';
            $overview_title = !empty($description) ? decodeAnnotationText($description) : '';

            // How this gene was named (gene_naming). The first statement says what the gene
            // is — the Identity sentence, or why it has no name — and sits under the title;
            // the rest are the labelled point-by-point list. Absent on databases without
            // naming tables, which leaves the card exactly as it was.
            $naming_statements = $gene_naming['statements'] ?? [];
            $naming_lead = null;
            $naming_list = [];
            foreach ($naming_statements as $__s) {
                if ($naming_lead === null && in_array($__s['kind'], ['identity', 'no_name'], true)) {
                    $naming_lead = $__s;
                } else {
                    $naming_list[] = $__s;
                }
            }
            if ($naming_lead !== null && $naming_lead['kind'] === 'no_name') {
                // The description of an unnamed gene is only its own transcript ID, which
                // the heading would repeat to no purpose. Say plainly that it has no name;
                // the reason is the line directly beneath.
                $overview_title = 'Unnamed gene';
                $gene_symbol = '';
            } else {
                // The naming pipeline ends each name with its evidence code, e.g.
                // "Sushi/SCR/CCP domain-containing protein [ISM|ipr|sim~|omaR]". Unreadable at a
                // glance (user, 2026-10-06); the Identity sentence below says it in words. Matched
                // by the pipeline's own codes only, so it applies whether or not this database
                // has naming tables (organisms not yet reloaded still carry the tag).
                $overview_title = moop_strip_naming_tag($overview_title);
            }

            // Plain-text summary for pasting into notes. Built here rather than scraped
            // from the DOM: the overview is a <dl> of labels and links, so a hand
            // selection drags in blank lines and layout whitespace. Same fields, same
            // order as the box, one per line, no headings — the user asked for exactly
            // what they would have highlighted, minus the mess.
            // One line however many isoforms: the longest protein, and "longest of N" only
            // when there is a choice. Plain text here; the card adds the same words.
            $protein_length_text = '';
            if ($longest_protein !== '') {
                $n_prot = count($protein_lengths);
                $protein_length_text = 'Protein: ' . number_format($protein_lengths[$longest_protein]) . ' aa'
                    . ($n_prot > 1 ? ' (longest of ' . $n_prot . ')' : '');
            }
            // The copy button: plain text in short labelled sections with blank lines between, the
            // naming evidence indented under its heading, and a link back (Sofia, 2026-11-19: it was
            // one 17-line block). Assembly and gene set stay LABELLED -- on 19 of 92 gene sets they
            // are near identical ("bvag.kc1 (bvag.kc1.ref)" over "bvag.kc1"), unreadable later unlabelled.
            $__title = trim($gene_symbol . ($gene_symbol !== '' && $overview_title !== '' ? ' — ' : '') . $overview_title);
            $__head  = [$feature_uniquename . ($__title !== '' ? ' — ' . $__title : ''),
                        trim($genus . ' ' . $species . ($common_name ? " ($common_name)" : ''))];

            $__kind = htmlspecialchars_decode(strip_tags($type));
            if (!empty($children_hierarchical)) {
                $n = count($children_hierarchical);
                $__ct = $children_hierarchical[0]['feature_type'] ?? 'mRNA';
                $__kind .= ', ' . ($n > 1 ? t_plain('%1$d %2$s children', $n, $__ct) : t_plain('%1$d %2$s child', $n, $__ct));
            }
            if ($longest_protein !== '') $__kind .= '; ' . lcfirst($protein_length_text);
            $__where = ['Assembly:  ' . assembly_label($genome_name, $genome_accession),
                        'Gene set:  ' . $gene_set_name];
            if (!empty($feature_loc)) {
                $__where[] = 'Location:  ' . $feature_loc['seqname'] . ':' . number_format($feature_loc['start'])
                           . '-' . number_format($feature_loc['end'])
                           . (in_array($feature_loc['strand'], ['+','-'], true) ? ' (' . $feature_loc['strand'] . ')' : '');
            }
            $__where[] = 'Type:      ' . $__kind;

            // The naming statements, after the rest: the lead sentence, then one labelled line per
            // statement, in the card's order (user, 2026-10-06) -- indented under it.
            $__name = [];
            if ($naming_lead !== null) {
                $__name[] = 'Name: ' . $naming_lead['naming_text']
                    . (!empty($naming_lead['accession']) ? ' (' . $naming_lead['accession'] . ')' : '');
            }
            foreach ($naming_list as $__s) {
                $__txt = ($__s['kind'] === 'copies' && !empty($gene_coorthologs['genes']))
                    ? implode(', ', $gene_coorthologs['genes']) . ' (in this genome)'
                    : $__s['naming_text'];
                $__name[] = ($__name ? '  - ' : '') . moop_gene_naming_label($__s['kind']) . ': ' . $__txt;
            }

            $__link = moop_public_url('tools/parent.php') . '?' . http_build_query(array_filter([
                'organism' => $organism_name, 'uniquename' => $feature_uniquename,
                'assembly' => $genome_accession, 'gene_set' => $gene_set_name], 'strlen'));

            $__clean = fn(array $lines) => array_values(array_filter($lines, fn($l) => trim((string) $l) !== ''));
            $copy_text = implode("\n\n", array_map(fn($b) => implode("\n", $b),
                array_filter([$__clean($__head), $__clean($__where), $__clean($__name), [$__link]])));
            ?>
            <div class="feature-header-id">
                <span><?= htmlspecialchars($feature_uniquename) ?></span>
                <?php /* The page-level (i) sits in the title bar, matching every other
                         section on this page — Gene Structure and Annotations each carry
                         theirs in their own card header. */ ?>
                <span class="ms-auto d-flex align-items-center gap-2">
                    <button type="button" class="feature-header-copy"
                            data-copy-text="<?= htmlspecialchars($copy_text, ENT_QUOTES) ?>"
                            title="Copy this summary as plain text, ready to paste into notes">
                        <i class="fa fa-copy"></i> <span class="copy-label"><?= t('Copy') ?></span>
                    </button>
                    <?php // The gene record (api/v1/gene.php): this page as a file, for notes or for an agent.
                    $__rec = moop_url('api/v1/gene.php?' . http_build_query(['organism' => $organism_name,
                        'id' => $feature_uniquename, 'assembly' => $genome_accession, 'gene_set' => $gene_set_name, 'download' => 1])); ?>
                    <span class="dropdown">
                        <button type="button" class="feature-header-copy dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"
                                title="<?= t('Download this gene\'s record: everything on this page, as one file') ?>">
                            <i class="fa fa-download"></i> <?= t('Download') ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="<?= htmlspecialchars($__rec . '&format=md') ?>"><?= t('Gene record (Markdown, to read)') ?></a></li>
                            <li><a class="dropdown-item" href="<?= htmlspecialchars($__rec) ?>"><?= t('Gene record (JSON, for scripts and AI agents)') ?></a></li>
                        </ul>
                    </span>
                    <?= help_modal_trigger('gene-page-help', '', 'Help: what this page shows') ?>
                    <?php /* Declared, not shown — the title bar already says which gene this is;
                             this exists so the page declares its PURPOSE for the router. */ ?>
                    <?= page_purpose('Everything recorded for one gene — its structure, transcripts, annotations and sequences.', '', false, false) ?>
                </span>
            </div>
            <div class="feature-overview-body">
                <?php /* Which species, first: hopping between orthologs, two gene pages otherwise
                         look alike until the details list far below. */ ?>
                <a class="feature-species" href="<?= htmlspecialchars(moop_url('tools/organism.php') . '?' . http_build_query(['organism' => $organism_name])) ?>">
                    <?php if (!empty($organism_thumb)): ?><img src="<?= htmlspecialchars($organism_thumb) ?>" alt="" loading="lazy"><?php endif; ?>
                    <em><?= htmlspecialchars(trim($genus . ' ' . $species) ?: str_replace('_', ' ', $organism_name)) ?></em><?php if (trim((string) $common_name) !== ''): ?> <span class="feature-species-common"><?= htmlspecialchars($common_name) ?></span><?php endif; ?>
                </a>
                <h1 class="feature-title">
                    <?php if ($gene_symbol !== ''): ?>
                        <span class="feature-symbol" title="<?= t('Gene symbol') ?>"><?= htmlspecialchars($gene_symbol) ?></span>
                    <?php endif; ?>
                    <?php if ($overview_title !== ''): ?>
                        <?= htmlspecialchars($overview_title) ?>
                    <?php elseif ($gene_symbol === ''): ?>
                        <span class="feature-title-empty"><?= t('No description available') ?></span>
                    <?php endif; ?>
                </h1>
                <?php /* The chips belong to the title: they say what kind of feature this is.
                         They sat below the naming statements for a while, cut off from it. */ ?>
                <div class="mb-2">
                    <span class="badge bg-feature-gene text-white badge-sm"><?= htmlspecialchars($type) ?></span>
                    <?php if (!empty($children_hierarchical)):
                        $first_child_type = $children_hierarchical[0]['feature_type'] ?? 'mRNA';
                        $child_class = strtoupper($first_child_type) === 'MRNA' ? 'bg-feature-mrna' : 'bg-feature-gene';
                        $direct_child_count = count($children_hierarchical);
                    ?>
                        <span class="badge text-white ms-1 badge-sm <?= $child_class ?>">
                            <?= $direct_child_count > 1 ? t('%1$d %2$s children', $direct_child_count, $first_child_type) : t('%1$d %2$s child', $direct_child_count, $first_child_type) . "\n" ?>
                        </span>
                    <?php endif; ?>
                </div>
                <?php if ($naming_lead !== null): ?>
                <p class="gene-naming-lead<?= $naming_lead['kind'] === 'no_name' ? ' is-unnamed' : '' ?>">
                    <?= htmlspecialchars($naming_lead['naming_text']) ?>
                    <?php if (!empty($naming_lead['accession'])): ?>
                        <?php if (!empty($naming_lead['url'])): ?>
                            <a href="<?= htmlspecialchars($naming_lead['url']) ?>" target="_blank" rel="noopener"
                               class="gene-naming-acc"><?= htmlspecialchars($naming_lead['accession']) ?><i class="fa fa-external-link-alt link-icon"></i></a>
                        <?php else: ?>
                            <span class="gene-naming-acc"><?= htmlspecialchars($naming_lead['accession']) ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
                <?php endif; ?>
                <?php if (!empty($naming_list)): ?>
                <?php /* Open by default; the annotation tables below start collapsed instead
                         (user, 2026-10-06: "I really don't want to overwhelm users"). Long
                         statements clamp to two lines with a "more" — Cautions run to 571
                         characters. */ ?>
                <dl class="gene-naming-list">
                    <?php foreach ($naming_list as $__s): ?>
                        <?php if ($__s['kind'] === 'copies' && !empty($gene_coorthologs['genes'])):
                            // Built here, not the pipeline's sentence: that one stops at 10 names
                            // as plain text. Every co-ortholog, each a link to its gene page.
                            $__co_links = implode(', ', array_map(function ($__g) use ($annotation_link_ctx) {
                                $__u = moop_same_organism_hit_url($annotation_link_ctx, $__g);
                                return $__u !== null
                                    ? '<a href="' . htmlspecialchars($__u) . '">' . htmlspecialchars($__g) . '</a>'
                                    : htmlspecialchars($__g);
                            }, $gene_coorthologs['genes']));
                            $__co_n = count($gene_coorthologs['genes']);
                            $__co_h = $gene_coorthologs['human'] !== null ? htmlspecialchars($gene_coorthologs['human']) : null; ?>
                        <dt class="gn-kind-copies"><?= gloss('co-ortholog', 'Co-orthologs') ?></dt>
                        <dd class="gn-kind-copies">
                            <span class="gn-text"><?php
                                if ($__co_h !== null) {
                                    echo $__co_n === 1
                                        ? t_markup('1 other gene in this genome is also a co-ortholog of human %1$s: %2$s', $__co_h, $__co_links)
                                        : t_markup('%1$s other genes in this genome are also co-orthologs of human %2$s: %3$s', number_format($__co_n), $__co_h, $__co_links);
                                } else {
                                    echo $__co_n === 1
                                        ? t_markup('1 other gene in this genome is a co-ortholog of the same human gene: %s', $__co_links)
                                        : t_markup('%1$s other genes in this genome are co-orthologs of the same human gene: %2$s', number_format($__co_n), $__co_links);
                                } ?></span>
                            <button type="button" class="gn-more" hidden><?= t('more') ?></button>
                        </dd>
                        <?php continue; endif; ?>
                        <dt class="gn-kind-<?= htmlspecialchars($__s['kind']) ?>"><?= htmlspecialchars(moop_gene_naming_label($__s['kind'])) ?></dt>
                        <dd class="gn-kind-<?= htmlspecialchars($__s['kind']) ?>">
                            <span class="gn-text"><?= htmlspecialchars($__s['naming_text']) ?><?php
                                if ($__s['kind'] === 'protein' && !empty($naming_isoform['mrna'])): ?>
                                <a href="#<?= htmlspecialchars(moop_annotation_card_anchor($naming_isoform['mrna'])) ?>" class="gene-naming-acc">its annotations</a><?php endif; ?></span>
                            <button type="button" class="gn-more" hidden><?= t('more') ?></button>
                        </dd>
                    <?php endforeach; ?>
                </dl>
                <?php if (!empty($gene_naming['data_version'])):
                    // A gene that keeps its own name (RefSeq, Ensembl…) carries a source_name
                    // statement ending "(from RefSeq)". MOOP did not name it then — saying so
                    // contradicted the lead line, which reads "Named by its own annotation".
                    $__kept_from = null;
                    $__moop_name = false;
                    foreach ($naming_statements as $__s) {
                        if ($__s['kind'] === 'source_name' && preg_match('/\(from ([^)]+)\)\s*$/', $__s['naming_text'], $__m)) {
                            $__kept_from = $__m[1];
                        }
                        $__moop_name = $__moop_name || $__s['kind'] === 'pipeline_name';
                        // A name from a naming species (copied or "-like") or a curator is not from
                        // HGNC: "Named by MOOP from HGNC release" was wrong for planarian names copied
                        // from S. mediterranea S3h1 (user, 2026-11-04). The Identity statement says
                        // where the name came from; the HGNC release dates MOOP's human evidence.
                        if ($__s['kind'] === 'identity' && $__kept_from === null) {
                            if (($__s['link_kind'] ?? '') === 'ncbi'
                                && preg_match('/(?:name copied from (.+)|named after it \((.+)\), marked -like)$/', $__s['naming_text'], $__m)) {
                                $__kept_from = $__m[1] !== '' ? $__m[1] : $__m[2];
                            } elseif (str_starts_with($__s['naming_text'], 'Named by a curator')) {
                                // (a curated Identity has no link: its link_kind is blank)
                                $__kept_from = 'a curator';
                            }
                        }
                    }
                    $__release = htmlspecialchars($gene_naming['data_version']);
                ?>
                    <?php if ($__kept_from !== null): ?>
                    <p class="gene-naming-version"><?= $__moop_name
                        ? t_markup("Name from %1\$s · MOOP's evidence and suggested name use HGNC release %2\$s", htmlspecialchars($__kept_from), $__release)
                        : t_markup("Name from %1\$s · MOOP's evidence uses HGNC release %2\$s", htmlspecialchars($__kept_from), $__release) ?></p>
                    <?php else: ?>
                    <p class="gene-naming-version"><?= t_markup('Named by MOOP from HGNC release %s', $__release) ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php endif; ?>
                <?php
                $jbrowse_assembly_file = $config->getPath('metadata_path')
                    . '/jbrowse2-configs/assemblies/'
                    . $organism_name . '_' . $genome_accession . '.json';
                $jbrowse_loc = file_exists($jbrowse_assembly_file)
                    ? (!empty($feature_loc) ? $feature_loc['loc_string'] : $feature_uniquename)
                    : null;
                ?>
                <dl class="feature-info-grid mb-0">
                    <dt><?= t('Organism') ?></dt>
                    <dd><a href="<?= moop_url_base() ?>/tools/organism.php?organism=<?= urlencode($organism_name) ?>&parent=<?= urlencode($feature_uniquename) ?>" class="link-light-bordered"><em class="sci-name"><?= htmlspecialchars($genus) ?> <?= htmlspecialchars($species) ?></em><?php if ($common_name): ?> (<?= htmlspecialchars($common_name) ?>)<?php endif; ?><i class="fa fa-external-link-alt link-icon"></i></a></dd>
                    <dt><?= t('Assembly') ?></dt>
                    <dd><a href="<?= moop_url_base() ?>/tools/assembly.php?organism=<?= urlencode($organism_name) ?>&assembly=<?= urlencode($genome_accession) ?>&parent=<?= urlencode($feature_uniquename) ?>" class="link-light-bordered"><?= htmlspecialchars(assembly_label($genome_name, $genome_accession)) ?><i class="fa fa-external-link-alt link-icon"></i></a></dd>
                    <dt><?= t('Gene Set') ?></dt>
                    <dd><a href="<?= moop_url_base() ?>/tools/gene_set.php?organism=<?= urlencode($organism_name) ?>&assembly=<?= urlencode($genome_accession) ?>&gene_set=<?= urlencode($gene_set_name) ?>" class="link-light-bordered"><?= htmlspecialchars($gene_set_name) ?><i class="fa fa-external-link-alt link-icon"></i></a></dd>
                    <?php if (!empty($feature_loc)): ?>
                    <dt><?= t('Location') ?></dt>
                    <dd><?php
                        $loc_text = htmlspecialchars($feature_loc['seqname'])
                            . ':' . number_format($feature_loc['start'])
                            . '&ndash;' . number_format($feature_loc['end']);
                        if ($feature_loc['strand'] === '+' || $feature_loc['strand'] === '-') {
                            $loc_text .= ' (' . ($feature_loc['strand'] === '+' ? '+' : '&minus;') . ')';
                        }
                        if ($jbrowse_loc && moop_tool_on('genome_browser')) {  // switched-off tool: no link to it (moop_tool_on(), lib/functions_tools.php)
                            $browser_url = moop_url_base() . '/jbrowse2.php?organism=' . urlencode($organism_name)
                                . '&assembly=' . urlencode($genome_accession)
                                . '&loc=' . urlencode($feature_loc['loc_string']);
                            echo '<a href="' . $browser_url . '" target="_blank" class="link-light-bordered">' . $loc_text . ' <i class="fa fa-external-link-alt link-icon"></i></a>';
                        } else {
                            echo $loc_text;
                        }
                    ?></dd>
                    <?php endif; ?>
                    <?php if ($longest_protein !== ''): ?>
                    <dt><?= t('Protein') ?></dt>
                    <dd><?= t('%s aa', number_format($protein_lengths[$longest_protein])) ?><?php if (count($protein_lengths) > 1): ?>
                        <span class="text-muted" title="<?= htmlspecialchars($longest_protein) ?>"><?= t('(longest of %d)', count($protein_lengths)) ?></span><?php endif; ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>
      </div>

      <!-- Tools Column -->
      <div class="col-lg-4">
        <?php
        $context = createToolContext('parent', [
            'organism'     => $organism_name,
            'assembly'     => $genome_accession,
            'gene_set'     => $gene_set_name,
            'display_name' => $feature_uniquename,
            // The gene's own id, separate from display_name: Primer Maker uses it
            // to list the gene's transcripts and prefill one. Passing it as
            // display_name would have worked by accident today and broken the
            // moment either meaning changed.
            'feature'      => $feature_uniquename,
            'loc'          => $jbrowse_loc,
        ]);
        include_once TOOL_SECTION_PATH;
        ?>
      </div>
    </div>


    <?php if (!empty($gene_model)): ?>
    <!-- Gene Structure Section -->
    <div class="card shadow-sm mb-4" id="pnav-gene-structure" data-nav-label="Gene Structure">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#geneModelSection" aria-expanded="true" role="button" aria-label="<?= t('Show or hide Gene Structure') ?>" title="<?= t('Show or hide Gene Structure') ?>">
                <i class="fas fa-minus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Gene Structure') ?></span>
            <span class="ms-2 text-muted small">
                <?= number_format(count($gene_model['isoforms'])) ?> <?= gloss('isoform', count($gene_model['isoforms']) !== 1 ? 'isoforms' : 'isoform') ?>
                <?php if (!empty($big_gene)): ?>
                    · <span title="<?= t('Too many to draw at once. Open a transcript under Annotations to draw its own structure.') ?>"><?= t('showing the longest') ?></span>
                <?php endif; ?>
            </span>
            <?= help_modal_trigger('gene-model-help', '', 'Help: reading the gene structure diagram') ?>
            <?php /* One treatment for all of these: they are all "get this gene's data out".
                     They used to be outline-secondary, outline-primary and outline-success,
                     so the colours implied three different kinds of thing and signalled
                     nothing. The VERB is carried by the icon instead — palette opens a
                     viewer, download downloads — and the two downloads are grouped because
                     they are the same action in two formats. */ ?>
            <?php /* flex-wrap: on a phone the three buttons were 0.6 px wider than the header,
                     enough to make the page scroll sideways. */ ?>
            <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
                <?php if (!empty($genome_seq_available)): ?>
                <button class="btn btn-sm moop-data-btn" id="gene-model-fmt-btn"
                        title="<?= t('Open the sequence with each feature type highlighted') ?>"><i class="fas fa-palette me-1"></i><?= t('Format sequence') ?></button>
                <?php endif; ?>
                <div class="btn-group btn-group-sm" role="group" aria-label="<?= t('Download this gene') ?>">
                    <?php /* Not on a transcript assembly: the "genomic" sequence would be the transcript again */ ?>
                    <?php if (!empty($genome_seq_available) && empty($genome_is_transcripts)): ?>
                    <button class="btn moop-data-btn" id="gene-model-seq-btn"
                            title="<?= t('Download the genomic sequence — gene locus plus each isoform span') ?>"><i class="fas fa-download me-1"></i><?= t('FASTA') ?></button>
                    <?php endif; ?>
                    <button class="btn moop-data-btn" id="gene-model-gff-btn"
                            title="<?= t('Download GFF3 — gene, mRNA, exon, CDS, UTR and all sub-features') ?>"><i class="fas fa-download me-1"></i><?= t('GFF') ?></button>
                </div>
            </div>
        </div>
        <div id="geneModelSection" class="collapse show">
            <div class="card-body p-3">
                <?php
                $__svg = '<svg id="gene-model-svg" width="100%" style="display:block; overflow:visible; flex:1 1 0; min-width:0;"'
                       . (!empty($big_gene_diagram_anchor) ? ' data-show-only="' . htmlspecialchars($big_gene_diagram_anchor) . '"' : '')
                       . '></svg>';
                ?>
                <?php if (!empty($neighbor_nav)):
                    // GENOME order on every page: « = the nearest gene at lower coordinates, » = higher
                    // (Sofia, 2026-11-25). Until then they meant upstream/downstream of THIS gene's
                    // strand, so where neighbours face opposite ways the same button turned round on
                    // the next page and two genes bounced back and forth -- » could never walk on.
                    // A reverse-strand gene's picture is drawn 5'->3' (flipped), so there « leads off
                    // its 3' end; the hover and the help card say "lower/higher coordinates".
                    $__up_side  = 'left';
                    $__dn_side  = 'right';
                    // In the visitor's language: the words also reach js/modules/gene-neighbors.js via data-label.
                    $__up_label = htmlspecialchars(t_plain('previous gene'));
                    $__dn_label = htmlspecialchars(t_plain('next gene')); ?>
                <?php /* « and » either side of the diagram, on the side each neighbour lies (Sofia,
                         2026-10-27). They were two labelled buttons on a row of their own, which on
                         a phone needed ~300 px and stuck out of the card, so the page scrolled
                         sideways. data-label carries the words the status line uses; the hover says
                         "Go to the upstream gene page" (a Bootstrap tooltip made by gene-neighbors.js, with no
                         fade). No data-bs-toggle="tooltip": parent-tools.js would then make a second,
                         default (fading) one on the same button, and that is the one that showed. */ ?>
                <div class="gene-neighbors"
                     data-organism="<?= htmlspecialchars($neighbor_nav['organism']) ?>"
                     data-assembly="<?= htmlspecialchars($neighbor_nav['assembly']) ?>"
                     data-gene-set="<?= htmlspecialchars($neighbor_nav['gene_set']) ?>"
                     data-uniquename="<?= htmlspecialchars($neighbor_nav['uniquename']) ?>">
                    <div class="d-flex align-items-center gap-1">
                        <button type="button" class="btn btn-sm moop-data-btn gene-neighbor-btn gene-neighbor-chevron" data-side="<?= $__up_side ?>"
                                data-label="<?= $__up_label ?>" aria-label="<?= t_markup('Go to the %s', $__up_label) ?>"
                                title="<?= t_markup('Go to the %s page', $__up_label) ?>">
                            <i class="fas fa-angle-double-left" aria-hidden="true"></i></button>
                        <?= $__svg ?>
                        <button type="button" class="btn btn-sm moop-data-btn gene-neighbor-btn gene-neighbor-chevron" data-side="<?= $__dn_side ?>"
                                data-label="<?= $__dn_label ?>" aria-label="<?= t_markup('Go to the %s', $__dn_label) ?>"
                                title="<?= t_markup('Go to the %s page', $__dn_label) ?>">
                            <i class="fas fa-angle-double-right" aria-hidden="true"></i></button>
                    </div>
                    <div class="gene-neighbor-status small text-muted text-center mt-1" role="status"></div>
                </div>
                <?php else: ?>
                <?= $__svg ?>
                <?php endif; ?>
                <?php /* The legend drops Intron for these, but a one-block drawing with no note
                         reads as a broken or missing gene model. Say why there is nothing to draw. */ ?>
                <?php if (!empty($genome_is_transcripts) && moop_site_is_transcriptomes()): ?>
                <p class="small text-muted mb-0 mt-2">
                    <?= t('Exons already joined: a transcriptome') . "\n" ?>
                    <?= field_help(
                        'This species\' gene sequences come from its RNA, where each gene is already a '
                        . 'spliced transcript: the exons are joined and the introns are gone, so there '
                        . 'are none to draw.',
                        'Exons already joined'
                    ) ?>
                </p>
<?php elseif (!empty($genome_is_transcripts)): ?>
                <p class="small text-muted mb-0 mt-2">
                    <?= t('No introns: transcript assembly') . "\n" ?>
                    <?= field_help(
                        'This assembly is one assembled transcript per gene, not a genome. Each gene is '
                        . 'its own spliced transcript, so its exons are already joined and there is no '
                        . 'genome sequence to place introns or flanks in.',
                        'No introns'
                    ) ?>
                </p>
                <?php endif; ?>

                <?php
                // ONE definition of the diagram's colour key, shared by this legend and the
                // help modal at the foot of the page. Hexes mirror the COLOR_* constants in
                // js/modules/gene-model-viewer.js, which is what actually paints the SVG —
                // the modal previously approximated them with Bootstrap colour names and got
                // Downstream (purple) rendering as grey.
                $gene_model_legend = [
                    ['label' => 'UTR',    'hex' => '#e8833a', 'text' => 'Untranslated region — transcribed but not coding. Drawn as the thin part of an exon.'],
                    ['label' => 'CDS',    'hex' => '#2171b5', 'text' => 'The coding stretch within the exons — what becomes protein. Drawn thick.'],
                    ['label' => 'Exon',   'hex' => '#17becf', 'text' => 'A transcribed block on an isoform with no CDS, so nothing here is known to code.'],
                    ['label' => 'Intron', 'hex' => '#888888', 'text' => 'The thin line joining exons. Spliced out of the mature transcript.'],
                ];
                // An assembled transcript has no introns (and no flanks, below) to point at
                if (!empty($genome_is_transcripts)) $gene_model_legend = array_values(array_filter($gene_model_legend, fn($l) => $l['label'] !== 'Intron'));
                if (!empty($genome_seq_available) && empty($genome_is_transcripts)) {
                    $gene_model_legend[] = ['label' => 'Upstream',   'hex' => '#31a354', 'text' => 'Flanking sequence before the transcript start.'];
                    $gene_model_legend[] = ['label' => 'Downstream', 'hex' => '#756bb1', 'text' => 'Flanking sequence after the transcript end.'];
                }
                ?>
                <div class="mt-2 d-flex flex-wrap gap-3" style="font-size:0.78rem; font-weight:600; letter-spacing:0.02em;">
                    <?php foreach ($gene_model_legend as $__l): ?>
                    <span style="color:<?= htmlspecialchars($__l['hex']) ?>;"><?= htmlspecialchars($__l['label']) ?></span>
                    <?php endforeach; ?>
                </div>

            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Feature Hierarchy Section -->
    <div class="card shadow-sm mb-4" id="pnav-hierarchy" data-nav-label="Feature Hierarchy">
        <div class="card-header d-flex align-items-center">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#hierarchySection" aria-expanded="true" role="button" aria-label="<?= t('Show or hide Feature Hierarchy') ?>" title="<?= t('Show or hide Feature Hierarchy') ?>">
                <i class="fas fa-minus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Feature Hierarchy') ?></span>
            <?= help_modal_trigger('hierarchy-help', '', 'Help: reading the feature hierarchy') ?>
        </div>
        <div id="hierarchySection" class="collapse show">
            <div class="card-body">
                <div class="tree-container">
                    <div class="tree">
                        <ul id="tree1">
                            <li>
                                <?php
                                // Calculate annotation count for parent feature
                                $parent_annot_count = 0;
                                if (isset($all_annotations[$feature_id])) {
                                    foreach ($all_annotations[$feature_id] as $annotation_type => $annots) {
                                        $parent_annot_count += count($annots);
                                    }
                                }
                                // The gene links to its OWN annotation sections, which are only
                                // rendered when the gene itself carries annotations — usually it
                                // does not, since annotations attach to the transcript. This used
                                // to point at "$analysis_order[0]" unconditionally and was dead on
                                // every gene without that one type.
                                // Point at the first type the gene ACTUALLY has, not at
                                // $analysis_order[0] — sections are rendered per type that has
                                // results, so naming a type the gene lacks is a dead link.
                                $parent_annot_anchor = '';
                                foreach ($analysis_order as $__t) {
                                    if (!empty($all_annotations[$feature_id][$__t])) {
                                        $parent_annot_anchor = 'annot_section_' . preg_replace(
                                            '/[^a-zA-Z0-9_]/', '_', $feature_uniquename . '_' . $__t);
                                        break;
                                    }
                                }
                                ?>
                                <span class="feature-color-gene"><strong><?php if ($parent_annot_anchor !== ''): ?><a href="#<?= htmlspecialchars($parent_annot_anchor) ?>" class="link-light-bordered text-decoration-none"><?= htmlspecialchars($feature_uniquename) ?></a><?php else: ?><?= htmlspecialchars($feature_uniquename) ?><?php endif; ?></strong></span> 
                                <span class="badge bg-feature-gene text-white badge-sm"><?= htmlspecialchars($type) ?></span>
                                <?php if ($parent_annot_count > 0): ?>
                                    <span class="badge bg-success text-white badge-sm"><?= $parent_annot_count > 1 ? t('%d annotations', $parent_annot_count) : t('%d annotation', $parent_annot_count) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($big_gene)):
                                    // Thousands of tree lines (each transcript with its CDS and
                                    // protein: 632 KB at 1,083 transcripts) say nothing a reader can
                                    // take in. One line, and the list under Annotations has them all.
                                    $__first = $children_hierarchical[0]['feature_type'] ?? 'mRNA'; ?>
                                    <ul><li><span class="tree-char">└── </span>
                                        <span class="text-dark"><?= number_format(count($children_hierarchical)) ?> <?= htmlspecialchars($__first) ?></span>
                                        <span class="text-muted small"><?= t('— each with its CDS and protein; listed under Annotations') ?></span>
                                    </li></ul>
                                <?php else: ?>
                                <?= generateTreeHTML($children_hierarchical, $all_annotations, $analysis_order, 0, $protein_lengths, $longest_protein, (string)($naming_isoform['protein'] ?? '')) ?>
                                <?php endif; ?>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($expression_summary)):
        // Expression — "is this gene expressed?", in words. Deliberately no chart and no numbers
        // on the face of it (user, 2026-10-09: "most users don't care about TPM, they like
        // genes"); the TPM behind each word is in the hover text for those who do.
        // Spec: docs/plans/archive/EXPRESSION_COUNT_TABLES_PLAN.md.
        $__ex      = $expression_summary;
        $__n_exp   = count($__ex['experiments']);
        $__tpm     = fn(?float $v) => $v === null ? '' : ($v < 10 ? number_format($v, 1) : number_format($v, 0));
    ?>
    <!-- Expression Section -->
    <div class="card shadow-sm mb-4" id="pnav-expression" data-nav-label="Expression">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#expressionSection" aria-expanded="true" role="button" aria-label="<?= t('Show or hide Expression') ?>" title="<?= t('Show or hide Expression') ?>">
                <i class="fas fa-minus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Expression') ?></span>
            <?= help_modal_trigger('expression-help', '', 'Help: reading the expression card') ?>
            <span class="ms-2 text-muted small">
                <?php if ($__ex['with_data'] === 0): ?>
                    <?= ($__n_exp !== 1 ? t('not measured in any of %d experiments', $__n_exp) : t('not measured in any of %d experiment', $__n_exp)) . "\n" ?>
                <?php else: ?>
                    <?= ($__ex['with_data'] !== 1 ? t('detected in %1$d of %2$d experiments', $__ex['detected'], $__ex['with_data'])
                                                   : t('detected in %1$d of %2$d experiment', $__ex['detected'], $__ex['with_data'])) . "\n" ?>
                    <?php if ($__ex['with_data'] < $__n_exp): ?>
                        · <?= t('%d without data for this gene', $__n_exp - $__ex['with_data']) . "\n" ?>
                    <?php endif; ?>
                <?php endif; ?>
            </span>
            <?php if ($__ex['with_data'] > 0): ?>
            <?php /* Into the RNA-seq Expression Explorer with this gene already in the list, to add others. */ ?>
<?php if (moop_tool_on('expression')): ?>
            <a class="btn btn-sm btn-outline-secondary py-0 ms-auto"
               href="<?= htmlspecialchars(moop_url_base()) ?>/tools/expression.php?<?= htmlspecialchars(http_build_query([
                   'organism' => $organism_name, 'assembly' => $genome_accession, 'gene_set' => $gene_set_name,
                   'genes' => $feature_uniquename])) ?>"
               title="<?= t('Open the RNA-seq Expression Explorer with this gene, to compare it with others') ?>">
                <i class="fa fa-th"></i> <?= t('Compare genes') ?></a>
<?php endif; ?>
            <form method="POST" action="" class="ms-1">
                <?= csrf_input_field() ?>
                <input type="hidden" name="download_expression" value="1">
                <button type="submit" class="btn btn-sm btn-outline-secondary py-0"
                        title="<?= t('This gene\'s value in every sample, one row per sample, with its unit') ?>">
                    <i class="fa fa-download"></i> <?= t('TSV') . "\n" ?>
                </button>
            </form>
            <?php endif; ?>
        </div>
        <div id="expressionSection" class="collapse show">
            <div class="card-body py-2">
                <?php
                // The first few experiments are shown; the rest sit in a collapsed block behind
                // "Show all" (user, 2026-10-09). All values come from the one read the controller
                // already made, so revealing them costs nothing — Bootstrap's collapse does the
                // toggle, no script of ours.
                $__first = 5;
                $__render_row = function (array $__e) use ($__tpm) {
                    $__lvl  = $__e['level'];
                    $__hint = $__e['call'] === 'unknown'
                        ? 'This gene is not in this experiment\'s data.'
                        : 'Highest condition average: ' . $__tpm($__e['top_mean']) . ' ' . $__e['unit']
                          . ' (' . $__e['top_group'] . '). Detected means at least '
                          . $__tpm($__e['threshold']) . ' ' . $__e['unit'] . ' in some condition.';
                    $__pmid = preg_match('/\bPMID:?\s*(\d+)/i', $__e['citation'], $__m) ? $__m[1] : '';
                    ?>
                        <tr>
                            <td class="expr-exp">
                                <?= htmlspecialchars($__e['label']) ?>
                                <?php if ($__pmid !== ''): ?>
                                    <a class="expr-cite" href="https://pubmed.ncbi.nlm.nih.gov/<?= $__pmid ?>/" target="_blank" rel="noopener"
                                       title="Publication for this experiment">PMID <?= $__pmid ?></a>
                                <?php endif; ?>
                            </td>
                            <td class="expr-lvl-cell">
                                <span class="expr-level expr-level-<?= str_replace(' ', '-', $__lvl) ?>" title="<?= htmlspecialchars($__hint) ?>"><?= htmlspecialchars($__lvl) ?></span>
                            </td>
                            <td class="expr-spark-cell"><?= !empty($__e['series'])
                                ? moop_expression_series_html($__e['groups'], $__lvl, $__e['series'], $__e['unit'])
                                : moop_expression_sparkline_svg($__e['groups'], $__lvl, $__e['unit'], $__e['times'] ?? null) ?></td>
                        </tr>
                    <?php
                };
                // Featured experiments (Admin -> Featured expression experiments) come first and are the
                // ones shown; with none featured, the first five (2026-12-02).
                $__n_feat = count(array_filter($__ex['experiments'], fn($__e) => !empty($__e['featured'])));
                if ($__n_feat) $__first = $__n_feat;
                $__shown = array_slice($__ex['experiments'], 0, $__first);
                $__more  = array_slice($__ex['experiments'], $__first);
                ?>
                <table class="table table-sm align-middle mb-1 expr-table">
                    <tbody>
                    <?php foreach ($__shown as $__e) $__render_row($__e); ?>
                    </tbody>
                    <?php if ($__more): ?>
                    <tbody id="expressionMore" class="collapse">
                    <?php foreach ($__more as $__e) $__render_row($__e); ?>
                    </tbody>
                    <?php endif; ?>
                </table>
                <?php if ($__more): ?>
                <button type="button" class="btn btn-sm btn-link px-0 expr-more-btn collapsed"
                        data-bs-toggle="collapse" data-bs-target="#expressionMore" aria-expanded="false" aria-controls="expressionMore">
                    <span class="when-collapsed"><?= t('Show all %d experiments', $__n_exp) ?></span>
                    <span class="when-expanded"><?= t('Show fewer') ?></span>
                </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
<?php if (!empty($track_picture)):   /* at column 0, no blank line before: emits nothing at all when absent */
        // Genome-browser picture of chosen tracks around this gene (tools/parent.php, moop_gtp_card()).
        // Closed by default and drawn only when asked: js/modules/gene-track-picture.js shows a cached
        // picture when the card opens, or draws it on Show picture (with a person check for anonymous
        // visitors when the site has Turnstile on).
        $__tp = $track_picture;
        // The default title is translated; an admin's own title is site text (t_plain, CLAUDE.md 7b).
        $__tp_title = $__tp['title'] === MOOP_GTP_TITLE_DEF ? t_plain('Chromatin around this gene') : t_plain($__tp['title']);
?>
    <!-- Genome-browser picture around this gene -->
    <div class="card shadow-sm mb-4" id="pnav-trackpicture" data-nav-label="<?= htmlspecialchars($__tp_title) ?>">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#trackPictureSection" aria-expanded="false" aria-controls="trackPictureSection" role="button" aria-label="<?= t('Show or hide the genome browser picture') ?>" title="<?= t('Show or hide the genome browser picture') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= htmlspecialchars($__tp_title) ?></span>
            <?= help_modal_trigger('track-picture-help', '', 'Help: reading this picture') ?>
            <span class="ms-2 text-muted small"><?= ($__tp['rows'] !== 1 ? t('%d tracks from the genome browser', $__tp['rows'])
                                                                       : t('%d track from the genome browser', $__tp['rows'])) . "\n" ?></span>
        </div>
        <div class="collapse" id="trackPictureSection">
            <?= '<div class="card-body gtp-card" data-picture="' . htmlspecialchars($__tp['picture_url']) . '" data-cached="' . ($__tp['cached'] ? '1' : '0')
                . '" data-organism="' . htmlspecialchars($__tp['organism']) . '" data-assembly="' . htmlspecialchars($__tp['assembly'])
                . '" data-gene-set="' . htmlspecialchars($__tp['gene_set']) . '" data-gene="' . htmlspecialchars($__tp['gene']) . '">' . "\n" ?>
                <p class="small text-muted mb-2"><?= t('Each row is one track from the genome browser around this gene, on a fixed scale that is the same on every gene. This gene is the coloured model at the top; neighbouring genes are grey.') ?></p>
                <div class="gtp-start mb-2">
                    <button type="button" class="btn btn-sm moop-data-btn gtp-show"><i class="fas fa-image me-1"></i><?= t('Show picture') ?></button>
                    <span class="small text-muted ms-2"><?= t('Drawn by the genome browser when asked; it takes a few seconds the first time.') ?></span>
                </div>
                <div class="gtp-busy small text-muted mb-2 d-none" role="status"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span><?= t('Drawing from the genome browser… a few seconds.') ?></div>
                <div class="gtp-human mb-2 d-none">
                    <p class="small mb-1"><?= t('Please confirm you are a person to draw this picture.') ?></p>
                    <div class="gtp-human-box"></div>
                </div>
                <div class="gtp-error alert alert-warning small py-2 mb-2 d-none" role="alert"></div>
                <div class="gtp-figure mb-2 d-none">
                    <img class="gtp-img img-fluid border rounded" alt="<?= t('Genome browser tracks around %s', $__tp['gene']) ?>">
                    <?php /* One key for every row, instead of JBrowse's legend repeated on each row over the data
                             (turned off 12-04). Grey swatches: each mark has its own colour. */ ?>
                    <p class="gtp-key small text-muted mt-1 mb-0">
                        <span class="gtp-sw gtp-sw-rep1" aria-hidden="true"></span><?= t('replicate 1') ?>
                        <span class="gtp-sw gtp-sw-rep2 ms-2" aria-hidden="true"></span><?= t('replicate 2') ?>
                        <span class="gtp-sw gtp-sw-input ms-2" aria-hidden="true"></span><?= t('dark shading: control without antibody (background)') ?>
                        <span class="gtp-sw gtp-sw-clip ms-2" aria-hidden="true"></span><?= t('red line at the top: signal above the scale') . "\n" ?>
                    </p>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <?php if ($__tp['browser_url'] !== null): ?>
                    <a class="btn btn-sm moop-data-btn" href="<?= htmlspecialchars($__tp['browser_url']) ?>" target="_blank" rel="noopener" title="<?= t('Every replicate and input of these tracks, at this region; scroll and zoom from there') ?>"><i class="fas fa-external-link-alt me-1"></i><?= t('Open in genome browser') ?></a>
                    <?php endif; ?>
                    <a class="btn btn-sm moop-data-btn gtp-download d-none" href="<?= htmlspecialchars($__tp['download_url']) ?>" title="<?= t('The picture as an SVG file, which stays sharp at any size and opens in Illustrator or Inkscape') ?>"><i class="fas fa-download me-1"></i><?= t('Download SVG') ?></a>
                    <span class="small text-muted font-monospace"><?= htmlspecialchars($__tp['region']) ?></span>
                </div>
                <?php if ($__tp['sources']): ?>
                <p class="small text-muted mt-2 mb-0"><?= t('Data:') ?>
                    <?php foreach ($__tp['sources'] as $__si => $__s): ?><?= $__si ? '; ' : '' ?><?= htmlspecialchars($__s['text']) ?><?php if ($__s['cite'] !== ''): ?> (<?= $__s['url'] !== '' ? '<a href="' . htmlspecialchars($__s['url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($__s['cite']) . '</a>' : htmlspecialchars($__s['cite']) ?>)<?php endif; ?><?php endforeach; ?>
                </p>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php if (!empty($page_section['curations'])):   /* at column 0, no blank line before: emits nothing at all when absent */
        // PAGE: where this gene was published as expressed (curated, by anatomy term), and its ids in
        // other transcriptomes. Built in tools/parent.php from anatomy_expression.sqlite + crosswalk.sqlite.
        // A compact summary first (terms with counts); the records and the ids open on demand.
        $__pc  = $page_section['curations'];
        $__pl  = $page_section['labels'];
        $__PL  = fn(?string $id) => $id === null || $id === '' ? '' : ($__pl[$id] ?? $id);
        $__by_term = [];
        foreach ($__pc as $__r) $__by_term[$__r['term_id']] = ($__by_term[$__r['term_id']] ?? 0) + 1;
        arsort($__by_term);
        $__papers = count(array_unique(array_column($__pc, 'pmid')));
    ?>
    <!-- Anatomical expression (curated; data source per organism, e.g. PAGE) -->
    <div class="card shadow-sm mb-4" id="pnav-page" data-nav-label="Anatomical expression">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#pageSection" aria-expanded="false" aria-controls="pageSection" role="button" aria-label="<?= t('Show or hide Anatomical expression') ?>" title="<?= t('Show or hide Anatomical expression') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Anatomical expression') ?></span>
            <?= help_modal_trigger('anatomy-expression-help', '', 'Help: anatomical expression') ?>
            <span class="ms-2 text-muted small">
                <?php if ($__pc): ?>
                    <?= ($__papers !== 1 ? t('%1$d records in %2$d anatomy terms, from %3$d papers', count($__pc), count($__by_term), $__papers)
                                         : t('%1$d records in %2$d anatomy terms, from %3$d paper', count($__pc), count($__by_term), $__papers)) . "\n" ?>
                <?php else: ?>
                    <?= t('no published expression records') . "\n" ?>
                <?php endif; ?>
            </span>
        </div>
        <div class="collapse" id="pageSection">
            <div class="card-body">
                <?php if ($__pc): ?>
                <p class="small text-muted mb-2"><?= t('Published as expressed in:') ?><?php if ($page_section['source'] !== ''): ?> <span class="ms-1"><?= t('Data:') ?> <?= $page_section['source_url'] !== '' ? '<a href="' . htmlspecialchars($page_section['source_url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($page_section['source']) . '</a>' : htmlspecialchars($page_section['source']) ?></span><?php endif; ?></p>
                <div class="d-flex flex-wrap gap-1 mb-3">
                    <?php foreach (array_slice($__by_term, 0, 40, true) as $__tid => $__n): ?>
                        <a class="badge rounded-pill text-bg-light border text-decoration-none" href="<?= htmlspecialchars(moop_url('tools/anatomy_search.php') . '?' . http_build_query(['term' => $__tid, 'rel' => 'rdfs:subClassOf'])) ?>" title="<?= htmlspecialchars($__tid) ?>"><?= htmlspecialchars($__PL($__tid)) ?> <span class="text-muted"><?= (int) $__n ?></span></a>
                    <?php endforeach; ?>
                    <?php if (count($__by_term) > 40): ?><span class="small text-muted"><?= t('and %d more', count($__by_term) - 40) ?></span><?php endif; ?>
                </div>
                <details class="mb-3">
                    <summary class="small"><?= t('Show all %d records', count($__pc)) ?></summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm table-striped align-middle small mb-0">
                            <thead><tr><th><?= t('Expressed in') ?></th><th><?= t('Evidence') ?></th><th><?= t('Life stage') ?></th><th><?= t('Specimen') ?></th><th><?= t('Recorded on') ?></th><th><?= t('Paper') ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($__pc as $__r): ?>
                                <tr>
                                    <td><?= htmlspecialchars($__PL($__r['term_id'])) ?></td>
                                    <?php foreach (['evidence_id', 'stage_id', 'specimen_id'] as $__col): $__v = (string) ($__r[$__col] ?? ''); ?>
                                    <td><?= $__v === '' ? '' : moop_term_icon($__v, $__PL($__v)) . htmlspecialchars($__PL($__v)) ?></td>
                                    <?php endforeach; ?>
                                    <td class="font-monospace"><?= htmlspecialchars($__r['accession']) ?></td>
                                    <td><a href="https://pubmed.ncbi.nlm.nih.gov/<?= rawurlencode((string) $__r['pmid']) ?>/" target="_blank" rel="noopener" title="<?= htmlspecialchars((string) $__r['title']) ?>"><?= htmlspecialchars(trim(($__r['authors'] ?: 'PMID ' . $__r['pmid']) . ' ' . $__r['year'])) ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
<?php if (!empty($image_section)):
    // Gene images, one titled part per ANALYSIS (images/analyses.tsv). Thumbnails open a quick
    // view (js/modules/gene-images.js); every file goes through api/gene_image.php, which
    // re-checks access. docs/ORGANISM_SIDE_FILES.md §2.
    $__il  = $image_section['labels'];
    $__IL  = fn(?string $id) => $id === null || $id === '' ? '' : ($__il[$id] ?? $id);
    $__img_url = fn(string $file, bool $thumb) => moop_url('api/gene_image.php') . '?'
        . http_build_query(['organism' => $organism_name, 'file' => $file] + ($thumb ? ['size' => 'thumb'] : []));
    $__ng = count($image_section['groups']);
    // Stills are thumbnails here; movies and panels (MOOP_IMAGE_GALLERY_ONLY) are counted and linked to
    // the gallery, filtered to this gene -- a gene page about one gene, not the embryo's architecture.
    $__still_total = 0;
    foreach ($image_section['groups'] as &$__gg) {
        $__gg['stills'] = array_values(array_filter($__gg['images'], fn($i) => !in_array($i['kind'], MOOP_IMAGE_GALLERY_ONLY, true)));
        $__gg['elsewhere'] = array_count_values(array_column(array_filter($__gg['images'], fn($i) => in_array($i['kind'], MOOP_IMAGE_GALLERY_ONLY, true)), 'kind'));
        $__still_total += count($__gg['stills']);
    }
    unset($__gg);
?>
    <!-- Gene images, by analysis -->
    <div class="card shadow-sm mb-4" id="pnav-images" data-nav-label="Images">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#imagesSection" aria-expanded="false" aria-controls="imagesSection" role="button" aria-label="<?= t('Show or hide Images') ?>" title="<?= t('Show or hide Images') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Images') ?></span>
            <?= help_modal_trigger('gene-images-help', '', 'Help: images') ?>
            <span class="ms-2 text-muted small"><?= ($__ng !== 1 ? t('%1$d images from %2$d analyses', $__still_total, $__ng)
                                                                 : t('%1$d images from %2$d analysis', $__still_total, $__ng)) . "\n" ?></span>
        </div>
        <div class="collapse" id="imagesSection">
            <div class="card-body">
                <?php /* Anchors are named by analysis (#pnav-images-zeng_2018_x1), so a link from another page lands
                         on the same section whatever else this gene has. */ ?>
                <?php foreach ($image_section['groups'] as $__gi => $__g): $__a = $__g['analysis']; ?>
                <?= '<div class="gene-images-analysis' . ($__gi ? ' mt-4' : '') . '" id="pnav-images-' . htmlspecialchars(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $__a['analysis'])) . '" data-nav-sub="' . htmlspecialchars($__a['title']) . '">' . "\n" ?>
                    <h6 class="mb-1"><?= htmlspecialchars($__a['title']) ?></h6>
                    <p class="small text-muted mb-2">
                        <?= $__a['description'] !== null ? htmlspecialchars($__a['description']) : '' ?>
                        <?php if ($__a['pmid']): ?><a href="https://pubmed.ncbi.nlm.nih.gov/<?= rawurlencode($__a['pmid']) ?>/" target="_blank" rel="noopener"><?= htmlspecialchars($__a['citation'] ?: 'PMID ' . $__a['pmid']) ?></a><?php endif; ?>
                        <?php if (!empty($__a['link_url'])): ?><br><a href="<?= htmlspecialchars($__a['link_url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t_plain($__a['link_text'])) ?></a><?php endif; ?>
                    </p>
                    <?php if ($__g['elsewhere']):
                        $__parts = [];
                        foreach ($__g['elsewhere'] as $__k => $__n) {
                            $__parts[] = $__k === 'movie' ? ($__n !== 1 ? t('%d embryo movies', $__n) : t('%d embryo movie', 1))
                                                          : ($__n !== 1 ? t('%d stage panels', $__n) : t('%d stage panel', 1));
                        }
                        $__gal = moop_url('tools/image_gallery.php') . '?' . http_build_query(['organism' => $organism_name, 'analysis' => $__a['analysis'],
                                 'gene' => $feature_uniquename, 'kind' => implode(',', array_keys($__g['elsewhere']))]);
                    ?>
                    <p class="small mb-2 gene-images-elsewhere"><i class="fas fa-film me-1 text-muted"></i><?= t_markup('This gene also appears in %1$s. %2$s', count($__parts) === 2 ? t_plain('%1$s and %2$s', $__parts[0], $__parts[1]) : implode(', ', $__parts),
                        '<a href="' . htmlspecialchars($__gal) . '">' . t('View them') . '</a>') ?></p>
                    <?php endif; ?>
                    <?php if ($__g['stills']): ?>
                    <div class="gene-images-grid">
                        <?php if (!empty($__a['key_image'])):
                            // The analysis's key (a cluster map): first, so the plots after it can be read.
                            $__key_url = moop_url('api/gene_image.php') . '?' . http_build_query(['organism' => $organism_name, 'key' => $__a['analysis']]);
                            $__key_cap = (string) ($__a['key_caption'] ?: t_plain('Key'));
                        ?>
                        <?= '<button type="button" class="gene-image-tile gene-image-key" title="' . htmlspecialchars($__key_cap) . '" data-full="' . htmlspecialchars($__key_url) . '" data-movie="" data-title="' . htmlspecialchars($__key_cap) . '" data-caption="" data-genes="" data-terms="" data-credit="">' . "\n" ?>
                            <?= '<img src="' . htmlspecialchars($__key_url . '&size=thumb') . '" alt="' . htmlspecialchars($__key_cap) . '" loading="lazy" decoding="async" width="160" height="120">' . "\n" ?>
                            <span class="gene-image-label"><strong><?= t('Cluster map') ?></strong></span>
                        </button>
                        <?php endif; ?>
                        <?php foreach ($__g['stills'] as $__im):
                            $__is_movie = $__im['kind'] === 'movie';
                            $__stage = $__IL($__im['stage_id']);
                            $__label = trim(($__stage !== '' ? $__stage . ' · ' : '') . t_plain($__im['kind']));
                            $__data = [
                                'full'    => $__img_url($__im['file'], false),
                                'movie'   => $__is_movie ? '1' : '',
                                'title'   => $__label,
                                'caption' => (string) $__im['caption'],
                                'genes'   => implode(', ', array_map(fn($id) => isset($image_section['names'][$id]) ? "$id ({$image_section['names'][$id]})" : $id, $__im['accessions'])),
                                'terms'   => implode(', ', array_map($__IL, $__im['terms'])),
                                'credit'  => trim((string) $__im['credit']),
                            ];
                        ?>
                        <?= '<button type="button" class="gene-image-tile" title="' . htmlspecialchars($__label) . '"'
                            . implode('', array_map(fn($k, $v) => ' data-' . $k . '="' . htmlspecialchars($v) . '"', array_keys($__data), $__data)) . '>' . "\n" ?>
                            <?php if ($__is_movie): ?>
                            <span class="gene-image-movie" aria-hidden="true"><i class="fas fa-play"></i></span>
                            <?php else: ?>
                            <?= '<img src="' . htmlspecialchars($__img_url($__im['file'], true)) . '" alt="' . htmlspecialchars($__label) . '" loading="lazy" decoding="async" width="160" height="120">' . "\n" ?>
                            <?php endif; ?>
                            <span class="gene-image-label"><?= htmlspecialchars($__label) ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="modal fade" id="geneImageModal" tabindex="-1" aria-labelledby="geneImageModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="geneImageModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
                </div>
                <div class="modal-body text-center">
                    <div class="gene-image-full mb-3"></div>
                    <dl class="row small text-start mb-0 gene-image-facts"></dl>
                </div>
                <div class="modal-footer">
                    <a class="btn btn-sm btn-outline-secondary gene-image-open" href="#" target="_blank" rel="noopener"><?= t('Open full size') ?></a>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php foreach ($atlas_section ?? [] as $__at):
    // A spatial atlas (EndoAtlas ...): 3-D predicted expression, in situ, similar genes. Closed by default;
    // the viewer (js/modules/spatial-atlas-card.js) loads plotly and the data only when opened.
    // #pnav-atlas-<name> in a link opens it (js/modules/parent-tools.js).
    $__aid = preg_replace('/[^a-z0-9_-]/', '', $__at['name']); ?>
    <?= '<div class="card shadow-sm mb-4" id="pnav-atlas-' . $__aid . '" data-nav-label="' . htmlspecialchars($__at['title']) . '">' . "\n" ?>
        <div class="card-header d-flex align-items-center flex-wrap">
            <?= '<span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#atlasSection-' . $__aid . '" aria-expanded="false" aria-controls="atlasSection-' . $__aid
                . '" role="button" aria-label="' . t('Show or hide Spatial expression') . '" title="' . t('Show or hide Spatial expression') . '">' . "\n" ?>
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Spatial expression') ?></span>
            <span class="ms-2 text-muted small"><?= htmlspecialchars($__at['title']) ?></span>
        </div>
        <?= '<div class="collapse sa-card-body" id="atlasSection-' . $__aid . '" data-atlas="' . htmlspecialchars(json_encode($__at['opts'], JSON_UNESCAPED_SLASHES)) . '">' . "\n" ?>
            <div class="card-body">
                <p class="small text-muted mb-2">
                    <?= t('Where this gene is predicted to be expressed, on a 3-D model of the animal. Drag to turn it, scroll to zoom.') ?>
                    <a href="<?= htmlspecialchars($__at['tool_url']) ?>"><?= htmlspecialchars(t_plain('Open in %s', $__at['title'])) ?></a>
                </p>
                <div class="sa-mount"></div>
                <p class="small text-muted mt-2 mb-0">
                    <?= htmlspecialchars($__at['citation']) ?>
                    <?php if ($__at['pmid'] !== ''): ?><a href="https://pubmed.ncbi.nlm.nih.gov/<?= rawurlencode($__at['pmid']) ?>/" target="_blank" rel="noopener"><?= t('PubMed %s', $__at['pmid']) ?></a><?php endif; ?>
                    <?php if ($__at['data_url'] !== ''): ?> &middot; <a href="<?= htmlspecialchars($__at['data_url']) ?>" target="_blank" rel="noopener"><?= t('Sequencing data (GEO)') ?></a><?php endif; ?>
                    &middot; <?= t('Values are rounded for display.') ?>
                </p>
            </div>
        </div>
    </div>
<?php endforeach; ?>
<?php if (!empty($page_section['aka'])):
    // The Rosetta Stone: this gene under its other ids in THIS species (crosswalk.sqlite, matched by
    // sequence). Its own card -- it serves the curations, the images and the orthologs alike --
    // placed right before the orthologs so "within this species" and "across species" sit side
    // by side (Sofia, 2026-11-12). Ids of gene sets on this site link to their gene page.
    $__aka_by = [];
    foreach ($page_section['aka'] as $__m) $__aka_by[$__m['source']][] = $__m['accession'];
    $__xs = moop_crosswalk_sources()[$organism_name]['sources'] ?? [];
    uksort($__aka_by, fn($a, $b) => [empty($__xs[$a]['gene_set']), $__xs[$a]['label'] ?? $a] <=> [empty($__xs[$b]['gene_set']), $__xs[$b]['label'] ?? $b]);
    $__n_ids = count(array_unique(array_column($page_section['aka'], 'accession')));
    // One id: its gene page when its gene set is on this site, plus an outside link when the source has
    // one (crosswalk sources' 'url', {id} filled in -- the same setting the ID Translator uses).
    $__aka_fmt = function (array $c, string $id) use ($organism_name): string {
        $h = '<span class="font-monospace">' . htmlspecialchars($id) . '</span>';
        if (!empty($c['gene_set'])) {
            $u = moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism_name, 'uniquename' => $id, 'assembly' => (string) ($c['assembly'] ?? ''), 'gene_set' => (string) $c['gene_set']]);
            $h = '<a class="font-monospace" href="' . htmlspecialchars($u) . '">' . htmlspecialchars($id) . '</a>';
        }
        if (!empty($c['url']) && preg_match('#^https://#', (string) $c['url'])) {
            $h .= ' <a class="small text-muted" href="' . htmlspecialchars(str_replace('{id}', rawurlencode($id), (string) $c['url'])) . '" target="_blank" rel="noopener" title="' . t('Open outside this site') . '"><i class="fa fa-external-link-alt"></i></a>';
        }
        return $h;
    };
    // A gene set's genes and its transcripts are one row (RS_101 + RS_101_transcripts): what a reader
    // thinks of as one source. Rows: [label => [['kind', ids, cfg], ...]], gene sets on this site first.
    // Grouped by GENE SET when the source is one on this site (its genes and its transcripts are
    // separate crosswalk sources), else by source. The row is labelled by its genes' source; the words
    // gene / transcript(s) only appear when a row has both.
    $__aka_rows = [];
    foreach ($__aka_by as $__src => $__ids) {
        $__c = $__xs[$__src] ?? [];
        $__key = !empty($__c['gene_set']) ? 'gs:' . $__c['gene_set'] : 'src:' . $__src;
        $__is_tx = str_ends_with($__src, '_transcripts') || stripos((string) ($__c['label'] ?? ''), 'transcript model') !== false;
        $__row = &$__aka_rows[$__key];
        $__row['site'] = !empty($__c['gene_set']);
        if (!isset($__row['label']) || !$__is_tx) $__row['label'] = preg_replace('/,\s*transcripts?$/i', '', (string) ($__c['label'] ?? $__src));
        $__row['parts'][] = ['kind' => $__is_tx ? 'transcripts' : 'gene', 'ids' => array_values(array_unique($__ids)), 'cfg' => $__c];
        unset($__row);
    }
    foreach ($__aka_rows as &$__row) {
        usort($__row['parts'], fn($a, $b) => strcmp($a['kind'], $b['kind']));   // gene before transcripts
        if (count($__row['parts']) === 1) $__row['parts'][0]['kind'] = '';
    }
    unset($__row);
    uasort($__aka_rows, fn($a, $b) => [!$a['site'], $a['label']] <=> [!$b['site'], $b['label']]);
?>
    <!-- Same gene in this species (the Rosetta Stone) -->
    <div class="card shadow-sm mb-4" id="pnav-samegene" data-nav-label="Same gene in this species">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#sameGeneSection" aria-expanded="false" aria-controls="sameGeneSection" role="button" aria-label="<?= t('Show or hide Same gene in this species') ?>" title="<?= t('Show or hide Same gene in this species') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Same gene in this species') ?></span>
            <?= help_modal_trigger('same-gene-help', '', 'Help: same gene in this species') ?>
            <?php $__aka_lead = $__n_ids !== 1 ? t_plain('This gene has %d ids in other assemblies, gene sets and data sets of this species (Rosetta Stone).', $__n_ids)
                                                : t_plain('This gene has %d id in another assembly, gene set or data set of this species (Rosetta Stone).', 1); ?>
            <span class="badge rounded-pill section-count ms-2" title="<?= htmlspecialchars($__aka_lead) ?>"><?= (int) $__n_ids ?></span>
            <?php if (!empty($page_section['zfin'])): /* seen while the block is closed; the details are inside */ ?>
            <span class="badge moop-badge-attention ms-2" title="<?= t('Two of these sources link this gene to different ZFIN genes. Open this section for details.') ?>"><i class="fa fa-exclamation-triangle"></i> <?= t('ZFIN does not match') ?></span>
            <?php endif; ?>
            <form method="POST" action="" class="ms-auto">
                <?= csrf_input_field() ?>
                <input type="hidden" name="download_card" value="same_gene">
                <button type="submit" class="btn btn-sm moop-data-btn"
                        title="<?= t('Every other id of this gene in this species, one row per id (TSV)') ?>">
                    <i class="fas fa-download me-1"></i><?= t('Download') . "\n" ?>
                </button>
            </form>
        </div>
        <div class="collapse" id="sameGeneSection">
            <div class="card-body">
                <p class="small mb-2"><a href="<?= htmlspecialchars(moop_url('tools/crosswalk.php') . '?' . http_build_query(['organism' => $organism_name, 'ids' => $feature_uniquename])) ?>"><i class="fas fa-exchange-alt me-1" aria-hidden="true"></i><?= t('Translate this gene, or many ids at once, in the Rosetta Stone ID Translator') ?></a></p>
                <?php foreach ($page_section['zfin'] ?? [] as $__z): /* moop_crosswalk_zfin_for_members() */ ?>
                <div class="moop-callout-attention rounded px-2 py-1 mb-2 small"><i class="fa fa-exclamation-triangle"></i> <?= moop_crosswalk_zfin_html($__z) ?></div>
                <?php endforeach; ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle small mb-0">
                        <thead><tr><th><?= t('Source') ?></th><th><?= t('Ids') ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($__aka_rows as $__row): ?>
                            <tr>
                                <td><?= htmlspecialchars(t_plain($__row['label'])) ?><?= $__row['site'] ? ' <span class="badge text-bg-light border fw-normal">' . t('on this site') . '</span>' : '' ?></td>
                                <td><?php foreach ($__row['parts'] as $__part): ?>
                                    <div><?php if ($__part['kind'] === 'gene'): ?><span class="text-muted"><?= t('gene') ?></span> <?php elseif ($__part['kind'] === 'transcripts'): ?><span class="text-muted"><?= count($__part['ids']) !== 1 ? t('transcripts') : t('transcript') ?></span> <?php endif; ?><?= implode(', ', array_map(fn($id) => $__aka_fmt($__part['cfg'], (string) $id), array_slice($__part['ids'], 0, 50))) . (count($__part['ids']) > 50 ? ' …' : '') ?></div>
                                <?php endforeach; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php if (!empty($compgen_section)):
    // Orthologs and gene family across MOOP organisms (OrthoFinder clades, lib/clade_homologs.php). Words
    // fixed in docs/CLADE_HOMOLOGS_FORMAT.md: "Orthologs in <clade>", "Paralogs in <species>" (same
    // species), "Other family members (not orthologs of this gene)" (other species) -- never plain
    // "homologs" (that is the similarity annotation type below).
    $__cl_labels = $compgen_section['labels'];
    // A gene: its id (linked), then its symbol if it has a real one, then a short description --
    // so a reader can see when a listed gene is plainly something else (a zinc finger in a PARP family).
    $__cur_aliases = [];   // the clade being drawn: [organism => [gene => [['gene_set','assembly','gene'], ...]]] (format 2)
    $__cl_also = function (string $org, string $gene) use (&$__cur_aliases): string {
        $by = [];
        foreach ($__cur_aliases[$org][$gene] ?? [] as $a) {
            $u = moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $org, 'uniquename' => $a['gene'], 'assembly' => $a['assembly'], 'gene_set' => $a['gene_set']]);
            $by[$a['gene_set']][] = '<a class="font-monospace" href="' . htmlspecialchars($u) . '">' . htmlspecialchars($a['gene']) . '</a>';
        }
        $h = '';
        foreach ($by as $gs => $links) $h .= ' <span class="compgen-also">' . t_markup('also in %1$s: %2$s', htmlspecialchars($gs), implode(', ', $links)) . '</span>';
        return $h;
    };
    $__cl_link = function (string $org, array $o, string $gene) use ($__cl_labels, $__cl_also): string {
        $url  = moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $org, 'uniquename' => $gene, 'assembly' => $o['assembly'], 'gene_set' => $o['gene_set']]);
        $l    = $__cl_labels[$org][$gene] ?? null;
        $name = $l ? trim($l['name']) : '';
        $desc = $l ? trim(preg_replace('/\s*\[[^\]]*\]\s*$/', '', $l['description'])) : '';   // drop the "[ISO|1to1|...]" evidence tag
        $is_id = !moop_clade_has_symbol($name, $gene);
        if ($desc !== '' && !moop_clade_has_symbol($desc, $gene)) $desc = '';     // a "description" that is only an id
        $short = mb_strlen($desc) > 70 ? mb_substr($desc, 0, 68) . '…' : $desc;
        return '<a class="font-monospace" href="' . htmlspecialchars($url) . '"' . ($desc !== '' ? ' title="' . htmlspecialchars($desc) . '"' : '') . '>'
             . htmlspecialchars($gene) . '</a>'
             . (!$is_id ? ' <strong>' . htmlspecialchars($name) . '</strong>' : '')
             . ($short !== '' ? ' <span class="text-muted">' . htmlspecialchars($short) . '</span>' : '')
             . $__cl_also($org, $gene);
    };
    $__kind_tip = fn(string $k) => [
        '1:1'       => t_plain('One gene on each side: the clearest ortholog.'),
        '1:many'    => t_plain('This gene has several copies in the other species (duplicated there).'),
        'many:1'    => t_plain('Several genes here share one counterpart in the other species (duplicated here).'),
        'many:many' => t_plain('Duplicated in both species.'),
    ][$k] ?? $k;
    // Sequence evidence of a /2 clade file (DIAMOND), as a small badge whose tooltip has the numbers.
    $__ev_tip = function (array $g): string {
        if ($g['evalue'] === null) return t_plain('No sequence match between the two proteins.');
        return t_plain('E-value %1$s, %2$s%% identity, alignment covers %3$s%% of this protein and %4$s%% of the other.',
            sprintf('%.1e', (float) $g['evalue']), round((float) $g['pident']), round(100 * (float) $g['cov_self']), round(100 * (float) $g['cov_other']));
    };
    $__ev_badge = function (array $g) use ($__ev_tip): string {
        if (!isset($g['support'])) return '';
        $label = ['reciprocal_best' => t_plain('reciprocal best'), 'co_ortholog' => t_plain('co-ortholog'),
                  'weak' => t_plain('weak match'), 'no_hit' => t_plain('no match')][$g['support']] ?? $g['support'];
        // A merged block (one gene here, several in the clade's gene set): each pair's own numbers, named.
        $tip = isset($g['ev_by'])
            ? implode("\n", array_map(fn($ref, $e) => t_plain('Through %s:', $ref) . ' ' . $__ev_tip($e), array_keys($g['ev_by']), $g['ev_by']))
            : $__ev_tip($g);
        return ' <span class="badge compgen-ev compgen-ev-' . htmlspecialchars($g['support']) . '" title="' . htmlspecialchars($tip) . '">' . htmlspecialchars($label) . '</span>';
    };
    $__cl_item = fn(string $org, array $o, $g) => '<div>' . (is_array($g)
        ? '<span class="badge compgen-kind" title="' . htmlspecialchars($__kind_tip($g['kind'])) . '">' . htmlspecialchars($g['kind']) . '</span> ' . $__cl_link($org, $o, $g['gene']) . $__ev_badge($g)
        : $__cl_link($org, $o, $g)) . '</div>';
    $__cl_list = function (string $org, array $o, array $genes, int $show, string $more_label) use ($__cl_item): string {
        $h = '';
        foreach (array_slice($genes, 0, $show) as $g) $h .= $__cl_item($org, $o, $g);
        if (count($genes) > $show) {
            $h .= '<details><summary>' . htmlspecialchars($more_label) . '</summary>';
            foreach (array_slice($genes, $show, 200) as $g) $h .= $__cl_item($org, $o, $g);
            if (count($genes) > $show + 200) $h .= '<div class="text-muted">' . t('and %d more', count($genes) - $show - 200) . '</div>';
            $h .= '</details>';
        }
        return $h;
    };
    $__ncl = count($compgen_section['clades']);
    // Within each organism: 1:1 first, then genes with a real gene symbol, then the rest -- so a
    // named counterpart is not buried under unnamed gene models (PARP16 among 43 Scolanthus genes).
    foreach ($compgen_section['clades'] as &$__c0) foreach ($__c0['organisms'] as $__org0 => &$__o0) {
        $__named = fn(string $g) => moop_clade_has_symbol((string) ($__cl_labels[$__org0][$g]['name'] ?? ''), $g);
        $__rb = fn(array $g) => ($g['support'] ?? '') === 'reciprocal_best';
        usort($__o0['orthologs'], fn($a, $b) => [$__rb($b), $b['kind'] === '1:1', $__named($b['gene']), $a['gene']] <=> [$__rb($a), $a['kind'] === '1:1', $__named($a['gene']), $b['gene']]);
    }
    unset($__c0, $__o0);
?>
    <!-- Orthologs in related species (OrthoFinder clades on this site; until 2026-11-12 "Comparative genomics") -->
    <?php
        $__methods = array_values(array_unique(array_column($compgen_section['clades'], 'method')));
        $__by = implode(', ', $__methods);
        $__fam_any = false;
        foreach ($compgen_section['clades'] as $__c) foreach ($__c['organisms'] as $__o) if ($__o['family']) $__fam_any = true;
        // The header counts: distinct genes, so a gene seen in two groups of species counts once.
        $__n_orth = $__n_fam = [];
        foreach ($compgen_section['clades'] as $__c) foreach ($__c['organisms'] as $__org => $__o) {
            if (!$__o['self']) foreach ($__o['orthologs'] as $__g) $__n_orth[$__org . "\t" . $__g['gene']] = true;
            foreach ($__o['family'] as $__g) $__n_fam[$__org . "\t" . (is_array($__g) ? $__g['gene'] : $__g)] = true;   // family: plain ids
        }
        $__n_orth = count($__n_orth); $__n_fam = count($__n_fam);
        $__orth_lead = $__ncl !== 1 ? t_plain('%1$d orthologs of this gene, across %2$d groups of species on this site, by %3$s.', $__n_orth, $__ncl, $__by)
                                    : t_plain('%1$d orthologs of this gene, across %2$d group of species on this site, by %3$s.', $__n_orth, 1, $__by);
        if ($__n_orth === 1) $__orth_lead = $__ncl !== 1 ? t_plain('%1$d ortholog of this gene, across %2$d groups of species on this site, by %3$s.', 1, $__ncl, $__by)
                                                         : t_plain('%1$d ortholog of this gene, across %2$d group of species on this site, by %3$s.', 1, 1, $__by);
        $__fam_lead = $__n_fam !== 1 ? t_plain('%1$d genes in this gene\'s family besides its orthologs: paralogs and other family members, by %2$s.', $__n_fam, $__by)
                                     : t_plain('%1$d gene in this gene\'s family besides its orthologs: a paralog or other family member, by %2$s.', 1, $__by);
        $__dl = function (string $card, string $title): string {
            return '<form method="POST" action="" class="ms-auto">' . csrf_input_field()
                 . '<input type="hidden" name="download_card" value="' . htmlspecialchars($card) . '">'
                 . '<button type="submit" class="btn btn-sm moop-data-btn" title="' . htmlspecialchars($title) . '">'
                 . '<i class="fas fa-download me-1"></i>' . t('Download') . '</button></form>';
        };
        // The organism cell of the ortholog and family tables: the species, its assembly and gene set,
        // each a link to its own page on this site (Sofia 2026-11-13: link out to more than genes).
        $__cl_org = function (string $org, array $o): string {
            $q = ['organism' => $org];
            $h = '<a class="fst-italic" href="' . htmlspecialchars(moop_url('tools/organism.php') . '?' . http_build_query($q)) . '">' . htmlspecialchars(str_replace('_', ' ', $org)) . '</a>';
            $asm = (string) ($o['assembly'] ?? ''); $gs = (string) ($o['gene_set'] ?? '');
            if ($asm !== '') {
                $h .= '<div class="compgen-org-sets text-muted">'
                    . '<a class="link-secondary" href="' . htmlspecialchars(moop_url('tools/assembly.php') . '?' . http_build_query($q + ['assembly' => $asm])) . '" title="' . t('Assembly') . '">' . htmlspecialchars($asm) . '</a>';
                if ($gs !== '') $h .= ' &middot; <a class="link-secondary" href="' . htmlspecialchars(moop_url('tools/gene_set.php') . '?' . http_build_query($q + ['assembly' => $asm, 'gene_set' => $gs])) . '" title="' . t('Gene set') . '">' . htmlspecialchars($gs) . '</a>';
                $h .= '</div>';
            }
            return $h;
        };
        $__cl_id = fn(string $prefix, array $c) => $prefix . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $c['clade']);
        // How the card was computed: one short line + an (i), not a paragraph of method text on the card
        // (Sofia, 2026-11-19). The (i) holds the method, the gene family, the outgroup and -- when the
        // clade file has it -- the sequence-evidence rule, one category per line. The rule is compute's
        // own text (data), only laid out: "a = b; c = d" -> one "a: b" line each, <= as ≤.
        $__cl_foot = function (array $c): string {
            $txt = t_plain('Computed with %1$s %2$s on one gene set per species (%3$d gene sets); gene family %4$s.', $c['method'], $c['version'], $c['gene_sets'], $c['family'] ?? $c['orthogroup']);
            if (($c['outgroups'] ?? '') !== '') $txt .= ' ' . t_plain('Rooted with an outgroup: %s.', $c['outgroups']);
            if (!empty($c['evidence'])) {
                $txt .= "\n\n" . t_plain('Sequence evidence: %1$s %2$s.', $c['evidence']['tool'], $c['evidence']['version']);
                foreach (preg_split('/;\s*/', (string) $c['evidence']['rule']) as $part) {
                    $part = trim($part);
                    if ($part === '') continue;
                    if (preg_match('/^([a-z_]+)\s*=\s*(.*)$/s', $part, $m)) $part = '• ' . str_replace('_', ' ', $m[1]) . ': ' . $m[2];
                    $txt .= "\n" . str_replace(['<=', '>='], ['≤', '≥'], $part);
                }
            }
            return '<p class="small text-muted mb-0">' . t('How this was computed') . ' ' . field_help($txt, t_plain('How this was computed'), true) . '</p>';
        };
    ?>
    <div class="card shadow-sm mb-4" id="pnav-compgen" data-nav-label="Orthologs in related species">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#compgenSection" aria-expanded="false" aria-controls="compgenSection" role="button" aria-label="<?= t('Show or hide Orthologs in related species') ?>" title="<?= t('Show or hide Orthologs in related species') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Orthologs in related species') ?></span>
            <?= help_modal_trigger('compgen-help', '', 'Help: orthologs in related species') ?>
            <span class="badge rounded-pill section-count ms-2" title="<?= htmlspecialchars($__orth_lead) ?>"><?= (int) $__n_orth ?></span>
            <?= $__dl('compgen', t_plain('The orthologs in every group of species, one row per pair, with their sequence evidence where there is some (TSV)')) . "\n" ?>
        </div>
        <div class="collapse" id="compgenSection">
            <div class="card-body">
            <?php foreach ($compgen_section['clades'] as $__ci => $__c):
                $__cur_aliases = $__c['aliases'] ?? [];
                $__others = array_filter($__c['organisms'], fn($o) => !$o['self']);
            ?>
                <?= '<div class="compgen-clade' . ($__ci ? ' mt-4' : '') . '" id="' . htmlspecialchars($__cl_id('pnav-compgen', $__c)) . '" data-nav-sub="' . htmlspecialchars($__c['label']) . '">' . "\n" ?>
                    <h6 class="mb-1"><?= htmlspecialchars($__c['label']) ?></h6>
                    <?php if (!empty($__c['via']['genes']) && count($__c['via']['genes']) > 1):
                        // One gene here, several there (moop_clade_merge_bridged): one block naming them all.
                        $__vl = moop_gene_labels($organism_name, $__c['via']['genes']);
                        $__vg = array_map(function ($g) use ($organism_name, $__c, $__vl) {
                            $n = $__vl[$g]['name'] ?? '';
                            return '<a class="font-monospace" href="' . htmlspecialchars(moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism_name, 'uniquename' => $g, 'gene_set' => $__c['via']['gene_set']])) . '">' . htmlspecialchars($g) . '</a>'
                                . (moop_clade_has_symbol($n, $g) ? ' (' . htmlspecialchars($n) . ')' : '');
                        }, $__c['via']['genes']); ?>
                    <p class="small mb-2 compgen-via"><?= t_markup('Orthologs are computed on gene set %2$s. Within this species, this gene matches %3$d genes there, %1$s (matched on the genome, the Rosetta Stone). They have the same orthologs in other species, listed once below.',
                        count($__vg) === 2 ? t_markup('%s and %s', $__vg[0], $__vg[1]) : implode(', ', $__vg),
                        htmlspecialchars($__c['via']['gene_set']), count($__vg)) ?></p>
                    <?php elseif (!empty($__c['via'])): ?>
                    <p class="small mb-2 compgen-via"><?= t_markup('Orthologs are computed on gene set %2$s. Within this species, this gene is the same gene as %1$s there (matched on the genome, the Rosetta Stone), so these are its orthologs in other species.',
                        '<a class="font-monospace" href="' . htmlspecialchars(moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism_name, 'uniquename' => $__c['via']['gene'], 'gene_set' => $__c['via']['gene_set']])) . '">' . htmlspecialchars($__c['via']['gene']) . '</a>',
                        htmlspecialchars($__c['via']['gene_set'])) ?></p>
                    <?php endif; ?>
                    <?php if ($__others): ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle small mb-2 compgen-table">
                            <thead><tr><th><?= t('Organism') ?></th><th><?= t('Orthologs of this gene') ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($__others as $__org => $__o):
                                // A /2 file: orthologs with weak support (weak or no protein match) fold away under the supported ones.
                                $__sup = array_values(array_filter($__o['orthologs'], 'moop_clade_supported'));
                                $__uns = array_values(array_filter($__o['orthologs'], fn($g) => !moop_clade_supported($g)));
                                $__no = count($__sup); $__nu = count($__uns); ?>
                                <tr>
                                    <td class="text-nowrap"><?= $__cl_org($__org, $__o) ?></td>
                                    <td><?= ($__no ? $__cl_list($__org, $__o, $__sup, 10, t_plain('Show %d more orthologs', $__no - 10)) : '<span class="text-muted">' . ($__nu ? t('no well-supported orthologs') : t('none')) . '</span>')
                                          . ($__nu ? '<details class="compgen-unsupported"><summary>' . ($__nu !== 1 ? t('%d with weak support', $__nu) : t('1 with weak support')) . '</summary>'
                                                     . $__cl_list($__org, $__o, $__uns, 200, '') . '</details>' : '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <p class="small text-muted mb-2"><?= t('No orthologs in the other species of this group.') ?></p>
                    <?php endif; ?>
                    <?= $__cl_foot($__c) . "\n" ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if ($__fam_any): ?>
    <!-- Gene family in related species: paralogs (this species) and the other members (other species). -->
    <div class="card shadow-sm mb-4" id="pnav-family" data-nav-label="Gene family in related species">
        <div class="card-header d-flex align-items-center flex-wrap">
            <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#familySection" aria-expanded="false" aria-controls="familySection" role="button" aria-label="<?= t('Show or hide Gene family in related species') ?>" title="<?= t('Show or hide Gene family in related species') ?>">
                <i class="fas fa-plus toggle-icon text-primary"></i>
            </span>
            <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Gene family in related species') ?></span>
            <?= help_modal_trigger('family-help', '', 'Help: gene family in related species') ?>
            <span class="badge rounded-pill section-count ms-2" title="<?= htmlspecialchars($__fam_lead) ?>"><?= (int) $__n_fam ?></span>
            <?= $__dl('family', t_plain('Paralogs and the other family members in every group of species, one row per gene (TSV)')) . "\n" ?>
        </div>
        <div class="collapse" id="familySection">
            <div class="card-body">
            <?php $__fi = 0; foreach ($compgen_section['clades'] as $__c):
                $__cur_aliases = $__c['aliases'] ?? [];
                $__rows = array_filter($__c['organisms'], fn($o) => (bool) $o['family']);   // own species first (already ordered so)
                if (!$__rows) continue;
            ?>
                <?= '<div class="compgen-clade' . ($__fi++ ? ' mt-4' : '') . '" id="' . htmlspecialchars($__cl_id('pnav-family', $__c)) . '" data-nav-sub="' . htmlspecialchars($__c['label']) . '">' . "\n" ?>
                    <h6 class="mb-1"><?= htmlspecialchars($__c['label']) ?></h6>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle small mb-2 compgen-table">
                            <thead><tr><th><?= t('Organism') ?></th><th><?= t('Family members') ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($__rows as $__org => $__o): $__nf = count($__o['family']); ?>
                                <tr>
                                    <td class="text-nowrap"><?= $__cl_org($__org, $__o) ?><?= $__o['self'] ? ' <span class="text-muted">' . t('(this species)') . '</span>' : '' ?></td>
                                    <td><details><summary><?= $__o['self'] ? ($__nf !== 1 ? t('%d paralogs', $__nf) : t('%d paralog', 1))
                                                                         : ($__nf !== 1 ? t('%d genes, not orthologs of this gene', $__nf) : t('%d gene, not an ortholog of this gene', 1)) ?></summary>
                                        <?= $__cl_list($__org, $__o, $__o['family'], 200, '') ?></details></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?= $__cl_foot($__c) . "\n" ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>

    <!-- Annotations Section -->
    <div class="card shadow-sm mb-4" id="pnav-annotations" data-nav-label="Annotations">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center">
                <?php /* Starts COLLAPSED (user, 2026-10-06: "I really don't want to overwhelm
                         users"). The overview card above is the summary; the tables are the
                         detail. The count says what is inside before it is opened, and every
                         link into it — sidebar, gene-structure rows, the hierarchy, a #hash —
                         opens it first (parent-nav.js, parent-tools.js). */ ?>
                <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#annotationsSection" aria-expanded="false" aria-controls="annotationsSection" role="button" aria-label="<?= t('Show or hide Annotations') ?>" title="<?= t('Show or hide Annotations') ?>">
                    <i class="fas fa-plus toggle-icon text-primary"></i>
                </span>
                <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Annotations') ?></span>
                <span class="ms-2 small text-muted annotations-count"><?php
                    $__n_tx = count($children_hierarchical);
                    if (empty($annotation_total)) {
                        echo 'none';
                    } else {
                        echo number_format($annotation_total) . ' annotation' . ($annotation_total == 1 ? '' : 's');
                        if ($__n_tx > 1) echo ' across ' . $__n_tx . ' transcripts';
                    }
                ?></span>
                <?php if (!empty($isoforms_share_annotations)): ?>
                    <?php /* Stated, not acted on. The tables stay per transcript — an annotation
                             belongs to the transcript, and grouping only the genes where the sets
                             happen to match would make the page structure depend on the data.
                             This is the one thing the per-transcript layout cannot show: that a
                             reader comparing N isoforms would find them identical. */ ?>
                    <span class="badge rounded-pill ms-2 fw-normal"
                          style="background-color:#e0f2f1; color:#0f5132; font-size:0.72rem;"
                          title="<?= t('Every transcript of this gene carries the same set of annotation types and accessions. Scores and descriptions may still differ.') ?>">
                        <?php /* "identical", not "annotated the same": the point is that the
                                 N sets below are the same set, which is the exception. About
                                 a third of multi-isoform genes are like this, so the normal
                                 expectation on arriving is that they differ and must be
                                 compared. "Annotated the same" read as a neutral description
                                 of how the data was produced rather than as a finding. */ ?>
                        <i class="fa fa-equals me-1" aria-hidden="true"></i><?= t('identical on all %d transcripts', (int)$annotated_isoform_count) . "\n" ?>
                    </span>
                <?php endif; ?>
                <?= help_modal_trigger('annotations-help', '', 'Help: what is an annotation?') ?>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <?php /* Collapse-all: on a gene with 17 transcripts, getting from the first
                         to the last means scrolling past every annotation table in between.
                         There was no way to fold them and no keyboard shortcut either. Only
                         shown when there is more than one transcript to fold. */ ?>
                <?php /* Not on a big gene: its cards are opened one at a time, and each has its own close. */ ?>
                <?php if (count($children_hierarchical) > 1 && empty($big_gene)): ?>
                <button type="button" class="btn btn-sm moop-data-btn" id="toggle-all-transcripts"
                        data-state="expanded"
                        title="<?= t('Collapse every transcript so the list fits on one screen') ?>">
                    <i class="fas fa-compress me-1"></i><span class="label"><?= t('Collapse all') ?></span>
                </button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(moop_url('api/download_annotations.php')) ?>?organism=<?= urlencode($organism_name) ?>&uniquename=<?= urlencode($feature_uniquename) ?>"
                   class="btn btn-sm moop-data-btn" title="Download every annotation on this page as one CSV">
                    <i class="fas fa-download me-1"></i><?= t('Download all') . "\n" ?>
                </a>
                <?php /* "Back to Top" removed: the section nav on the left already returns
                         you there from anywhere, and it duplicated that in one spot only. */ ?>
            </div>
        </div>
        <div id="annotationsSection" class="collapse">
            <div class="card-body">
                <?php
                // Parent annotations - using cached results
                $count = 0;
                $has_annotations = false;
                
                foreach ($analysis_order as $annotation_type) {
                    $count++;
                    $annot_results = $all_annotations[$feature_id][$annotation_type] ?? [];
                    if (!empty($annot_results)) {
                        $has_annotations = true;
			// color is defined and configurable in the annotation_config.json. example "gene ontology" : "#ffc107" 
                        $color = $annotation_colors[$annotation_type] ?? 'warning';
                        $display_label = $annotation_labels[$annotation_type] ?? $annotation_type;
                        echo generateAnnotationTableHTML($annot_results, $feature_uniquename, $type, $count, $display_label, $analysis_desc[$annotation_type] ?? '', $color, $organism_name, $annotation_type, $annotation_link_ctx);
                    }
                }
                
                // Big gene (tools/parent.php, MOOP_BIG_GENE_TRANSCRIPTS): a list of the
                // transcripts, each one's card loaded on demand, instead of every card at once.
                if (!empty($big_gene)) {
                    $has_annotations = true;
                    $__n_tx = count($children_hierarchical);
                    // Each transcript's protein, for its length (protein -> cds -> mRNA).
                    $__protein_of = [];
                    foreach ($children_hierarchical as $__c) {
                        $__stack = [$__c];
                        while ($__stack) {
                            $__node = array_pop($__stack);
                            if (isset($protein_lengths[$__node['feature_uniquename']])) {
                                $__protein_of[$__c['feature_uniquename']] = $__node['feature_uniquename'];
                            }
                            foreach ($__node['grandchildren'] ?? [] as $__g) $__stack[] = $__g;
                        }
                    }
                    ?>
                    <div class="isoform-note">
                        <i class="fas fa-info-circle" aria-hidden="true"></i>
                        <?= t_markup("%s — too many to show at once, so each transcript's annotations load when you ask for them.",
                                     '<strong>' . t('%s transcripts', number_format($__n_tx)) . '</strong>') . "\n" ?>
                        <?= t('Sort the list by annotations or protein length to find the ones worth opening.') . "\n" ?>
                    </div>
                    <?php
                    // The rows as compact data (~60 bytes a transcript); the browser builds the
                    // table from it (parent-tools.js). As server-rendered rows with their buttons
                    // this was ~600 bytes a transcript, 656 KB at 1,083 transcripts.
                    // [id, annotation count, protein length or null, is the longest protein]
                    $__rows = [];
                    foreach ($children_hierarchical as $__c) {
                        $__u = $__c['feature_uniquename'];
                        $__p = $__protein_of[$__u] ?? null;
                        $__rows[] = [$__u, (int)($child_annotation_counts[$__c['feature_id']] ?? 0),
                                     $__p !== null ? (int)$protein_lengths[$__p] : null, $__p !== null && $__p === $longest_protein];
                    }
                    ?>
                    <script type="application/json" id="bigGeneRows"><?= json_encode($__rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
                    <div class="table-responsive">
                    <table id="bigGeneTranscripts" class="table table-sm table-striped table-hover" style="width:100%">
                        <thead><tr><th><?= t('Transcript') ?></th><?php if (!empty($gene_model['isoforms'])): ?><th class="col-structure"><?= t('Structure') ?></th><?php endif; ?><th><?= t('Annotations') ?></th><th><?= t('Protein') ?></th><th></th></tr></thead>
                    </table>
                    </div>
                    <div id="bigGeneCards" class="mt-3"
                         data-organism="<?= htmlspecialchars($organism_name) ?>"
                         data-gene="<?= htmlspecialchars($feature_uniquename) ?>"></div>
                    <?php
                }
                // Children annotations (with hierarchical support for grandchildren)
                elseif (!empty($children_hierarchical)) {
                    // Summary when there is more than one child.
                    //
                    // This used to say "Each may have different annotations" unconditionally.
                    // We now compute whether they actually do, so "may" was both vaguer than
                    // necessary and — on a gene where the sets are identical — a flat
                    // contradiction of the badge in the section header above.
                    //
                    // The parent and child TYPE now come from the data too, rather than the
                    // hardcoded "gene"/"mRNA" this carried a TO DO about. A gene with mRNAs
                    // reads the same as before; a hierarchy of any other shape now describes
                    // itself correctly instead of calling its children isoforms.
                    if (count($children_hierarchical) > 1) {
                        $n_children  = count($children_hierarchical);
                        $child_type  = $children_hierarchical[0]['feature_type'] ?? 'child';
                        $is_transcript = in_array(strtolower($child_type), ['mrna', 'transcript'], true);
                        $child_word  = $is_transcript ? 'transcripts' : (htmlspecialchars($child_type) . ' children');

                        // Both states are ORIENTATION, not alerts. A full-width coloured
                        // alert block is the page's loudest device, and nothing here is a
                        // warning: one says "you need not compare these", the other says
                        // "you should". Using alert-success/alert-info made a routine fact
                        // about the data shout louder than the annotation tables it
                        // introduces -- and the differing case, which is roughly two thirds
                        // of multi-isoform genes, was the louder of the two. A quiet line
                        // with a left rule says the same thing without competing.
                        if (!empty($isoforms_share_annotations)) {
                            echo '<div class="isoform-note isoform-note-same">';
                            echo '  <i class="fas fa-equals" aria-hidden="true"></i> ';
                            echo '  <strong>Identical on all ' . $n_children . ' ' . $child_word . '.</strong> ';
                            echo '  Listed separately because an annotation belongs to the '
                               . htmlspecialchars(moop_type_word($child_type)) . ', not the '
                               . htmlspecialchars(moop_type_word($type)) . '; scores and descriptions may still differ.';
                            echo '</div>';
                        } else {
                            echo '<div class="isoform-note">';
                            echo '  <i class="fas fa-info-circle" aria-hidden="true"></i> ';
                            echo '  <strong>' . $n_children . ' ' . $child_word . ', annotated differently.</strong> ';
                            echo '  Compare the sections below rather than reading only the first.';
                            echo '</div>';
                        }
                    }
                    
                    // Render children with hierarchical nesting support
                    foreach ($children_hierarchical as $child) {
                        $rendered = generateChildAnnotationCards($child, $all_annotations, $analysis_order, $annotation_colors, $annotation_labels, $analysis_desc, $organism_name, $count, false, $annotated_child_types ?? [], $annotation_link_ctx);
                        if ($rendered !== '') {
                            $has_annotations = true;
                            echo $rendered;
                        }
                    }
                }
                
                if (!$has_annotations) {
                    echo '<p class="text-muted">No annotations available for this feature.</p>';
                }
                ?>
            </div>
        </div>
    </div>

    <!-- Sequences Section -->
    <div id="pnav-sequences" data-nav-label="Sequences">
    <?php
    // $gene_name is built in the controller and passed via $data
    $enable_downloads = true;
    // Gene pages only. sequences_display.php is shared with Retrieve Sequences,
    // and Primer Maker is deliberately a gene-page tool (user, 2026-08-07) — so
    // the send-to-maker button is opted INTO here rather than appearing wherever
    // this component happens to be included.
    $enable_primer_design = true;
    // Each sequence's TRANSCRIPT, so Primer Maker's own isoform list shows the one picked: a
    // transcript is its own; a CDS (or protein) is under its transcript in the feature tree.
    $__by_id = array_column($children, null, 'feature_id');
    $__transcript_of = [];
    foreach ($children as $__c) {
        $__t = $__c;
        while (isset($__by_id[$__t['parent_feature_id']]) && !in_array(strtolower($__t['feature_type']), ['mrna', 'transcript'], true)) {
            $__t = $__by_id[$__t['parent_feature_id']];
        }
        $__transcript_of[$__c['feature_uniquename']] = $__t['feature_uniquename'];
    }
    $primer_design_context = [
        'organism' => $organism_name,
        'assembly' => $genome_accession,
        'gene_set' => $gene_set_name,
        'feature'  => $feature_uniquename,
        'transcript_of' => $__transcript_of,
    ];
    $assembly_name    = $genome_accession;
    $organism_data    = $config->getPath('organism_data');

    $sequences_file = __DIR__ . '/../sequences_display.php';
    if (!empty($big_gene)) {
        // Hundreds of transcripts' sequences printed inline is what made these pages tens of
        // megabytes. Offer the same FASTA downloads the full page has; the controller streams
        // them (tools/parent.php, download_file).
        ?>
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span class="collapse-section" data-bs-toggle="collapse" data-bs-target="#bigGeneSequences" aria-expanded="true" role="button" aria-label="<?= t('Show or hide Sequences') ?>" title="<?= t('Show or hide Sequences') ?>">
                    <i class="fas fa-minus toggle-icon text-primary"></i>
                </span>
                <span class="ms-2 text-uppercase fw-semibold section-eyebrow"><?= t('Sequences') ?></span>
            </div>
            <div id="bigGeneSequences" class="collapse show">
            <div class="card-body">
                <p class="text-muted mb-2"><?= t('This gene has %s transcripts — too many to print here.', number_format(count($children_hierarchical))) ?> <?= t('Download them as FASTA:') ?></p>
                <?php foreach (($sequence_types ?? $config->getSequenceTypes()) as $__st => $__conf):
                    if ($__st === 'genome') continue; ?>
                    <form method="POST" action="" class="d-inline">
                        <input type="hidden" name="sequence_type" value="<?= htmlspecialchars($__st) ?>">
                        <input type="hidden" name="download_file" value="1">
                        <button type="submit" class="btn btn-sm btn-success me-1">
                            <i class="fa fa-download"></i> <?= htmlspecialchars($__conf['label'] ?? $__st) ?>
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
            </div>
        </div>
        <?php
    } elseif (file_exists($sequences_file)) {
        include_once $sequences_file;
    }
    ?>
    </div><!-- /#pnav-sequences -->

      </div><!-- /.pnav-main -->
    </div><!-- /.pnav-layout -->

</div>
</div><!-- End page_container -->

<?php
// ── Page help ────────────────────────────────────────────────────────────────
// Card modals, not the collapsible alert boxes these replace. A collapsible pushes the
// page down when it opens, so what you were reading moves; and collapsed content is
// invisible content, which is how the old help drifted unnoticed. Modals need no JS init
// (Bootstrap data-api), so they cannot sit dead the way a per-page-init popover can.

// The Gene Structure help exists only when the Gene Structure card does. That card (and the
// legend it defines, which this help reuses) is drawn only when the gene set has a GFF to
// build a gene model from. Without this guard the help read an undefined $gene_model_legend
// and the whole gene page died with a fatal error for every gene in a gene set with no GFF
// (15 organisms on 2026-10-01, mostly transcriptome-only planarians). The rule for this
// page: no GFF means the GFF-dependent parts are left out, never that the page fails.
if (!empty($gene_model)) {
    // "How to read it" varies with whether genome sequence is actually present — otherwise the
    // help promises a click that does nothing.
    $gm_read_cards = [
        ['label' => 'Always 5′ → 3′',
         'text'  => 'Drawn left to right in the direction of transcription. A reverse-strand gene is flipped, so the diagram reads the same way on either strand.'],
        ['label' => 'One row per isoform',
         'text'  => 'The gene spans the top; each mRNA below is one alternative transcript. Rows are aligned, so exon differences line up vertically.'],
        ['label' => 'Click a row',
         'text'  => 'Jumps to that isoform\'s annotations further down the page.'],
    ];
    if (!empty($neighbor_nav)) {
        $gm_read_cards[] = ['label' => '« and » either side: the neighbouring genes',
            'text' => '« goes to the gene page of the previous gene on the same sequence (lower coordinates), » to the next one (higher coordinates), whichever strand each gene is on, so clicking the same button walks along the sequence. A reverse-strand gene is drawn 5′ to 3′, flipped, so on its page « leads off its 3′ end. ' . (moop_tool_on('genome_browser') ? 'Genes with no page of their own (non-coding RNAs, which are in the genome browser only) are skipped.' : 'Genes with no page of their own (non-coding RNAs) are skipped.')];
    }
    if (!empty($genome_seq_available) && !empty($genome_is_transcripts)) {
        $gm_read_cards[] = ['label' => 'Click a feature',
            'text' => 'Exons and CDS blocks open their sequence. This gene set\'s sequences are assembled transcripts, not a genome, so there are no introns and no flanking sequence around them.'];
    } elseif (!empty($genome_seq_available)) {
        $gm_read_cards[] = ['label' => 'Click a feature',
            'text' => 'Exons, CDS blocks, introns and both flanking regions open their sequence. Flank size is adjustable inside that popup.'];
    }

    echo help_modal(
        'gene-model-help',
        'Reading the gene structure diagram',
        [
            ['heading' => 'What the parts are', 'cards' => array_map(
                // A swatch in the exact colour the SVG is painted, not a Bootstrap colour name.
                // The names have no orange/purple that matches, so 'secondary' turned Downstream
                // grey — and a legend whose colours disagree with the picture is worse than none.
                function (array $l) {
                    return [
                        'label' => $l['label'],
                        'html'  => true,
                        'text'  => '<span style="display:inline-block;width:.75rem;height:.75rem;'
                                 . 'border-radius:3px;vertical-align:-1px;margin-right:.4rem;'
                                 . 'background:' . htmlspecialchars($l['hex']) . ';"></span>'
                                 . t($l['text']),
                    ];
                },
                $gene_model_legend
            )],
            ['heading' => 'How to read it', 'cards' => $gm_read_cards],
            ['heading' => 'Getting sequence out', 'cards' => array_merge([
                ['label' => 'This gene',
                 'text'  => 'Use FASTA or GFF in the header of this box, or the Sequences section at the foot of the page.'],
            ], !moop_tool_on('moopmart') ? [] : [   // no Data Exporter on this site: no card pointing at it
                ['label' => 'Many genes at once', 'html' => true,
                 'text'  => t_markup('For mRNA, CDS, protein, genomic or flanking sequence across many features, use %s.',
                                     '<a href="' . htmlspecialchars(moop_url('tools/moopmart.php')) . '?organism='
                                     . urlencode($organism_name) . '">' . t('the Data Exporter') . '</a>')],
            ])],
        ],
        ['intro' => 'Every isoform of this gene, drawn to scale against the genome.']
    );
}

// ── Feature Hierarchy ────────────────────────────────────────────────────────
// The tree is the one place the page states the parent/child model outright, and three of
// its four signals are silent: the green badge, the fact that an ID is sometimes a link
// and sometimes not, and why the count sits on the transcript rather than the gene. The
// not-a-link case is the one that reads as broken — cds and protein rows are deliberately
// plain text because no annotation section exists for them anywhere on the page, and
// without saying so the user is left clicking something that looks live. (Those rows WERE
// links once, and dead ones; see moop_annotation_card_anchor().)
echo help_modal(
    'hierarchy-help',
    'Reading the feature hierarchy',
    [
        ['heading' => 'What it shows', 'cards' => [
            ['label' => 'What belongs to what',
             'text'  => 'The ' . htmlspecialchars(moop_type_word($type)) . ', the transcripts it produces, and the coding sequence and protein each transcript gives.'],
            ['label' => 'Color = feature type',
             'text'  => 'The badge after each ID uses the same color for a type everywhere on the site.'],
        ]],
        ['heading' => 'The green count', 'cards' => [
            ['label' => 'How many annotations',
             'text'  => 'A green badge counts every annotation on that feature, across all types. No badge means none.'],
            ['label' => 'Usually on the transcript',
             'text'  => 'Annotations attach to the transcript, so the ' . htmlspecialchars(moop_type_word($type)) . ' itself often carries none even when the page is full of results.'],
        ]],
        ['heading' => 'Clicking', 'cards' => [
            ['label' => 'An ID that is a link jumps to its annotations',
             'text'  => 'It scrolls to that feature\'s section further down the page.'],
            ['label' => 'Plain text means there is nothing to jump to',
             'text'  => 'Coding sequences and proteins have no annotation section of their own, so their IDs are not links rather than links that do nothing.'],
        ]],
    ],
    ['intro' => 'How this ' . htmlspecialchars(moop_type_word($type)) . ' is built, and where its annotations sit.']
);

// ── Page-level orientation ───────────────────────────────────────────────────
// A gene page is dense — five sections, a diagram, and a table per annotation type per
// transcript. This is the "where am I and what am I looking at" card, not a manual: the
// sections each carry their own (i) for detail. One card = one thing, ~20 words.
//
// The section cards are built conditionally so the help never describes a section that is
// not on the page — Gene Structure is absent when there is no gene model, and Annotations
// when nothing is annotated.
$page_sections = [];
if (!empty($naming_statements)) {
    $page_sections[] = ['label' => 'How this gene was named',
        'text' => 'Under the title: what the gene is, then the evidence point by point. Cautions flags what to check before relying on the name.'];
}
if (!empty($gene_model)) {
    $page_sections[] = ['label' => 'Gene Structure',
        'text' => 'Every transcript drawn to scale against the genome. Click a feature for its sequence, or a row to jump to its annotations.'];
}
$page_sections[] = ['label' => 'Feature Hierarchy',
    'text' => 'What belongs to what: the ' . htmlspecialchars(moop_type_word($type)) . ', its transcripts, and their coding sequences and proteins.'];
if (!empty($children_hierarchical) || !empty($all_annotations[$feature_id])) {
    $page_sections[] = ['label' => 'Annotations',
        'text' => 'What analyses found for this sequence, grouped by transcript and then by type. Starts folded — click its heading to open.'];
}
$page_sections[] = ['label' => 'Sequences',
    'text' => 'Download the genomic, transcript, coding or protein sequence for anything on this page.'];

echo help_modal(
    'gene-page-help',
    'What this page shows',
    [
        ['heading' => 'In short', 'cards' => [
            ['label' => 'One ' . htmlspecialchars(moop_type_word($type)),
             'text'  => 'Everything this site holds about it: its structure, its transcripts, what is known about them, and their sequences.'],
            ['label' => 'You may have searched for a transcript',
             'text'  => 'A transcript, CDS or protein ID all land here. The page always opens at the ' . htmlspecialchars(moop_type_word($type)) . ' they belong to.'],
        ]],
        ['heading' => 'The sections', 'cards' => $page_sections],
        ['heading' => 'Worth knowing', 'cards' => array_merge($naming_lead === null ? [] : [
            // Only on a pipeline-named gene: the sentence under the title says where its name came
            // from; the help topic says what a plain / -like / family name means (Sofia 2026-11-24:
            // inside an existing (i), not a new one -- the busiest page).
            ['label' => 'Where the name comes from', 'html' => true,
             'text'  => t_markup('The sentence under the gene\'s name says how it was named and on what evidence. A "-like" name means a similar gene that may be a paralog; "family member" or "domain-containing" means only a family or domain is known. More: %s.',
                                 '<a href="' . htmlspecialchars(moop_url('help.php?topic=gene-names')) . '">' . t('How genes are named') . '</a>')],
        ], [
            ['label' => 'Annotations belong to the transcript',
             'text'  => 'Not to the ' . htmlspecialchars(moop_type_word($type)) . '. That is why they are listed separately under each one, even when they match.'],
            ['label' => 'Use the list on the left',
             'text'  => 'It mirrors the page and carries the count beside each entry, so you can see where the results are before scrolling.'],
            ['label' => 'Every section folds',
             'text'  => 'Click a section heading to collapse it, and again to reopen. Nothing is lost — it is only hidden.'],
            ['label' => 'Collapse all transcripts',
             'text'  => 'The button by Annotations folds every transcript at once, which on a long gene turns the whole page into one screen.'],
        ])],
    ],
    ['intro' => 'A long page — this is what is on it and in what order.']
);

// Annotation-type cards are generated from $annotation_labels / $analysis_desc — the same
// arrays that colour the badges on this page — in the admin's own order. Only the types that
// have results on THIS page (Sofia 2026-11-13: the help titled "Annotations on this page"
// listed every type on the site, so a reader looked for sections that were not there).
$__types_here = [];
foreach ($all_annotations as $__per_type) foreach ($__per_type as $__t => $__rows) if (!empty($__rows)) $__types_here[$__t] = true;
$annot_cards = [];
foreach ($analysis_order as $__t) {
    if (!isset($__types_here[$__t])) continue;
    $__desc = trim((string)($analysis_desc[$__t] ?? ''));
    if ($__desc === '') continue;
    // These descriptions are ADMIN-SUPPLIED (metadata/annotation_config.json) and some
    // legitimately carry emphasis — 2 of the 10 types here use <strong>. Escaped, that
    // showed as literal "<strong>orthologs</strong>" in the modal; passed raw it would make
    // an admin-editable field into stored HTML, which is exactly the injection risk
    // lib/help_ui.php cites for defaulting card text to escaped.
    //
    // So: allow a small inline whitelist and escape everything else. strip_tags() removes
    // any tag outside the list (including <script> and any attribute-bearing tag, since it
    // drops whole tags rather than sanitising them).
    $annot_cards[] = [
        'label' => $annotation_labels[$__t] ?? $__t,
        'color' => $annotation_colors[$__t] ?? 'secondary',
        'html'  => true,
        'text'  => strip_tags($__desc, '<strong><b><em><i><code><sub><sup>'),
    ];
}

$annot_sections = [
    ['heading' => 'What an annotation is', 'cards' => [
        ['label' => 'A computed hit',
         'text'  => 'Not a curated statement about this gene — a result some analysis produced for this sequence.'],
        ['label' => 'Attached per transcript', 'html' => true,
         'text'  => t_markup('Annotations belong to an %1$s, not to the %2$s, which is why they are grouped under each isoform.', gloss('mRNA'), gloss('gene'))],
        ['label' => 'Only what exists',
         'text'  => 'A type with no results is not shown at all, so a missing section means no hits, not an error.'],
        ['label' => 'The number on each badge',
         'text'  => 'How many rows that type has for that transcript. The same counts appear in the section list on the left.'],
    ]],
];
if ($annot_cards) {
    $annot_sections[] = ['heading' => 'The types on this page', 'cards' => $annot_cards];
}
$annot_sections[] = ['heading' => 'Getting them out', 'cards' => [
    ['label' => 'Download All Annotations',
     'text'  => 'Every annotation for this gene, all types and all transcripts, as one CSV.'],
    ['label' => 'Per-table export', 'html' => true,
     'text'  => t_markup('Each table has its own %1$s, %2$s and %3$s buttons for just that type.', '<strong>' . t('Copy') . '</strong>', '<strong>CSV</strong>', '<strong>Excel</strong>')],
    ['label' => 'Search within a type',
     'text'  => 'The box beside those buttons filters that one table as you type.'],
]];

if (!empty($expression_summary)) echo help_modal('expression-help', 'Expression', [
    ['heading' => 'What it shows', 'cards' => [
        ['label' => 'One row per experiment', 'text' => 'Each row is an RNA-seq experiment that measured this gene: who made it, its paper, how strongly the gene is expressed, and a small chart of its conditions (stages, tissues, treatments or time points).'],
        // The chips themselves, in the card's own classes (so the same colours), each with its range.
        ['label' => 'The word', 'html' => true, 'text' =>
            '<span class="d-flex flex-wrap gap-2 mb-2 align-items-center">'
            . implode('', array_map(fn($__c) => '<span class="text-nowrap"><span class="expr-level expr-level-' . $__c[0] . '">' . htmlspecialchars($__c[1]) . '</span> '
                                    . '<span class="small text-muted">' . htmlspecialchars($__c[2]) . '</span></span>', [
                ['high', 'high', t_plain('100 and above')], ['medium', 'medium', t_plain('10 to 100')],
                ['low', 'low', t_plain('1 to 10')], ['off', 'off', t_plain('below 1, not detected')],
                ['no-data', 'no data', t_plain('not measured')]]))
            . '</span>'
            . htmlspecialchars(t_plain('From this gene\'s highest condition in that experiment, its replicates averaged (TPM or CPM). It describes the peak: a gene that is high at one time point and off everywhere else is still high, and the chart beside it shows that shape. Hover the word for the value and the condition.'))],
        ['label' => 'Same scale on every page', 'text' => 'The cut-offs are fixed numbers, not a ranking among genes, so medium means the same on every gene page. Each experiment gets its own word: a gene can be high in one and low in another. '],
        ['label' => 'Bars', 'text' => 'One bar per condition, in the experiment\'s order. Hover a bar for its value. A dashed outline means the condition was not measured, which is not the same as zero.'],
        ['label' => 'Lines', 'text' => 'A time course: one point per time point, placed by its time, so uneven sampling looks uneven. Hover the line for a value. A gap in the line means no measurement at that time.'],
        ['label' => 'Several lines', 'text' => 'An experiment that followed two or more series over the same times (wild type and treated, light colours, single animals and pools) gets one thin line per series, named beside it, all on the same scale so their heights compare. Hover a name to see it in full and what it is (treatment, condition or sample type).'],
        ['label' => 'Shape, not size', 'text' => 'Each chart is scaled to this gene\'s highest condition in that experiment, so it shows the pattern; the word says how much. A gene that is off gets no chart.'],
    ]],
    ['heading' => 'The numbers', 'cards' => [
        ['label' => 'TPM and CPM', 'text' => 'Most experiments are in TPM (transcripts per million). Experiments that read only the 3\' end of each transcript, and single-cell data, are in CPM (counts per million). For those libraries each transcript gives about one read whatever its length, so CPM is on the same scale as TPM and the same words apply.'],
        ['label' => 'Replicates', 'text' => 'Each condition\'s value is the average of its replicate samples. Hover a bar or a point to see it.'],
        ['label' => 'What the numbers mean', 'text' => 'TPM counts how many of every million transcripts come from this gene. Each word covers a tenfold range: low is roughly one to a few copies per cell, high hundreds. A sample averages over all its cells, so a gene strong in a few cells can be low in a whole animal and high in a dissected tissue.'],
    ]],
    ['heading' => 'More', 'cards' => [
        ['label' => 'Compare genes', 'text' => 'Opens the RNA-seq Expression Explorer with this gene, so you can add other genes and see them side by side as a heatmap.'],
        ['label' => 'TSV', 'text' => 'Downloads this gene\'s value in every sample of every experiment, one row per sample, with its unit.'],
    ]],
], ['intro' => 'How much this gene is expressed in each RNA-seq experiment, and in which conditions.']);

if (!empty($page_section['curations'])) echo help_modal('anatomy-expression-help', 'Anatomical expression', [
    ['heading' => 'What it shows', 'cards' => [
        ['label' => 'Published records', 'text' => 'Where this gene is reported to be expressed, by anatomy term, as recorded by hand from published papers: the kind of experiment (evidence), the life stage, the specimen and the paper.'],
        ['label' => 'The anatomy terms', 'text' => 'Each badge is an anatomy term with its number of records. Click one to find every gene recorded there.'],
    ]],
    ['heading' => 'Why records made under other ids show here', 'cards' => [
        ['label' => 'Same species, other ids', 'text' => 'Papers name a gene by whatever transcript or array id they used. The Rosetta Stone matches those ids to this gene by where they align on the genome, within this species only, so a record made under any of them appears here.'],
    ]],
], ['intro' => 'Curated expression records for this gene, and the other names it goes by in this species.']);

if (!empty($page_section['aka'])) echo help_modal('same-gene-help', 'Same gene in this species', [
    ['heading' => 'Within one species: the Rosetta Stone', 'cards' => [
        ['label' => 'What it lists', 'text' => 'The same gene can carry a different id in every data set made for this species. This card lists those other ids: in other genome versions and haplotypes, older gene sets, transcriptomes, microarrays and EST collections.'],
        ['label' => 'How they are matched', 'text' => 'By position on the genome: the sequences of every data set are aligned to this species\' reference genome, and a sequence whose alignment overlaps one of this gene\'s exons by at least 100 bases, or matches an exon exactly, is listed as the same gene.'],
        ['label' => 'What it is used for', 'text' => 'It is how published expression records, images and orthologs found under another id reach this gene page.'],
        ['label' => 'On this site', 'text' => 'Ids from gene sets on this site open their own gene page. The others are names from older data sets.'],
    ]],
    ['heading' => 'Not the same as', 'cards' => [
        ['label' => 'Orthologs in related species', 'text' => 'Genes in other species (orthologs, and the gene family) are in the next cards. The Rosetta Stone never crosses species.'],
        ['label' => 'Rosetta Stone ID Translator', 'text' => 'To translate many ids at once, use the Rosetta Stone ID Translator tool (the link at the top of the card).'],
    ]],
], ['intro' => 'One gene, many names, one species.', 'lead' => $__aka_lead]);

if (!empty($image_section)) echo help_modal('gene-images-help', 'Images', [
    ['heading' => 'What it shows', 'cards' => [
        ['label' => 'In situ images', 'text' => 'Where this gene is expressed in the embryo, one image per stage, from whole-mount in situ hybridization.'],
        ['label' => 'Cluster map', 'text' => 'The first tile of a single-cell section names its cell clusters (for example Nb1 to Nb12). Read the plots after it against it.'],
        ['label' => 'Feature plot', 'text' => 'Every cell on the cluster map, coloured by how much of this gene it expresses.'],
        ['label' => 'Violin plot', 'text' => 'This gene\'s expression in each cluster: the wider the shape, the more cells at that level.'],
    ]],
    ['heading' => 'Movies and stage panels', 'cards' => [
        ['label' => 'Not shown here', 'text' => 'Embryo movies mostly show several genes stained together, and stage panels summarise all stages. The line in each section counts them; View them opens them in the image gallery.'],
    ]],
    ['heading' => 'Where they come from', 'cards' => [
        ['label' => 'Same species, other ids', 'text' => 'An image recorded under another id of this gene in this species (matched on the genome, the Rosetta Stone) is shown here too.'],
        ['label' => 'Tap or click', 'text' => 'A thumbnail opens a larger view with its caption, genes, anatomy terms and credit.'],
    ]],
], ['intro' => 'Pictures of this gene\'s expression from published analyses.']);

// Text agreed with Sofia 12-04 (docs/plans/GENE_PAGE_TRACK_IMAGE_PLAN_2026-12-03.md, "The card's (i) text").
if (!empty($track_picture)) echo help_modal('track-picture-help', $__tp_title, [
    ['heading' => 'What the picture shows', 'cards' => [
        ['label' => 'ChIP-seq signal', 'text' => 'Signals from experiments that map where proteins and chemical marks sit on the DNA (ChIP-seq), around this gene. Each row is one mark at one stage; the gene\'s exons are the boxes at the top.'],
        ['label' => 'This gene and its neighbours', 'text' => 'This gene is drawn in colour, neighbouring genes in grey. The region reaches further upstream (before the gene\'s start) than downstream, because most regulatory DNA lies upstream and in introns.'],
    ]],
    ['heading' => 'How to read a row', 'cards' => [
        ['label' => 'Two replicates', 'text' => 'The two replicates (repeat experiments) are drawn on top of each other, dark and light. Where they agree, the signal is reproducible; a peak in only one replicate is doubtful.'],
        ['label' => 'Dark shading: control without antibody (input)', 'text' => 'The same DNA processed the same way, but without the antibody: the background level. Only colour rising clearly above the dark shading means enrichment; signal at its level is background.'],
        ['label' => 'Fixed scale', 'text' => 'Every row has a fixed scale, the same on every gene (written in its label), so a tall peak means the same thing on every page. A red line at the top means the signal goes higher than the scale.'],
        ['label' => 'Blank in every row', 'text' => 'Blank in every row at once means no data there (a gap in the assembly, or DNA where reads cannot be placed), not "no mark".'],
    ]],
    ['heading' => 'The marks', 'cards' => [
        ['label' => 'H3K4me3', 'text' => 'Active promoter: where transcription starts on a gene that is switched on (or ready to be).'],
        ['label' => 'H3K27ac', 'text' => 'Active promoters and active enhancers.'],
        ['label' => 'H3K4me1', 'text' => 'Enhancers, active or waiting ("primed"); also flanks active promoters.'],
        ['label' => 'H3K36me3', 'text' => 'The body of a gene that is being transcribed; it builds up toward the gene\'s end.'],
        ['label' => 'Pol II', 'text' => 'RNA polymerase II, the enzyme that makes the RNA: a peak at the start, spread over the body when the gene is transcribed.'],
        ['label' => 'p300', 'text' => 'A coactivator that transcription factors recruit to DNA they are using: active enhancers and also active promoters.'],
        ['label' => 'DNA methylation', 'text' => 'Bisulfite sequencing: percent of reads methylated at each CpG (0 to 100%), drawn as a single line with no control shading. Only CpGs covered by enough reads have a value (the study under the picture gives the cut-off): a blank means too few reads to measure, while 0 means measured and unmethylated.'],
        ['label' => 'RNA-seq', 'text' => 'How much RNA is made, by strand.'],
    ]],
    ['heading' => 'What it cannot tell you', 'cards' => [
        ['label' => 'Candidates, not proof', 'text' => 'A peak is a candidate regulatory element, not a proven one; proof needs an experiment, such as a reporter assay or a deletion.'],
        ['label' => 'Not always this gene', 'text' => 'Enhancers can sit upstream, inside introns, downstream, or inside a neighbouring gene, and act through DNA looping, so the nearest gene is not necessarily the one they control.'],
        ['label' => 'Weak antibodies', 'text' => 'Antibodies against p300 and Pol II enrich weakly: trust peaks seen in both replicates and clearly above the control (dark shading).'],
    ]],
    ['heading' => 'More', 'cards' => [
        ['label' => 'Open in genome browser', 'text' => 'Opens these tracks at this region with every replicate and input, to scroll, zoom or add other tracks. The study behind each row is listed under the picture.'],
    ]],
], ['intro' => 'Genome browser tracks around this gene, drawn on request.']);

if (!empty($compgen_section)) echo help_modal('compgen-help', 'Orthologs in related species', [
    ['heading' => 'Across related species on this site', 'cards' => [
        ['label' => 'What it compares', 'text' => 'This gene with the genes of related species on this site, in groups such as planarians or sea anemones. Gene trees are built from the protein sequences (OrthoFinder), one gene set per species.'],
        ['label' => 'Orthologs', 'text' => 'Genes in other species that descend from the same ancestral gene, separated when the species split.'],
        ['label' => '1:1, 1:many, many:many', 'text' => '1:1 is one gene on each side, the clearest ortholog. 1:many means the gene was duplicated in the other species, many:1 in this one, many:many in both.'],
        ['label' => 'Reciprocal best, co-ortholog', 'text' => 'Where shown, each ortholog is checked against the protein sequences. Reciprocal best: the two proteins match well and are each other\'s best match. Co-ortholog: they match well, but a duplicated copy matches better. Hover a badge for the E-value, identity and coverage.'],
        ['label' => 'Weak support', 'text' => 'The gene tree pairs these genes, but comparing the two proteins directly gives only a partial match (weak match) or none at all (no match). They may still be true orthologs: fast-evolving genes, families that share only one conserved domain, and incomplete gene models all look like this. Treat them as the least certain. They are folded away under each species; open the list to see them, and hover a badge for the E-value, identity and coverage.'],
    ]],
    ['heading' => 'Not the same as', 'cards' => [
        ['label' => 'Gene family', 'text' => 'Paralogs and the rest of the gene family are in the next card.'],
        ['label' => 'Rosetta Stone', 'text' => 'The same gene\'s ids in other assemblies and gene sets of this species, matched on the genome. That is within one species; orthologs are across species.'],
        ['label' => 'Annotations: Orthologs, Homologs', 'text' => 'Those compare this gene with reference species outside this site (OMA, eggNOG, BLAST). This card compares related species on this site.'],
    ]],
], ['intro' => 'This gene\'s orthologs in related species on this site.', 'lead' => $__orth_lead]);
if (!empty($compgen_section)) echo help_modal('family-help', 'Gene family in related species', [
    ['heading' => 'One family, one ancestral gene', 'cards' => [
        ['label' => 'Gene family', 'text' => 'Every gene in a group of related species that descends from one ancestral gene: orthologs, paralogs and the copies of older duplications.'],
        ['label' => 'Paralogs', 'text' => 'Copies of the gene within this species, from a duplication.'],
        ['label' => 'Other family members', 'text' => 'Genes of the same family in another species that are not orthologs of this gene, for example copies of an older duplication. Its orthologs are in the card above.'],
    ]],
], ['intro' => 'Paralogs of this gene, and the other members of its gene family in related species on this site.', 'lead' => $__fam_lead]);

echo help_modal('annotations-help', 'Annotations on this page', $annot_sections,
    ['intro' => 'What these results are, and where each one came from.']);
