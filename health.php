<?php
/**
 * health.php — is this site up? For an outside uptime monitor (Stowers IT runs UptimeRobot, 2026-12-18).
 *
 * Answers "200 ok" when the site can serve a visitor, "503 fail: <check>" when it cannot. Meant to be
 * asked about once a minute from outside, so it must stay cheap and must never be gated:
 *
 *  - It loads config only (config_init.php), NOT access_control.php. So no session, no login, no
 *    human check (a monitor cannot pass Turnstile — until now every UptimeRobot check ended in a 403),
 *    and no line in the request log (it would swamp the System Monitor's visitor and bot counts).
 *  - It shows no data and no paths: only the name of the check that failed.
 *
 * Checks, in the order a visitor depends on them:
 *   php       — this file ran at all (php-fpm up, files readable)
 *   database  — the organism folder can be listed, and one organism database (if the site has any)
 *               opens read-only and answers a query
 *   cache     — the cache directory exists and the web server can write to it
 *   disk      — the cache disk has at least 1 GB free
 *
 * Note: nginx's php.conf replaces a PHP 503 with /50x.html, so where that file is missing a monitor
 * sees 404 instead of "fail: <check>". Either way it is not 200 "ok", which is what a monitor tests.
 */

include_once __DIR__ . '/includes/config_init.php';
require_once __DIR__ . '/lib/functions_database.php';

// Intent: a monitor must never see a cached answer, and nothing here is worth indexing.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

/** Run the checks; return the name of the first one that fails, or null when all pass. */
function moop_health_failure(): ?string {
    $config = ConfigManager::getInstance();

    // database: the first organism with a database stands for all of them (same disk, same SQLite).
    // A site may hold no organism databases at all (Planosphere's data lives on SIMRbase), so "none
    // found" is not a failure -- but an organism folder we cannot even list is.
    $db_file = null;
    $org_dir = $config->getPath('organism_data');
    $names   = @scandir($org_dir);
    if ($names === false) return 'database';
    foreach ($names as $name) {
        if ($name === '' || $name[0] === '.') continue;
        if (is_file(organism_db_path($name))) { $db_file = organism_db_path($name); break; }
    }
    if ($db_file !== null) try {
        $dbh = new PDO('sqlite:' . $db_file, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_ERRMODE           => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT           => 5,
        ]);
        $dbh->query('SELECT 1 FROM sqlite_master LIMIT 1')->fetchColumn();
    } catch (Throwable $e) {
        return 'database';
    }

    // cache: asked from php-fpm, so is_writable() answers for the web user (CLAUDE.md §11).
    $cache = moop_cache_root();
    if (!is_dir($cache) || !is_writable($cache)) return 'cache';

    // disk: a full cache disk breaks BLAST, downloads and the genome browser before anything shows.
    $free = @disk_free_space($cache);
    if ($free !== false && $free < 1024 ** 3) return 'disk';

    return null;
}

$failed = moop_health_failure();
if ($failed === null) {
    echo "ok\n";
} else {
    http_response_code(503);
    echo "fail: $failed\n";
}
