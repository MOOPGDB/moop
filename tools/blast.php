<?php
/**
 * BLAST SEARCH - BLAST Search Tool
 * 
 * Integrated tool for performing BLAST searches against organism databases.
 * Respects user permissions for accessing specific assemblies.
 * Context-aware: Can be limited to specific organism/assembly/group from referring page.
 * 
 * ========== DATA FLOW ==========
 * 
 * Browser Request → This file (controller)
 *   ↓
 * Load configuration and accessibility settings
 *   ↓
 * Process form submission if present
 *   ↓
 * Configure layout (title, scripts, styles)
 *   ↓
 * Call display-template.php with content file + data
 *   ↓
 * layout.php renders complete HTML page
 *   ↓
 * Content file (pages/blast.php) displays form and results
 */

include_once __DIR__ . '/tool_init.php';
include_once __DIR__ . '/../lib/blast_functions.php';
include_once __DIR__ . '/../lib/blast_jobs.php';
include_once __DIR__ . '/../lib/functions_errorlog.php';
include_once __DIR__ . '/../lib/blast_results_visualizer.php';
include_once __DIR__ . '/../lib/extract_search_helpers.php';
include_once __DIR__ . '/../lib/feature_coords.php';
include_once __DIR__ . '/../includes/source-selector-helpers.php';

// Load page-specific config
$organism_data = $config->getPath('organism_data');
$sequence_types = $config->getSequenceTypes();
$siteTitle = $config->getString('siteTitle');

// Get context parameters from referring page using standard parser
$context = parseContextParameters();
$display_name = $context['display_name'];

// Get ALL accessible assemblies early (needed for source selection)
$sources_by_group = getAccessibleGeneSets(null, null, null, true);   // + BLAST-only genomes (gene_set 'blast_only')
$accessible_sources = flattenSourcesList($sources_by_group);

// Get organisms for filtering - support both array and comma-separated string formats
$organisms_param         = $_GET['organisms'] ?? $_POST['organisms'] ?? '';
$organism_result         = parseOrganismParameter($organisms_param, '');
$filter_organisms_string = $organism_result['string'] ?? '';

// Get form data
$search_query = trim($_POST['query'] ?? '');
$blast_db = trim($_POST['blast_db'] ?? '');

// The program the user picked, checked against blast_programs() -- the same list the
// dropdown is rendered from. An unknown value falls back to the default, never through
// to the command line (see the 2026-10-13 fix in executeBlastSearch()).
$programs = blast_programs();
$blast_program_selected = trim($_POST['blast_program'] ?? 'blastx');
if (!isset($programs[$blast_program_selected])) $blast_program_selected = 'blastx';
// What we EXECUTE: the binary, and the -task the registry names for it. Kept apart from
// $blast_program_selected, which re-renders the form: without the split, running a short
// search returned a page whose dropdown said plain "BLASTn" while the short parameters were
// still in the advanced fields -- the form disagreed with the search that had just run.
$blast_program = $programs[$blast_program_selected]['binary'] ?? $blast_program_selected;
$_POST['task'] = $programs[$blast_program_selected]['task'] ?? '';

// blastn-short's parameters.
//
// Only fill in what the user did not choose. Anything set here is passed as an EXPLICIT
// flag, and an explicit flag beats the task's own default -- which is exactly how the
// old '10' here defeated blastn-short's built-in E-value of 1000 and cut a real 20nt
// primer from 566 hits to 26.
foreach (blast_program_presets($blast_program_selected) as $opt => $val) {
    if ($opt === 'filter') { if (!$val) unset($_POST['filter_seq']); continue; }   // the checkbox: absent = off
    $_POST[$opt] = $_POST[$opt] ?? (string) $val;
}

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
$filter_organisms = $source_selection['filter_organisms'];
$selected_source = $source_selection['selected_source'];
$selected_organism = $source_selection['selected_organism'];
$selected_assembly_accession = $source_selection['selected_assembly_accession'];
$selected_assembly_name = $source_selection['selected_assembly_name'];

// The organism list: the shared selector in single mode, BLAST-only genomes included (they
// have a genome database and nothing else). Which gene set starts selected -- the one a
// finished search used, a group arrival nothing -- follows moop_scope_single_state().
require_once __DIR__ . '/../lib/scope_selector.php';
$scope       = moop_scope_selector_data(true);
$scope_state = moop_scope_single_state($scope, $selected_source);

// Extract context values for backward compatibility
$context_organism = $context['organism'];
$context_assembly = $context['assembly'];
$context_gene_set = $context['gene_set'];
$context_group    = $context['group'];

// Handle evalue with custom option
$evalue = trim($_POST['evalue'] ?? '1e-3');
$evalue_custom = '';
if ($evalue === 'custom' && !empty($_POST['evalue_custom'])) {
    $evalue_custom = trim($_POST['evalue_custom']);
    $evalue = $evalue_custom;
}

// Maximum Hits, within the site's ceiling (blast_max_hits): clamped here, not only by the
// form's max=, so a crafted post cannot ask for more. Unlimited belongs on BLAST+ locally.
$max_hits_cap = max(1, $config->getInt('blast_max_hits', 1000));
$max_results  = max(1, min($max_hits_cap, (int)trim($_POST['max_results'] ?? '50')));

$matrix = trim($_POST['matrix'] ?? 'BLOSUM62');
$filter_seq = isset($_POST['filter_seq']);
$task = trim($_POST['task'] ?? '');
$word_size = (int)($_POST['word_size'] ?? 0);
$gapopen = (int)($_POST['gapopen'] ?? 0);
$gapextend = (int)($_POST['gapextend'] ?? 0);
$max_hsps = (int)($_POST['max_hsps'] ?? 0);
$perc_identity = trim($_POST['perc_identity'] ?? '');
$culling_limit = (int)($_POST['culling_limit'] ?? 0);
$threshold = trim($_POST['threshold'] ?? '');
$soft_masking = isset($_POST['soft_masking']);
$ungapped = isset($_POST['ungapped']);
$strand = trim($_POST['strand'] ?? 'both');   // BLAST's own default; 'plus' missed every opposite-strand match

// Initialize result variables
$search_error  = null;
$blast_result  = null;
$blast_options = [];
$blast_hit_ids = [];  // Hit uniquenames, used for targeted feature_coords lookup
$blast_job_id  = '';  // the saved result files the download links point at (lib/blast_jobs.php)

// If search is submitted
if (!empty($search_query) && !empty($blast_db) && !empty($selected_source)) {
    // Parse selected_source (format: organism|assembly|gene_set)
    $source_parts = explode('|', $selected_source);
    $selected_organism = $source_parts[0] ?? '';
    $selected_assembly = $source_parts[1] ?? '';
    $selected_gene_set = $source_parts[2] ?? '';

    // Find the selected source to verify access
    $selected_source_obj = null;
    foreach ($accessible_sources as $source) {
        if ($source['organism'] === $selected_organism &&
            $source['assembly'] === $selected_assembly &&
            ($source['gene_set'] ?? '') === $selected_gene_set) {
            $selected_source_obj = $source;
            break;
        }
    }
    
    if (!$selected_source_obj) {
        $search_error = "You do not have access to the selected assembly.";
    } else {
        // Get BLAST databases for this assembly
        $all_dbs = getBlastDatabases($selected_source_obj['path']);

        // Find the selected database.
        //
        // The client posts 'organism|assembly|gene_set|seq_type', not a filesystem path. The
        // path is resolved here, server-side, from the already access-checked
        // $selected_source_obj. See the $client_databasesByAssembly comment below for why the
        // path must never travel to the browser.
        //
        // The scope prefix is verified rather than trusted: the database radio and the
        // assembly radio are two independent controls, so a posted database that names a
        // DIFFERENT assembly than the selected source means the two disagree. Resolving it
        // against the selected source anyway would run the query on one assembly's sequences
        // while the page reports another's -- a wrong result, not a wrong-looking page.
        $db_parts     = explode('|', $blast_db);
        $db_seq_type  = array_pop($db_parts);
        $db_scope_key = implode('|', $db_parts);

        $selected_db_obj = null;
        if ($db_scope_key !== $selected_source) {
            $search_error = "The selected database does not belong to the selected assembly.";
        } else {
            // seq_type is unique within one assembly's database list (it is the sequence_types
            // config key), so this identifies exactly one entry.
            foreach ($all_dbs as $db) {
                if (($db['seq_type'] ?? '') === $db_seq_type) {
                    $selected_db_obj = $db;
                    break;
                }
            }
        }

        if (!$selected_db_obj) {
            // Keep the scope-mismatch message if that is what failed -- it says something
            // different and more specific than "not found".
            $search_error = $search_error ?: "Selected BLAST database not found.";
        } else {
            // Validate sequence
            $validation = validateBlastSequence($search_query);
            $too_big    = blast_query_limit_error($search_query);
            if (!$validation['valid']) {
                $search_error = "Invalid sequence: " . $validation['error'];
            } elseif ($too_big !== '') {
                $search_error = $too_big;   // same limits as api/v1/blast.php
            } else {
                // If validation passed, ensure sequence has header
                $query_with_header = $search_query;
                if ($search_query[0] !== '>') {
                    $query_with_header = ">query_sequence\n" . $search_query;
                }
                
                // Execute BLAST search
                $blast_options = [
                    'evalue' => $evalue,
                    'max_hits' => $max_results,
                    'matrix' => $matrix,
                    'filter' => $filter_seq,
                    'task' => $task,
                    'word_size' => $word_size,
                    'gapopen' => $gapopen,
                    'gapextend' => $gapextend,
                    'max_hsps' => $max_hsps,
                    'perc_identity' => $perc_identity,
                    'culling_limit' => $culling_limit,
                    'threshold' => $threshold,
                    'soft_masking' => $soft_masking,
                    'ungapped' => $ungapped,
                    'strand' => $strand,
                    // Lets the waiting page ask api/blast_queue_status.php for its place in line.
                    'queue_ticket' => $_POST['queue_ticket'] ?? null,
                ];

                // Let go of the session before a search that may wait in line and run for
                // minutes. PHP locks the session file for the whole request, so holding it
                // would freeze this visitor's other tabs, and the place-in-line poll, until
                // BLAST finished. Nothing below writes to the session; the CSRF token is made
                // first so the page rendered afterwards still carries a saved one.
                generate_csrf_token();
                session_write_close();
                
                // $selected_db_obj['path'], NOT $blast_db -- $blast_db is now the client-supplied
                // sequence type, and the path comes from the server-side lookup above.
                $blast_result = executeBlastSearch($query_with_header, $selected_db_obj['path'], $blast_program, $blast_options);

                if (!$blast_result['success']) {
                    // BLAST's own stderr can name server paths: only input errors reach a
                    // visitor verbatim; server faults are logged and detailed to admins only.
                    $failure = blast_failure_for_display($blast_result, moop_session_is_admin());
                    $search_error = $failure['message'];
                    if ($failure['log']) {
                        logError('BLAST run failed', 'blast', [
                            'error'    => $blast_result['error'] ?? '',
                            'stderr'   => blast_stderr_summary((string)($blast_result['stderr'] ?? '')),
                            'program'  => $blast_program,
                            'database' => $selected_db_obj['path'],
                        ]);
                    }
                } elseif (!empty($blast_result['output'])) {
                    // Save the TXT/TSV/XML exactly as BLAST wrote them; the download links serve
                    // these files -- the same ones api/v1/blast.php hands out.
                    $blast_job_id = blast_job_store_page_result($blast_result, [
                        'organism' => $selected_organism, 'assembly' => $selected_assembly,
                        'gene_set' => $selected_gene_set, 'database' => $selected_db_obj['seq_type'] ?? '',
                        'program'  => $blast_program_selected,
                    ]);
                    // Extract hit IDs for targeted feature_coords lookup — avoids loading
                    // entire (potentially 80MB+) coords file into the 128MB memory limit.
                    preg_match_all('/<Hit_id>(.*?)<\/Hit_id>/', $blast_result['output'], $hit_id_matches);
                    // The same cleaning the linkout renderer applies when it looks them up.
                    $blast_hit_ids = array_map('blastHitFeatureId', $hit_id_matches[1] ?? []);
                }
            }
        }
    }
}

// Build linkout context for BLAST results visualization
$blast_linkout_context = [];
if (!empty($selected_source_obj) && !empty($selected_db_obj)) {
    $assembly_path  = $selected_source_obj['path'];
    $is_genome_db   = ($selected_db_obj['seq_type'] ?? '') === 'genome';
    $linkout_config = $config->getArray('blast_linkouts', [
        'gene_page' => true, 'jbrowse' => true, 'external' => [],
    ]);

    $has_sqlite = file_exists($config->getPath('organism_data') . '/' . $selected_organism . '/organism.sqlite');

    // Off with the genome browser too: every per-hit and per-HSP browser link reads this one flag.
    $has_jbrowse = moop_tool_on('genome_browser') && isJBrowseAssemblyRegistered($selected_organism, $selected_assembly);

    $coords = (!$is_genome_db && ($linkout_config['jbrowse'] ?? false))
        ? moop_feature_coords_by_feature($assembly_path, $blast_hit_ids)
        : [];

    $blast_linkout_context = [
        'site'           => $site,
        'organism'       => $selected_organism,
        'assembly'       => $selected_assembly,
        'gene_set'       => $selected_gene_set ?? '',
        'is_genome_db'   => $is_genome_db,
        'has_sqlite'     => $has_sqlite,
        'has_jbrowse'    => $has_jbrowse,
        'coords'         => $coords,
        'linkout_config' => $linkout_config,
        'db_seq_type'    => $selected_db_obj['seq_type'] ?? '',
    ];
}

// Build databasesByAssembly array
$databasesByAssembly = [];
foreach ($sources_by_group as $group => $organisms) {
    foreach ($organisms as $organism => $assemblies) {
        foreach ($assemblies as $source) {
            $key = $source['organism'] . '|' . $source['assembly'] . '|' . ($source['gene_set'] ?? '');
            $databasesByAssembly[$key] = getBlastDatabases($source['path']);
        }
    }
}

// Client-safe copy: everything the dropdown needs, and NO filesystem path.
//
// getBlastDatabases() returns an absolute 'path' because the server needs it to run BLAST.
// Handing that same array to json_encode() put strings like
//   /var/www/html/moop/organisms/Nematostella_vectensis/GCF_932526225.1/RS_101/protein.aa.fa
// into the page source of every visitor, including anonymous ones -- 4 per gene set, so it
// grew with each assembly made PUBLIC. It disclosed the docroot layout for no benefit: the
// browser only ever used 'path' as a radio VALUE and a DOM id, never as a path.
//
// It was not exploitable -- the posted value was matched against a freshly built list from an
// already access-checked source, so a forged path matched nothing -- but "not exploitable"
// is a property of the current validation, whereas not sending it at all is a property of
// the data. seq_type identifies the database just as well and means nothing off-box.
$client_databasesByAssembly = [];
foreach ($databasesByAssembly as $key => $dbs) {
    $client_databasesByAssembly[$key] = array_map(static function (array $db): array {
        return [
            'name'     => $db['name'],
            'type'     => $db['type'],
            'seq_type' => $db['seq_type'] ?? '',
        ];
    }, $dbs);
}

// Configure display template
$display_config = [
    'title' => 'BLAST Search',
    'content_file' => __DIR__ . '/pages/blast.php',
    'page_script' => [
        moop_url_base() . '/js/modules/collapse-handler.js',
        moop_url_base() . '/js/modules/scope-selector.js',
        moop_url_base() . '/js/blast-manager.js',
        moop_url_base() . '/js/modules/blast-short-nudge.js',
        moop_url_base() . '/js/modules/blast-results.js'   // results view clicks
    ],
    'inline_scripts' => [
        "const previouslySelectedDb = '" . addslashes($blast_db) . "';",
        "const sampleSequences = " . json_encode($config->getArray('blast_sample_sequences', [])) . ";",
        "const databasesByAssembly = " . json_encode($client_databasesByAssembly) . ";",
        "const blastShortQueryNt = " . (int) BLAST_SHORT_QUERY_NT . ";",
        // For applyBlastProgramDefaults() (js/blast-manager.js). `let`: the preset flag changes.
        "let blastShortPresetApplied = " . ($blast_program_selected === 'blastn-short' ? 'true' : 'false') . ";",
        "const blastProgramDefaults = " . json_encode(array_map(fn($p) => ['filter' => $p['filter'], 'soft_masking' => $p['soft_masking']], blast_programs())) . ";",
    ]
];

// Prepare data for content file
$data = [
    'site' => $site,
    'siteTitle' => $siteTitle,
    'config' => $config,
    'accessible_sources' => $accessible_sources,
    'sources_by_group' => $sources_by_group,
    'scope'       => $scope,
    'scope_state' => $scope_state,
    'context_organism' => $context_organism,
    'context_assembly' => $context_assembly,
    'context_gene_set' => $context_gene_set,
    'context_group'    => $context_group,
    'selected_gene_set' => $selected_gene_set ?? '',
    'display_name' => $display_name,
    'filter_organisms' => $filter_organisms,
    'filter_organisms_string' => $filter_organisms_string,
    'search_query' => $search_query,
    // The form must re-render the user's CHOICE, not the binary we translated it to.
    'blast_program' => $blast_program_selected,
    'selected_source' => $selected_source,
    'selected_organism' => $selected_organism,
    'selected_assembly_name' => $selected_assembly_name,
    'selected_assembly_accession' => $selected_assembly_accession,
    'blast_db' => $blast_db,
    'search_error' => $search_error,
    'blast_result'          => $blast_result,
    'blast_job_id'          => $blast_job_id,
    'blast_linkout_context' => $blast_linkout_context,
    'evalue' => $evalue,
    'evalue_custom' => $evalue_custom,
    'max_results' => $max_results,
    'max_hits_cap' => $max_hits_cap,
    'blast_options' => $blast_options,
    'page_styles' => [
        moop_url_base() . '/css/display.css',
    ]
];

// Use generic template to render
include_once __DIR__ . '/display-template.php';

?>
