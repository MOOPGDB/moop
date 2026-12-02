<?php
/**
 * All MOOP sites on this machine, and what each one needs an admin to look at.
 *
 * Admin -> All sites (admin/all_sites.php). Sofia checks simrbase daily but not Planosphere or
 * Cutting Class, so a problem or a visitor's message there could sit unseen (work list, 11-25).
 * This page reads only what each site has ALREADY saved -- its housekeeping status file, its
 * error log, its message inbox -- so it runs no checks and loads fast. Each alert links to the
 * admin page on THAT site that deals with it.
 *
 * Who sees which site: you see a site only if your username is an ADMIN in that site's own
 * users file. No setting to keep in step: an admin of one site sees that site alone, and a
 * person who administers all of them (same username on each) sees them all.
 *
 * Sites are found the way scripts/update_sites.sh finds them: every folder beside this one that
 * is a MOOP checkout. A new site appears without configuration.
 */

require_once __DIR__ . '/housekeeping.php';      // housekeeping_health(), housekeeping_ago()
require_once __DIR__ . '/functions_errorlog.php'; // moop_error_log_key()
require_once __DIR__ . '/feedback.php';           // moop_feedback_new_count()

/** Every MOOP checkout beside this one (this one included): list of absolute folder paths. */
function moop_fleet_site_dirs(?string $parent = null): array {
    $parent = $parent ?? dirname(dirname(__DIR__));
    $out = [];
    foreach (glob(rtrim($parent, '/') . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (is_dir("$d/.git") && is_file("$d/setup-check.php") && is_file("$d/includes/ConfigManager.php")) $out[] = $d;
    }
    sort($out);
    return $out;
}

/**
 * The few settings this page needs from another site, WITHOUT loading its site_config.php
 * (that would also load its secrets). Defaults mirror config/site_config.php: users_file =
 * <parent of web root>/<site>-private/users.json, link_prefix = /<site>, siteTitle = folder name.
 */
function moop_fleet_site_info(string $dir): array {
    $site = basename($dir);
    $root = dirname($dir);
    $cfg  = json_decode((string) @file_get_contents("$dir/config/config_editable.json"), true);
    $cfg  = is_array($cfg) ? $cfg : [];
    $str  = fn($k, $d) => (isset($cfg[$k]) && is_string($cfg[$k]) && $cfg[$k] !== '') ? $cfg[$k] : $d;
    $prefix = rtrim($str('link_prefix', '/' . $site), '/');            // '/' -> '' (site at its own address)
    $public = rtrim($str('public_url', ''), '/');
    return [
        'site'       => $site,
        'dir'        => $dir,
        'title'      => $str('siteTitle', $site),
        'users_file' => $str('users_file', dirname($root) . '/' . $site . '-private/users.json'),
        'error_log'  => $str('error_log_file', "$dir/logs/error.log"),
        'base_url'   => $public !== '' ? $public . $prefix : $prefix,   // links into that site
    ];
}

/** Is $username an admin in that site's users file? Unreadable or missing file = no. */
function moop_fleet_is_admin_there(string $users_file, string $username): bool {
    if ($username === '' || !is_readable($users_file)) return false;
    $users = json_decode((string) @file_get_contents($users_file), true);
    return is_array($users) && (($users[$username]['role'] ?? '') === 'admin');
}

/** Distinct problems in a site's error log seen in the last $days (same grouping as Manage Error Log). */
function moop_fleet_error_problems(string $log_file, int $now, int $days = 7): int {
    if (!is_readable($log_file)) return 0;
    $keys = [];
    $fh = @fopen($log_file, 'r');
    while ($fh && ($line = fgets($fh)) !== false) {
        $e = json_decode($line, true);
        if (!is_array($e) || empty($e['timestamp'])) continue;
        $t = strtotime($e['timestamp']);   // logError() writes date(): same PHP time zone as here
        if ($t !== false && $t >= $now - $days * 86400) $keys[moop_error_log_key($e)] = true;
    }
    if ($fh) fclose($fh);
    return count($keys);
}

/**
 * What needs attention, from one site's saved state. Pure (no I/O) so it can be tested.
 *
 * @param array $status   that site's logs/.housekeeping_status.json, decoded
 * @param array $extra    ['messages' => int, 'errors' => int, 'requested_at' => ?int]
 * @return list<array{type:string, label:string, tone:string, page:string}>  tone: danger | warn
 */
function moop_fleet_alerts(array $status, array $extra, int $now): array {
    $a = [];
    $add = function (string $type, string $label, string $tone, string $page) use (&$a) {
        $a[] = ['type' => $type, 'label' => $label, 'tone' => $tone, 'page' => $page];
    };

    // Housekeeping first: if it is not running, every other figure here is old.
    $runs = $status['housekeeping_runs'] ?? [];
    $hk = housekeeping_health(is_array($runs) ? $runs : [], false, $now, $extra['requested_at'] ?? null);
    if ($hk['tone'] === 'danger') $add('checks', 'Maintenance checks not finishing', 'danger', 'admin/admin.php');
    elseif ($hk['tone'] === 'warn') $add('checks', 'Maintenance tasks failed', 'warn', 'admin/admin.php');
    $full_at = 0;
    foreach ((array) $runs as $r) {
        if (($r['scope'] ?? '') === 'all' && !empty($r['finished_at'])) { $full_at = (int) $r['finished_at']; break; }
    }
    // Checks run only when an admin opens that site, so a site nobody visits is never checked.
    if ($hk['tone'] !== 'danger' && $full_at && $now - $full_at > 86400) {
        $add('stale', 'Last checked ' . housekeeping_ago($now - $full_at) . ' — open its dashboard to refresh', 'warn', 'admin/admin.php');
    } elseif (!$runs) {
        $add('stale', 'Never checked — open its dashboard', 'warn', 'admin/admin.php');
    }

    if (($n = (int) ($extra['messages'] ?? 0)) > 0) {
        $add('messages', $n === 1 ? '1 new message' : "$n new messages", 'warn', 'admin/manage_feedback.php');
    }
    if (($n = (int) ($extra['errors'] ?? 0)) > 0) {
        $add('errors', $n === 1 ? '1 problem in the error log (7 days)' : "$n problems in the error log (7 days)", 'warn', 'admin/manage_error_log.php');
    }

    $ps = $status['perm_summary'] ?? [];
    if (!empty($ps['high'])) $add('permissions', 'Permission problems (' . (int) $ps['high'] . ' serious)', 'danger', 'admin/manage_filesystem_permissions.php');
    elseif (!empty($ps['finding_count'])) $add('permissions', 'Permission warnings (' . (int) $ps['finding_count'] . ')', 'warn', 'admin/manage_filesystem_permissions.php');

    if (!empty($status['env_warnings'])) {
        $add('environment', 'Server setup warnings (' . count((array) $status['env_warnings']) . ')', 'warn', 'admin/admin.php');
    }

    $jb = $status['jbrowse_index_summary'] ?? [];
    $jb_need = (int) ($jb['need'] ?? 0) + (int) ($jb['broken'] ?? 0);
    if ($jb_need > 0) $add('jbrowse', "Genome browser tracks to rebuild ($jb_need gene sets)", !empty($jb['broken']) ? 'danger' : 'warn', 'admin/manage_jbrowse.php');
    if (!empty($status['jbrowse_version']['outdated'])) {
        $add('jbrowse_version', 'JBrowse update available (' . ($status['jbrowse_version']['latest'] ?? '?') . ')', 'warn', 'admin/manage_jbrowse.php');
    }

    $vuln = 0;
    foreach (($status['library_advisories']['packages'] ?? []) as $p) if (!empty($p['vulns'])) $vuln++;
    if ($vuln) $add('libraries', $vuln === 1 ? '1 library with a known security problem' : "$vuln libraries with known security problems", 'danger', 'admin/admin.php');

    $bk = $status['site_data_backup'] ?? [];
    if (($bk['status'] ?? 'ok') !== 'ok' || !empty($bk['files_failed'])) $add('backup', 'Site-data backup failed', 'danger', 'admin/admin.php');
    elseif (!empty($bk['git']['uncommitted'])) $add('backup', 'Site-data backup: ' . (int) $bk['git']['uncommitted'] . ' changes not committed', 'warn', 'admin/admin.php');

    // Building is opt-in per site, so 'not_built' is normal; only a failed build needs someone.
    $failed = [];
    foreach (($status['ontologies']['ontologies'] ?? []) as $name => $o) if (($o['state'] ?? '') === 'failed') $failed[] = $name;
    if ($failed) $add('ontologies', 'Ontology build failed: ' . implode(', ', $failed), 'danger', 'admin/manage_site_config.php');

    return $a;
}

/** This machine's OS updates (one report for every site): null when nothing needs doing. */
function moop_fleet_host_alerts(?array $su): array {
    if (!$su) return [];
    $a = [];
    if (!empty($su['error'])) $a[] = ['label' => 'Security-update report could not be read', 'tone' => 'warn'];
    $sev = $su['by_severity'] ?? [];
    $crit = (int) ($sev['Critical'] ?? 0) + (int) ($sev['Important'] ?? 0);
    if ($crit) $a[] = ['label' => "$crit critical/important OS security updates waiting", 'tone' => 'danger'];
    elseif (array_sum(array_map('intval', $sev))) $a[] = ['label' => array_sum(array_map('intval', $sev)) . ' OS security updates waiting', 'tone' => 'warn'];
    if (!empty($su['reboot'])) $a[] = ['label' => 'Restart needed to finish updates', 'tone' => 'warn'];
    if (!empty($su['stale'])) $a[] = ['label' => 'Security-update report is out of date', 'tone' => 'warn'];
    return $a;
}

/**
 * The page's data: the sites this user administers, each with its alerts. Sites where the user
 * is not an admin are counted, never named or opened.
 */
function moop_fleet_overview(string $username, string $this_dir, ?int $now = null): array {
    $now = $now ?? time();
    $sites = [];
    $hidden = 0;
    foreach (moop_fleet_site_dirs() as $dir) {
        $info = moop_fleet_site_info($dir);
        $is_here = realpath($dir) === realpath($this_dir);
        if (!$is_here && !moop_fleet_is_admin_there($info['users_file'], $username)) { $hidden++; continue; }
        $status = json_decode((string) @file_get_contents("$dir/logs/.housekeeping_status.json"), true);
        $marker = "$dir/logs/.housekeeping_last_run";
        $extra = [
            'messages'     => moop_feedback_new_count(dirname($info['users_file']) . '/feedback.json'),
            'errors'       => moop_fleet_error_problems($info['error_log'], $now),
            'requested_at' => is_file($marker) ? (int) filemtime($marker) : null,
        ];
        $sites[] = $info + ['here' => $is_here, 'alerts' => moop_fleet_alerts(is_array($status) ? $status : [], $extra, $now)];
    }
    usort($sites, fn($x, $y) => [$y['here'], $x['title']] <=> [$x['here'], $y['title']]);   // this site first
    return ['sites' => $sites, 'hidden' => $hidden];
}
