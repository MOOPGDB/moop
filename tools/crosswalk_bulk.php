<?php
/**
 * Rosetta Stone ID Translator: the WHOLE-LIST download (2026-12-08). The page (tools/crosswalk.php)
 * translates up to 500 ids on screen; this writes a TSV for a list of any size -- a whole
 * transcriptome -- in batches of 500, sent as each batch is done.
 *
 * Why batches: the whole dd_Smed_v4 set (38,633 ids) into dd_Smes_v2 + h2 is 173k rows; in ONE
 * moop_crosswalk_translate() call it took 1.7 GB. 500 ids at a time: ~60 MB, ~1.6 s a batch.
 *
 * Who may start one (Sofia, 2026-12-07: "double check humans are launching" it):
 *  - POST only, with the page's CSRF token -- a crawler following links never starts one;
 *  - a FRESH Cloudflare Turnstile token on every request, action 'rosetta_bulk', so a token from
 *    another page cannot stand in (signed-in and institute visitors are not checked, as on the
 *    message form; off when Turnstile is off);
 *  - the 'heavy' rate limit (rate_limit_heavy, config/site_config.php);
 *  - one run at a time per visitor, and at most MOOP_CROSSWALK_BULK_SLOTS on the site at once.
 * Errors before the file starts are JSON ({error}); js/crosswalk.js shows them on the page.
 */
include_once __DIR__ . '/tool_init.php';
require_once __DIR__ . '/../lib/crosswalk.php';
require_once __DIR__ . '/../lib/cache_paths.php';
require_once __DIR__ . '/../lib/download_filename.php';

const MOOP_CROSSWALK_BULK_MAX_IDS = 200000;   // the largest source (dd_Smed_v6) is well under this
const MOOP_CROSSWALK_BULK_BATCH   = 500;
const MOOP_CROSSWALK_BULK_SLOTS   = 3;        // ~60 MB each

// intent: every refusal is a short JSON message the page can show next to the button.
$fail = function (int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $msg]);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, t_plain('This file is made from the Rosetta Stone ID Translator page.'));
if (!verify_csrf_token(get_csrf_token_from_request())) $fail(403, t_plain('This page is out of date. Reload it and try again.'));

$organism = (string) ($_POST['organism'] ?? '');
if (!in_array($organism, moop_crosswalk_visible_organisms(), true)) $fail(404, t_plain('No ID translations for this organism.'));
$cfg     = moop_crosswalk_sources()[$organism];
$sources = moop_crosswalk_source_list($organism);
$into    = array_values(array_intersect(array_map('strval', (array) ($_POST['into'] ?? [])), array_keys($sources)));

// The ids: an uploaded file if one was chosen, else the box on the page.
$text = (string) ($_POST['ids'] ?? '');
$up   = $_FILES['ids_file'] ?? null;
if ($up && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    if ($up['error'] === UPLOAD_ERR_INI_SIZE || $up['error'] === UPLOAD_ERR_FORM_SIZE) $fail(413, t_plain('The file is too large. Split it into smaller files.'));
    if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) $fail(400, t_plain('The file could not be uploaded. Try again.'));
    $text = (string) file_get_contents($up['tmp_name']);
}
$ids = array_values(array_unique(preg_split('/[\s,;]+/', moop_clean_typed_text($text), -1, PREG_SPLIT_NO_EMPTY)));
if (!$ids) $fail(400, t_plain('Paste IDs in the box, or choose a file of IDs.'));
if (count($ids) > MOOP_CROSSWALK_BULK_MAX_IDS) $fail(413, t_plain('That is more than %s IDs. Split the list into smaller files.', number_format(MOOP_CROSSWALK_BULK_MAX_IDS)));

// A fresh human check for THIS request. 'unreachable' (Cloudflare could not be asked) lets it
// through, as the message form does -- the rate limit and the run limits still apply.
$ts = moop_human_check_config();
if ($ts !== null && !is_logged_in()) {
    $token = (string) ($_POST['cf-turnstile-response'] ?? '');
    if ($token === '' || moop_human_check_siteverify($ts['secret_key'], $token, $_SERVER['REMOTE_ADDR'] ?? '', 'rosetta_bulk') === 'fail') {
        $fail(403, t_plain('The check that you are a person did not pass. Wait for it to finish, then press the button again.'));
    }
}

// One run per visitor, a few on the site. flock is released if the process dies, so nothing sticks.
$dir = moop_cache_root() . '/crosswalk_bulk';
if (!moop_ensure_cache_dir($dir)) { error_log('MOOP crosswalk_bulk: cannot create ' . $dir); $fail(500, t_plain('The file could not be made. Please tell us.')); }
$mine_file = $dir . '/visitor_' . sha1(session_id() ?: ($_SERVER['REMOTE_ADDR'] ?? '')) . '.lock';
$mine = @fopen($mine_file, 'c');
if (!$mine || !flock($mine, LOCK_EX | LOCK_NB)) $fail(429, t_plain('A file is already being made for you. Wait for it to finish, then start the next.'));
$slot = null;
for ($i = 0; $i < MOOP_CROSSWALK_BULK_SLOTS && !$slot; $i++) {
    $h = @fopen($dir . "/slot_$i.lock", 'c');
    if ($h && flock($h, LOCK_EX | LOCK_NB)) $slot = $h; elseif ($h) fclose($h);
}
if (!$slot) $fail(503, t_plain('Several files are being made right now. Try again in a minute.'));

// From here on nothing more is read from the session: release it, so the visitor's other tabs
// are not held for the minute this takes.
session_write_close();
set_time_limit(900);
while (ob_get_level()) ob_end_clean();

$always = array_values(array_filter((array) ($cfg['always_show'] ?? []), 'is_string'));
header('Content-Type: text/tab-separated-values; charset=utf-8');
header('Content-Disposition: attachment; filename="' . addcslashes(moop_download_filename('id_translator', [$organism, 'whole_list'], 'tsv'), '"\\') . '"');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');                       // nginx: pass each batch on as it comes
header('X-Moop-Ids: ' . count($ids));                  // the page's progress line
foreach (array_chunk($ids, MOOP_CROSSWALK_BULK_BATCH) as $n => $batch) {
    $r   = moop_crosswalk_translate($organism, $batch, $into, PHP_INT_MAX, true);
    $why = $r['not_found'] ? moop_crosswalk_unlinked($organism, $r['not_found']) : [];
    $nf  = [];
    foreach ($r['not_found'] as $id) $nf[$id] = $why[mb_strtolower($id)] ?? null;
    echo moop_crosswalk_translate_tsv($organism, $r, $always, (bool) $into, ['counts' => true, 'not_found' => $nf, 'header' => $n === 0]);
    flush();
    unset($r, $why, $nf);
    if (connection_aborted()) break;                   // the visitor left: stop working for nobody
}
flock($slot, LOCK_UN); fclose($slot);
flock($mine, LOCK_UN); fclose($mine); @unlink($mine_file);
