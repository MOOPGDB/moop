<?php
/**
 * Track files on THIS server (data/tracks/) for a visitor's genome browser, decided by their
 * session -- no token in the address (lib/jbrowse/track_allow.php, docs/security/TRACK_FILE_ACCESS.md).
 *
 * The file must be listed in the browser setup api/jbrowse2/config.php would build for this
 * visitor for the assembly the address names. Serving, path checks and Range are tracks.php's --
 * one copy. A request WITH a token is checked exactly as tracks.php checks it.
 *
 * GET ?organism=&assembly=&file={path under data/tracks}
 */
require_once __DIR__ . '/../../includes/config_init.php';
require_once __DIR__ . '/../../lib/request_metrics.php';   // System Monitor
moop_metrics_register();

if (($_GET['token'] ?? '') === '') {
    require_once __DIR__ . '/../../lib/jbrowse/track_allow.php';
    moop_jbrowse_session_readonly();
    $SESSION_CHECK = function (string $file): bool {
        return moop_jbrowse_session_file_allowed((string) ($_GET['organism'] ?? ''), (string) ($_GET['assembly'] ?? ''), 'tracks:' . $file);
    };
}

require __DIR__ . '/tracks.php';
