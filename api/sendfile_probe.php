<?php
/**
 * Probe for lib/send_file.php: asks nginx (X-Accel-Redirect) to send organisms/.moop_sendfile_probe,
 * a random token that moop_sendfile_probe() has just written there. Nothing else, no session.
 *
 * The prober reads the answer: the token = nginx sends files from organisms/ (internal location
 * deployed, file readable through its group); 404 = location not deployed; 403 = nginx cannot read
 * it; 204 = not nginx at all (Apache), so PHP keeps sending downloads.
 *
 * Harmless to anyone else who calls it: the file holds only the last token.
 */

include_once __DIR__ . '/../includes/config_init.php';
require_once __DIR__ . '/../lib/send_file.php';

while (ob_get_level() > 0) ob_end_clean();

if (stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== 0) {
    http_response_code(204);
    exit;
}
$org = moop_sendfile_organisms_dir();
if ($org === null || !is_file("$org/" . MOOP_SENDFILE_PROBE_NAME)) {
    http_response_code(410);
    exit;
}
header('Content-Type: text/plain');
header('Cache-Control: no-store');
header('X-Accel-Redirect: ' . moop_sendfile_internal_uri($org, "$org/" . MOOP_SENDFILE_PROBE_NAME));
exit;
