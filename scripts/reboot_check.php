<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
/**
 * Is THIS site busy right now? One site's half of scripts/reboot_check.sh (which runs it once per
 * MOOP checkout on the host, from that checkout, so each site reads its own cache and settings).
 *
 *   php scripts/reboot_check.php [--minutes=10]
 *   php scripts/reboot_check.php --cache-root   # print this site's cache directory
 *
 * Reads only what the site already records -- nothing here needs root:
 *   - visitors in the last N minutes, from the per-request log ({cache}/metrics/requests-*.tsv),
 *     sorted by the System Monitor's own rules (moop_metrics_visitors): crawlers, form bots,
 *     one-page bots and this machine's own checks are left out; logged-in users and people on
 *     the institute network are kept apart from anonymous visitors.
 *   - BLAST / Primer BLAST searches running or waiting in the queue (lib/blast_queue.php)
 *   - background BLAST jobs not yet finished (lib/blast_jobs.php)
 *   - genome-browser pictures waiting for the moop-jbimg service (lib/jbimg.php)
 *
 * Exit: 0 = quiet, 1 = busy (someone would notice a reboot), 3 = could not tell.
 * Anonymous visitors are listed but do not make a site busy: they would see a few minutes of
 * downtime and reload, while a logged-in user or a running search loses work.
 */

// Intent: run from any directory, reading the checkout this file lives in
chdir(dirname(__DIR__));
require_once 'includes/config_init.php';
require_once 'lib/cache_paths.php';
require_once 'lib/request_metrics.php';
require_once 'lib/blast_queue.php';
require_once 'lib/blast_jobs.php';
require_once 'lib/jbimg.php';

$opts    = getopt('', ['minutes:', 'cache-root']);
// Intent: lets reboot_check.sh find the host's security report without a second bootstrap
if (isset($opts['cache-root'])) { echo moop_cache_root(), "\n"; exit(0); }
$minutes = max(1, (int)($opts['minutes'] ?? 10));
$busy    = [];   // reasons a reboot should wait
$notes   = [];   // worth knowing, not a reason to wait
$unknown = [];   // could not read something

// Intent: "3 min ago" is what the reader needs, not a timestamp
$ago = fn(float $ts) => max(0, (int)round((time() - $ts) / 60)) . ' min ago';

// --- 1. Visitors -------------------------------------------------------------------------------
if (!is_dir(moop_metrics_dir())) {
    $unknown[] = 'no request log (' . moop_metrics_dir() . ')';
} else {
    $v = moop_metrics_visitors(moop_metrics_rows_since($minutes * 60));
    $users = $internal = $anon = [];
    foreach ($v['people'] as $p) {
        if ($p['kind'] === 'user')         $users[]    = $p['user'] . ' (' . $ago($p['last']) . ')';
        elseif ($p['kind'] === 'internal') $internal[] = $ago($p['last']);
        else                               $anon[]     = $p['last'];
    }
    if ($users)    $busy[]  = count($users) . ' logged-in user(s): ' . implode(', ', $users);
    if ($internal) $busy[]  = count($internal) . ' visitor(s) on the institute network, last ' . min($internal);
    if ($anon)     $notes[] = count($anon) . ' anonymous visitor(s), last ' . $ago(max($anon));
    $crawl = array_sum(array_column($v['crawlers'], 'requests'));
    if ($crawl)    $notes[] = "$crawl crawler request(s) (ignored)";
    if (!$users && !$internal && !$anon) $notes[] = "no visitors in the last $minutes min";
}

// --- 2. BLAST / Primer BLAST queue -------------------------------------------------------------
$q = blast_queue_snapshot();
if (!$q['ok'])            $unknown[] = 'BLAST queue directory unreadable';
elseif ($q['running'])    $busy[] = $q['running'] . ' BLAST/primer search(es) running';
if ($q['ok'] && $q['waiting']) $busy[] = $q['waiting'] . ' BLAST/primer search(es) waiting in the queue';

// Background jobs: the worker holds a lock while it runs; only the last hour can still be live
$jobs = 0;
if (($root = blast_jobs_dir()) !== '') {
    foreach (glob("$root/*/request.json") ?: [] as $req) {
        if (time() - filemtime($req) > 3600 || is_file(dirname($req) . '/result.json')) continue;
        $state = blast_job_state(basename(dirname($req)))['state'];
        if (in_array($state, ['starting', 'waiting', 'running'], true)) $jobs++;
    }
}
if ($jobs) $busy[] = "$jobs background BLAST job(s) not finished";

// --- 3. Genome-browser picture service ---------------------------------------------------------
$jq = moop_jbimg_queue_dir();
if (is_dir($jq)) {
    $pending = array_filter(scandir($jq) ?: [], fn($f) => $f[0] !== '.');
    if ($pending) $busy[] = count($pending) . ' genome-browser picture(s) being drawn';
} // no queue = service not set up for this site; nothing can be lost

// --- Report ------------------------------------------------------------------------------------
foreach ($busy as $line)    echo "  WAIT  $line\n";
foreach ($unknown as $line) echo "  ??    $line\n";
foreach ($notes as $line)   echo "  ok    $line\n";
if (!$busy && !$unknown) echo "  ok    no searches or pictures in progress\n";
exit($busy ? 1 : ($unknown ? 3 : 0));
