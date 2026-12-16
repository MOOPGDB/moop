<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
/**
 * Is nginx's tracks-auth location there and checking? Prints one JSON line {ok, detail}; ok null =
 * not in use. Run by setup-check.php (which does not load the site's runtime config itself), or by
 * hand: php scripts/tracks_auth_probe.php. See moop_tracks_auth_probe_run(), lib/jbrowse/track_allow.php.
 */
require_once __DIR__ . '/../includes/config_init.php';
require_once __DIR__ . '/../includes/access_control.php';     // get_access_level(): no session = PUBLIC
require_once __DIR__ . '/../lib/functions_access.php';
require_once __DIR__ . '/../lib/jbrowse/track_allow.php';

$cfg  = ConfigManager::getInstance();
$host = (string) (parse_url(trim($cfg->getString('public_url', '')), PHP_URL_HOST) ?? '');
echo json_encode(moop_tracks_auth_probe_run($host, moop_url_base())), "\n";
