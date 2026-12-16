<?php
/**
 * nginx auth_request for tracks-server files: may THIS visitor's session read this file? If so,
 * mint the per-file token for the server-to-server hop (docs/security/TRACK_FILE_ACCESS.md, "Session mode (no token in the address)").
 *
 * Browser:  GET /api/jbrowse2/tracks-auth?organism=…&assembly=…&file=…   (cookie, no token)
 * nginx:    asks this script (an internal subrequest), passing the original address as
 *           MOOP_ORIGINAL_URI; on 200 takes X-Track-File + X-Track-Token from the answer and
 *           fetches https://<tracks server>/…/tracks.php?file=<X-Track-File>&token=<X-Track-Token>.
 *           The browser never sees the token; the tracks server checks it exactly as before.
 *
 * nginx uses the file name THIS script validated (X-Track-File), never its own parse of the
 * address, so the two can never disagree about which file was approved. The address must hold
 * exactly organism, assembly and file, once each -- anything else is refused.
 *
 * The rule is lib/jbrowse/track_allow.php's: the file must be in this viewer's browser setup.
 * Config: docs/nginx/moop-tracks-auth.conf.example.
 */

// Without nginx's parameter this was requested directly, not as nginx's check: refuse.
$original = (string) ($_SERVER['MOOP_ORIGINAL_URI'] ?? '');
if ($original === '') { http_response_code(403); exit; }

require_once __DIR__ . '/../../includes/config_init.php';
require_once __DIR__ . '/../../lib/jbrowse/track_allow.php';

$asked = moop_track_auth_parse($original);
if ($asked === null) { http_response_code(403); exit; }
[$organism, $assembly, $file] = $asked;

moop_jbrowse_session_readonly();

if (!moop_jbrowse_session_file_allowed($organism, $assembly, 'remote:' . $file)) {
    http_response_code(403);
    exit;
}

try {
    $token = generateTrackToken($organism, $assembly, $file);
} catch (Throwable $e) {
    error_log('track_auth: cannot mint token: ' . $e->getMessage());
    http_response_code(500);
    exit;
}
// Each path segment encoded, slashes kept: nginx puts this into the upstream address as is.
header('X-Track-File: ' . implode('/', array_map('rawurlencode', explode('/', $file))));
header('X-Track-Token: ' . rawurlencode($token));
http_response_code(200);
