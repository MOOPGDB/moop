<?php
/**
 * MOOP Mega Search (MOOPmart)
 *
 * Filter-based bulk export of gene features, annotations, and sequences
 * across organisms, assemblies, and gene sets.
 */

include_once __DIR__ . '/tool_init.php';
include_once __DIR__ . '/../includes/layout.php';
include_once __DIR__ . '/../lib/extract_search_helpers.php';
include_once __DIR__ . '/../lib/blast_functions.php';
include_once __DIR__ . '/../lib/moopmart_functions.php';
include_once __DIR__ . '/../lib/moop_functions.php';
require_once __DIR__ . '/../lib/expression_functions.php';

$organism_data = $config->getPath('organism_data');
$siteTitle     = $config->getString('siteTitle');

// The organism selector: tree, display info and what to pre-select from where the visitor came
// (organism / assembly / gene set / group / organisms[]). Shared with Annotation Search.
require_once __DIR__ . '/../lib/scope_selector.php';
$scope          = moop_scope_selector_data();
$scope_context  = moop_scope_context_from_request($scope);
$all_accessible = flattenSourcesList($scope['sources_by_group']);

// Load annotation type colors and descriptions from config
$metadata_path   = $config->getPath('metadata_path');
$ann_config_file = "$metadata_path/annotation_config.json";
$ann_types_config = [];
$ann_type_info    = [];
if (file_exists($ann_config_file)) {
    $ann_cfg = loadJsonFile($ann_config_file, []);
    $ann_types_config = $ann_cfg['annotation_types'] ?? [];
    foreach ($ann_types_config as $type => $data) {
        $ann_type_info[$type] = [
            'color'       => $data['color']       ?? 'secondary',
            'description' => $data['description'] ?? '',
        ];
    }
}

// Collect annotation sources grouped by type (for the panel) and flat (for the filter dropdown)
$annotation_source_types = []; // [type => ['color'=>..., 'sources'=>[name,...]]]
$annotation_source_names = []; // flat sorted list
$seen_orgs = [];
foreach ($all_accessible as $src) {
    $org = $src['organism'];
    if (isset($seen_orgs[$org])) continue;
    $seen_orgs[$org] = true;
    $data = moop_load_annotation_sources_cache($org);
    if ($data === null) continue;
    foreach ($data as $type => $sources) {
        if (!isset($annotation_source_types[$type])) {
            $annotation_source_types[$type] = [
                'color'   => $ann_types_config[$type]['color'] ?? 'secondary',
                'sources' => [],
            ];
        }
        foreach ($sources as $s) {
            $name = $s['name'];
            if (!in_array($name, $annotation_source_types[$type]['sources'], true)) {
                $annotation_source_types[$type]['sources'][] = $name;
            }
            $annotation_source_names[$name] = true;
        }
    }
}
$ann_order = array_keys($ann_type_info);
uksort($annotation_source_types, function ($a, $b) use ($ann_order) {
    $ai = array_search($a, $ann_order);
    $bi = array_search($b, $ann_order);
    if ($ai === false && $bi === false) return strcmp($a, $b);
    if ($ai === false) return 1;
    if ($bi === false) return -1;
    return $ai - $bi;
});
$annotation_source_names = array_keys($annotation_source_names);
sort($annotation_source_names);

// A link can pre-fill the first annotation criterion: ?annotation=GO:0006629[&annotation_source=...]
// [&annotation_sub=1 -- and its more specific terms]
// (a GO term page sends visitors here). Only a plain accession, and only a source this page
// lists; anything else is ignored, never echoed.
$prefill_annotation = ['acc' => '', 'src' => '', 'sub' => !empty($_GET['annotation_sub'])];
$_acc = trim((string) ($_GET['annotation'] ?? ''));
if (preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,63}$/', $_acc)) $prefill_annotation['acc'] = $_acc;
$_src = (string) ($_GET['annotation_source'] ?? '');
if ($_src !== '' && in_array($_src, $annotation_source_names, true)) $prefill_annotation['src'] = $_src;
unset($_acc, $_src);
// A link made by "Copy link to this search" (Step 4) carries the whole search and shared=1. The
// page fills itself in from it (js/modules/moopmart.js, applySharedLink) and says so at the top.
$shared_link = !empty($_GET['shared']);
// ...and tick annotation types for the TSV's annotation columns: ?annotation_columns[]=Gene Ontology
// (a GO term page sends its genes WITH their GO terms). Only types this page lists.
$prefill_ann_types = array_values(array_intersect(array_map('strval', (array) ($_GET['annotation_columns'] ?? [])),
                                                  array_keys($annotation_source_types)));
// ...or single sources, when a whole type would be too much: ?annotation_column_sources[]=KEGG Orthology (eggNOG)
// (KEGG pathway links send the KO only, not every gene-family source). Only sources this page lists.
$prefill_ann_sources = array_values(array_intersect(array_map('strval', (array) ($_GET['annotation_column_sources'] ?? [])),
                                                    $annotation_source_names));

// Curated anatomical expression (e.g. PAGE) is offered as one more annotation COLUMN for the
// organisms that have it. Not a filter source ($annotation_source_names): the filters query
// organism.sqlite, and these terms live in their own file.
$anatomy_organisms = moopmartAnatomyOrganisms(array_keys($seen_orgs));
if ($anatomy_organisms) {
    $annotation_source_types[MOOPMART_ANATOMY_TYPE] = ['color' => 'success', 'sources' => [MOOPMART_ANATOMY_SOURCE]];
}

// Gene sets this visitor can open that have expression data, as "org|asm|gene_set" keys (the
// source-key format). Step 4 offers "Send to Expression" only for these: a heatmap is one gene set.
$expression_gene_sets = array_map(fn($gs) => "{$gs['organism']}|{$gs['assembly']}|{$gs['gene_set']}",
    moop_expression_gene_sets($config->getPath('organism_data')));

// Chr names are loaded dynamically via API when exactly one assembly is selected.
// No pre-loading here — avoids reading N×M cache files on every page load.

echo render_display_page(
    __DIR__ . '/pages/moopmart.php',
    [
        'ann_type_info'           => $ann_type_info,
        'scope'                   => $scope,
        'annotation_source_types'  => $annotation_source_types,
        'anatomy_organisms'        => $anatomy_organisms,
        'prefill_annotation'       => $prefill_annotation,
        'prefill_ann_types'        => $prefill_ann_types,
        'prefill_ann_sources'      => $prefill_ann_sources,
        'shared_link'              => $shared_link,
        'annotation_source_names'  => $annotation_source_names,
        'siteTitle'               => $siteTitle,
        // scope-selector BEFORE moopmart.js: moopmart.js calls initScopeSelector().
        'page_script'             => [moop_url_base() . "/js/modules/scope-selector.js",
                                      moop_url_base() . "/js/modules/moopmart.js"],
        'inline_scripts'          => [
            'const annotationSources = ' . json_encode($annotation_source_names) . ';',
            "const moopSite = '" . moop_url_base() . "';",
            "const siteTitle = '"        . addslashes($siteTitle)                . "';",
            'const scopeContext = '      . json_encode($scope_context, JSON_HEX_TAG | JSON_HEX_AMP) . ';',
            'const expressionGeneSets = ' . json_encode($expression_gene_sets) . ';',
            'const expressionMaxGenes = ' . MOOP_EXPRESSION_TOOL_MAX_GENES      . ';',
        ],
    ],
    'MOOPmart — Data Exporter'
);
