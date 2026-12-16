<?php
/**
 * Gene page picture: which genome-browser tracks are drawn on a gene page, per assembly.
 *
 * Site data, edited on Admin -> Manage JBrowse -> "Gene page picture":
 *   metadata/gene_page_tracks.json
 *   {"version": 1,
 *    "assemblies": {"<organism>": {"<assembly>": {
 *        "enabled": true, "title": "Chromatin around this gene", "upstream_bp": 5000, "downstream_bp": 2000,
 *        "tracks": [{"trackId": "...", "file": "combo/x.json", "label": "...", "height_px": 60, "max": 2, "unit": "RPM"}, ...]}}}}
 *
 * Every track gets a FIXED y-range (0..max) and height, the same on every gene, so a tall bump means
 * the same thing on every page (autoscaling made a 0.35 track look as tall as a 4 one, 12-03 mockup).
 * Only PUBLIC bigWig and grouped (combo) tracks may be chosen: one cached picture then serves every
 * visitor, with no per-user access logic in the renderer. The renderer (step 3) checks again at draw
 * time, because a track's access can change after it was chosen here.
 *
 * Plan: docs/plans/GENE_PAGE_TRACK_IMAGE_PLAN_2026-12-03.md.
 */

require_once __DIR__ . '/functions_json.php';
require_once __DIR__ . '/functions_access.php';
require_once __DIR__ . '/cache_paths.php';

const MOOP_GTP_MAX_TRACKS   = 14;   // 12-05: was 12; the NV2 stage set filled it, no room for methylation
const MOOP_GTP_HEIGHT_MIN   = 20;
const MOOP_GTP_HEIGHT_MAX   = 200;
const MOOP_GTP_HEIGHT_DEF   = 60;
// Region around the gene, by the gene's STRAND (upstream = before its start). Regulatory DNA is mostly
// upstream and in introns, so the default is lopsided (Sofia 12-04: Brachyury showed no free upstream).
const MOOP_GTP_UPSTREAM_DEF   = 5000;
const MOOP_GTP_DOWNSTREAM_DEF = 2000;
const MOOP_GTP_FLANK_MAX      = 50000;
const MOOP_GTP_LABEL_MAX    = 60;
/** The scale's unit, written after it in the row label ("scale 0–10 RPM"); optional, from how the bigWig was made. */
const MOOP_GTP_UNIT_MAX     = 12;
/**
 * The gene-page card's title, per assembly (Sofia 12-04). Not "DNA modification": histone marks, p300
 * and Pol II are not DNA. An assembly showing RNA-seq or methylation rows wants its own words.
 */
const MOOP_GTP_TITLE_DEF    = 'Chromatin around this gene';
const MOOP_GTP_TITLE_MAX    = 60;
/** A short gene still gets a readable window (the renderer widens to this). */
const MOOP_GTP_MIN_WIDTH_BP = 5000;

/**
 * A grouped track's files that are SAMPLES (replicates), not input/control.
 * The picture draws one row per grouped track: replicates overlaid (filled), then ONE input file on top
 * as a see-through dark band (Sofia chose this 12-04, demo "7a"): signal above the band = enrichment
 * over control. The other input files stay one click away in the genome browser.
 * ⚠️ Input is recognised by the file's NAME ("Input_gastrula-1", the track-sheet convention) because
 * the sheet carries no role column. A group made only of inputs keeps them all (it IS the control).
 */
function moop_gtp_sample_parts(array $track): array
{
    $subs = array_values($track['adapter']['subadapters'] ?? []);
    $samples = array_values(array_filter($subs, fn($s) => !preg_match('/^input[\s_-]/i', (string)($s['name'] ?? ''))));
    return $samples ?: $subs;
}

/** The one input file drawn in a grouped track's row (the first), or null if the group has none. */
function moop_gtp_input_part(array $track): ?array
{
    $subs = array_values($track['adapter']['subadapters'] ?? []);
    $samples = moop_gtp_sample_parts($track);
    if (count($samples) === count($subs)) return null;          // no inputs, or an all-input group
    foreach ($subs as $s) {
        if (preg_match('/^input[\s_-]/i', (string)($s['name'] ?? ''))) return $s;
    }
    return null;
}

/** Track folders whose tracks can be drawn as a fixed-scale signal. */
const MOOP_GTP_TRACK_DIRS = ['bigwig' => 'bigWig', 'combo' => 'Grouped'];

/**
 * May this track definition be drawn? PUBLIC, and a quantitative signal: a grouped bigWig set
 * (MultiQuantitativeTrack) from combo/, or a single bigWig from bigwig/. The picker lists only these,
 * and the renderer asks again at draw time (access can change after a track was chosen).
 */
function moop_gtp_choosable(array $t, string $dir): bool
{
    if ((string)($t['trackId'] ?? '') === '' || moop_jbrowse_track_access($t) !== 'PUBLIC') return false;
    if ($dir === 'combo')  return ($t['type'] ?? '') === 'MultiQuantitativeTrack';
    if ($dir === 'bigwig') return !empty($t['adapter']['bigWigLocation']);
    return false;
}

/**
 * One chosen track's definition, re-checked: [definition, folder, path] or null when it is gone or no
 * longer choosable. $file is the "bigwig/x.json" the settings recorded at save time (file names are
 * NOT always the trackId -- Congeria's are hashed ids); without it, or if it moved, both folders are
 * searched.
 */
function moop_gtp_track_def(string $organism, string $assembly, string $trackId, string $file = ''): ?array
{
    $base = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/')
          . "/jbrowse2-configs/tracks/$organism/$assembly";
    $check = function (string $dir, string $f) use ($trackId): ?array {
        $t = is_file($f) ? loadJsonFile($f, []) : [];
        if (($t['trackId'] ?? '') !== $trackId) return null;
        return moop_gtp_choosable($t, $dir) ? [$t, $dir, $f] : [];       // [] = found but not choosable
    };
    if (preg_match('#^(bigwig|combo)/([A-Za-z0-9._-]+\.json)$#', $file, $m) && $m[2][0] !== '.') {
        $r = $check($m[1], "$base/$file");
        if ($r !== null) return $r ?: null;
    }
    foreach (array_keys(MOOP_GTP_TRACK_DIRS) as $dir) {               // recorded file gone or renamed
        foreach (glob("$base/$dir/*.json") ?: [] as $f) {
            $r = $check($dir, $f);
            if ($r !== null) return $r ?: null;
        }
    }
    return null;
}

function moop_gtp_file(): string
{
    return rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/gene_page_tracks.json';
}

/** Organism / assembly folder names: the same shape every track path uses. */
function moop_gtp_valid_name(string $s): bool
{
    return $s !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $s) && $s[0] !== '.';
}

/** The whole file, never null. */
function moop_gtp_load_all(): array
{
    $all = loadJsonFile(moop_gtp_file(), []);
    if (!is_array($all) || !is_array($all['assemblies'] ?? null)) {
        $all = ['version' => 1, 'assemblies' => []];
    }
    return $all;
}

/** One assembly's settings, with defaults filled in (enabled=false when never set up). */
function moop_gtp_get(string $organism, string $assembly): array
{
    $one = moop_gtp_load_all()['assemblies'][$organism][$assembly] ?? null;
    return [
        'enabled'  => !empty($one['enabled']),
        'title'    => trim((string)($one['title'] ?? '')) !== '' ? trim((string)$one['title']) : MOOP_GTP_TITLE_DEF,
        'upstream_bp'   => (int)($one['upstream_bp'] ?? MOOP_GTP_UPSTREAM_DEF),
        'downstream_bp' => (int)($one['downstream_bp'] ?? MOOP_GTP_DOWNSTREAM_DEF),
        'tracks'   => is_array($one['tracks'] ?? null) ? array_values($one['tracks']) : [],
    ];
}

/**
 * Tracks of this assembly that may be chosen, keyed by trackId: PUBLIC bigWig and combo tracks.
 * parts = replicate files drawn, inputs = input files in the group (the first is drawn as a band).
 * @return array<string, array{trackId:string,name:string,kind:string,file:string,technique:string,
 *                             stage:string,source:string,category:string,parts:int,inputs:int}>
 */
function moop_gtp_candidates(string $organism, string $assembly): array
{
    if (!moop_gtp_valid_name($organism) || !moop_gtp_valid_name($assembly)) return [];
    $base = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/')
          . "/jbrowse2-configs/tracks/$organism/$assembly";
    $out = [];
    foreach (MOOP_GTP_TRACK_DIRS as $dir => $kind) {
        foreach (glob("$base/$dir/*.json") ?: [] as $file) {
            $t = loadJsonFile($file, []);
            $id = (string)($t['trackId'] ?? '');
            if (!moop_gtp_choosable($t, $dir)) continue;
            $g = $t['metadata']['google_sheets_metadata'] ?? [];
            $out[$id] = [
                'trackId'   => $id,
                'name'      => (string)($t['name'] ?? $id),
                'kind'      => $kind,
                'file'      => "$dir/" . basename($file),
                'technique' => (string)($g['technique'] ?? ''),
                'stage'     => (string)($g['stage'] ?? ''),
                'source'    => (string)($g['source'] ?? ''),
                'category'  => implode(' / ', array_map('strval', (array)($t['category'] ?? []))),
                'parts'     => $dir === 'combo' ? count(moop_gtp_sample_parts($t)) : 1,
                // A group with no single stage (all-stage groups, time series, mutants over time points)
                // would blend different samples into one overlaid row: the picker warns.
                'mixed'     => $dir === 'combo' && trim((string)($g['stage'] ?? '')) === '',
                'inputs'    => $dir === 'combo' ? count($t['adapter']['subadapters'] ?? []) - count(moop_gtp_sample_parts($t)) : 0,
            ];
        }
    }
    uasort($out, fn($a, $b) => [$a['technique'], $a['name']] <=> [$b['technique'], $b['name']]);
    return $out;
}

/**
 * Check and normalise what the admin page sent. Never trusts the browser: every trackId must be a
 * current PUBLIC candidate of THIS assembly.
 * @return array{ok:bool, errors:string[], settings?:array}
 */
function moop_gtp_validate(string $organism, string $assembly, array $in): array
{
    $errors = [];
    if (!moop_gtp_valid_name($organism) || !moop_gtp_valid_name($assembly)) {
        return ['ok' => false, 'errors' => ['Unknown organism or assembly.']];
    }
    $candidates = moop_gtp_candidates($organism, $assembly);

    $flank = [];
    foreach (['upstream_bp' => ['Upstream', MOOP_GTP_UPSTREAM_DEF], 'downstream_bp' => ['Downstream', MOOP_GTP_DOWNSTREAM_DEF]] as $k => [$what, $def]) {
        $v = filter_var($in[$k] ?? $def, FILTER_VALIDATE_INT);
        if ($v === false || $v < 0 || $v > MOOP_GTP_FLANK_MAX) {
            $errors[] = "$what region must be a whole number from 0 to " . number_format(MOOP_GTP_FLANK_MAX) . ' bp.';
            $v = $def;
        }
        $flank[$k] = (int)$v;
    }

    $title = trim(preg_replace('/\s+/', ' ', (string)($in['title'] ?? '')));
    if ($title === '') $title = MOOP_GTP_TITLE_DEF;
    if (mb_strlen($title) > MOOP_GTP_TITLE_MAX) {
        $errors[] = 'The card title is longer than ' . MOOP_GTP_TITLE_MAX . ' characters.';
    }

    $tracks = [];
    $seen   = [];
    $list   = is_array($in['tracks'] ?? null) ? array_values($in['tracks']) : [];
    if (count($list) > MOOP_GTP_MAX_TRACKS) {
        $errors[] = 'At most ' . MOOP_GTP_MAX_TRACKS . ' tracks: a taller picture is slow to draw and hard to read.';
    }
    foreach (array_slice($list, 0, MOOP_GTP_MAX_TRACKS) as $i => $t) {
        $n  = $i + 1;
        $id = (string)($t['trackId'] ?? '');
        if (!isset($candidates[$id])) {
            $errors[] = "Track $n is not a public bigWig or grouped track of this assembly (it may have been removed or made non-public).";
            continue;
        }
        if (isset($seen[$id])) { $errors[] = "Track $n (" . $candidates[$id]['name'] . ') is listed twice.'; continue; }
        $seen[$id] = true;

        $label = trim(preg_replace('/\s+/', ' ', (string)($t['label'] ?? '')));
        if ($label === '') $label = $candidates[$id]['name'];
        if (mb_strlen($label) > MOOP_GTP_LABEL_MAX) {
            $errors[] = "Track $n: label is longer than " . MOOP_GTP_LABEL_MAX . ' characters.';
        }

        $h = filter_var($t['height_px'] ?? MOOP_GTP_HEIGHT_DEF, FILTER_VALIDATE_INT);
        if ($h === false || $h < MOOP_GTP_HEIGHT_MIN || $h > MOOP_GTP_HEIGHT_MAX) {
            $errors[] = "Track $n: height must be " . MOOP_GTP_HEIGHT_MIN . '–' . MOOP_GTP_HEIGHT_MAX . ' pixels.';
        }

        // The fixed top of the scale. Required: without it every gene autoscales and heights mean nothing.
        $max = filter_var($t['max'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($max === false || !is_finite($max) || $max <= 0) {
            $errors[] = "Track $n (" . $label . '): set a scale maximum greater than 0.';
        }

        // Unit of the scale (RPM, %, CPM...): as the bigWig was made -- the sheet has no column for it.
        $unit = trim(preg_replace('/\s+/', ' ', (string)($t['unit'] ?? '')));
        if (mb_strlen($unit) > MOOP_GTP_UNIT_MAX || ($unit !== '' && !preg_match('/^[\p{L}\p{N} %\/._-]+$/u', $unit))) {
            $errors[] = "Track $n: the unit must be up to " . MOOP_GTP_UNIT_MAX . ' letters, numbers or % / . - (for example RPM, CPM or %).';
        }

        // file: where the definition lives, from the server's own list (never from the browser).
        $tracks[] = ['trackId' => $id, 'file' => $candidates[$id]['file'], 'label' => $label,
                     'height_px' => (int)$h, 'max' => (float)$max, 'unit' => $unit];
    }

    $enabled = !empty($in['enabled']) && $in['enabled'] !== 'false';
    if ($enabled && !$tracks && !$errors) {
        $errors[] = 'Choose at least one track before showing the picture on gene pages.';
    }
    if ($errors) return ['ok' => false, 'errors' => $errors];
    return ['ok' => true, 'errors' => [], 'settings' => [
        'enabled' => $enabled, 'title' => $title, 'upstream_bp' => $flank['upstream_bp'], 'downstream_bp' => $flank['downstream_bp'],
        'tracks' => $tracks,
    ]];
}

/** Save one assembly's (already validated) settings. Locked read-modify-write of the whole file. */
function moop_gtp_save(string $organism, string $assembly, array $settings): array
{
    $file = moop_gtp_file();
    // The lock lives in the cache, not next to the file: metadata/ is site data (and a stray
    // .lock there would show in git status).
    $fh = @fopen(rtrim(moop_cache_root(), '/') . '/gene_page_tracks.lock', 'c');
    if (!$fh || !flock($fh, LOCK_EX)) {
        return ['ok' => false, 'error' => 'Could not lock the settings file (is the cache folder writable by the web server?)'];
    }
    try {
        $all = moop_gtp_load_all();
        $all['version'] = 1;
        if (!$settings['enabled'] && !$settings['tracks']) {
            unset($all['assemblies'][$organism][$assembly]);       // nothing left to keep
            if (empty($all['assemblies'][$organism])) unset($all['assemblies'][$organism]);
        } else {
            $all['assemblies'][$organism][$assembly] = $settings;
        }
        $tmp = "$file.tmp";
        // Checked write (bug_silent_write_failures): a failed save must never read as success.
        if (saveJsonFile($tmp, $all) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'Could not write ' . basename($file) . ' (is the metadata folder writable by the web server?)'];
        }
        @chmod($file, 0660);
        return ['ok' => true];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Assemblies that have at least one choosable track: [{organism, assembly, n, configured, enabled}]. */
function moop_gtp_assembly_list(): array
{
    $base = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/jbrowse2-configs/tracks';
    $all  = moop_gtp_load_all()['assemblies'];
    $out  = [];
    foreach (glob("$base/*/*", GLOB_ONLYDIR) ?: [] as $dir) {
        $asm = basename($dir); $org = basename(dirname($dir));
        // Cheap test first (any file at all); the full public count happens when one is opened.
        if (!glob("$dir/bigwig/*.json") && !glob("$dir/combo/*.json")) continue;
        $cfg = $all[$org][$asm] ?? null;
        $out[] = ['organism' => $org, 'assembly' => $asm,
                  'configured' => count($cfg['tracks'] ?? []), 'enabled' => !empty($cfg['enabled'])];
    }
    return $out;
}
