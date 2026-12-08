<?php
/**
 * RETRIEVE SEQUENCES - Sequence Download Tool
 * 
 * Allows users to manually search for and download sequences.
 * Accessible from organism, assembly, and groups display pages.
 * Uses blastdbcmd to extract from FASTA BLAST databases.
 * 
 * ========== DATA FLOW ==========
 * 
 * Browser Request → This file (controller)
 *   ↓
 * Validate user access to assembly
 *   ↓
 * Extract sequences if IDs provided
 *   ↓
 * IF download flag → sendFile() + exit (never reaches template)
 *   ↓
 * Configure layout (title, scripts, styles)
 *   ↓
 * Call display-template.php with content file + data
 *   ↓
 * layout.php renders complete HTML page
 *   ↓
 * Content file (pages/retrieve_sequences.php) displays data
 */

// Start output buffering to prevent any stray whitespace from includes
// affecting file downloads or headers
ob_start();

// Get parameters for processing
$sequence_ids_provided = !empty($_POST['uniquenames']);
// A download names one sequence type: download_type from the page's Download buttons (they
// submit the main form, so the ID list is not copied into the page once per button), or the
// older download_file + sequence_type pair.
$download_type = trim($_POST['download_type'] ?? '');
if ($download_type === '' && ($_POST['download_file'] ?? '') === '1') $download_type = trim($_POST['sequence_type'] ?? '');

include_once __DIR__ . '/tool_init.php';
include_once __DIR__ . '/../lib/home_examples.php';  // moop_home_examples(): example IDs
include_once __DIR__ . '/../lib/blast_functions.php';
include_once __DIR__ . '/../lib/extract_search_helpers.php';
include_once __DIR__ . '/../lib/genomic_regions.php';  // genomic region + flanks, shared with the gene page and Data Exporter
include_once __DIR__ . '/../includes/source-selector-helpers.php';

// Load page-specific config
$organism_data = $config->getPath('organism_data');
$sequence_types = $config->getSequenceTypes();
$admin_email = $config->getString('admin_email');
$siteTitle = $config->getString('siteTitle');

// Discard any output from includes
ob_end_clean();

// Check access to assembly if specified (visitors can access public assemblies without login)
$trying_public_access = !empty($_POST['assembly']) && !empty($_POST['organism']);
if ($trying_public_access) {
    if (!has_assembly_access($_POST['organism'], $_POST['assembly'])) {
        header("Location: " . moop_url_base() . "/login.php");
        exit;
    }
}

// Parse context parameters and organism filters
$context = parseContextParameters();

$organisms_param = $_GET['organisms'] ?? $_POST['organisms'] ?? '';
$organism_result = parseOrganismParameter($organisms_param, '');

$sequence_notes = [];

// Get uniquenames (may be empty on initial page load)
$uniquenames_string = trim($_POST['uniquenames'] ?? $_GET['uniquenames'] ?? '');

// Get ALL accessible assemblies organized by group and organism
$sources_by_group = getAccessibleGeneSets();
$accessible_sources = flattenSourcesList($sources_by_group);

// Initialize variables
$displayed_content = [];
$should_scroll_to_results = false;
$uniquenames = [];
$ranges = [];
$found_ids = [];
$download_error_msg = '';

// Get the assembly parameter from URL/POST (could be name or accession)
$assembly_param = trim($_POST['assembly'] ?? $_GET['assembly'] ?? '');

// First, try using context parameters (explicit intent to pre-select)
if (!empty($context['organism']) && !empty($context['assembly'])) {
    $assembly_param = $context['assembly'];
}

// Use centralized source selection helper
$selected_organism = trim($_POST['organism'] ?? $_GET['organism'] ?? '');
$source_selection = prepareSourceSelection(
    $context,
    $sources_by_group,
    $accessible_sources,
    $selected_organism,
    $assembly_param,
    $organism_result['organisms']
);
// The gene set picked in the selector beats the one the visitor arrived with.
$source_selection = moop_apply_posted_source($source_selection, $accessible_sources);

// Extract selected values
$filter_organisms            = $source_selection['filter_organisms'];
$selected_source             = $source_selection['selected_source'];
$selected_organism           = $source_selection['selected_organism'];
$selected_assembly_accession = $source_selection['selected_assembly_accession'];
$selected_assembly_name      = $source_selection['selected_assembly_name'];
$should_auto_select          = $source_selection['should_auto_select'];

// The organism list: the shared selector in single mode (includes/scope_selector.php). Which
// gene set starts selected and what the filter starts with follow one rule for every
// single-select tool (moop_scope_single_state()): a finished retrieval keeps its gene set,
// a group arrival filters and selects nothing.
require_once __DIR__ . '/../lib/scope_selector.php';
$scope       = moop_scope_selector_data();
$scope_state = moop_scope_single_state($scope, $selected_source);

// Extract gene_set from 3-part selected_source (organism|assembly|gene_set)
$source_parts        = explode('|', $selected_source);
$selected_gene_set   = $source_parts[2] ?? '';

// Which gene sets sit on a REAL genome -- the ones genomic sequence and flanks can be cut from
// (the two files moop_retrieve_genomic() needs, and a genome.fa that is not just one assembled
// transcript per gene: around a transcript there is nothing upstream or downstream, and its
// "genomic region" is the transcript again -- moop_genome_kind()). ~95 sources, microseconds each.
$source_has_genome = [];
foreach ($accessible_sources as $source) {
    $source_has_genome[$source['organism'] . '|' . $source['assembly'] . '|' . ($source['gene_set'] ?? '')] =
        is_file($source['path'] . '/feature_coords.tsv')
        && moop_genome_kind(dirname($source['path'])) === 'genome';
}

// Flanks for the genomic region, in bases (0 = none). Same limit as the Data Exporter.
// Offered only where there is a genome: js/sequence-retrieval.js hides AND disables the
// boxes otherwise, so they are not submitted; moop_retrieve_genomic() notes the rest.
$upstream_bp   = max(0, min(MOOP_MAX_FLANK_BP, (int)($_POST['upstream_bp'] ?? 0)));
$downstream_bp = max(0, min(MOOP_MAX_FLANK_BP, (int)($_POST['downstream_bp'] ?? 0)));

// If sequence IDs are provided, extract ALL sequence types
if (!empty($sequence_ids_provided)) {
    $extraction_errors = [];
    
    // Find matching source for selected assembly
    // Works with either accession or genome_name
    $fasta_source = null;
    foreach ($accessible_sources as $source) {
        if ($source['organism'] === $selected_organism &&
            ($source['assembly'] === $selected_assembly_accession || $source['genome_name'] === $selected_assembly_name) &&
            ($selected_gene_set === '' || ($source['gene_set'] ?? '') === $selected_gene_set)) {
            $fasta_source = $source;
            break;
        }
    }
    
    if (!$fasta_source) {
        $extraction_errors[] = "Assembly not found or not accessible.";
    }
    
    // Parse the IDs, each with an optional range -- one request per entry (parseFeatureIds()).
    $requests = [];
    if (empty($extraction_errors)) {
        $id_parse = parseFeatureIds($uniquenames_string);
        if (!$id_parse['valid']) {
            $extraction_errors[] = $id_parse['error'];
        } else {
            $requests    = $id_parse['requests'];
            $uniquenames = $id_parse['uniquenames'];
        }
    }

    if (empty($extraction_errors) && $uniquenames) {
        $db_path = $organism_data . '/' . $selected_organism . '/organism.sqlite';
        [$gene_set_id] = getGeneSetInfo($fasta_source['assembly'], $fasta_source['gene_set'] ?? '', $db_path);
        $gs_ids = $gene_set_id ? [$gene_set_id] : [];
    }

    // A download: ONE type, streamed in batches (moop_retrieval_stream), then exit -- none of
    // the page's all-types extraction below. Only types this gene set has; anything else falls
    // through to the page, which says what is there.
    $source_key = $selected_organism . '|' . ($fasta_source['assembly'] ?? '') . '|' . ($fasta_source['gene_set'] ?? '');
    $can_download = $download_type === 'genome'
        ? !empty($source_has_genome[$source_key])
        : isset($sequence_types[$download_type]) && glob(($fasta_source['path'] ?? '') . '/' . $sequence_types[$download_type]['pattern']);
    if (empty($extraction_errors) && $uniquenames && $download_type !== '' && $can_download) {
        try {
            $db = verifyOrganismDatabase($selected_organism, $organism_data);
        } catch (Exception $e) {
            $db = $db_path;   // as the page does: the typed IDs, unexpanded
        }
        $out = beginSequenceDownload($download_type, [$selected_organism, $selected_assembly_accession, $selected_gene_set]);
        moop_retrieval_stream($out, $requests, $download_type, [
            'db_path'        => $db,
            'gene_set_ids'   => $gs_ids,
            'gene_set_dir'   => $fasta_source['path'],
            'assembly_dir'   => dirname($fasta_source['path']),
            'sequence_types' => $sequence_types,
            'assembly'       => $fasta_source['assembly'],
            'gene_set'       => $fasta_source['gene_set'] ?? '',
            'organism'       => $selected_organism,
            'upstream'       => $upstream_bp,
            'downstream'     => $downstream_bp,
        ]);
        fclose($out);
        exit;
    }

    // Every descendant of each typed ID, so a gene reaches its transcripts, CDS and proteins
    // and a range typed on the gene applies to all of them. Scoped to the selected gene set:
    // a uniquename is unique only within one, and this organism may carry several.
    //
    // A long list is not drawn: more than MOOP_RETRIEVAL_SHOW_MAX_IDS entries, or more sequence
    // than MOOP_RETRIEVAL_SHOW_MAX_BYTES, and the page says what was found and offers each type
    // as a download (streamed above) instead. Nothing is capped: every ID still downloads. Drawn,
    // 300 Myotis genes was a 502 and 100 a 6 MB page.
    $parent_to_children = [];
    $genomic_anchors    = [];
    $retrieval_summary  = null;
    if (empty($extraction_errors) && $uniquenames) {
        $too_many = count($requests) > MOOP_RETRIEVAL_SHOW_MAX_IDS;
        if (!$too_many) {
            try {
                $db = verifyOrganismDatabase($selected_organism, $organism_data);
                $parent_to_children = moop_retrieval_children($uniquenames, $db, $gs_ids);
                // Where each typed ID's genomic sequence comes from: a protein or CDS ID uses its
                // transcript's span, so its flanks are its isoform's (lib/genomic_regions.php).
                $genomic_anchors = moop_genomic_anchors($uniquenames, $db, $gs_ids);
            } catch (Exception $e) {
                // Without the database, extract the typed IDs as they are.
                $parent_to_children = [];
            }
        }
        $too_big = !$too_many && moop_retrieval_estimate_bytes($requests, $parent_to_children, $fasta_source['path'], $sequence_types, [
            'anchors' => $genomic_anchors, 'upstream' => $upstream_bp, 'downstream' => $downstream_bp,
            'has_genome' => !empty($source_has_genome[$source_key]),
        ]) > MOOP_RETRIEVAL_SHOW_MAX_BYTES;

        if ($too_many || $too_big) {
            $found = moop_retrieval_found($uniquenames, $db_path, $gs_ids);
            $download_types = [];
            foreach ($sequence_types as $t => $t_config) {
                if ($t === 'genome' ? !empty($source_has_genome[$source_key]) : (bool)glob($fasta_source['path'] . '/' . $t_config['pattern'])) {
                    $download_types[] = $t;
                }
            }
            // What the genomic download will leave out, and why (no coordinates, a chromosome
            // the genome lacks, a region over the limit): the download's own rules, no sequence read.
            if (in_array('genome', $download_types, true)) {
                if ($too_many) $genomic_anchors = moop_genomic_anchors($uniquenames, $db_path, $gs_ids);
                $sequence_notes = moop_retrieve_genomic($requests, $fasta_source['path'], dirname($fasta_source['path']),
                                                        $upstream_bp, $downstream_bp, $genomic_anchors, null, true)['notes'];
            }
            $retrieval_summary = [
                'reason'  => $too_many ? 'count' : 'size',
                'ids'     => count($uniquenames),
                'missing' => array_values(array_filter($uniquenames, fn($id) => !isset($found[$id]))),
                'types'   => $download_types,
            ];
            $parent_to_children = [];
        } else {
            $uniquenames = array_values(array_unique(array_merge($uniquenames, ...array_values($parent_to_children))));
        }
    }

    // Extract sequences for ALL available types
    if (empty($extraction_errors) && !empty($uniquenames) && !$retrieval_summary) {
        $typed_ids = buildTypedIds($uniquenames, $db_path, $fasta_source['assembly'], $fasta_source['gene_set'] ?? '');
        $extract_result = extractSequencesForAllTypes($fasta_source['path'], $typed_ids, $sequence_types, $selected_organism, $selected_assembly_accession, $requests, $parent_to_children);
        // gene=, gene_name=, transcript= in the headers (lib/genomic_regions.php's standard); the
        // download (moop_retrieval_stream) adds the same, so the two still match
        $displayed_content = moop_content_with_context($extract_result['content'], $db_path, $gs_ids);
        if (!empty($extract_result['errors'])) {
            $extraction_errors = array_merge($extraction_errors, $extract_result['errors']);
        }

        // Genomic region (and flanks) of each typed gene or transcript -- lib/genomic_regions.php.
        // Only on a real genome: on a transcript assembly it would be the transcript again.
        if (!empty($source_has_genome[$source_key])) {
            $genomic = moop_retrieve_genomic($requests, $fasta_source['path'], dirname($fasta_source['path']), $upstream_bp, $downstream_bp, $genomic_anchors);
            if ($genomic['fasta'] !== '') $displayed_content['genome'] = rtrim($genomic['fasta']);
            $sequence_notes = $genomic['notes'];
        }
        
        // Parse returned sequences to find which IDs were actually found
        foreach ($displayed_content as $seq_type => $fasta_content) {
            // Extract all header lines (start with >) from FASTA
            preg_match_all('/^>([^\s]+)/m', $fasta_content, $matches);
            if (!empty($matches[1])) {
                foreach ($matches[1] as $header_id) {
                    $found_ids[] = $header_id;
                    
                    // Also the ID without its range: X:pep:1-30 -> X:pep. (Cutting at the first
                    // colon gave X, which is a different feature.)
                    $found_ids[] = preg_replace('/:\d+-\d+$/', '', $header_id);
                }
            }
        }
        // A gene has no sequence of its own, so its ID never appears in a header -- it was
        // found if anything beneath it was, and showing it red ("not found") said otherwise.
        foreach ($parent_to_children as $parent => $children) {
            if (array_intersect($children, $found_ids)) $found_ids[] = $parent;
        }
        $found_ids = array_values(array_unique($found_ids));
    }
    
    // Log server faults only. $extraction_errors is mostly the visitor's own input (IDs not
    // found, a bad range) — shown to them on the page, and not something an admin can fix.
    foreach ($extract_result['system_errors'] ?? [] as $err) {
        logError($err, 'sequence_retrieval', ['organism' => $selected_organism, 'assembly' => $selected_assembly_accession]);
    }
    
    // Set download error message only if no content was retrieved
    if (empty($displayed_content) && !empty($extraction_errors)) {
        $download_error_msg = implode(' ', $extraction_errors);
    }
    
    // Flag to scroll to results section if sequences were displayed
    $should_scroll_to_results = !empty($displayed_content) || !empty($retrieval_summary);
}

// Get available sequence types from all accessible sources
$available_types = getAvailableSequenceTypesForDisplay($accessible_sources, $sequence_types);

// Configure display template
$display_config = [
    'title' => 'Retrieve Sequences',
    'content_file' => __DIR__ . '/pages/retrieve_sequences.php',
    'page_script' => [
	moop_url_base() . '/js/modules/utilities.js',
        moop_url_base() . '/js/modules/scope-selector.js',
	moop_url_base() . '/js/sequence-retrieval.js'
    ]
];

// 'genome' is what the results show for a genomic REGION here, not a whole genome file.
$display_types = array_replace_recursive($sequence_types, ['genome' => ['label' => 'Genomic region']]);

// Prepare data for content file
$data = [
    'site' => $site,
    'siteTitle' => $siteTitle,
    'config' => $config,
    'accessible_sources' => $accessible_sources,
    'selected_organism' => $selected_organism,
    'selected_assembly_accession' => $selected_assembly_accession,
    'selected_assembly_name' => $selected_assembly_name,
    'uniquenames_string' => $uniquenames_string,
    'displayed_content' => $displayed_content,
    'sequence_types' => $display_types,
    'sequence_notes' => $sequence_notes,
    'source_has_genome' => $source_has_genome,
    'upstream_bp'    => $upstream_bp,
    'downstream_bp'  => $downstream_bp,
    'organism_data' => $organism_data,
    'available_sequences' => !empty($displayed_content) ? formatSequenceResults($displayed_content, $display_types) : [],
    'context' => $context,
    'context_organism' => $context['organism'] ?? '',
    'context_assembly' => $context['assembly'] ?? '',
    'context_gene_set' => $context['gene_set'] ?? '',
    'context_group' => $context['group'] ?? '',
    'should_auto_select' => $should_auto_select,
    'filter_organisms' => $filter_organisms,
    'sources_by_group' => $sources_by_group,
    'scope'       => $scope,
    'scope_state' => $scope_state,
    'download_error_msg' => $download_error_msg,
    // A long list is summarised, not drawn, so the ID box gets nothing to colour (the JS shows
    // a count instead, at the same MOOP_RETRIEVAL_SHOW_MAX_IDS).
    'uniquenames' => empty($retrieval_summary) ? $uniquenames : [],
    'found_ids' => $found_ids,
    'retrieval_ran' => !empty($sequence_ids_provided),   // IDs only pre-filled (a link): nothing looked up yet
    'retrieval_summary' => $retrieval_summary ?? null,
    'show_max_ids' => MOOP_RETRIEVAL_SHOW_MAX_IDS,
    'should_scroll_to_results' => $should_scroll_to_results,
    'selected_source'   => $selected_source,
    'selected_gene_set' => $selected_gene_set,
    // Examples follow the selected gene set (and api/gene_set_examples.php follows a new
    // selection in the browser), so "Load examples" finds something in the source the user
    // is about to extract from -- including one with a range. lib/home_examples.php.
    'examples' => moop_retrieval_examples($selected_organism, $selected_assembly_accession, $selected_gene_set),
    'parent_to_children' => $parent_to_children ?? [],
    'page_styles' => [
        moop_url_base() . '/css/display.css',
    ]
];

// PHP -> JS values for js/sequence-retrieval.js (CLAUDE.md §7). JSON_HEX_TAG so an ID can never
// close the <script> element it is printed into.
$__js_json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$data['inline_scripts'] = [
    // Sample feature IDs for "Load examples"
    'window.sampleFeatureIds = ' . json_encode(array_values($data['examples']['ids'] ?? []), $__js_json) . ';',
    // Parent-to-children mapping, for colouring the ID box
    'window.parentToChildren = ' . json_encode((object)$data['parent_to_children'], $__js_json) . ';',
    // Longer lists are a download only; the ID box shows a count instead of every ID (same limit)
    'window.retrievalShowMax = ' . (int)MOOP_RETRIEVAL_SHOW_MAX_IDS . ';',
];

// Use generic template to render
include_once __DIR__ . '/display-template.php';

?>
