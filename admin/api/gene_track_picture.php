<?php
/**
 * Admin API: the gene page picture settings (lib/gene_track_picture.php).
 *
 *   POST action=list                         -> assemblies that have bigWig/grouped tracks
 *   POST action=load  organism, assembly     -> settings + choosable tracks + limits
 *   POST action=save  organism, assembly, settings (JSON)
 *   POST action=preview organism, assembly, gene  -> draws with the SAVED settings, even before
 *                                                   "Show on gene pages" is on; {ok, svg (base64), ms}
 *   POST action=clear   organism, assembly        -> forgets every drawn picture of the assembly
 *                                                   ("Redraw all pictures": a bigWig replaced under
 *                                                   the same name is invisible to the cache key)
 *
 * admin_init.php: admin role + CSRF on every POST (csrf.js sends the token).
 */
require_once __DIR__ . '/../admin_init.php';
require_once __DIR__ . '/../../lib/gene_track_picture_draw.php';
require_once __DIR__ . '/../../lib/gene_lookup.php';

header('Content-Type: application/json');

function gtp_reply(array $body, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') gtp_reply(['ok' => false, 'error' => 'POST only'], 405);

$action   = (string)($_POST['action'] ?? '');
$organism = (string)($_POST['organism'] ?? '');
$assembly = (string)($_POST['assembly'] ?? '');

if ($action === 'list') {
    gtp_reply(['ok' => true, 'assemblies' => moop_gtp_assembly_list()]);
}

if (!moop_gtp_valid_name($organism) || !moop_gtp_valid_name($assembly)) {
    gtp_reply(['ok' => false, 'error' => 'Unknown organism or assembly.'], 400);
}

if ($action === 'load') {
    $settings   = moop_gtp_get($organism, $assembly);
    $candidates = moop_gtp_candidates($organism, $assembly);
    // Say plainly if a saved track is no longer choosable (removed from the sheet, made non-public).
    foreach ($settings['tracks'] as &$t) {
        $t['missing'] = !isset($candidates[$t['trackId']]);
    }
    unset($t);
    gtp_reply([
        'ok'         => true,
        'settings'   => $settings,
        'candidates' => array_values($candidates),
        'limits'     => [
            'max_tracks' => MOOP_GTP_MAX_TRACKS, 'height_min' => MOOP_GTP_HEIGHT_MIN,
            'height_max' => MOOP_GTP_HEIGHT_MAX, 'height_def' => MOOP_GTP_HEIGHT_DEF,
            'flank_max'  => MOOP_GTP_FLANK_MAX,  'label_max'  => MOOP_GTP_LABEL_MAX,
            'min_width'  => MOOP_GTP_MIN_WIDTH_BP,
            'title_def'  => MOOP_GTP_TITLE_DEF,  'unit_max' => MOOP_GTP_UNIT_MAX,  'title_max'  => MOOP_GTP_TITLE_MAX,
        ],
    ]);
}

if ($action === 'save') {
    $in = json_decode((string)($_POST['settings'] ?? ''), true);
    if (!is_array($in)) gtp_reply(['ok' => false, 'errors' => ['Nothing to save (bad request).']], 400);
    $v = moop_gtp_validate($organism, $assembly, $in);
    if (!$v['ok']) gtp_reply(['ok' => false, 'errors' => $v['errors']], 422);
    $r = moop_gtp_save($organism, $assembly, $v['settings']);
    if (!$r['ok']) gtp_reply(['ok' => false, 'errors' => [$r['error']]], 422);   // not 5xx: nginx hides those bodies
    gtp_reply(['ok' => true, 'settings' => $v['settings']]);
}

if ($action === 'preview') {
    $settings = moop_gtp_get($organism, $assembly);
    if (!$settings['tracks']) gtp_reply(['ok' => false, 'error' => 'Save at least one track first.'], 422);
    $gene_in = trim((string)($_POST['gene'] ?? ''));
    $lookup  = moop_gene_lookup($organism, $gene_in, $assembly);
    if (($lookup['status'] ?? '') === 'choose') {
        gtp_reply(['ok' => false, 'error' => "$gene_in is in more than one gene set of this assembly; use the gene's own ID."], 422);
    }
    if (($lookup['status'] ?? '') !== 'ok') gtp_reply(['ok' => false, 'error' => "No gene $gene_in in this assembly."], 404);
    $row = $lookup['row'];
    session_write_close();                           // the drawing can take a while
    $r = moop_gtp_picture($organism, $assembly, (string)$row['gene_set_name'], (string)$row['feature_uniquename'],
                          true, $settings, !empty($_POST['redraw']));
    if (!$r['ok']) gtp_reply(['ok' => false, 'error' => $r['error'] ?? 'Not drawn.'], 422);   // not 5xx: nginx hides those bodies
    gtp_reply(['ok' => true, 'gene' => $row['feature_uniquename'], 'gene_set' => $row['gene_set_name'],
               'drawn' => !empty($r['drawn']), 'ms' => $r['ms'] ?? 0,
               'svg' => base64_encode(gzdecode((string)file_get_contents($r['file'])))]);
}

if ($action === 'clear') {
    gtp_reply(['ok' => true, 'removed' => moop_gtp_clear_cache($organism, $assembly)]);
}

gtp_reply(['ok' => false, 'error' => 'Unknown action'], 400);
