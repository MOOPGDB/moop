<?php
/**
 * JBrowse2 Config Generation Functions
 * 
 * Shared functions for generating JBrowse2 configurations dynamically.
 * Used by config.php and other config endpoints.
 */

// Access-level ladder + case-insensitive normalisation used by loadFilteredTracks().
// Required explicitly rather than relying on the caller having loaded it first.
require_once __DIR__ . '/../functions_access.php';
require_once __DIR__ . '/../extract_search_helpers.php';   // flattenSourcesList()

/**
 * The gene sets this viewer may open, for the genome browser: [organism][assembly] => [gene_set => true].
 * An assembly appears under its accession AND its directory name (they differ for a few).
 *
 * The ONE access decision for JBrowse, from the same rules every other page uses
 * (getAccessibleGeneSets() -> has_gene_set_access(): organism_assembly_groups.json + users.json).
 * Until 2026-10-20 api/jbrowse2/config.php decided from its own fields instead -- an assembly
 * JSON's defaultAccessLevel and a gene track's metadata.access_level, both written as 'PUBLIC'
 * at registration, a missing value also PUBLIC -- so an anonymous request for any organism's
 * config got its genome and gene track, while the jbrowse2.php picker (which used these rules)
 * hid it. Those fields are no longer read for access.
 */
function moop_jbrowse_viewer_gene_sets(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    // BLAST-only genomes count (gene_set 'blast_only'): a genome hit opens a sequence-only view of the assembly.
    foreach (flattenSourcesList(getAccessibleGeneSets(null, null, null, true)) as $src) {
        foreach (array_unique(array_filter([$src['genome_accession'] ?? '', $src['assembly'] ?? ''])) as $asm) {
            $memo[$src['organism']][$asm][$src['gene_set']] = true;
        }
    }
    return $memo;
}

/** May this viewer open this assembly in the genome browser: at least one of its gene sets. */
function moop_jbrowse_can_open_assembly(?string $organism, ?string $assembly): bool {
    if ((string)$organism === '' || (string)$assembly === '') return false;
    return !empty(moop_jbrowse_viewer_gene_sets()[$organism][$assembly]);
}

/** May this viewer see this gene set's gene track. */
function moop_jbrowse_can_open_gene_set(string $organism, string $assembly, string $gene_set): bool {
    return !empty(moop_jbrowse_viewer_gene_sets()[$organism][$assembly][$gene_set]);
}

/**
 * May this viewer see this registered track -- the ONE rule, used by the browser's own track list
 * (api/jbrowse2/config.php loadFilteredTracks()) and by pages that link into the browser with a
 * track turned on (the Rosetta Stone's mapping tracks), so a link never promises a track the
 * browser then leaves out.
 *
 * A gene set's own track (metadata.gene_set): visible exactly when the gene set is. Any other
 * track: its access_level (no level = admins only, fails closed); a COLLABORATOR also needs the
 * assembly in their own access list for a track above PUBLIC.
 */
function moop_jbrowse_track_visible(string $organism, string $assembly, array $track_def, $user_access_level): bool {
    $track_gene_set = (string)($track_def['metadata']['gene_set'] ?? '');
    if ($track_gene_set !== '') return moop_jbrowse_can_open_gene_set($organism, $assembly, $track_gene_set);
    $track_level_value = required_access_level_value($track_def['metadata']['access_level'] ?? null);
    if (granted_access_level_value($user_access_level) < $track_level_value) return false;
    if (normalize_access_level($user_access_level) === 'COLLABORATOR' && $track_level_value >= 2) {
        $user_access = get_user_access();   // not $_SESSION directly: honours "view as public"
        if (!isset($user_access[$organism][$assembly])) return false;
    }
    return true;
}

/**
 * A gene track's "formatDetails": one extra line, "Gene page", in the panel JBrowse opens when a
 * visitor clicks a gene -- a link to tools/parent.php for the clicked feature.
 *
 * The GFF ID IS the gene page's ID: all 93 gene sets checked 2026-11-24 -- every gene and mRNA
 * uniquename in organism.sqlite is an ID= in genes.gff. The reverse is not true: ~190k non-coding
 * genes are in the GFF only (decision: JBrowse-only), and their link lands on the gene page's
 * "in the genome browser only" message (tools/pages/gene_not_found.php).
 *
 * The anchor carries data-moop-gene-page and a title: the right-click menu item
 * (js/jbrowse-plugin-moop-gene-page.js) reads its address and label from this same result, so
 * the URL is built in one place. Jexl has no URL-encoding function; the IDs here are
 * [A-Za-z0-9._:|-] apart from two mitochondrial rRNAs with a space, which a browser encodes.
 * formatDetails is a FeatureTrack slot in JBrowse 4.3's schema (an unknown key rejects the
 * whole config).
 */
function moop_jbrowse_gene_page_details(string $organism, string $assembly, string $gene_set): array {
    // from=browser: the request log records the visit as came-from-the-genome-browser (via
    // 'gene_link'), which a Back button cannot fake (2026-12-15). The gene page ignores it.
    $prefix = moop_url('tools/parent.php') . '?' . http_build_query([
        'organism' => $organism, 'assembly' => $assembly, 'gene_set' => $gene_set, 'from' => 'browser',
    ]) . '&uniquename=';
    // Values go into single-quoted jexl strings: escape \ and ' for jexl, the rest for HTML.
    $js = function (string $s): string { return addcslashes($s, "\\'"); };
    $open = '<a data-moop-gene-page="1" target="_blank" rel="noopener" title="'
          . htmlspecialchars(t_plain('Open gene page'), ENT_QUOTES) . '" href="' . htmlspecialchars($prefix, ENT_QUOTES);
    return [
        'feature' => "jexl:{'" . $js(t_plain('Gene page')) . "': '" . $js($open)
                   . "' + feature.id + '\">' + feature.id + '</a>'}",
    ];
}

/**
 * A track's metadata as the BROWSER should see it: what describes the data, flattened so
 * JBrowse can filter on it. The stored track JSON is left as it is.
 *
 * JBrowse's faceted track selector (Available tracks -> menu -> faceted view) makes one
 * filter column per TOP-LEVEL metadata key and skips any value that is an object; its search
 * box does the same. Everything that describes a track lives in ONE nested object --
 * google_sheets_metadata (technique, source, project, experiment, developmental_stage, tissue,
 * condition, citation, ...) -- so until 2026-10-23 none of it could be filtered or searched,
 * and the columns JBrowse did offer were internal bookkeeping (file path, access level,
 * management id, remote flag, date added). On Nematostella that is 966 RNA-seq tracks in one
 * flat "Gene Expression" folder with nothing to narrow them by.
 *
 * Here the sheet's fields are lifted to the top level (blank ones dropped, runs of whitespace
 * collapsed), a non-empty description and read counts are kept, and the internal keys are left
 * out. The admin track-details view reads the stored file, so it still shows everything.
 * The sheet stays the source of truth for the values: no synonyms are merged here.
 */
function moop_jbrowse_browser_metadata(array $metadata): array
{
    $clean = function ($v) {
        if (is_array($v)) {
            $v = implode(', ', array_filter(array_map('strval', array_filter($v, 'is_scalar')), 'strlen'));
        }
        if (!is_scalar($v) || is_bool($v)) return '';
        return trim(preg_replace('/\s+/u', ' ', (string)$v));
    };

    $out = [];
    if (($d = $clean($metadata['description'] ?? '')) !== '') $out['description'] = $d;
    foreach ((array)($metadata['google_sheets_metadata'] ?? []) as $key => $value) {
        if (($v = $clean($value)) !== '' && !isset($out[$key])) $out[$key] = $v;
    }
    // Read counts are facts about the data; 'not_calculated' is not.
    foreach (['total_reads', 'mapped_reads'] as $key) {
        if (isset($metadata[$key]) && is_numeric($metadata[$key])) $out[$key] = (int)$metadata[$key];
    }
    return $out;
}

/**
 * JBrowse's own "configuration" block, the same for every MOOP browser.
 *
 * Folders that hold TRACKS start closed (configuration.hierarchical.defaultCollapsed.subCategories):
 * each study's "Grouped tracks" / "Individual tracks", Gene Models and other single-level folders.
 * Folders that only hold folders (Gene Expression, the labs, the studies) stay open, so the whole
 * structure is visible without a wall of 1,148 tracks. Defaults only: JBrowse remembers each
 * visitor's own open/closed folders per assembly in their browser and uses that once it exists.
 * JBrowse rejects the WHOLE config on an unknown key, so check the schema before adding one.
 *
 * @return array
 */
function moop_jbrowse_ui_configuration(): array
{
    return [
        // JBrowse otherwise reports each session to analytics.jbrowse.org AND Google Analytics
        // (gtag) — found 2026-10-28 by the CSP crawl. Visitors' browsing is not ours to send to
        // Google, and the CSP blocks it anyway. Key checked against JBrowse 4.3.0's schema.
        'disableAnalytics' => true,
        'hierarchical' => [
            'defaultCollapsed' => ['subCategories' => true],
        ],
    ];
}

/**
 * Put single tracks that share a folder with grouped tracks into an "Individual tracks" sub-folder.
 *
 * A study folder then holds two sub-folders side by side, "Grouped tracks" (combos, written by
 * ComboTrack::describe()) and "Individual tracks", instead of 3 combos lost among 36 single tracks.
 * Only folders that HAVE grouped tracks get the split, so Gene Models and the like keep their
 * tracks directly. Done when the list is served: it depends on which combos exist, so it is not
 * stored in any track file and needs no sync.
 *
 * @param array $tracks Track configs as sent to JBrowse
 * @return array
 */
function moop_jbrowse_split_individual_tracks(array $tracks): array
{
    $isCombo = fn($t) => ($t['type'] ?? '') === 'MultiQuantitativeTrack';
    $grouped = [];
    foreach ($tracks as $t) {
        $cat = $t['category'] ?? [];
        if ($isCombo($t) && end($cat) === 'Grouped tracks') {
            array_pop($cat);
            $grouped[implode("\x1f", $cat)] = true;
        }
    }
    foreach ($tracks as &$t) {
        if (!$isCombo($t) && isset($grouped[implode("\x1f", $t['category'] ?? [])])) {
            $t['category'][] = 'Individual tracks';
        }
    }
    unset($t);
    return $tracks;
}

/**
 * Order tracks for JBrowse's track list, which lists folders in the order of their first track.
 *
 * Top-level folders by $category_order, then by name. Below that every folder keeps the position
 * of its first single track in the sheet, so lab and study folders stay in sheet order. A grouped
 * (combo) track is placed by the folder it groups -- its path without the trailing
 * ComboTrack::FOLDER -- and first within it, so each study shows its "Grouped tracks" sub-folder
 * before its single tracks. Ties keep the incoming order.
 *
 * @param array $tracks         Track configs as sent to JBrowse
 * @param array $category_order Top-level folder name => rank (lower first; others 99)
 * @return array
 */
function moop_jbrowse_order_tracks(array $tracks, array $category_order = []): array
{
    $isCombo = fn($t) => ($t['type'] ?? '') === 'MultiQuantitativeTrack';
    $firstSeen = [];
    foreach (array_values($tracks) as $i => $t) {
        if ($isCombo($t)) continue;
        $cat = $t['category'] ?? [];
        if (end($cat) === 'Individual tracks') array_pop($cat);
        for ($n = 1; $n <= count($cat); $n++) {
            $key = implode("\x1f", array_slice($cat, 0, $n));
            if (!isset($firstSeen[$key])) $firstSeen[$key] = $i;
        }
    }
    $keyed = [];
    foreach (array_values($tracks) as $i => $t) {
        $cat = $t['category'] ?? [];
        if (in_array(end($cat), ['Grouped tracks', 'Individual tracks'], true)) array_pop($cat);
        $top = $t['category'][0] ?? 'Z';
        $keyed[] = [$category_order[$top] ?? 99, $top, $firstSeen[implode("\x1f", $cat)] ?? PHP_INT_MAX,
                    $isCombo($t) ? 0 : 1, $i, $t];
    }
    usort($keyed, function ($a, $b) {
        foreach ([0, 1, 2, 3, 4] as $k) {
            if ($a[$k] != $b[$k]) return $a[$k] < $b[$k] ? -1 : 1;
        }
        return 0;
    });
    return array_column($keyed, 5);
}

/**
 * Parse assembly name into organism and assembly components
 * 
 * Format: Organism_Assembly (e.g., Nematostella_vectensis_GCA_033964005.1)
 * Returns: [organism, assembly]
 * 
 * @param string $full_name - Full assembly name
 * @return array - [organism, assembly] or [null, null] if invalid
 */
function parseAssemblyName($full_name)
{
    // Assembly IDs typically start with GCA_ or GCF_
    if (preg_match('/^(.+?)_(GC[AF]_\d+\.\d+)$/', $full_name, $matches)) {
        return [$matches[1], $matches[2]];
    }
    
    // Fallback: split on last underscore
    $parts = explode('_', $full_name);
    if (count($parts) < 2) {
        return [null, null];
    }
    
    $assembly = array_pop($parts);
    $organism = implode('_', $parts);
    
    return [$organism, $assembly];
}

/**
 * Load synteny tracks connecting two assemblies
 * 
 * Searches for synteny tracks in both possible directory orderings and
 * filters them based on user access level.
 * 
 * @param string $assembly1 - First assembly name (format: Organism_Assembly)
 * @param string $assembly2 - Second assembly name (format: Organism_Assembly)
 * @param string $user_access_level - User's access level (PUBLIC, COLLABORATOR, IP_IN_RANGE, ADMIN)
 * @return array - Array of synteny track configurations
 */
function loadSyntenyTracks($assembly1, $assembly2, $user_access_level)
{
    $tracks_dir = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/jbrowse2-configs/tracks/synteny';
    
    if (!is_dir($tracks_dir)) {
        return []; // No synteny tracks exist yet
    }
    
    // Synteny tracks can be stored in either order
    // Try both: assembly1_assembly2 and assembly2_assembly1
    $pattern1 = "{$assembly1}_{$assembly2}";
    $pattern2 = "{$assembly2}_{$assembly1}";
    
    $track_files = [];
    
    // Check first pattern
    if (is_dir("$tracks_dir/$pattern1")) {
        $files = glob("$tracks_dir/$pattern1/*/*.json");
        if ($files) {
            $track_files = array_merge($track_files, $files);
        }
    }
    
    // Check second pattern (reversed)
    if (is_dir("$tracks_dir/$pattern2")) {
        $files = glob("$tracks_dir/$pattern2/*/*.json");
        if ($files) {
            $track_files = array_merge($track_files, $files);
        }
    }
    
    if (empty($track_files)) {
        return [];
    }
    
    $filtered_tracks = [];

    // Levels are compared case-insensitively — track JSONs store 'Public', the ladder is
    // keyed 'PUBLIC'. See required_/granted_access_level_value() in lib/functions_access.php.
    $user_level_value = granted_access_level_value($user_access_level);

    foreach ($track_files as $track_file) {
        $track_def = loadJsonFile($track_file, []);

        if (!$track_def) continue;

        // Get track access level
        $track_access_level = $track_def['metadata']['access_level'] ?? null;   // none set = admins only
        $track_level_value = required_access_level_value($track_access_level);

        // Check if user has access
        if ($user_level_value < $track_level_value) {
            continue;
        }

        // COLLABORATOR check: Must have access to at least one of the assemblies
        if (normalize_access_level($user_access_level) === 'COLLABORATOR' && $track_level_value >= 2) {
            $user_access = get_user_access();   // not $_SESSION directly: honours "view as public"
            
            // Parse assembly names
            list($org1, $asm1) = parseAssemblyName($assembly1);
            list($org2, $asm2) = parseAssemblyName($assembly2);
            
            $has_access = false;
            
            // Check if user has access to assembly1
            if (isset($user_access[$org1]) && in_array($asm1, (array)$user_access[$org1])) {
                $has_access = true;
            }
            
            // Check if user has access to assembly2
            if (isset($user_access[$org2]) && in_array($asm2, (array)$user_access[$org2])) {
                $has_access = true;
            }
            
            if (!$has_access) {
                continue;
            }
        }
        
        $track_with_tokens = addTokensToTrack($track_def, null, null);
        
        if ($track_with_tokens) {
            $filtered_tracks[] = $track_with_tokens;
        }
    }
    
    return $filtered_tracks;
}

/**
 * Generate dual-assembly configuration with synteny tracks
 * 
 * Generates JBrowse2 config for comparing two assemblies side-by-side.
 * Includes both assembly definitions, all tracks for both assemblies,
 * and synteny tracks connecting them.
 * 
 * @param string $assembly1 - First assembly (format: Organism_Assembly)
 * @param string $assembly2 - Second assembly (format: Organism_Assembly)
 * @param string $user_access_level - User's access level
 * @return void - Outputs JSON and exits
 */
function generateDualAssemblyConfig($assembly1, $assembly2, $user_access_level)
{
    // Parse assembly names
    list($organism1, $asm1) = parseAssemblyName($assembly1);
    list($organism2, $asm2) = parseAssemblyName($assembly2);
    
    if (!$organism1 || !$asm1 || !$organism2 || !$asm2) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid assembly name format. Use: Organism_Assembly']);
        exit;
    }
    
    // Access first, answered as "not found", so a restricted assembly's existence is not revealed.
    foreach ([[$organism1, $asm1, $assembly1], [$organism2, $asm2, $assembly2]] as [$check_org, $check_asm, $check_name]) {
        if (!moop_jbrowse_can_open_assembly($check_org, $check_asm)) {
            http_response_code(404);
            echo json_encode(['error' => "Assembly not found: $check_name"]);
            exit;
        }
    }

    // Load assembly definitions
    $metadata_path = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/jbrowse2-configs/assemblies';
    $assembly1_file = "$metadata_path/{$organism1}_{$asm1}.json";
    $assembly2_file = "$metadata_path/{$organism2}_{$asm2}.json";
    
    if (!file_exists($assembly1_file)) {
        http_response_code(404);
        echo json_encode(['error' => "Assembly not found: $assembly1"]);
        exit;
    }
    
    if (!file_exists($assembly2_file)) {
        http_response_code(404);
        echo json_encode(['error' => "Assembly not found: $assembly2"]);
        exit;
    }
    
    $assembly1_def = loadJsonFile($assembly1_file, []);
    $assembly2_def = loadJsonFile($assembly2_file, []);
    
    if (!$assembly1_def || !$assembly2_def) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load assembly definitions']);
        exit;
    }
    
    // Build dual-assembly config
    $config = [
        'assemblies' => [
            [
                'name' => $assembly1_def['name'],
                'displayName' => $assembly1_def['displayName'] ?? "{$organism1} ({$asm1})",
                'aliases' => $assembly1_def['aliases'] ?? [$asm1],
                'sequence' => moop_jbrowse_tokenize_sequence($assembly1_def['sequence'] ?? null, $organism1, $asm1)
            ],
            [
                'name' => $assembly2_def['name'],
                'displayName' => $assembly2_def['displayName'] ?? "{$organism2} ({$asm2})",
                'aliases' => $assembly2_def['aliases'] ?? [$asm2],
                'sequence' => moop_jbrowse_tokenize_sequence($assembly2_def['sequence'] ?? null, $organism2, $asm2)
            ]
        ],
        'plugins' => getJBrowse2PluginConfiguration(),
        'configuration' => moop_jbrowse_ui_configuration(),
        'tracks' => [],
        'defaultSession' => [
            'name' => "{$assembly1} vs {$assembly2} Comparison",
            'views' => [
                [
                    'type' => 'LinearSyntenyView',
                    'views' => [
                        [
                            'type' => 'LinearGenomeView',
                            'assemblyNames' => [$assembly1_def['name']],
                            'tracks' => []
                        ],
                        [
                            'type' => 'LinearGenomeView',
                            'assemblyNames' => [$assembly2_def['name']],
                            'tracks' => []
                        ]
                    ],
                    'tracks' => []
                ]
            ]
        ]
    ];
    
    // Load tracks for both assemblies
    $tracks1 = loadFilteredTracks($organism1, $asm1, $user_access_level);
    $tracks2 = loadFilteredTracks($organism2, $asm2, $user_access_level);
    
    // Load synteny tracks connecting these assemblies
    $synteny_tracks = loadSyntenyTracks($assembly1, $assembly2, $user_access_level);
    
    // Combine all tracks
    $config['tracks'] = array_merge($tracks1, $tracks2, $synteny_tracks);
    
    echo json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
