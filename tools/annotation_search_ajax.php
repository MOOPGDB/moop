<?php
/**
 * AJAX endpoint for progressive organism search
 * Searches one organism at a time and returns results
 */

// Start output buffering to catch any errors
ob_start();

include_once __DIR__ . '/tool_init.php';

// Load page-specific config
$organism_data = $config->getPath('organism_data');
$absolute_images_path = $config->getPath('absolute_images_path');

// Clear any output that might have occurred
ob_end_clean();

header('Content-Type: application/json');

// Get parameters
$search_keywords = $_GET['search_keywords'] ?? '';
$organism = $_GET['organism'] ?? '';
$group = $_GET['group'] ?? '';
$assembly = $_GET['assembly'] ?? '';
$gene_set = $_GET['gene_set'] ?? '';
$quoted_search = isset($_GET['quoted']) && $_GET['quoted'] === '1';
$source_names = $_GET['source_names'] ?? '';

// scope: JSON array of {assembly, gene_set} pairs — overrides individual assembly/gene_set params
$scope_pairs = [];
$scope_json = $_GET['scope'] ?? '';
if (!empty($scope_json)) {
    $decoded = json_decode($scope_json, true);
    if (is_array($decoded)) {
        // Validate each pair has the expected keys
        foreach ($decoded as $pair) {
            if (isset($pair['assembly'], $pair['gene_set'])) {
                $scope_pairs[] = [
                    'assembly' => (string)$pair['assembly'],
                    'gene_set' => (string)$pair['gene_set'],
                ];
            }
        }
    }
}

// Parse source names if provided
$source_filter    = [];
$gene_only_search = !empty($_GET['no_annotations']);  // user explicitly deselected all sources
if (!$gene_only_search && !empty($source_names)) {
    $source_filter = moop_parse_source_names($source_names);   // JSON list; exact names
}

// Validate inputs
if (empty($search_keywords) || empty($organism)) {
    echo json_encode(['error' => 'Missing required parameters']);
    exit;
}

// Check access: Admin has access to everything.
// Read the role through moop_session_is_admin() rather than $_SESSION['role'] directly, so
// an admin using "View as PUBLIC" gets a visitor's search results here too. A raw read would
// have quietly kept full search access during the preview — the worst possible outcome, since
// the preview would then report that public users can find data they actually cannot.
$is_admin = moop_session_is_admin();
$user_has_group_access = has_access('COLLABORATOR', $group);
$organism_is_public = is_public_organism($organism);
$user_has_organism_access = has_access('COLLABORATOR', $organism);

if (!$is_admin && !$user_has_group_access && !$organism_is_public && !$user_has_organism_access) {
    echo json_encode(['error' => 'Access denied', 'results' => [], 'debug' => [
        'session_role' => moop_session_role() ?? 'not set',
        'is_admin' => $is_admin
    ]]);
    exit;
}

// Sanitize search input using function from search_functions.php
$search_input = sanitize_search_input($search_keywords, $quoted_search);

// Refuse a query with nothing selective in it, BEFORE opening any database. The browser
// checks this too (js/modules/search-terms.js) for a faster message, but that is a
// courtesy: a hand-made request skips it, and a lone "1" is a 1.86M-row scan per organism.
// Checked here rather than after the access checks above so an unauthorised caller still
// gets "Access denied" and learns nothing about the data.
if (!moop_search_input_is_usable($search_input, $quoted_search)) {
    echo json_encode([
        'error'   => 'Enter at least 2 characters in one word. Single letters match too '
                   . 'much to be useful; short words are fine alongside longer ones, '
                   . 'e.g. "histone deacetylase 1".',
        'results' => [],
    ]);
    exit;
}

// Build database path
$db = "$organism_data/$organism/organism.sqlite";
if (!file_exists($db)) {
    include_once __DIR__ . '/../lib/moop_functions.php';
    logError('Database not found for organism', $organism, [
        'search_term' => $search_keywords,
        'searched_path' => $db
    ]);
    echo json_encode(['error' => 'Database not found for organism', 'results' => []]);
    exit;
}

// Validate database is readable and accessible
$db_validation = validateDatabaseFile($db);
if (!$db_validation['valid']) {
    logError('Database file not accessible', $organism, [
        'search_term' => $search_keywords,
        'database_path' => $db,
        'validation_error' => $db_validation['error']
    ]);
    echo json_encode(['error' => 'Database file not accessible: ' . $db_validation['error'], 'results' => []]);
    exit;
}

// Load organism info and get image path
$organism_data_result = loadOrganismAndGetImagePath($organism, $images_path, $absolute_images_path);
$organism_image_path = $organism_data_result['image_path'];

// What may be searched is decided here, not by the browser: its scope can only narrow the
// gene sets this viewer may see (lib/functions_access.php). Unfiltered stays unfiltered when
// everything in the database is open, so the fast path is kept.
$permitted_scope = moop_search_permitted_scope($organism);
$narrowed = moop_search_narrow_scope($permitted_scope, $scope_pairs, $assembly, $gene_set);
$scope_pairs = $narrowed['pairs'];
if ($narrowed['blocked']) {
    echo json_encode(['organism' => $organism, 'results' => [], 'count' => 0, 'capped' => false,
                      'results_limit' => moop_search_results_limit()]);
    exit;
}

// Check if searching by feature uniquename first
$results = searchFeaturesByUniquenameForSearch($search_input, $db, '', $assembly, $gene_set, $scope_pairs);
$uniquename_search = !empty($results);
$warning_message = null;

// If no results by uniquename, search by annotation or gene fields depending on source selection
if (!$uniquename_search) {
    if ($gene_only_search) {
        $search_result = searchFeaturesByNameDescription($search_input, $quoted_search, $db, $assembly, $gene_set, $scope_pairs, $organism);
    } else {
        $search_result = searchFeaturesAndAnnotations($search_input, $quoted_search, $db, $source_filter, $assembly, $gene_set, $scope_pairs);
    }
    $results = $search_result['results'];
    $warning_message = $search_result['warning'];
}

// Format results for JSON
$formatted_results = [];

foreach ($results as $row) {
    $species = $row['species'];
    if (!empty($row['subtype']) && $row['subtype'] != 'NULL') {
        $species .= ' ' . $row['subtype'];
    }
    
    $formatted_results[] = [
        'organism' => $organism,
        'genus' => $row['genus'],
        'species' => $species,
        'common_name' => $row['common_name'],
        'feature_type' => $row['feature_type'],
        'feature_uniquename' => $row['feature_uniquename'],
        'feature_name' => $row['feature_name'] ?? '',
        'feature_description' => htmlspecialchars(decodeAnnotationText($row['feature_description'] ?? ''), ENT_QUOTES, 'UTF-8'),
        'score' => $row['score'] ?? '',
        'annotation_source_name' => $row['annotation_source_name'] ?? '',
        'annotation_accession' => $row['annotation_accession'] ?? '',
        'annotation_description' => htmlspecialchars(decodeAnnotationText($row['annotation_description'] ?? ''), ENT_QUOTES, 'UTF-8'),
        'genome_accession' => $row['genome_accession'] ?? '',
        // Assembly and gene set travel with every result row. Both were already JOINed by
        // all three search queries (the scope filter needs them) — only the SELECT list left
        // them out, so carrying them costs nothing. A result is not fully identified without
        // them: an organism can have several assemblies, and an assembly several gene sets,
        // so "gene X in Nematostella" is ambiguous on its own.
        'genome_name' => $row['genome_name'] ?? '',
        'gene_set'    => $row['gene_set_name'] ?? '',
        'uniquename_search' => $uniquename_search
    ];
}

// No "incomplete annotation records" log here any more. Name and description matches carry
// no annotation BY DESIGN (searchFeaturesByNameDescription selects NULL for those columns),
// and the old check logged every one of them, with the search words, user and address: 98% of
// the error log by 2026-10-29. A real integrity check belongs in housekeeping, not per search.

// Check whether results hit the configured per-organism cap
$result_count = count($formatted_results);
$results_limit = moop_search_results_limit();
$is_capped = $result_count >= $results_limit;

// Nothing found, and this organism has a crosswalk: the word may be an ID from another source (a
// transcriptome MOOP does not load, a GenBank accession) -- say which gene it maps to. Only on
// zero results, so ordinary searches never pay for it (lib/crosswalk.php).
$crosswalk_genes = [];
if ($result_count === 0) {
    require_once __DIR__ . '/../lib/crosswalk.php';
    foreach (moop_crosswalk_search_hint($organism, $search_keywords) as $l) {
        $crosswalk_genes[] = ['id' => $l['id'], 'name' => $l['name'] ?? '', 'url' => $l['url'], 'external' => $l['external']];
    }
}

// Still nothing: the word may be a gene the genome browser has but the gene pages do not (non-coding,
// pseudogene) -- say so, with a link to it. Reads whole coordinate files, so only when the page says
// few organisms are searched (few=1, js/modules/annotation-search.js) (2026-12-16).
$browser_only = [];
if ($result_count === 0 && !$crosswalk_genes && ($_GET['few'] ?? '') === '1') {
    require_once __DIR__ . '/../lib/gene_lookup.php';
    $browser_only = moop_browser_only_hits($organism, $search_keywords, $scope_pairs);
}

// Still nothing, but the ID Translator knows the ID and why it reaches no gene (a model NCBI has since
// dropped, a transcript that did not align): give that reason rather than a bare "No results".
$not_linked = null;
if ($result_count === 0 && !$crosswalk_genes && !$browser_only) {
    require_once __DIR__ . '/../lib/crosswalk.php';
    $term = trim(trim($search_keywords), '"\'');
    if (isset(moop_crosswalk_sources()[$organism]) && $term !== '' && strlen($term) <= 100 && !preg_match('/\s/', $term)) {
        $row = moop_crosswalk_unlinked($organism, [$term])[mb_strtolower($term)] ?? null;
        if ($row) {
            $not_linked = [
                'reason'     => moop_crosswalk_unlinked_reason($row),
                'translator' => moop_url('tools/crosswalk.php') . '?' . http_build_query(['organism' => $organism, 'ids' => $term]),
                'browser_url' => (($row['seqid'] ?? '') !== '' && ($row['assembly'] ?? '') !== '' && $row['start'] !== null && moop_tool_on('genome_browser'))
                    ? moop_url('jbrowse2.php') . '?' . http_build_query(['organism' => $organism, 'assembly' => $row['assembly'],
                        'loc' => $row['seqid'] . ':' . (int) $row['start'] . '-' . (int) $row['end']])
                    : null,
            ];
        }
    }
}

echo json_encode([
    'organism' => $organism,
    'genus' => $organism_data_result['organism_info']['genus'] ?? '',
    'species' => $organism_data_result['organism_info']['species'] ?? '',
    'organism_image_path' => $organism_image_path,
    'results' => $formatted_results,
    'count' => $result_count,
    'search_type' => $uniquename_search ? 'Gene/Transcript ID' : ($quoted_search ? 'Quoted' : 'Keyword'),
    'warning' => $warning_message,
    'capped' => $is_capped,
    // Sent so the results UI and its help can state the real cap rather than a
    // number baked into the JavaScript, which would go stale the moment an admin
    // changes it in Site Configuration.
    'results_limit' => $results_limit,
    'crosswalk_genes' => $crosswalk_genes,
    'browser_only'    => $browser_only,
    'not_linked'      => $not_linked
]);
