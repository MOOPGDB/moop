<?php
/**
 * Send a data file under organisms/ to the browser — by nginx when it is proven able, else by PHP.
 *
 * WHY (2026-12-16): PHP streaming a file holds one php-fpm worker for the whole transfer. On
 * 2026-12-08 one visitor's slow FASTA downloads held 11 of 50 workers for up to 5 hours. With
 * X-Accel-Redirect PHP only decides ACCESS, then hands nginx an internal address and is done in
 * milliseconds; nginx sends the bytes, and answers Range requests, so a broken download resumes.
 *
 * HOW: the site's guard (docs/nginx/moop-security.conf) makes /<prefix>/organisms/ an `internal`
 * location — a visitor asking for it still gets 404, but nginx follows an X-Accel-Redirect there.
 *
 * NEVER SILENTLY BROKEN. X-Accel-Redirect to a location that is not deployed, or to a file nginx
 * cannot read, is a 404/403 the visitor sees and nobody else does. So nginx is used ONLY when:
 *   1. a PROBE has proved it end to end within the last day (moop_sendfile_probe(): a real
 *      request through api/sendfile_probe.php for a group-only dot-file in organisms/ — the same
 *      path shape as .older_versions/), run by housekeeping every hour and by setup-check; and
 *   2. nginx can read THIS file: world-readable, or readable by the group the probe proved
 *      (nginx runs as user nginx, which must be in the apache group — README / INSTALL.md), and
 *      every folder on the way is traversable the same way.
 * Anything else — Apache, a stale or failed probe, a 600 file, organism_data outside the
 * docroot — and PHP sends the file exactly as before.
 */

require_once __DIR__ . '/cache_paths.php';

/** The probe's file, in organisms/ itself. A dot-name on purpose: .older_versions/ is one too. */
const MOOP_SENDFILE_PROBE_NAME = '.moop_sendfile_probe';
/** How long a passed probe is trusted. Housekeeping re-probes hourly when an admin is about. */
const MOOP_SENDFILE_MAX_AGE = 86400;

function moop_sendfile_record_file(): string {
    return moop_cache_root() . '/nginx_sendfile.json';
}

/** The last probe's result, or null if never run / unreadable. */
function moop_sendfile_record(): ?array {
    $raw = @file_get_contents(moop_sendfile_record_file());
    $rec = $raw === false ? null : json_decode($raw, true);
    return is_array($rec) ? $rec : null;
}

/** The organisms/ folder inside the docroot (what /<prefix>/organisms/ maps to), resolved. */
function moop_sendfile_organisms_dir(): ?string {
    $dir = realpath(ConfigManager::getInstance()->getPath('site_path') . '/organisms');
    return $dir === false ? null : $dir;
}

/** URL path of a file under organisms/, each segment encoded. */
function moop_sendfile_internal_uri(string $organisms_dir, string $real_file): string {
    $rel = substr($real_file, strlen($organisms_dir) + 1);
    return moop_url_base() . '/organisms/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
}

/**
 * Can nginx read $real_file? Readable by others, or by the group the probe proved nginx is in —
 * and every folder from the file up to organisms/ traversable on the same terms. (organisms/
 * and above were crossed by the probe itself.)
 */
function moop_sendfile_nginx_can_read(string $real_file, string $organisms_dir, int $gid): bool {
    clearstatcache();
    $ok = function (string $path, int $other_bit, int $group_bit) use ($gid): bool {
        $st = @stat($path);
        if ($st === false) return false;
        return ($st['mode'] & $other_bit) || ($gid >= 0 && $st['gid'] === $gid && ($st['mode'] & $group_bit));
    };
    if (!$ok($real_file, 0004, 0040)) return false;
    for ($d = dirname($real_file); strlen($d) > strlen($organisms_dir); $d = dirname($d)) {
        if (!$ok($d, 0001, 0010)) return false;
    }
    return true;
}

/** The X-Accel-Redirect address for $real_file, or null when PHP must send it (see header). */
function moop_sendfile_uri(string $real_file): ?string {
    if (stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== 0) return null;
    $rec = moop_sendfile_record();
    if (!$rec || empty($rec['ok']) || (time() - (int) ($rec['checked_ts'] ?? 0)) > MOOP_SENDFILE_MAX_AGE) return null;
    $org = moop_sendfile_organisms_dir();
    if ($org === null || strpos($real_file, $org . '/') !== 0) return null;
    if (!moop_sendfile_nginx_can_read($real_file, $org, (int) ($rec['gid'] ?? -1))) return null;
    return moop_sendfile_internal_uri($org, $real_file);
}

/**
 * Send $real_file (an already-resolved, access-checked path) and exit. The caller has set
 * Content-Type, Content-Disposition and Cache-Control; nginx keeps those and sets Content-Length.
 */
function moop_send_file(string $real_file): void {
    // Release the session lock first (2026-12-11): a slow download otherwise blocks every other
    // request from this visitor, each one holding a php-fpm worker.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // Close EVERY output buffer, php.ini's implicit one included: readfile() into a buffer holds
    // the whole file in memory (a 2.2 GB genome.fa 500'd on 2026-08-04). Discard, never flush —
    // a stray byte ahead of a FASTA corrupts it.
    while (ob_get_level() > 0) ob_end_clean();

    $uri = moop_sendfile_uri($real_file);
    if ($uri !== null) {
        header('X-Accel-Redirect: ' . $uri);
        exit;
    }
    header('Content-Length: ' . filesize($real_file));
    readfile($real_file);
    exit;
}

/**
 * Prove nginx sends a group-only file from organisms/: write a random token into the probe file,
 * request api/sendfile_probe.php over HTTP, compare. Returns
 * ['ok' => bool, 'detail' => string, 'checked_at' => ISO, 'checked_ts' => int, 'gid' => int].
 *
 * No ConfigManager, so setup-check (which runs before the site is configured) calls it too:
 *   $org_dir     the organisms/ folder in the site folder
 *   $prefix      the link prefix ("/moop", or "" at a domain's root)
 *   $public_host the site's public name, or '' -- then http://127.0.0.1<prefix>/ (the machine's own
 *                server block, never redirected to https). With a name: https to that NAME,
 *                connected to 127.0.0.1, so SNI picks the site's own server block.
 */
function moop_sendfile_probe_run(string $org_dir, string $prefix, string $public_host): array {
    $now    = time();
    $result = ['ok' => false, 'detail' => '', 'checked_at' => date('c', $now), 'checked_ts' => $now, 'gid' => -1];
    if (!function_exists('curl_init')) {
        $result['detail'] = 'PHP curl extension missing; cannot test.';
        return $result;
    }
    $org = realpath($org_dir);
    if ($org === false || !is_dir($org)) {
        $result['detail'] = 'No organisms/ folder in the site folder.';
        return $result;
    }
    $probe = "$org/" . MOOP_SENDFILE_PROBE_NAME;
    $token = 'MOOP-SENDFILE-' . bin2hex(random_bytes(8));
    // Group-only (0660), like most real data files: it proves nginx reads through the GROUP.
    // 0660, not 0640: housekeeping (apache) and setup-check (the site owner) both rewrite it, and
    // only the owner may chmod -- so chmod is best effort; the write is what must succeed.
    if (@file_put_contents($probe, $token) === false) {
        $result['detail'] = "Cannot write the probe file $probe.";
        return $result;
    }
    @chmod($probe, 0660);
    clearstatcache();
    $result['gid'] = (int) @filegroup($probe);

    $path = $prefix . '/api/sendfile_probe.php';
    $ch = curl_init($public_host !== '' ? "https://$public_host$path" : "http://127.0.0.1$path");
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
             CURLOPT_USERAGENT => 'MOOP-sendfile-probe'];
    if ($public_host !== '') $opts[CURLOPT_RESOLVE] = ["$public_host:443:127.0.0.1"];
    curl_setopt_array($ch, $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code === 200 && $body === $token) {
        $result['ok'] = true;
        $result['detail'] = 'nginx sent a group-only file from organisms/ (X-Accel-Redirect)';
    } elseif ($code === 0) {
        $result['detail'] = "no answer from the site ($err)";
    } elseif ($code === 204) {
        $result['detail'] = 'the web server is not nginx, so PHP sends downloads';
    } elseif ($code === 403) {
        $result['detail'] = 'nginx cannot read the file (HTTP 403): the nginx user must be in the files\' group, and nginx restarted after';
    } elseif ($code === 404) {
        $result['detail'] = 'the internal organisms/ location is not deployed (HTTP 404): re-deploy the site guard';
    } else {
        $result['detail'] = "unexpected answer: HTTP $code";
    }
    return $result;
}

/** Save a probe result where moop_sendfile_uri() reads it (temp file + rename: never half-written). */
function moop_sendfile_save_record(array $r, string $file): bool {
    if (!is_dir(dirname($file))) return false;
    return @file_put_contents("$file.tmp", json_encode($r, JSON_PRETTY_PRINT)) !== false
        && @rename("$file.tmp", $file);
}

/** Probe this site (as configured) and save the record. Housekeeping calls this hourly. */
function moop_sendfile_probe(): array {
    $config = ConfigManager::getInstance();
    $host   = (string) (parse_url(trim((string) $config->getString('public_url', '')), PHP_URL_HOST) ?? '');
    $r = moop_sendfile_probe_run($config->getPath('site_path') . '/organisms', moop_url_base(), $host);
    $file = moop_sendfile_record_file();
    moop_ensure_cache_dir(dirname($file));
    moop_sendfile_save_record($r, $file);
    return $r;
}
