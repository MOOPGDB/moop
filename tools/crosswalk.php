<?php
/**
 * ID Translator (simrbase: "Rosetta Stone ID Translator") -- paste ids of any kind (older
 * transcriptomes, ESTs, array probes, gene models) and get the reference gene each maps to, plus
 * the ids of that same gene in the sources you pick. Data: the organism's crosswalk.sqlite
 * (lib/crosswalk.php, format docs/CROSSWALK_FORMAT.md). Plan: docs/plans/archive/PLANOSPHERE_PAGE_ROSETTA_PLAN.md
 * step 4. Read-only; a GET form, so a result is a shareable link.
 */
include_once __DIR__ . '/tool_init.php';
require_once __DIR__ . '/../lib/crosswalk.php';
include_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/home_examples.php';

const MOOP_CROSSWALK_MAX_IDS  = 500;
const MOOP_CROSSWALK_MAX_ROWS = 5000;

// The organisms with a crosswalk this visitor may see; ?organism= picks one, else the first.
$organisms = moop_crosswalk_visible_organisms();
$organism = in_array($_GET['organism'] ?? '', $organisms, true) ? (string) $_GET['organism'] : ($organisms[0] ?? '');

$sources  = $organism ? moop_crosswalk_source_list($organism) : [];
$ids_text = moop_clean_typed_text($_GET['ids'] ?? '');   // invisible pasted characters; keeps newlines
$into     = array_values(array_intersect(array_map('strval', (array) ($_GET['into'] ?? [])), array_keys($sources)));
$typed    = array_slice(preg_split('/[\s,;]+/', $ids_text, -1, PREG_SPLIT_NO_EMPTY), 0, MOOP_CROSSWALK_MAX_IDS + 1);
$too_many = count($typed) > MOOP_CROSSWALK_MAX_IDS;
$typed    = array_slice($typed, 0, MOOP_CROSSWALK_MAX_IDS);

$result = null;
$want_tsv = ($_GET['download'] ?? '') === 'tsv';
if ($organism && $typed) {
    $result = moop_crosswalk_translate($organism, $typed, $into, MOOP_CROSSWALK_MAX_ROWS);
}
$cfg = $organism ? moop_crosswalk_sources()[$organism] : [];

// ?download=tsv: the same result as a file, written on the server by the one TSV writer the gene
// page's "Same gene in this species" download also uses (organism, assembly, gene set columns; the
// whole result, not the table's current page/sort; English headings in every language).
if ($want_tsv && $result && $result['rows']) {
    require_once __DIR__ . '/../lib/download_filename.php';
    $__fn = moop_download_filename('id_translator', [$organism], 'tsv');
    header('Content-Type: text/tab-separated-values; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . addcslashes($__fn, '"\\') . '"');
    $__why = moop_crosswalk_unlinked($organism, $result['not_found']);
    $__nf  = [];
    foreach ($result['not_found'] as $__id) $__nf[$__id] = $__why[mb_strtolower($__id)] ?? null;
    echo moop_crosswalk_pairs_tsv($organism, $result, (bool) $into, ['not_found' => $__nf]);
    exit;
}
$tool_title = trim((string) ($cfg['name'] ?? '')) ?: 'Rosetta Stone ID Translator';

echo render_display_page(__DIR__ . '/pages/crosswalk.php', [
    'organism' => $organism, 'organisms' => $organisms, 'sources' => $sources, 'ids_text' => $ids_text,
    // Translate pressed with an empty box (the form always sends ids=): say so. A plain visit (no ids=) does not.
    'ids_missing' => isset($_GET['ids']) && !$typed,
    'source_groups' => $organism ? moop_crosswalk_source_groups($organism) : [],
    'into' => $into, 'result' => $result, 'too_many' => $too_many, 'tool_title' => $tool_title,
    // Why each untranslated id reaches no gene, and where it aligned (crosswalk `unlinked`, 2026-11-19).
    // Per row: the genome browser at the reference gene with both IDs' alignment tracks on ('' = none).
    'browser_links' => ($result && $result['rows']) ? moop_crosswalk_browser_links($organism, $result['rows']) : [],
    'not_found_why' => ($result && $result['not_found']) ? moop_crosswalk_unlinked($organism, $result['not_found']) : [],
    'always' => array_values(array_filter((array) ($cfg['always_show'] ?? []), 'is_string')),
    'source_about' => array_map(fn($c) => (string) ($c['about'] ?? ''), (array) ($cfg['sources'] ?? [])),
    'max_ids' => MOOP_CROSSWALK_MAX_IDS, 'max_rows' => MOOP_CROSSWALK_MAX_ROWS,
    // The whole-list file (tools/crosswalk_bulk.php) asks a fresh Turnstile check of anonymous visitors.
    'bulk_turnstile_key' => (($__ts = moop_human_check_config()) !== null && !is_logged_in()) ? $__ts['site_key'] : '',
    'examples'    => $organism ? moop_curated_examples($organism)['ids'] : [],
    'page_script' => [moop_url_base() . '/js/crosswalk.js', moop_url_base() . '/js/modules/example-fill.js'],
], $tool_title);
