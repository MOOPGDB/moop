<?php
/**
 * Request log for the System Monitor — one line per PHP request: what ran, how long, how much
 * memory, and for whom. Plan: docs/plans/archive/SYSTEM_MONITOR_PLAN.md (piece 1).
 *
 * Why PHP and not the nginx log: nginx cannot see peak memory or who is logged in, and those
 * are the two questions that matter most here — RAM is what runs out first on this host
 * (capacity test 2026-10-23), and "which page, by whom" is what the admin wants to see.
 *
 * Cost: one append per request, at shutdown, after the page is built. A line is ~200 bytes, well
 * under PIPE_BUF, so concurrent appends never interleave (O_APPEND); no lock is taken.
 *
 * Files: {cache_path}/metrics/requests-YYYY-MM-DD.tsv, kept 30 days (housekeeping
 * request_metrics_retention). Holds usernames and addresses: admin-only, never backed up.
 *
 * A failed append is silent per request by design (a page must never fail because its log line
 * could not be written) — the monitor reports a day with no lines instead, which is visible.
 */

const MOOP_METRICS_RETENTION_DAYS = 30;
// org/asm/gs (added 2026-10-28): which organism / assembly / gene set the request was about, for
// "most viewed / searched / downloaded". The usage tables never record search WORDS — only which
// organisms a search covered. (Slow or failed requests do keep them, in params: see below.)
// Lines written before then have 10 columns; moop_metrics_parse() accepts both.
//
// db_ms/db_n/disk_kb/params (added 2026-10-28): SQLite time and statement count (lib/db_timer.php);
// bytes this request actually read from DISK (/proc/self/io read_bytes — reads served from the RAM
// cache do not count, so 0 = warm, megabytes = cold); and, for SLOW or FAILED requests only, the
// request's parameters from an allowlist, so the request can be opened again exactly as it ran.
const MOOP_METRICS_COLUMNS = ['ts', 'script', 'method', 'status', 'ms', 'peak_mb', 'user', 'level', 'ip', 'agent', 'org', 'asm', 'gs',
                              'db_ms', 'db_n', 'disk_kb', 'params', 'visitor', 'sid', 'nav', 'ref', 'via'];
const MOOP_METRICS_COLUMNS_V1 = 10;   // before org/asm/gs
const MOOP_METRICS_COLUMNS_V2 = 13;   // before db/disk/params
const MOOP_METRICS_COLUMNS_V3 = 17;   // before visitor
const MOOP_METRICS_COLUMNS_V4 = 18;   // before sid/nav
const MOOP_METRICS_COLUMNS_V5 = 20;   // before ref
const MOOP_METRICS_COLUMNS_V6 = 21;   // before via (2026-12-15)
// ref (added 2026-11-23): for a page load whose Referer is ANOTHER site, that page as host + path
// (query dropped: a search engine's query is someone's search) -- how people arrive.
// sid/nav (added 2026-11-23, for visits and paths): sid = the first 12 hex digits of sha1(session id)
// -- enough to follow one browser from page to page, useless for taking over its session; nav = '1'
// for a page the browser navigated to (GET, asks for HTML, not AJAX), '' for everything else.
// visitor (added 2026-11-23): 'human' = an anonymous visitor who passed the human check;
// 'turned_away' = the human check sent it to the challenge or refused it;
// 'google' / 'bing' / 'duckduckgo' = a verified search crawler (lib/crawler_verify.php); '' otherwise
// (logged-in and institute-network visitors are told apart by `level`).

const MOOP_METRICS_SLOW_MS = 2000;    // slower than this, or a 5xx: parameters recorded
const MOOP_METRICS_BIG_MB  = 64;      // more peak memory than this = a costly request (heavy-group advice)
const MOOP_METRICS_COLD_KB = 64;      // read more than this from disk = a cold request
// Per-address tables are BOUNDED (2026-12-15). A scraper spread over 28,000 addresses (one request
// each) made "Heaviest users" hold 23,000 rows for one day -- 16 MB decoded per daily file -- and the
// System Monitor died at the 128 MB memory limit. Signed-in users and institute addresses are always
// kept; of the public ones, the heaviest MOOP_METRICS_WHO_KEEP, the rest folded into one row.
const MOOP_METRICS_WHO_KEEP = 200;
const MOOP_METRICS_AGENT_IPS_KEEP = 50;   // per agent: the busiest addresses; 'address_n' keeps the count
// Safety cap: the log lives on /var (4 GB here). Past either limit, ordinary fast requests are
// only COUNTED (skipped-YYYY-MM-DD.cnt, one byte each), never written; slow and failed ones still
// are. A crawler storm then cannot fill the disk nginx and the OS log to.
const MOOP_METRICS_DAILY_CAP_MB = 200;
const MOOP_METRICS_MIN_FREE_PCT = 15;

/**
 * Parameters worth keeping to reproduce a slow request — an ALLOWLIST, never "everything but".
 * Search words ARE kept here (search_keywords, quoted, and the gene-ID lookup's q): Sofia,
 * 2026-10-28 — for a slow or failed search they are what is needed to see what went on. Only
 * for those requests, admin-only, 30 days; the usage tables still never record them.
 * Deliberately absent: BLAST sequences (query — can be unpublished data, and large), pasted
 * gene-ID lists (uniquenames), tokens (JBrowse puts its JWT in the URL), anything password-like.
 */
const MOOP_METRICS_PARAM_ALLOW = ['organism', 'organisms', 'assembly', 'gene_set', 'uniquename', 'transcript', 'loc',
                                  'sequence_type', 'group', 'range', 'feature_type', 'source_names',
                                  'search_keywords', 'quoted', 'scope', 'no_annotations', 'q'];

function moop_metrics_dir(): string {
    require_once __DIR__ . '/cache_paths.php';   // functions only; access_control.php does not load it
    return moop_cache_root() . '/metrics';
}

/** Run once per request, from access_control.php. */
function moop_metrics_register(): void {
    static $done = false;
    if ($done || PHP_SAPI === 'cli') return;
    $done = true;
    moop_metrics_disk_read_bytes(true);    // baseline for this request
    register_shutdown_function('moop_metrics_record');
}

/**
 * Bytes this process has read from storage — NOT from the RAM page cache. With $reset, remember the
 * current value as the request's starting point; otherwise return the bytes read since then.
 *
 * getrusage()'s ru_inblock (512-byte blocks the kernel had to read from the device), not
 * /proc/self/io: php-fpm workers switch from root to the web user at start, which makes a
 * process "non-dumpable", and a non-dumpable process cannot read its own /proc/self/io — the
 * first version recorded nothing. Measured 2026-10-28: a just-evicted database read 16 MB in
 * 20 ms; the same query again read 0 KB in 3.9 ms.
 */
function moop_metrics_disk_read_bytes(bool $reset = false): ?int {
    static $start = null;
    $ru = function_exists('getrusage') ? getrusage() : [];
    if (!isset($ru['ru_inblock'])) return null;
    $bytes = (int) $ru['ru_inblock'] * 512;
    if ($reset) { $start = $bytes; return 0; }
    return $start === null ? null : max(0, $bytes - $start);
}

/** The allowlisted parameters of this request, as a query string ('' when none). */
function moop_metrics_params(array $params): string {
    $keep = [];
    foreach (MOOP_METRICS_PARAM_ALLOW as $k) {
        if (!isset($params[$k])) continue;
        $v = is_array($params[$k]) ? array_slice(array_filter($params[$k], 'is_scalar'), 0, 20) : $params[$k];
        if (is_scalar($v) && strlen((string) $v) > 300) continue;
        $keep[$k] = $v;
    }
    $q = http_build_query($keep);
    return strlen($q) > 1000 ? substr($q, 0, 1000) : $q;
}

function moop_metrics_record(): void {
    $dir = moop_metrics_dir();
    if ($dir === '' || !moop_ensure_cache_dir($dir)) return;

    $start  = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    $status = http_response_code();
    $ms     = (int) round((microtime(true) - $start) * 1000);
    $notable = $ms >= MOOP_METRICS_SLOW_MS || (int) $status >= 500;
    $date   = date('Y-m-d', (int) $start);
    $file   = $dir . "/requests-$date.tsv";

    // Safety cap (see MOOP_METRICS_DAILY_CAP_MB): count, do not write, ordinary requests.
    if (!$notable) {
        clearstatcache(true, $file);
        $total = @disk_total_space($dir);
        $free  = @disk_free_space($dir);
        if ((is_file($file) && filesize($file) > MOOP_METRICS_DAILY_CAP_MB * 1048576)
            || ($total && $free !== false && 100 * $free / $total < MOOP_METRICS_MIN_FREE_PCT)) {
            @file_put_contents($dir . "/skipped-$date.cnt", '.', FILE_APPEND);
            return;
        }
    }

    $disk = moop_metrics_disk_read_bytes();
    $script = moop_metrics_script_name($_SERVER['SCRIPT_FILENAME'] ?? '');
    $line = moop_metrics_line([
        'ts'      => sprintf('%.3f', $start),
        'script'  => $script,
        'method'  => $_SERVER['REQUEST_METHOD'] ?? '',
        'status'  => $status === false ? '' : (string) $status,
        'ms'      => (string) $ms,
        'peak_mb' => sprintf('%.1f', memory_get_peak_usage(true) / 1048576),
        'user'    => (string) ($_SESSION['username'] ?? ''),
        'level'   => (string) ($_SESSION['access_level'] ?? 'PUBLIC'),
        'ip'      => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        'agent'   => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160),
        'db_ms'   => class_exists('MoopDbTimer', false) ? (string) (int) round(MoopDbTimer::$ms) : '',
        'db_n'    => class_exists('MoopDbTimer', false) ? (string) MoopDbTimer::$n : '',
        'disk_kb' => $disk === null ? '' : (string) (int) round($disk / 1024),
        // The Not found page: which address was asked for, so the monitor can list what people miss on
        // THIS site (2026-12-03; the root collector reads one host-less nginx log for all sites).
        'params'  => $script === 'tools/not_found.php' ? moop_metrics_not_found_param((string) ($_SERVER['REQUEST_URI'] ?? ''))
                     : ($notable ? moop_metrics_params($_GET + $_POST) : ''),
        'visitor' => isset($GLOBALS['moop_human_check_outcome']) ? 'turned_away' : (string) ($GLOBALS['moop_verified_crawler']
                     ?? (function_exists('moop_human_verified') && session_id() !== ''
                         && empty($_SESSION['logged_in']) && moop_human_verified() ? 'human' : '')),
        'sid'     => session_id() !== '' ? substr(sha1(session_id()), 0, 12) : '',
        'nav'     => ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                     && strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') !== 0
                     && stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') !== false ? '1' : '',
        'ref'     => moop_metrics_referrer((string) ($_SERVER['HTTP_REFERER'] ?? ''), (string) ($_SERVER['HTTP_HOST'] ?? '')),
        'via'     => moop_metrics_via($script, (string) ($_GET['from'] ?? ''), (string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')),
    ] + moop_metrics_context($_GET + $_POST));
    $new = !is_file($file);
    @file_put_contents($file, $line, FILE_APPEND);
    // The log names users and addresses: no access for other local users (2026-12-02; it was
    // 644 in a 2775 folder). Once a day, on the day's first line -- not on every request.
    if ($new) { @chmod($file, 0640); @chmod($dir, 02770); }
}

/**
 * The asked-for address of a Not found visit, as "path=/old/address": the path only (a query string
 * can hold a search or a token), at most 200 characters; '' for a direct visit to the page itself.
 * nginx's error_page keeps the original REQUEST_URI.
 */
function moop_metrics_not_found_param(string $uri): string {
    $path = (string) parse_url($uri, PHP_URL_PATH);
    if ($path === '' || preg_match('#/tools/not_found\.php$#', $path)) return '';
    return http_build_query(['path' => mb_substr($path, 0, 200)]);
}

/**
 * What led to this request, when the site can tell (2026-12-15): 'gene_link' = a gene page opened
 * from the genome browser's "Gene page" link (it carries from=browser); for the JBrowse app
 * (auth_gateway.php), 'embedded' = loaded inside the genome browser page, 'window' = in its own tab
 * or window ("New window", a bookmark), from the browser's Sec-Fetch-Dest header. '' = unknown. Pure.
 * Before this, every app load was labelled "full screen" -- including the one inside every
 * genome browser page, so the visit paths showed a full-screen step that nobody took.
 */
function moop_metrics_via(string $script, string $from, string $fetch_dest): string {
    if ($script === 'tools/parent.php') return $from === 'browser' ? 'gene_link' : '';
    if ($script === 'auth_gateway.php') {
        $d = strtolower($fetch_dest);
        return $d === 'iframe' ? 'embedded' : ($d === 'document' ? 'window' : '');
    }
    return '';
}

/** Another site's page that linked here, as "host/path" (no query, no scheme); '' for this site or none. */
function moop_metrics_referrer(string $ref, string $own_host): string {
    $u = $ref !== '' ? parse_url($ref) : false;
    if (!$u || empty($u['host'])) return '';
    $host = strtolower($u['host']);
    if ($host === strtolower(preg_replace('/:\d+$/', '', $own_host))) return '';
    $host = preg_replace('/^www\./', '', $host);
    return substr($host . rtrim($u['path'] ?? '', '/'), 0, 150);
}

/**
 * The organism / assembly / gene set a request names, from its parameters (organism, assembly,
 * gene_set; or organisms[] on multi-organism pages, up to 10, comma-joined). Only identifier-shaped
 * values are kept — anything else (a mistyped or hostile parameter) is recorded as ''.
 */
function moop_metrics_context(array $params): array {
    $clean = function ($v): string {
        if (is_array($v)) $v = implode(',', array_slice(array_filter($v, 'is_string'), 0, 10));
        $v = (string) $v;
        return preg_match('/^[A-Za-z0-9_.,-]{1,300}$/', $v) ? $v : '';
    };
    return [
        'org' => $clean($params['organism'] ?? ($params['organisms'] ?? '')),
        'asm' => $clean($params['assembly'] ?? ''),
        'gs'  => $clean($params['gene_set'] ?? ''),
    ];
}

/** "/var/www/html/moop/tools/parent.php" -> "tools/parent.php" (path under the app root). */
function moop_metrics_script_name(string $file): string {
    $root = dirname(__DIR__) . '/';
    return strpos($file, $root) === 0 ? substr($file, strlen($root)) : basename($file);
}

/** One TSV line; tabs and newlines inside a value become spaces, so a field can never split. */
function moop_metrics_line(array $row): string {
    $out = [];
    foreach (MOOP_METRICS_COLUMNS as $col) {
        $out[] = str_replace(["\t", "\r", "\n"], ' ', (string) ($row[$col] ?? ''));
    }
    return implode("\t", $out) . "\n";
}

/** Parse one line back into a row, or null if it is not a complete line. */
function moop_metrics_parse(string $line): ?array {
    $f = explode("\t", rtrim($line, "\n"));
    $old = in_array(count($f), [MOOP_METRICS_COLUMNS_V1, MOOP_METRICS_COLUMNS_V2, MOOP_METRICS_COLUMNS_V3, MOOP_METRICS_COLUMNS_V4, MOOP_METRICS_COLUMNS_V5, MOOP_METRICS_COLUMNS_V6], true);
    if ($old) {
        $f = array_merge($f, array_fill(0, count(MOOP_METRICS_COLUMNS) - count($f), ''));
    }
    if (count($f) !== count(MOOP_METRICS_COLUMNS)) return null;
    $row = array_combine(MOOP_METRICS_COLUMNS, $f);
    $row['ts'] = (float) $row['ts'];
    $row['status'] = (int) $row['status'];
    $row['ms'] = (int) $row['ms'];
    $row['peak_mb'] = (float) $row['peak_mb'];
    $row['db_ms'] = (int) $row['db_ms'];
    $row['db_n'] = (int) $row['db_n'];
    $row['disk_kb'] = $row['disk_kb'] === '' ? null : (int) $row['disk_kb'];   // null = not measured
    // Lines from before nav existed: guess a page load from the script (a GET that is not api/ or *_ajax).
    if ($old) $row['nav'] = $row['method'] === 'GET' && strpos($row['script'], 'api/') !== 0
                            && substr($row['script'], -9) !== '_ajax.php' && strpos($row['script'], 'admin/api/') !== 0
                            && strpos($row['script'], 'tools/get_') !== 0 && strpos($row['script'], 'lib/') !== 0
                            && $row['script'] !== 'llms.php' ? '1' : '';
    return $row;
}

/**
 * Summarise rows: per script and per visitor, the numbers the monitor page shows.
 * Pure (takes any iterable of parsed rows) so it is testable and works on a stream.
 *
 * Visitor = the username when logged in, else the address — an anonymous visitor's address is
 * the only identity there is.
 */
/**
 * Keep every signed-in user and non-PUBLIC address, plus the MOOP_METRICS_WHO_KEEP heaviest public
 * addresses (by total time); fold the rest into $rest (requests, total time, peak memory, and how
 * many entries were folded). Heaviest first. Returns [$kept, $rest].
 */
function moop_metrics_trim_who(array $by_who, array $rest = []): array {
    uasort($by_who, fn($a, $b) => $b['total_ms'] <=> $a['total_ms']);
    $rest += ['addresses' => 0, 'count' => 0, 'total_ms' => 0, 'max_mb' => 0];
    $kept = [];
    $public = 0;
    foreach ($by_who as $k => $w) {
        if (($w['level'] ?? 'PUBLIC') !== 'PUBLIC' || $public++ < MOOP_METRICS_WHO_KEEP) { $kept[$k] = $w; continue; }
        $rest['addresses']++;
        $rest['count'] += $w['count'];
        $rest['total_ms'] += $w['total_ms'];
        $rest['max_mb'] = max($rest['max_mb'], $w['max_mb']);
    }
    return [$kept, $rest];
}

/** Agent-API tallies: each agent keeps 'address_n' (distinct addresses) and only its busiest addresses. */
function moop_metrics_trim_agents(array $agents): array {
    foreach (($agents['by_agent'] ?? []) as $name => $t) {
        $ips = $t['addresses'] ?? [];
        $agents['by_agent'][$name]['address_n'] = $t['address_n'] ?? count($ips);
        arsort($ips);
        $agents['by_agent'][$name]['addresses'] = array_slice($ips, 0, MOOP_METRICS_AGENT_IPS_KEEP, true);
    }
    return $agents;
}

/** A daily summary with its per-address tables bounded (files written before 2026-12-15 were not). */
function moop_metrics_daily_compact(array $d): array {
    if (isset($d['by_who']) && !isset($d['by_who_rest'])) [$d['by_who'], $d['by_who_rest']] = moop_metrics_trim_who($d['by_who']);
    if (isset($d['visitors']['agents'])) $d['visitors']['agents'] = moop_metrics_trim_agents($d['visitors']['agents']);
    return $d;
}

function moop_metrics_summarise(iterable $rows, int $slowest_n = 0): array {
    $by_script = [];
    $by_who = [];
    $slowest = [];
    $peaks = [];
    $by_org = [];
    $io = ['measured' => 0, 'cold' => 0, 'disk_kb' => 0];
    $total = 0;
    foreach ($rows as $r) {
        if (!$r) continue;
        $total++;
        $peaks[] = $r['peak_mb'];
        if ($slowest_n > 0) {
            // Keep the N slowest without holding every row: trim back to N whenever it doubles.
            $slowest[] = $r;
            if (count($slowest) >= 2 * $slowest_n) {
                usort($slowest, fn($a, $b) => $b['ms'] <=> $a['ms']);
                $slowest = array_slice($slowest, 0, $slowest_n);
            }
        }
        $s = &$by_script[$r['script']];
        $s['count'] = ($s['count'] ?? 0) + 1;
        $s['total_ms'] = ($s['total_ms'] ?? 0) + $r['ms'];
        $s['max_ms'] = max($s['max_ms'] ?? 0, $r['ms']);
        $s['sum_mb'] = ($s['sum_mb'] ?? 0) + $r['peak_mb'];
        $s['max_mb'] = max($s['max_mb'] ?? 0, $r['peak_mb']);
        $s['errors'] = ($s['errors'] ?? 0) + ($r['status'] >= 500 ? 1 : 0);
        $s['times'][] = $r['ms'];
        // Costly requests by address: the heavy-group advice only counts the ones the nginx rate
        // limits would actually meet (not this server, not the auto-login ranges). [count, last ts]
        if ($r['ms'] >= MOOP_METRICS_SLOW_MS || $r['peak_mb'] >= MOOP_METRICS_BIG_MB) {
            $c = &$s['costly'][$r['ip']];
            $c = [($c[0] ?? 0) + 1, max($c[1] ?? 0, (float) $r['ts'])];
            unset($c);
        }
        $s['db_ms'] = ($s['db_ms'] ?? 0) + ($r['db_ms'] ?? 0);
        $s['db_n'] = ($s['db_n'] ?? 0) + ($r['db_n'] ?? 0);
        $cold = ($r['disk_kb'] ?? null) !== null && $r['disk_kb'] > MOOP_METRICS_COLD_KB;
        if (($r['disk_kb'] ?? null) !== null) {
            $s['io_n'] = ($s['io_n'] ?? 0) + 1;
            $s['cold'] = ($s['cold'] ?? 0) + ($cold ? 1 : 0);
            $s['disk_kb'] = ($s['disk_kb'] ?? 0) + $r['disk_kb'];
            $io['measured']++;
            $io['cold'] += $cold ? 1 : 0;
            $io['disk_kb'] += $r['disk_kb'];
            // Per organism: how much had to come from disk — the working set the RAM cache
            // would need to hold for these pages to be warm.
            if (($r['org'] ?? '') !== '' && strpos($r['org'], ',') === false) {
                $o = &$by_org[$r['org']];
                $o['requests'] = ($o['requests'] ?? 0) + 1;
                $o['cold'] = ($o['cold'] ?? 0) + ($cold ? 1 : 0);
                $o['disk_kb'] = ($o['disk_kb'] ?? 0) + $r['disk_kb'];
                unset($o);
            }
        }
        unset($s);

        $who = $r['user'] !== '' ? $r['user'] : $r['ip'];
        $w = &$by_who[$who];
        $w['count'] = ($w['count'] ?? 0) + 1;
        $w['total_ms'] = ($w['total_ms'] ?? 0) + $r['ms'];
        $w['max_mb'] = max($w['max_mb'] ?? 0, $r['peak_mb']);
        $w['level'] = $r['level'];
        $w['ip'] = $r['ip'];
        unset($w);
    }
    foreach ($by_script as &$s) {
        sort($s['times']);
        $s['p95_ms'] = $s['times'][(int) floor(0.95 * (count($s['times']) - 1))];
        $s['mean_ms'] = (int) round($s['total_ms'] / $s['count']);
        $s['mean_mb'] = round($s['sum_mb'] / $s['count'], 1);
        unset($s['times'], $s['sum_mb']);
    }
    unset($s);
    uasort($by_script, fn($a, $b) => $b['total_ms'] <=> $a['total_ms']);
    [$by_who, $who_rest] = moop_metrics_trim_who($by_who);
    usort($slowest, fn($a, $b) => $b['ms'] <=> $a['ms']);
    sort($peaks);
    // Memory per request across ALL pages: what one PHP worker typically needs at its busiest.
    // This, times the worker count, is what has to fit in RAM.
    $peak_p95 = $peaks ? $peaks[(int) floor(0.95 * (count($peaks) - 1))] : 0;
    uasort($by_org, fn($a, $b) => $b['disk_kb'] <=> $a['disk_kb']);
    return ['requests' => $total, 'by_script' => $by_script, 'by_who' => $by_who, 'by_who_rest' => $who_rest,
            'slowest' => array_slice($slowest, 0, $slowest_n),
            'peak_p95_mb' => $peak_p95, 'peak_max_mb' => $peaks ? end($peaks) : 0,
            'io' => $io, 'by_org_disk' => $by_org];
}

/**
 * Rows from the last $seconds, across however many daily files that spans (newest last).
 * Streams: never holds a whole file.
 */
function moop_metrics_rows_since(int $seconds, ?int $now = null): \Generator {
    $now = $now ?? time();
    $from = $now - $seconds;
    for ($d = strtotime(date('Y-m-d', $from)); $d <= $now; $d = strtotime('+1 day', $d)) {   // not +86400: DST days
        foreach (moop_metrics_rows(date('Y-m-d', $d)) as $row) {
            if ($row['ts'] >= $from) yield $row;
        }
    }
}

/** Stream the parsed rows of one day's file (no whole-file read: a busy day can be large). */
function moop_metrics_rows(string $date): \Generator {
    $file = moop_metrics_dir() . "/requests-$date.tsv";
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_readable($file)) return;
    $fh = fopen($file, 'r');
    if (!$fh) return;
    while (($line = fgets($fh)) !== false) {
        $row = moop_metrics_parse($line);
        if ($row) yield $row;
    }
    fclose($fh);
}

/** Housekeeping: delete request logs older than the retention. Returns how many went. */
function moop_metrics_prune(int $days = MOOP_METRICS_RETENTION_DAYS, ?int $now = null, ?string $dir = null): int {
    $dir = $dir ?? moop_metrics_dir();
    $cutoff = date('Y-m-d', ($now ?? time()) - $days * 86400);
    $deleted = 0;
    foreach (array_merge(glob("$dir/requests-*.tsv") ?: [], glob("$dir/daily-*.json") ?: [], glob("$dir/skipped-*.cnt") ?: [],
                         glob("$dir/search-misses-*.tsv") ?: []) as $file) {
        if (preg_match('/(?:requests|daily|skipped|search-misses)-(\d{4}-\d{2}-\d{2})\.(?:tsv|json|cnt)$/', $file, $m) && $m[1] < $cutoff && @unlink($file)) {
            $deleted++;
        }
    }
    return $deleted;
}

/**
 * What a request did, for usage counts: 'view' (organism / assembly / gene set / gene pages,
 * genome browser), 'search' (one annotation-search request per organism searched), 'blast' (a
 * BLAST run, i.e. POST), 'download' (files and sequences). Anything else: null (not counted).
 */
function moop_metrics_usage_kind(string $script, string $method): ?string {
    static $map = [
        'tools/organism.php' => 'view', 'tools/assembly.php' => 'view', 'tools/gene_set.php' => 'view',
        'tools/parent.php' => 'view', 'jbrowse2.php' => 'view', 'tools/multi_organism.php' => 'view',
        'tools/annotation_search_ajax.php' => 'search',
        'api/download_file.php' => 'download', 'api/get_sequence.php' => 'download',
        'tools/retrieve_sequences.php' => 'download', 'tools/retrieve_selected_sequences.php' => 'download',
    ];
    if ($script === 'tools/blast.php') return $method === 'POST' ? 'blast' : null;
    return $map[$script] ?? null;
}

/**
 * Most viewed / searched / BLASTed / downloaded organisms, assemblies and gene sets.
 * Internal = logged in (which includes the automatic login for internal/VPN addresses);
 * public = everyone else. Requests AND distinct visitors, so one busy visitor or crawler
 * cannot make an organism look popular.
 *
 * Returns [kind][level][name] => [in, out, in_v, out_v]; level is organism | assembly
 * ("Org/asm") | gene_set ("Org/asm/gs").
 */
function moop_metrics_usage(iterable $rows): array {
    $u = [];
    $seen = [];
    foreach ($rows as $r) {
        if (!$r || $r['org'] === '' || $r['status'] >= 400) continue;
        // Turned away by the human check (a 302 to verify-human.php): it never saw the page.
        // Counting these made Smed show ~3,800 'views' in the week to 12-10 where 116 pages
        // were actually served (2026-12-11).
        if (($r['visitor'] ?? '') === 'turned_away') continue;
        $kind = moop_metrics_usage_kind($r['script'], $r['method']);
        if ($kind === null) continue;
        $side = $r['level'] !== 'PUBLIC' ? 'in' : 'out';
        $who = $r['user'] !== '' ? $r['user'] : $r['ip'];
        $keys = [];
        $orgs = explode(',', $r['org']);
        foreach ($orgs as $o) $keys[] = ['organism', $o];
        if (count($orgs) === 1 && $r['asm'] !== '') {
            $keys[] = ['assembly', $r['org'] . '/' . $r['asm']];
            if ($r['gs'] !== '') $keys[] = ['gene_set', $r['org'] . '/' . $r['asm'] . '/' . $r['gs']];
        }
        foreach ($keys as [$level, $name]) {
            $c = &$u[$kind][$level][$name];
            $c = $c ?? ['in' => 0, 'out' => 0, 'in_v' => 0, 'out_v' => 0];
            $c[$side]++;
            if (!isset($seen[$kind][$level][$name][$side][$who])) {
                $seen[$kind][$level][$name][$side][$who] = true;
                $c[$side . '_v']++;
            }
            unset($c);
        }
    }
    return $u;
}

/**
 * Combine per-day usage (each from moop_metrics_usage on one day). Requests add up exactly;
 * visitors become VISITOR-DAYS (someone who came on 3 days counts 3) — distinct visitors across
 * days cannot be recovered from daily counts, and the page says which it shows.
 */
function moop_metrics_usage_merge(array $days): array {
    $u = [];
    foreach ($days as $d) {
        foreach ($d as $kind => $levels) foreach ($levels as $level => $names) foreach ($names as $name => $c) {
            $t = &$u[$kind][$level][$name];
            $t = $t ?? ['in' => 0, 'out' => 0, 'in_v' => 0, 'out_v' => 0];
            foreach ($t as $k => $_) $t[$k] += (int) ($c[$k] ?? 0);
            unset($t);
        }
    }
    return $u;
}

/**
 * Who the visitors were, as PEOPLE rather than requests, and where they were (System Monitor
 * "Visitors" card, 2026-11-23).
 *
 *   human    -- anonymous, passed the human check (visitor column 'human'; for lines written
 *               before that column existed: any address that POSTed verify-human.php, from then on)
 *   user     -- logged in (keyed by user name; located by their latest address)
 *   internal -- the institute network (IP_IN_RANGE, auto-login)
 * Verified search crawlers are counted separately, by engine. Everything else -- scrapers that
 * never pass the check -- is not a visitor and is left out.
 *
 * FORM BOTS (2026-11-30): an anonymous address whose only page, past the human check, was the
 * message form opened and never sent (GET tools/feedback.php) is not counted as a person: in the
 * week to 11-30 that was 235 addresses on planosphere, one visit each, one browser signature, no
 * referrer -- a bot that gets past Turnstile -- and it made the visitor counts several times too
 * high. Its requests move from gate 'people' to gate 'form_bots'; its addresses are 'form_bot_ips'.
 * Someone who sends a message, or opens any other page, is a person as before. This server's own checks
 * (127.0.0.1, ::1) are left out too.
 *
 * ONE PAGE, NOTHING AFTER (2026-12-02): an anonymous address where EVERY browser session (sid) made
 * exactly one request after passing the check -- a page load, arriving from no other site -- is
 * not counted as a person either. In the week to 12-02 that was ~70% of planosphere's "people":
 * a bot that solves the check (Mac "Chrome/148", Chinese networks, 4 requests per visit, 213
 * addresses) and another (Linux "Chrome/158"), both one page and gone. Matching on browser names was
 * rejected: real people send Chrome/158 too, and a bot changes its name for free. A real person who
 * opens one page and leaves lands here too, which is why it is its own tile, not "bots". Anything
 * more -- a second request of any kind (a search, JBrowse loading its config, an error), or a
 * referring site -- keeps them a person, and so does a private (institute) address. Gate 'one_page';
 * addresses 'one_page_ips'. The message-form rule above is checked first.
 *
 * Returns ['people' => [key => [kind, ip, user, requests, orgs => [organism => n], first, last,
 *          cc, country, region]], 'crawlers' => [engine => [requests, addresses => [ip => n]]]].
 * orgs counts organism VIEWS / searches / BLASTs / downloads (moop_metrics_usage_kind).
 */
function moop_metrics_visitors(iterable $rows): array {
    $people = [];
    $crawlers = [];
    $agents = [];
    $errors = [];
    $passed = [];   // legacy rule: address => true once it POSTed verify-human.php
    $trail = [];    // browser (sid, else person) => [[ts, label, org, person key], ...] page loads
    $refs = [];     // referring site => [n, people => [key => true], pages => [ref => n], landed => [label => n]]
    $gate = ['people' => 0, 'search' => 0, 'agents' => 0, 'turned_away' => 0, 'challenge' => 0, 'not_found' => 0, 'other' => 0, 'form_bots' => 0, 'one_page' => 0];
    $away_ips = [];
    $nf_paths = [];   // asked-for path => ['n', 'ips' => [ip => true], 'refs' => [linking page => n], 'last']
    $form_only = [];   // anonymous person key => still true while every page was GET tools/feedback.php
    $human_rows = [];  // anonymous person key => requests counted in $gate['people']
    $sessions = [];    // anonymous person key => sid => [requests after the check, all page loads, any referrer]
    foreach ($rows as $r) {
        // Not visitors at all: this machine's own requests (setup-check, test downloads, render_compare --
        // from its network address too, not just 127.0.0.1) and uptime monitors, which poll forever from
        // the institute network and kept planosphere "busy" in reboot_check.sh (2026-12-16).
        if (!$r || moop_metrics_is_own_address($r['ip']) || moop_metrics_is_monitor((string) ($r['agent'] ?? ''))) continue;
        // What outside visitors asked for and did not find (path recorded from 2026-12-03).
        if ($r['script'] === 'tools/not_found.php' && $r['level'] === 'PUBLIC' && !moop_geoip_is_private_or_self($r['ip'])) {
            parse_str((string) ($r['params'] ?? ''), $q);
            $path = is_string($q['path'] ?? null) ? $q['path'] : '';
            if ($path !== '') {
                $t = &$nf_paths[$path];
                $t['n'] = ($t['n'] ?? 0) + 1;
                $t['ips'][$r['ip']] = true;
                if (($r['ref'] ?? '') !== '') $t['refs'][$r['ref']] = ($t['refs'][$r['ref']] ?? 0) + 1;
                $t['last'] = max($t['last'] ?? 0, $r['ts']);
                unset($t);
            }
        }
        $is_api = strpos($r['script'], 'api/v1/') === 0 || $r['script'] === 'llms.php';
        $v = $r['visitor'] ?? '';
        // Calls the human check refused (a scraper posing as a browser, 2026-12-15) were never
        // served: they count as turned away below, not as agent-API use.
        if ($is_api && $v !== 'turned_away') moop_metrics_agent_add($agents, $r);
        if ($r['script'] === 'verify-human.php' && $r['method'] === 'POST') $passed[$r['ip']] = true;
        // The per-address $passed rule is for lines from before the visitor column; a request the check
        // turned away is never a person's, even from an address that passed earlier (2026-12-02).
        $passed_before = $v !== 'turned_away' && isset($passed[$r['ip']]);
        $person = in_array($r['level'], ['ADMIN', 'COLLABORATOR', 'IP_IN_RANGE'], true) || $v === 'human' || $passed_before;
        // Allowed vs turned away (the "Who got in" card). Lines from before 'turned_away' was
        // recorded: an anonymous non-person answered 302/403 (not the challenge page, login or api/v1).
        if ($person) $gate['people']++;
        elseif (in_array($v, ['google', 'bing', 'duckduckgo'], true)) $gate['search']++;
        elseif ($v === 'turned_away' || ($v === '' && !$is_api && in_array($r['status'], [302, 403], true)
                && !in_array($r['script'], ['verify-human.php', 'login.php', 'logout.php'], true))) {
            $gate['turned_away']++;
            $away_ips[$r['ip']] = true;
        }
        elseif ($r['script'] === 'verify-human.php') $gate['challenge']++;
        elseif ($is_api) $gate['agents']++;
        // The Not found page sits outside the human check on purpose (old addresses from papers
        // must still reach a page), so it is neither let in nor turned away: its own tile, and
        // out of the "turned away" percentage, which it used to pull down (Cutting Class 77-82%
        // on 11-24/25 vs ~97% without it).
        elseif ($r['script'] === 'tools/not_found.php') $gate['not_found']++;
        else $gate['other']++;
        if (in_array($v, ['google', 'bing', 'duckduckgo'], true)) {
            $c = &$crawlers[$v];
            $c['requests'] = ($c['requests'] ?? 0) + 1;
            $c['addresses'][$r['ip']] = ($c['addresses'][$r['ip']] ?? 0) + 1;
            unset($c);
            continue;
        }
        if (in_array($r['level'], ['ADMIN', 'COLLABORATOR'], true) && $r['user'] !== '') {
            $kind = 'user'; $key = 'user:' . $r['user'];
        } elseif ($r['level'] === 'IP_IN_RANGE') {
            $kind = 'internal'; $key = $r['ip'];
        } elseif ($v === 'human' || $passed_before) {
            $kind = 'human'; $key = $r['ip'];
        } else {
            continue;
        }
        if ($kind === 'human') {
            $human_rows[$key] = ($human_rows[$key] ?? 0) + 1;
            // intent: the challenge page and failed requests say nothing about what the visitor wanted.
            if ($r['script'] !== 'verify-human.php' && $r['status'] < 400) {
                $form_only[$key] = ($form_only[$key] ?? true)
                    && $r['script'] === 'tools/feedback.php' && $r['method'] === 'GET';
            }
            if ($r['script'] !== 'verify-human.php') {
                $s = &$sessions[$key][$r['sid'] ?? ''];
                $s = $s ?? [0, true, false];
                $s[0]++;
                $s[1] = $s[1] && ($r['nav'] ?? '') === '1';
                $s[2] = $s[2] || ($r['ref'] ?? '') !== '';
                unset($s);
            }
        }
        // A real person met a server error: the monitor shows these in red (scrapers' errors are noise).
        if ($r['status'] >= 500) {
            $errors[] = ['ts' => $r['ts'], 'script' => $r['script'], 'status' => $r['status'], 'who' => $key, 'kind' => $kind,
                         'params' => $r['params'] ?? ''];
        }
        if ($r['script'] === 'verify-human.php' || $r['status'] >= 400) continue;
        $p = &$people[$key];
        $p = $p ?? ['kind' => $kind, 'ip' => $r['ip'], 'user' => $kind === 'user' ? $r['user'] : '', 'level' => $r['level'],
                    'requests' => 0, 'orgs' => [], 'first' => $r['ts'], 'last' => $r['ts']];
        $p['requests']++;
        $p['first'] = min($p['first'], $r['ts']);
        if ($r['ts'] >= $p['last']) { $p['last'] = $r['ts']; $p['ip'] = $r['ip']; }
        if ($r['org'] !== '' && moop_metrics_usage_kind($r['script'], $r['method']) !== null) {
            foreach (explode(',', $r['org']) as $o) $p['orgs'][$o] = ($p['orgs'][$o] ?? 0) + 1;
        }
        unset($p);
        if (($r['ref'] ?? '') !== '') {
            $host = explode('/', $r['ref'], 2)[0];
            $refs[$host]['n'] = ($refs[$host]['n'] ?? 0) + 1;
            $refs[$host]['people'][$key] = true;
            $refs[$host]['pages'][$r['ref']] = ($refs[$host]['pages'][$r['ref']] ?? 0) + 1;
            $lbl = moop_metrics_page_label($r['script'], $r['via'] ?? '');
            $refs[$host]['landed'][$lbl] = ($refs[$host]['landed'][$lbl] ?? 0) + 1;
        }
        // The app inside a genome browser page is part of that page, not a step of its own.
        if (($r['nav'] ?? '') === '1' && $r['status'] < 300 && ($r['via'] ?? '') !== 'embedded') {
            $trail[($r['sid'] ?? '') !== '' ? 's:' . $r['sid'] : 'p:' . $key][] =
                [round($r['ts'], 1), moop_metrics_page_label($r['script'], $r['via'] ?? ''), explode(',', $r['org'])[0], $key];
        }
    }
    // Form bots out of the people, their visits and the 'people' gate count (see the doc comment).
    $form_bot_ips = [];
    foreach ($form_only as $key => $only) {
        if (!$only || !isset($people[$key])) continue;
        $form_bot_ips[] = $people[$key]['ip'];
        unset($people[$key]);
        $gate['people'] -= $human_rows[$key] ?? 0;
        $gate['form_bots'] += $human_rows[$key] ?? 0;
    }
    // One page, nothing after (see the doc comment): every session one request, a page load, no referrer.
    $one_page_ips = [];
    foreach ($sessions as $key => $by_sid) {
        // Our own network is staff, not a bot farm (planosphere/cuttingclass have no auto-login ranges).
        if (!isset($people[$key]) || moop_geoip_is_private_or_self($people[$key]['ip'])) continue;
        foreach ($by_sid as $s) if ($s[0] !== 1 || !$s[1] || $s[2]) continue 2;
        $one_page_ips[] = $people[$key]['ip'];
        unset($people[$key]);
        $gate['people'] -= $human_rows[$key] ?? 0;
        $gate['one_page'] += $human_rows[$key] ?? 0;
    }
    if ($form_bot_ips || $one_page_ips) {
        foreach ($trail as $b => $pages) {
            $trail[$b] = array_values(array_filter($pages, fn($pg) => isset($people[$pg[3]])));
            if (!$trail[$b]) unset($trail[$b]);
        }
    }
    return ['people' => moop_metrics_visitors_locate($people), 'crawlers' => $crawlers,
            'visits' => moop_metrics_split_visits($trail, $people), 'errors' => $errors, 'agents' => $agents,
            'gate' => $gate, 'away_ips' => array_keys($away_ips), 'referrers' => $refs,
            'form_bot_ips' => $form_bot_ips, 'one_page_ips' => $one_page_ips,
            'not_found_paths' => moop_metrics_not_found_top($nf_paths)];
}

/** Most-asked missing paths first; capped so random bot probes cannot swell a daily summary. */
function moop_metrics_not_found_top(array $paths, int $keep = 300): array {
    uasort($paths, fn($a, $b) => [count($b['ips']), $b['n']] <=> [count($a['ips']), $a['n']]);
    return array_slice($paths, 0, $keep, true);
}

const MOOP_METRICS_VISIT_GAP = 1800;   // 30 minutes without a page = the visit ended (the usual web-analytics rule)
const MOOP_METRICS_VISIT_MAX_PAGES = 60;

/** Page loads per browser -> visits: [who, kind, start, end, pages => [[ts, label, org], ...]]. */
function moop_metrics_split_visits(array $trail, array $people): array {
    $visits = [];
    foreach ($trail as $pages) {
        usort($pages, fn($a, $b) => $a[0] <=> $b[0]);
        $cur = null;
        foreach ($pages as [$ts, $label, $org, $who]) {
            if ($cur === null || $ts - $cur['end'] > MOOP_METRICS_VISIT_GAP) {
                if ($cur) $visits[] = $cur;
                $cur = ['who' => $who, 'kind' => $people[$who]['kind'] ?? '', 'start' => $ts, 'end' => $ts, 'pages' => []];
            }
            $cur['end'] = $ts;
            if (count($cur['pages']) < MOOP_METRICS_VISIT_MAX_PAGES) $cur['pages'][] = [$ts, $label, $org];
        }
        if ($cur) $visits[] = $cur;
    }
    usort($visits, fn($a, $b) => $b['start'] <=> $a['start']);
    return $visits;
}

/** A page's name for paths: what a visitor would call it, not the script file. */
function moop_metrics_page_label(string $script, string $via = ''): string {
    if ($script === 'auth_gateway.php') {
        // Lines from before 'via' cannot tell the embedded app from a new window.
        return $via === 'window' ? 'Genome browser (new window)' : ($via === 'embedded' ? 'Genome browser page' : 'Genome browser (app loaded)');
    }
    if ($script === 'tools/parent.php' && $via === 'gene_link') return 'Gene (link from genome browser)';
    static $map = [
        'index.php' => 'Home', 'about.php' => 'About', 'help.php' => 'Help', 'page.php' => 'Content page',
        'login.php' => 'Log in', 'jbrowse2.php' => 'Genome browser page',
        'tools/organism.php' => 'Organism', 'tools/assembly.php' => 'Assembly', 'tools/gene_set.php' => 'Gene set',
        'tools/parent.php' => 'Gene', 'tools/groups.php' => 'Group', 'tools/multi_organism.php' => 'Several organisms',
        'tools/search.php' => 'Search', 'tools/blast.php' => 'BLAST', 'tools/downloads.php' => 'Downloads',
        'tools/retrieve_sequences.php' => 'Retrieve sequences', 'tools/moopmart.php' => 'Data Exporter',
        'tools/anatomy_search.php' => 'Anatomy search', 'tools/ontology_browser.php' => 'Ontology browser',
        'tools/ontology_term.php' => 'Ontology term', 'tools/crosswalk.php' => 'ID translator',
        'tools/expression.php' => 'Expression', 'tools/primer_blast.php' => 'Primer BLAST', 'tools/primer_maker.php' => 'Primer Maker',
    ];
    if (isset($map[$script])) return $map[$script];
    if (strpos($script, 'admin/') === 0) return 'Admin';
    return ucfirst(str_replace('_', ' ', basename($script, '.php')));
}

/**
 * Agent API traffic (api/v1/ and llms.txt) -- what assistants DO, never what their users asked:
 * per agent and per endpoint, counts, speed, errors, and the busiest single minute (a loop
 * fetching gene by gene shows up as a burst; a bulk endpoint may serve it better).
 * Kept per day: [agent => [requests, outside, addresses => [ip => n], endpoints => [ep => n]],
 *                '_ep' => [ep => [n, ms, max_ms, errors, max_mb, burst]]]. Bursts: [ip|ep|minute => n].
 */
function moop_metrics_agent_add(array &$a, array $r): void {
    $name = moop_metrics_agent_name($r['agent'] ?? '');
    $ep = $r['script'] === 'llms.php' ? 'llms.txt' : substr($r['script'], strlen('api/v1/'), -4);
    $outside = !moop_geoip_is_private_or_self($r['ip']) && $r['level'] === 'PUBLIC';
    $t = &$a['by_agent'][$name];
    $t['requests'] = ($t['requests'] ?? 0) + 1;
    $t['outside'] = ($t['outside'] ?? 0) + ($outside ? 1 : 0);
    $t['addresses'][$r['ip']] = ($t['addresses'][$r['ip']] ?? 0) + 1;
    $t['endpoints'][$ep] = ($t['endpoints'][$ep] ?? 0) + 1;
    unset($t);
    $e = &$a['by_endpoint'][$ep];
    $e = $e ?? ['n' => 0, 'outside' => 0, 'ms' => 0, 'max_ms' => 0, 'errors' => 0, 'max_mb' => 0, 'burst' => 0, 'orgs' => []];
    $e['n']++;
    $e['outside'] += $outside ? 1 : 0;
    $e['ms'] += $r['ms'];
    $e['max_ms'] = max($e['max_ms'], $r['ms']);
    $e['errors'] += $r['status'] >= 500 ? 1 : 0;
    $e['max_mb'] = max($e['max_mb'], $r['peak_mb'] ?? 0);
    if ($r['org'] !== '') foreach (explode(',', $r['org']) as $o) $e['orgs'][$o] = ($e['orgs'][$o] ?? 0) + 1;
    $bk = $r['ip'] . '|' . $ep . '|' . intdiv((int) $r['ts'], 60);
    $a['_burst'][$bk] = ($a['_burst'][$bk] ?? 0) + 1;
    $e['burst'] = max($e['burst'], $a['_burst'][$bk]);
    unset($e);
}

/** This machine: loopback, or one of its own addresses (what gethostname() resolves to). */
function moop_metrics_is_own_address(string $ip): bool {
    static $own = null;
    if ($own === null) {
        $own = ['127.0.0.1' => true, '::1' => true];
        $host = gethostname();
        foreach (($host !== false ? (gethostbynamel($host) ?: []) : []) as $a) $own[$a] = true;
    }
    return isset($own[$ip]);
}

/** An uptime / health-check monitor, by User-Agent: it polls on a timer and is never a person. */
function moop_metrics_is_monitor(string $ua): bool {
    return $ua !== '' && preg_match('/Blackbox Exporter|Prometheus|UptimeRobot|Pingdom|StatusCake|Site24x7|check_http'
        . '|monitoring-plugins|Nagios|Zabbix|kube-probe|ELB-HealthChecker|Better ?Uptime|Uptime-Kuma|Datadog\/Synthetics/i', $ua) === 1;
}

function moop_geoip_is_private_or_self(string $ip): bool {
    require_once __DIR__ . '/geoip.php';
    return moop_geoip_is_private($ip);
}

const MOOP_AGENT_BROWSER = 'Web browser (or a tool posing as one)';

/** Which assistant or program, from the User-Agent. */
function moop_metrics_agent_name(string $ua): string {
    foreach (['ChatGPT-User' => 'ChatGPT', 'OAI-SearchBot' => 'ChatGPT search', 'GPTBot' => 'OpenAI crawler',
              'Claude-User' => 'Claude', 'Claude-SearchBot' => 'Claude search', 'ClaudeBot' => 'Anthropic crawler', 'Claude-Web' => 'Claude',
              'Perplexity-User' => 'Perplexity', 'PerplexityBot' => 'Perplexity crawler', 'MistralAI-User' => 'Mistral',
              'meta-externalfetcher' => 'Meta AI', 'Google-Extended' => 'Google AI', 'Gemini' => 'Gemini', 'DuckAssistBot' => 'DuckDuckGo AI',
              'python-requests' => 'Python script', 'python-httpx' => 'Python script', 'aiohttp' => 'Python script', 'Python-urllib' => 'Python script',
              'curl/' => 'curl', 'Wget' => 'wget', 'node-fetch' => 'Node script', 'axios' => 'Node script', 'undici' => 'Node script',
              'Go-http-client' => 'Go program', 'R (' => 'R', 'httr' => 'R', 'libcurl' => 'R / libcurl'] as $needle => $name) {
        if (stripos($ua, $needle) !== false) return $name;
    }
    if ($ua === '') return 'No name given';
    return stripos($ua, 'Mozilla/') === 0 ? MOOP_AGENT_BROWSER : 'Other program';
}

/** Combine per-day agent summaries. */
function moop_metrics_agents_merge(array $days): array {
    $out = ['by_agent' => [], 'by_endpoint' => []];
    foreach ($days as $a) {
        foreach (($a['by_agent'] ?? []) as $name => $t) {
            $o = &$out['by_agent'][$name];
            $o['requests'] = ($o['requests'] ?? 0) + $t['requests'];
            $o['outside'] = ($o['outside'] ?? 0) + $t['outside'];
            foreach ($t['addresses'] as $ip => $n) $o['addresses'][$ip] = ($o['addresses'][$ip] ?? 0) + $n;
            // Summed per day: an address seen on two days counts twice, so over several days this is
            // an upper bound ('address_n_upper'). Exact would mean keeping every address of every day.
            $o['address_n'] = ($o['address_n'] ?? 0) + ($t['address_n'] ?? count($t['addresses']));
            foreach ($t['endpoints'] as $ep => $n) $o['endpoints'][$ep] = ($o['endpoints'][$ep] ?? 0) + $n;
            unset($o);
        }
        foreach (($a['by_endpoint'] ?? []) as $ep => $e) {
            $o = &$out['by_endpoint'][$ep];
            $o = $o ?? ['n' => 0, 'outside' => 0, 'ms' => 0, 'max_ms' => 0, 'errors' => 0, 'max_mb' => 0, 'burst' => 0, 'orgs' => []];
            foreach (['n', 'outside', 'ms', 'errors'] as $f) $o[$f] += $e[$f];
            foreach (['max_ms', 'max_mb', 'burst'] as $f) $o[$f] = max($o[$f], $e[$f]);
            foreach ($e['orgs'] as $org => $n) $o['orgs'][$org] = ($o['orgs'][$org] ?? 0) + $n;
            unset($o);
        }
    }
    uasort($out['by_agent'], fn($x, $y) => $y['requests'] <=> $x['requests']);
    uasort($out['by_endpoint'], fn($x, $y) => $y['n'] <=> $x['n']);
    $out = moop_metrics_trim_agents($out);
    if (count(array_filter($days)) > 1) foreach ($out['by_agent'] as &$o) $o['address_n_upper'] = true;
    unset($o);
    return $out;
}

/**
 * Visits -> page statistics: per page, views, entrances, exits, and time on page (median and
 * typical upper end), measured as the gap to the next page in the same visit -- the last page of
 * a visit has no next page, so its time is unknown and not counted (every analytics tool has this
 * limit). Also the commonest "from -> to" steps and the commonest opening paths (first 4 pages).
 */
function moop_metrics_visit_stats(array $visits): array {
    $pages = [];
    $steps = [];
    $paths = [];
    $durations = [];
    foreach ($visits as $v) {
        $n = count($v['pages']);
        $durations[] = $v['end'] - $v['start'];
        $labels = [];
        foreach ($v['pages'] as $i => [$ts, $label, $org]) {
            $p = &$pages[$label];
            $p = $p ?? ['views' => 0, 'entrances' => 0, 'exits' => 0, 'times' => []];
            $p['views']++;
            if ($i === 0) $p['entrances']++;
            if ($i === $n - 1) {
                $p['exits']++;
            } else {
                $p['times'][] = $v['pages'][$i + 1][0] - $ts;
                $next = $v['pages'][$i + 1][1];
                $steps[$label . ' → ' . $next] = ($steps[$label . ' → ' . $next] ?? 0) + 1;
            }
            unset($p);
            if (end($labels) !== $label) $labels[] = $label;   // repeat views of one page = one step
        }
        $path = implode(' → ', array_slice($labels, 0, 4)) . (count($labels) > 4 ? ' → …' : '');
        $paths[$path] = ($paths[$path] ?? 0) + 1;
    }
    $pct = function (array $xs, float $q) { if (!$xs) return null; sort($xs); return $xs[(int) floor(($q) * (count($xs) - 1))]; };
    foreach ($pages as &$p) {
        $p['median_s'] = $pct($p['times'], 0.5);
        $p['p90_s'] = $pct($p['times'], 0.9);
        $p['timed'] = count($p['times']);
        unset($p['times']);
    }
    unset($p);
    uasort($pages, fn($a, $b) => $b['views'] <=> $a['views']);
    arsort($steps);
    arsort($paths);
    return ['pages' => $pages, 'steps' => array_slice($steps, 0, 30, true), 'paths' => array_slice($paths, 0, 30, true),
            'visits' => count($visits), 'median_visit_s' => $pct($durations, 0.5),
            'one_page' => count(array_filter($visits, fn($v) => count($v['pages']) === 1))];
}

/** Add cc / country / region to each person from their (latest) address. */
function moop_metrics_visitors_locate(array $people): array {
    require_once __DIR__ . '/geoip.php';
    foreach ($people as &$p) {
        if ($p['kind'] === 'internal') {
            $g = ['cc' => 'LAN', 'country' => 'Institute network', 'region' => ''];
        } else {
            $g = moop_geoip_lookup($p['ip']) ?? ['cc' => '', 'country' => 'Unknown', 'region' => ''];
            if ($g['cc'] === 'LAN') $g['country'] = 'Institute network';   // e.g. an admin signed in at work
        }
        $p += $g;
    }
    unset($p);
    return $people;
}

/**
 * Where a list of addresses is from, by country (local DB-IP lookup; nothing leaves the host).
 * Returns ['rows' => [[country, n, top region, its n], ...] most first, up to $top, 'more' => addresses
 * in the other countries, 'more_countries' => how many]. Used for the one-page tile (2026-12-02).
 */
function moop_metrics_ip_places(array $ips, int $top = 4): array {
    require_once __DIR__ . '/geoip.php';
    $c = [];
    foreach ($ips as $ip) {
        $g = moop_geoip_lookup((string) $ip) ?? ['country' => 'Unknown', 'region' => ''];
        $k = $g['country'] !== '' ? $g['country'] : 'Unknown';
        $c[$k]['n'] = ($c[$k]['n'] ?? 0) + 1;
        if ($g['region'] !== '') $c[$k]['r'][$g['region']] = ($c[$k]['r'][$g['region']] ?? 0) + 1;
    }
    uasort($c, fn($a, $b) => $b['n'] <=> $a['n']);
    $rows = [];
    foreach (array_slice($c, 0, $top, true) as $k => $x) {
        $r = $x['r'] ?? [];
        arsort($r);
        $rows[] = [$k, $x['n'], (string) (array_key_first($r) ?? ''), (int) (reset($r) ?: 0)];
    }
    $rest = array_slice($c, $top, null, true);
    return ['rows' => $rows, 'more' => array_sum(array_column($rest, 'n')), 'more_countries' => count($rest)];
}

/** Combine several moop_metrics_visitors() results (days). A person on several days counts once. */
function moop_metrics_visitors_merge(array $list): array {
    $out = ['people' => [], 'crawlers' => [], 'visits' => [], 'errors' => [], 'agents' => [], 'gate' => []];
    $agents = [];
    $away = [];
    $form_bots = [];
    $one_page = [];
    $nf = [];
    foreach ($list as $v) {
        foreach (($v['form_bot_ips'] ?? []) as $ip) $form_bots[$ip] = true;
        foreach (($v['one_page_ips'] ?? []) as $ip) $one_page[$ip] = true;
        foreach (($v['not_found_paths'] ?? []) as $path => $p) {
            $t = &$nf[$path];
            $t['n'] = ($t['n'] ?? 0) + $p['n'];
            $t['ips'] = ($t['ips'] ?? []) + $p['ips'];
            foreach (($p['refs'] ?? []) as $ref => $n) $t['refs'][$ref] = ($t['refs'][$ref] ?? 0) + $n;
            $t['last'] = max($t['last'] ?? 0, $p['last']);
            unset($t);
        }
        $out['visits'] = array_merge($out['visits'], $v['visits'] ?? []);
        $out['errors'] = array_merge($out['errors'], $v['errors'] ?? []);
        $agents[] = $v['agents'] ?? [];
        foreach (($v['gate'] ?? []) as $k => $n) $out['gate'][$k] = ($out['gate'][$k] ?? 0) + $n;
        foreach (($v['away_ips'] ?? []) as $ip) $away[$ip] = true;
        foreach (($v['referrers'] ?? []) as $host => $r) {
            $t = &$out['referrers'][$host];
            $t['n'] = ($t['n'] ?? 0) + $r['n'];
            $t['people'] = ($t['people'] ?? []) + $r['people'];
            foreach (['pages', 'landed'] as $f) foreach ($r[$f] as $k => $n) $t[$f][$k] = ($t[$f][$k] ?? 0) + $n;
            unset($t);
        }
        foreach (($v['people'] ?? []) as $k => $p) {
            $t = &$out['people'][$k];
            if ($t === null) { $t = $p; unset($t); continue; }
            $t['requests'] += $p['requests'];
            foreach ($p['orgs'] as $o => $n) $t['orgs'][$o] = ($t['orgs'][$o] ?? 0) + $n;
            $t['first'] = min($t['first'], $p['first']);
            if ($p['last'] >= $t['last']) {
                foreach (['last', 'ip', 'cc', 'country', 'region'] as $f) $t[$f] = $p[$f] ?? $t[$f];
            }
            unset($t);
        }
        foreach (($v['crawlers'] ?? []) as $e => $c) {
            $t = &$out['crawlers'][$e];
            $t['requests'] = ($t['requests'] ?? 0) + $c['requests'];
            foreach ($c['addresses'] as $ip => $n) $t['addresses'][$ip] = ($t['addresses'][$ip] ?? 0) + $n;
            unset($t);
        }
    }
    $out['agents'] = moop_metrics_agents_merge($agents);
    $out['away_ips'] = array_keys($away);
    $out['form_bot_ips'] = array_keys($form_bots);
    $out['not_found_paths'] = moop_metrics_not_found_top($nf);
    // An address that was a person on another day is a person, not a one-page visitor.
    $out['one_page_ips'] = array_values(array_diff(array_keys($one_page), array_column($out['people'], 'ip')));
    usort($out['visits'], fn($a, $b) => $b['start'] <=> $a['start']);
    usort($out['errors'], fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $out;
}

/**
 * Group people by place. $by = 'country' or 'region'. Each row: label, people, requests,
 * orgs => [organism => people who used it], kinds => [kind => people]. Most people first.
 */
function moop_metrics_visitor_places(array $people, string $by): array {
    $rows = [];
    foreach ($people as $p) {
        $label = $by === 'region' && ($p['region'] ?? '') !== '' ? $p['region'] . ', ' . $p['country'] : $p['country'];
        $t = &$rows[$label];
        $t = $t ?? ['label' => $label, 'people' => 0, 'requests' => 0, 'orgs' => [], 'kinds' => []];
        $t['people']++;
        $t['requests'] += $p['requests'];
        $t['kinds'][$p['kind']] = ($t['kinds'][$p['kind']] ?? 0) + 1;
        foreach (array_keys($p['orgs']) as $o) $t['orgs'][$o] = ($t['orgs'][$o] ?? 0) + 1;
        unset($t);
    }
    foreach ($rows as &$t) arsort($t['orgs']);
    unset($t);
    uasort($rows, fn($a, $b) => [$b['people'], $b['requests']] <=> [$a['people'], $a['requests']]);
    return array_values($rows);
}

/** Per organism: people, uses, and the places those people were (region-level, people each). */
function moop_metrics_visitor_organisms(array $people): array {
    $rows = [];
    foreach ($people as $p) {
        $place = ($p['region'] ?? '') !== '' ? $p['region'] . ', ' . $p['country'] : $p['country'];
        foreach ($p['orgs'] as $o => $n) {
            $t = &$rows[$o];
            $t = $t ?? ['organism' => $o, 'people' => 0, 'uses' => 0, 'places' => []];
            $t['people']++;
            $t['uses'] += $n;
            $t['places'][$place] = ($t['places'][$place] ?? 0) + 1;
            unset($t);
        }
    }
    foreach ($rows as &$t) arsort($t['places']);
    unset($t);
    uasort($rows, fn($a, $b) => [$b['people'], $b['uses']] <=> [$a['people'], $a['uses']]);
    return array_values($rows);
}

/**
 * One finished day, summarised, for the 30-day view: {cache}/metrics/daily-YYYY-MM-DD.json.
 * Built by housekeeping once the day is over, so the page adds up 30 small files instead of
 * re-reading 30 days of request lines. Rebuilt if the day's log is newer than its summary.
 * Same 30-day retention as the logs (it names users and addresses).
 */
function moop_metrics_build_daily(?int $now = null, ?string $dir = null): int {
    $dir = $dir ?? moop_metrics_dir();
    $today = date('Y-m-d', $now ?? time());
    $built = 0;
    foreach (glob("$dir/requests-*.tsv") ?: [] as $log) {
        if (!preg_match('/requests-(\d{4}-\d{2}-\d{2})\.tsv$/', $log, $m) || $m[1] >= $today) continue;
        $out = "$dir/daily-{$m[1]}.json";
        // v2 (2026-11-23) added 'visitors', v3 visits/errors/agents, v4 gate + person level, v6 form bots (2026-11-30), v7 gate 'not_found' (2026-12-02), v8 gate 'one_page' (2026-12-02), v9 not_found_paths (2026-12-03); older summaries are rebuilt once, while their log is kept.
        if (is_file($out) && filemtime($out) >= filemtime($log)
            && (json_decode((string) file_get_contents($out), true)['v'] ?? 1) >= 12) continue;
        $rows = function () use ($log) {
            $fh = fopen($log, 'r');
            while ($fh && ($line = fgets($fh)) !== false) {
                if ($row = moop_metrics_parse($line)) yield $row;
            }
            if ($fh) fclose($fh);
        };
        $summary = moop_metrics_summarise($rows(), 20);
        $summary['usage'] = moop_metrics_usage($rows());
        $summary['visitors'] = moop_metrics_visitors($rows());
        unset($summary['visitors']['agents']['_burst']);
        $summary['visitors']['agents'] = moop_metrics_trim_agents($summary['visitors']['agents']);
        $summary['v'] = 12;   // 10: usage skips turned-away requests (2026-12-11); 11: per-address tables bounded; 12: genome-browser page labels (2026-12-15)
        $summary['date'] = $m[1];
        $summary['skipped'] = moop_metrics_skipped($m[1], $dir);
        $tmp = tempnam($dir, '.daily.');
        if ($tmp && file_put_contents($tmp, json_encode($summary)) !== false && rename($tmp, $out)) {
            @chmod($out, 0640);   // names users and addresses, like the log it summarises
            $built++;
        } elseif ($tmp) {
            @unlink($tmp);
        }
    }
    return $built;
}

/**
 * Add up summaries (daily files, plus today's live one) into the same shape
 * moop_metrics_summarise() returns. Counts, totals and maxima are exact; "slowest 5%" becomes the
 * worst day's figure, and the overall memory percentile likewise — percentiles do not add.
 */
function moop_metrics_merge(array $summaries): array {
    $m = ['requests' => 0, 'by_script' => [], 'by_who' => [], 'slowest' => [], 'peak_p95_mb' => 0, 'peak_max_mb' => 0,
          'io' => ['measured' => 0, 'cold' => 0, 'disk_kb' => 0], 'by_org_disk' => [], 'skipped' => 0];
    foreach ($summaries as $s) {
        $m['requests'] += (int) ($s['requests'] ?? 0);
        foreach (($s['by_script'] ?? []) as $k => $v) {
            $t = &$m['by_script'][$k];
            $t = $t ?? ['count' => 0, 'total_ms' => 0, 'max_ms' => 0, 'p95_ms' => 0, 'mb_x_count' => 0, 'max_mb' => 0, 'errors' => 0];
            $t['count'] += $v['count'];
            $t['total_ms'] += $v['total_ms'];
            $t['max_ms'] = max($t['max_ms'], $v['max_ms']);
            $t['p95_ms'] = max($t['p95_ms'], $v['p95_ms']);
            $t['mb_x_count'] += $v['mean_mb'] * $v['count'];
            $t['max_mb'] = max($t['max_mb'], $v['max_mb']);
            $t['errors'] += $v['errors'];
            foreach (['db_ms', 'db_n', 'io_n', 'cold', 'disk_kb'] as $f) $t[$f] = ($t[$f] ?? 0) + ($v[$f] ?? 0);
            unset($t);
        }
        foreach (['measured', 'cold', 'disk_kb'] as $f) $m['io'][$f] += (int) ($s['io'][$f] ?? 0);
        foreach (($s['by_org_disk'] ?? []) as $k => $v) {
            $t = &$m['by_org_disk'][$k];
            foreach (['requests', 'cold', 'disk_kb'] as $f) $t[$f] = ($t[$f] ?? 0) + ($v[$f] ?? 0);
            unset($t);
        }
        $m['skipped'] += (int) ($s['skipped'] ?? 0);
        foreach (($s['by_who_rest'] ?? []) as $f => $v) $m['by_who_rest'][$f] = $f === 'max_mb' ? max($m['by_who_rest'][$f] ?? 0, $v) : ($m['by_who_rest'][$f] ?? 0) + $v;
        foreach (($s['by_who'] ?? []) as $k => $v) {
            $t = &$m['by_who'][$k];
            $t = $t ?? ['count' => 0, 'total_ms' => 0, 'max_mb' => 0, 'level' => $v['level'], 'ip' => $v['ip']];
            $t['count'] += $v['count'];
            $t['total_ms'] += $v['total_ms'];
            $t['max_mb'] = max($t['max_mb'], $v['max_mb']);
            unset($t);
        }
        $m['slowest'] = array_merge($m['slowest'], $s['slowest'] ?? []);
        $m['peak_p95_mb'] = max($m['peak_p95_mb'], $s['peak_p95_mb'] ?? 0);
        $m['peak_max_mb'] = max($m['peak_max_mb'], $s['peak_max_mb'] ?? 0);
    }
    foreach ($m['by_script'] as &$t) {
        $t['mean_ms'] = (int) round($t['total_ms'] / max(1, $t['count']));
        $t['mean_mb'] = round($t['mb_x_count'] / max(1, $t['count']), 1);
        unset($t['mb_x_count']);
    }
    unset($t);
    uasort($m['by_script'], fn($a, $b) => $b['total_ms'] <=> $a['total_ms']);
    [$m['by_who'], $m['by_who_rest']] = moop_metrics_trim_who($m['by_who'], $m['by_who_rest'] ?? []);
    uasort($m['by_org_disk'], fn($a, $b) => $b['disk_kb'] <=> $a['disk_kb']);
    usort($m['slowest'], fn($a, $b) => $b['ms'] <=> $a['ms']);
    $m['slowest'] = array_slice($m['slowest'], 0, 20);
    return $m;
}

/** Requests the safety cap counted but did not log on $date (0 = none, the day is complete). */
function moop_metrics_skipped(string $date, ?string $dir = null): int {
    $f = ($dir ?? moop_metrics_dir()) . "/skipped-$date.cnt";
    clearstatcache(true, $f);
    return is_file($f) ? (int) filesize($f) : 0;
}

/** The daily summaries for the last $days finished days (oldest first), as decoded arrays. */
function moop_metrics_daily(int $days, ?int $now = null): array {
    $out = [];
    $now = $now ?? time();
    for ($i = $days; $i >= 1; $i--) {
        $date = date('Y-m-d', strtotime("-$i day", $now));
        $file = moop_metrics_dir() . "/daily-$date.json";
        // Compacted one file at a time, so only one full old-format file is ever in memory.
        if (is_readable($file) && is_array($d = json_decode((string) file_get_contents($file), true))) $out[] = moop_metrics_daily_compact($d);
    }
    return $out;
}

/** Searches that found nothing (api/search_miss.php) since $since: newest first. */
function moop_metrics_search_misses(int $since): array {
    $out = [];
    for ($d = $since - 86400; $d <= time() + 60; $d += 86400) {
        $f = moop_metrics_dir() . '/search-misses-' . date('Y-m-d', $d) . '.tsv';
        if (!is_readable($f)) continue;
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $c = explode("\t", $line);
            if (count($c) < 7 || (int) $c[0] < $since) continue;
            $out[] = ['ts' => (int) $c[0], 'who' => $c[1], 'level' => $c[2], 'organisms' => (int) $c[3],
                      'maps_to' => $c[4] === '1', 'page' => $c[5], 'words' => $c[6]];
        }
    }
    usort($out, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $out;
}

