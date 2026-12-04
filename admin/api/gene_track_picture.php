<?php
/**
 * Admin API: the gene page picture settings (lib/gene_track_picture.php).
 *
 *   POST action=list                         -> assemblies that have bigWig/grouped tracks
 *   POST action=load  organism, assembly     -> settings + choosable tracks + limits
 *   POST action=save  organism, assembly, settings (JSON)
 *
 * admin_init.php: admin role + CSRF on every POST (csrf.js sends the token).
 */
require_once __DIR__ . '/../admin_init.php';
require_once __DIR__ . '/../../lib/gene_track_picture.php';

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
        ],
    ]);
}

if ($action === 'save') {
    $in = json_decode((string)($_POST['settings'] ?? ''), true);
    if (!is_array($in)) gtp_reply(['ok' => false, 'errors' => ['Nothing to save (bad request).']], 400);
    $v = moop_gtp_validate($organism, $assembly, $in);
    if (!$v['ok']) gtp_reply(['ok' => false, 'errors' => $v['errors']], 422);
    $r = moop_gtp_save($organism, $assembly, $v['settings']);
    if (!$r['ok']) gtp_reply(['ok' => false, 'errors' => [$r['error']]], 500);
    gtp_reply(['ok' => true, 'settings' => $v['settings']]);
}

gtp_reply(['ok' => false, 'error' => 'Unknown action'], 400);
