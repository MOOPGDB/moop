#!/usr/bin/env php
<?php

/**
 * MOOP Setup Preflight Check
 *
 * Validates that all prerequisites for a working MOOP installation are met.
 * Run after cloning the repo or after system changes (PHP upgrades, etc.).
 *
 * Usage: php setup-check.php
 *
 * Exit codes:
 *   0 = all checks passed
 *   1 = one or more checks failed
 */

// CLI-only: never expose install diagnostics (paths, OS user, tool inventory) over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// ── ANSI Colors ──────────────────────────────────────────────────────────────

const C_GREEN  = "\033[0;32m";
const C_RED    = "\033[0;31m";
const C_YELLOW = "\033[1;33m";
const C_CYAN   = "\033[1;36m";
const C_BOLD   = "\033[1m";
const C_RESET  = "\033[0m";

// ── Counters ─────────────────────────────────────────────────────────────────

$passes = 0;
$fails  = 0;
$warns  = 0;

// ── Utility Functions ────────────────────────────────────────────────────────

function pass($label) {
    global $passes;
    $passes++;
    echo "  " . C_GREEN . "[PASS]" . C_RESET . " $label\n";
}

function fail($label, $fix = '') {
    global $fails;
    $fails++;
    echo "  " . C_RED . "[FAIL]" . C_RESET . " $label\n";
    if ($fix) {
        echo "         " . C_YELLOW . "Fix: " . C_RESET . "$fix\n";
    }
}

function warn($label, $note = '') {
    global $warns;
    $warns++;
    echo "  " . C_YELLOW . "[WARN]" . C_RESET . " $label\n";
    if ($note) {
        echo "         $note\n";
    }
}

function section($title) {
    echo "\n" . C_CYAN . "── $title " . str_repeat('─', max(1, 56 - strlen($title))) . C_RESET . "\n\n";
}

/**
 * Detect the web server user/group from running processes.
 *
 * When this script runs from CLI, posix_getuid() returns the CLI user (e.g.
 * ubuntu), not the web server. Instead we inspect running apache2/httpd/nginx/
 * php-fpm worker processes (skipping root, which owns the parent process) to
 * find the actual web server identity. Falls back to 'www-data' if no web
 * server process is detected.
 */
function detectWebUser() {
    $user  = 'www-data';
    $group = 'www-data';

    // Look for non-root worker processes. PHP-FPM is checked first because
    // it's the process that actually runs PHP — its user is what matters for
    // file permissions, even if a different user runs the nginx/httpd frontend.
    $detect_cmds = [
        "ps -eo user,comm --no-headers | awk '\$2 ~ /php-fpm/ && \$1 != \"root\" {print \$1; exit}'",
        "ps -eo user,comm --no-headers | awk '\$2 ~ /apache2|httpd/ && \$1 != \"root\" {print \$1; exit}'",
        "ps -eo user,comm --no-headers | awk '\$2 ~ /nginx/ && \$1 != \"root\" {print \$1; exit}'",
    ];

    foreach ($detect_cmds as $cmd) {
        $output = [];
        @exec($cmd, $output);
        $detected = trim($output[0] ?? '');
        if (!empty($detected)) {
            $user = $detected;
            // Resolve primary group for this user
            if (function_exists('posix_getpwnam')) {
                $pwinfo = posix_getpwnam($user);
                if ($pwinfo !== false) {
                    $grinfo = posix_getgrgid($pwinfo['gid']);
                    if ($grinfo !== false) {
                        $group = $grinfo['name'];
                    }
                }
            } else {
                // Fallback without posix: parse `id` command output
                $id_output = [];
                @exec("id " . escapeshellarg($user) . " 2>/dev/null", $id_output);
                if (!empty($id_output[0]) && preg_match('/gid=\d+\(([^)]+)\)/', $id_output[0], $m)) {
                    $group = $m[1];
                }
            }
            break;
        }
    }

    return ['user' => $user, 'group' => $group];
}

/**
 * Check if a CLI tool is available via `which`.
 */
/**
 * Which web server is actually running? MOOP supports both Apache and nginx, so no
 * check may assume one. Detected from running processes (same approach as
 * detectWebUser), falling back to which config tree exists on disk.
 *
 * @return string 'nginx' | 'apache' | 'unknown'
 */
function detectWebServer() {
    static $flavor = null;
    if ($flavor !== null) return $flavor;

    $out = [];
    @exec("ps -eo comm --no-headers 2>/dev/null | sort -u", $out);
    $procs = implode(' ', $out);
    if (preg_match('/\bnginx\b/', $procs))          return $flavor = 'nginx';
    if (preg_match('/\b(apache2|httpd)\b/', $procs)) return $flavor = 'apache';

    // Nothing running (fresh install, or checking before starting the server).
    if (is_dir('/etc/nginx'))                        return $flavor = 'nginx';
    if (is_dir('/etc/httpd') || is_dir('/etc/apache2')) return $flavor = 'apache';
    return $flavor = 'unknown';
}

/**
 * Numeric uid/gid for the web server account. Cached; resolved without posix.
 *
 * The posix extension is NOT loaded in this PHP CLI (verified 2026-07-16), so
 * posix_getpwnam() and friends are unavailable here even though the same functions
 * work under php-fpm. Fall back to id/getent.
 *
 * @return array{uid:?int, gid:?int}
 */
function webUserIds($web_user, $web_group) {
    static $ids = null;
    if ($ids !== null) return $ids;

    $uid = $gid = null;
    if (function_exists('posix_getpwnam')) {
        $p = @posix_getpwnam($web_user);
        if (is_array($p)) $uid = (int) $p['uid'];
        $g = @posix_getgrnam($web_group);
        if (is_array($g)) $gid = (int) $g['gid'];
    }
    if ($uid === null) {
        $o = [];
        @exec('id -u ' . escapeshellarg($web_user) . ' 2>/dev/null', $o);
        if (!empty($o[0]) && ctype_digit(trim($o[0]))) $uid = (int) trim($o[0]);
    }
    if ($gid === null) {
        $o = [];
        @exec('getent group ' . escapeshellarg($web_group) . ' 2>/dev/null', $o);
        if (!empty($o[0])) {
            $parts = explode(':', $o[0]);
            if (isset($parts[2]) && ctype_digit($parts[2])) $gid = (int) $parts[2];
        }
    }
    return $ids = ['uid' => $uid, 'gid' => $gid];
}

/**
 * Can the WEB SERVER write here? — not "can whoever ran this script write here".
 *
 * is_writable() answers for the current process. Run as the deploy user (the normal case
 * for a preflight) it is owner-biased and wrong in BOTH directions: it says "no" for a
 * directory apache owns and can write (observed on archived_gene_sets, apache:apache 755)
 * and "yes" for one only the deploy user can write. Predict apache's DAC view from the
 * raw mode bits and numeric ids instead.
 *
 * DAC only. On an enforcing host the SELinux label can still block a write that passes
 * here — that is what the SELinux section checks, and it is the more common failure.
 */
function webCanWrite($path, $web_user, $web_group) {
    $st = @stat($path);
    if ($st === false) return false;

    $mode = $st['mode'];
    $ids  = webUserIds($web_user, $web_group);

    if ($ids['uid'] !== null && $st['uid'] === $ids['uid'] && ($mode & 0200)) return true; // owner
    if ($ids['gid'] !== null && $st['gid'] === $ids['gid'] && ($mode & 0020)) return true; // group
    if ($mode & 0002) return true;                                                         // world
    // Ids unresolvable (no posix, no id/getent): fall back rather than cry wolf.
    if ($ids['uid'] === null && $ids['gid'] === null) return is_writable($path);
    return false;
}

// Same lookup the running app uses (PATH, then /usr/local/bin, /usr/bin), so the check cannot
// pass a tool the web server then fails to find, or fail one it would find.
require_once __DIR__ . '/lib/functions_system.php';
require_once __DIR__ . '/lib/jbrowse/track_token.php';   // moop_jwt_key_paths(); needs no composer
function toolExists($tool) {
    return moop_find_executable($tool) !== '';
}

// ── Load Configuration ──────────────────────────────────────────────────────

$base = __DIR__;

require_once "$base/lib/distro_detect.php";
$distro = detectDistroFamily();
$pkg = $distro['pkg_cmd'];
$family = $distro['family'];

echo "\n" . C_BOLD . "MOOP Setup Preflight Check" . C_RESET . "\n";
echo str_repeat('=', 40) . "\n";
echo "Base directory: $base\n";

// Load site_config.php for paths
$config = null;
$config_file = "$base/config/site_config.php";
if (!file_exists($config_file)) {
    echo "\n" . C_RED . "FATAL: config/site_config.php not found." . C_RESET . "\n";
    echo "This file should exist in a freshly cloned repo.\n";
    exit(1);
}

$config = @require $config_file;
if (!is_array($config)) {
    echo "\n" . C_RED . "FATAL: config/site_config.php did not return a valid config array." . C_RESET . "\n";
    exit(1);
}

// ── Which installation are we actually reporting on? ───────────────────────
//
// Nearly every check below resolves its target from $config, not from $base. If the
// config describes a DIFFERENT deployment, this script inspects THAT one and reports
// PASS for directories, keys and users files that do not exist in the tree it was run
// from. Observed 2026-07-22 from a fresh clone on a host with a live MOOP: 29 checks
// passed — organisms/, certs/, both JWT keys, users file, data/tracks/.htaccess — all
// belonging to the OTHER install. A preflight that green-lights the wrong deployment is
// worse than no preflight, so say plainly which one is being examined.
$sc_configured = rtrim($config['root_path'] ?? '', '/') . '/' . trim($config['site'] ?? '', '/');
$sc_conf_real  = realpath($sc_configured);
$sc_base_real  = realpath($base);
$sc_mismatch   = ($sc_conf_real === false || $sc_base_real === false || $sc_conf_real !== $sc_base_real);

echo "Inspecting install: " . ($sc_conf_real ?: $sc_configured) . "\n";
if ($sc_mismatch) {
    echo "\n" . C_RED . "WARNING: config points at a DIFFERENT directory than this script."
        . C_RESET . "\n";
    echo "  Script running in : " . ($sc_base_real ?: $base) . "\n";
    echo "  Config points at  : " . ($sc_conf_real ?: $sc_configured) . "\n";
    echo "  Results below describe the CONFIGURED install, not this tree — passes here do\n";
    echo "  NOT mean this copy is ready. config/site_config.php derives the location from\n";
    echo "  its own path, so check config/site_paths.php or MOOP_ROOT_PATH / MOOP_SITE.\n";
    // Counted as a failure so it cannot be lost in a wall of passes, and so the exit
    // status is non-zero for anything scripting this.
    $fails++;
}

// Merge the admin-editable overrides, exactly as ConfigManager does at runtime
// (includes/ConfigManager.php:112 — override only when set and non-empty, so an empty
// value falls back to the shipped default).
//
// Without this, the preflight validates the SHIPPED DEFAULTS rather than the live
// config, and reports on paths the site does not use. Observed 2026-07-16: it looked
// for site_data_path at /var/www/html/moop-site-data (the stale default) while the
// real, admin-configured directory is /var/www/moop-site-data — a confident FAIL about
// a directory that is not supposed to exist. CLAUDE.md's rule ("never read
// site_config.php directly") exists for exactly this reason.
$editable_file = "$base/config/config_editable.json";
if (is_readable($editable_file)) {
    $editable = json_decode((string) @file_get_contents($editable_file), true);
    if (is_array($editable)) {
        foreach ($editable as $key => $value) {
            if ($value === '' || $value === null) continue;
            if (in_array($key, ['sequence_types', 'jbrowse2'], true)
                && is_array($value) && is_array($config[$key] ?? null)) {
                foreach ($value as $sub_key => $sub_value) {
                    if ($key === 'sequence_types' && isset($config[$key][$sub_key]) && is_array($sub_value)) {
                        $config[$key][$sub_key] = array_merge($config[$key][$sub_key], $sub_value);
                    } else {
                        $config[$key][$sub_key] = $sub_value;
                    }
                }
            } else {
                $config[$key] = $value;
            }
        }
    }
}

// The site's LINK PREFIX ("/moop", or "" when served at its domain's root) -- where its pages
// are, which is not always its folder name. Same rule as moop_url_base() in
// includes/config_init.php (this script does not load it): "/" is the root, and anything that
// is not plain path segments falls back to the folder.
$sc_prefix = trim((string) ($config['link_prefix'] ?? ''));
// No 'site' yet (before setup): the folder, as moop_url_base() does -- not "moop", which pointed a
// fresh planosphere checkout's checks at simrbase's pages (2026-11-11).
$sc_prefix = ($sc_prefix === '' ) ? '/' . trim((string) ($config['site'] ?? basename(__DIR__)), '/')
           : ($sc_prefix === '/' ? '' : '/' . trim($sc_prefix, '/'));
if ($sc_prefix !== '' && !preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $sc_prefix)) {
    $sc_prefix = '/' . preg_replace('/[^A-Za-z0-9._~-]/', '', (string) ($config['site'] ?? 'moop'));
}

$web = detectWebUser();
$web_user  = $web['user'];
$web_group = $web['group'];
echo "Web server user: $web_user:$web_group\n";
echo "Distro family: {$distro['family']} (package manager: {$distro['pkg_cmd']})\n";

// ── Section 1: PHP Environment ──────────────────────────────────────────────

section("PHP Environment");

// PHP version
if (version_compare(PHP_VERSION, '8.0.0', '>=')) {
    pass("PHP " . PHP_VERSION . " (8.0+ required)");
} else {
    fail("PHP " . PHP_VERSION . " — version 8.0+ required",
         "sudo $pkg php");
}

// Required extensions
$required_extensions = [
    'sqlite3'    => "sudo $pkg " . distroPackage('php-sqlite3', 'php-pdo', $family),
    'pdo_sqlite' => "sudo $pkg " . distroPackage('php-sqlite3', 'php-pdo', $family),
    'mbstring'   => "sudo $pkg php-mbstring",
    'json'     => $family === 'rhel'
                    ? '(bundled with php on RHEL 8+)'
                    : "sudo $pkg php-json",
    'openssl'  => "sudo $pkg " . distroPackage('php-xml', 'php-xml', $family) . ' (openssl is usually bundled)',
    'curl'     => "sudo $pkg php-curl",
];

foreach ($required_extensions as $ext => $fix) {
    if (extension_loaded($ext)) {
        pass("Extension: $ext");
    } else {
        fail("Extension: $ext not loaded", $fix);
    }
}

// posix is optional (app handles gracefully if missing)
if (extension_loaded('posix')) {
    pass("Extension: posix");
} else {
    warn("Extension: posix not loaded",
         "Optional — install with: sudo $pkg " . distroPackage('php-process', 'php-posix', $family) .
         "\n         Used for accurate file ownership detection in permission management");
}

// gd is optional: image thumbnails (gene images, lib/gene_images.php). Without it pages
// fall back to the full-size images -- slower, never broken.
if (extension_loaded('gd')) {
    pass("Extension: gd");
} else {
    warn("Extension: gd not loaded",
         "Optional — install with: sudo $pkg php-gd (then restart php-fpm / the web server)" .
         "\n         Makes thumbnails of gene images; without it pages send the full-size images");
}

// ── Section 2: CLI Tools ────────────────────────────────────────────────────

section("CLI Tools");

// On RHEL, check for EPEL repository first — several tools require it
if ($family === 'rhel') {
    $epelOutput = [];
    $epelRet = 1;
    @exec("rpm -q epel-release 2>/dev/null", $epelOutput, $epelRet);
    if ($epelRet === 0) {
        pass("EPEL repository enabled");
    } else {
        // Detect major version for the correct EPEL URL
        $rhelVer = PHP_MAJOR_VERSION >= 8 ? '9' : '8';  // safe default
        if (file_exists('/etc/os-release')) {
            $osrel = file_get_contents('/etc/os-release');
            if (preg_match('/^VERSION_ID=["\']?(\d+)/m', $osrel, $vm)) {
                $rhelVer = $vm[1];
            }
        }
        fail("EPEL repository not enabled — required for BLAST+, samtools, and other tools",
             "sudo dnf install -y https://dl.fedoraproject.org/pub/epel/epel-release-latest-$rhelVer.noarch.rpm");
    }
}

$blast_install_fix = $family === 'rhel'
    ? "BLAST+ is not in RHEL/EPEL repos. Install manually from NCBI:\n"
      . "         curl -O https://ftp.ncbi.nlm.nih.gov/blast/executables/blast+/LATEST/ncbi-blast-2.17.0+-x64-linux.tar.gz\n"
      . "         tar xzf ncbi-blast-*.tar.gz && sudo cp ncbi-blast-*/bin/* /usr/local/bin/"
    : "sudo $pkg ncbi-blast+";

$required_tools = [
    'blastn'          => $blast_install_fix,
    'blast_formatter' => $blast_install_fix,
    'blastdbcmd'      => $blast_install_fix,
    'samtools' => $family === 'rhel'
                    ? "Not in EPEL for RHEL 9. Install from source:\n"
                      . "         sudo dnf install -y gcc make zlib-devel bzip2-devel xz-devel curl-devel openssl-devel ncurses-devel\n"
                      . "         curl -LO https://github.com/samtools/samtools/releases/download/1.21/samtools-1.21.tar.bz2\n"
                      . "         tar xjf samtools-1.21.tar.bz2 && cd samtools-1.21 && ./configure && make && sudo make install"
                    : "sudo $pkg samtools",
    'tabix'    => $family === 'rhel'
                    ? "Not in EPEL for RHEL 9. Install htslib from source (provides tabix and bgzip):\n"
                      . "         curl -LO https://github.com/samtools/htslib/releases/download/1.21/htslib-1.21.tar.bz2\n"
                      . "         tar xjf htslib-1.21.tar.bz2 && cd htslib-1.21 && ./configure && make && sudo make install"
                    : "sudo $pkg tabix",
    'bgzip'    => $family === 'rhel'
                    ? "Installed with htslib (see tabix fix above)"
                    : "sudo $pkg tabix",
    'sqlite3'  => "sudo $pkg " . distroPackage('sqlite3', 'sqlite', $family),
];

foreach ($required_tools as $tool => $fix) {
    if (toolExists($tool)) {
        pass($tool);
    } else {
        fail("$tool not found in PATH", $fix);
    }
}

// Optional tools
if (toolExists('bigWigSummary')) {
    pass("bigWigSummary");
} else {
    warn("bigWigSummary not found in PATH",
         "Optional — required for the RNA-seq Expression Explorer. Install with:\n"
         . "         sudo wget -q https://hgdownload.soe.ucsc.edu/admin/exe/linux.x86_64/bigWigSummary -O /usr/local/bin/bigWigSummary && sudo chmod +x /usr/local/bin/bigWigSummary");
}

if (toolExists('jq')) {
    pass("jq");
} else {
    warn("jq not found in PATH", "Optional — install with: sudo $pkg jq");
}

// primer3 — TWO things have to be present, and only one of them is a binary.
//
// primer3's own `make install` installs the executables and NOT
// src/primer3_config/, the thermodynamic parameter tables. So primer3_core can
// be on the PATH, look installed to every check that asks "is the binary
// there", and fail on every query. Checking the binary alone would report a
// broken install as a good one — so the parameters directory is checked too,
// and a missing one is louder than a missing binary because it is the state
// that looks fine.
// The tables land in DIFFERENT places depending on how primer3 arrived — a
// Debian/Ubuntu package puts them in /etc/primer3_config/, a source build under
// the install prefix — so probe the known locations rather than name one. The
// file looked for is one primer3 actually opens: an empty primer3_config/
// directory is a real state and would pass a bare is_dir() while failing every
// query. Same list as Primer3::CONFIG_CANDIDATES; kept inline because this
// script runs before there is any config to read.
$primer3_config_dir = '';
foreach (['/etc/primer3_config', '/usr/local/share/primer3_config',
          '/usr/share/primer3_config', '/usr/share/primer3/primer3_config'] as $cand) {
    if (is_readable("$cand/dangle.dh")) { $primer3_config_dir = $cand; break; }
}

if (!toolExists('primer3_core')) {
    warn("primer3_core not found in PATH",
         "Optional — required for the primer designer. Debian and Ubuntu package it;\n"
         . "         RHEL/EPEL do not, and upstream ships a binary only for Windows.\n"
         . "         This handles either case:\n"
         . "         sudo bash scripts/install_primer3.sh");
} elseif ($primer3_config_dir === '') {
    warn("primer3_core is installed but its thermodynamic parameters are missing",
         "primer3 will FAIL ON EVERY QUERY, with PRIMER_ERROR and exit status 0.\n"
         . "         Its own `make install` does not copy primer3_config/ — that is what\n"
         . "         the installer adds:\n"
         . "         sudo bash scripts/install_primer3.sh\n"
         . "         Or set primer3_config_path if the tables are somewhere unusual.");
} else {
    pass("primer3_core (parameters in $primer3_config_dir)");
}

// jbrowse CLI — builds each gene track's search index (text-index) at registration, and sorts
// GFFs plain sort cannot. What matters is whether the WEB SERVER can run it, and this check used
// to ask only whether it existed: it passed on this host while every web build failed. Under
// SELinux a copy in the docroot (httpd_sys_content_t) may be read but not executed, and node
// needs --jitless because executable memory (httpd_execmem) is denied -- see
// scripts/install_jbrowse_cli.sh, which installs it in /usr/local/bin (bin_t) with both handled.
$jb_sys     = '/usr/local/bin/jbrowse';
$jb_local   = "$base/tools/jbrowse-cli/jbrowse-run.sh";
$jb_selinux = trim((string)@shell_exec('getenforce 2>/dev/null')) === 'Enforcing';
$jb_how     = "scripts/build_jbrowse_cli.sh ~/jbrowse-cli-build\n"
            . "         sudo scripts/install_jbrowse_cli.sh ~/jbrowse-cli-build";
if (is_file($jb_sys)) {
    if ($jb_selinux && strpos((string)@file_get_contents($jb_sys), '--jitless') === false) {
        warn("jbrowse CLI ($jb_sys) runs node without --jitless",
             "SELinux denies the web server executable memory, so node aborts and no search index is built.\n"
             . "         $jb_how");
    } else {
        pass("jbrowse CLI ($jb_sys)");
    }
    // The old hand-made bundle in the document root: unused once /usr/local/bin has the CLI,
    // downloadable over HTTP, and it carried Node 20 (no security fixes since April 2026).
    if (is_dir("$base/tools/jbrowse-cli")) {
        warn("Old jbrowse CLI bundle in the document root (tools/jbrowse-cli/)",
             "Unused -- the web server runs $jb_sys -- but served over HTTP, with its own Node. Delete it:\n"
             . "         rm -rf " . escapeshellarg("$base/tools/jbrowse-cli"));
    }
} elseif ($jb_selinux && (is_file($jb_local) || toolExists('jbrowse'))) {
    warn("jbrowse CLI found, but not where the web server may run it",
         "SELinux lets the web server read a program in the document root or a home directory, not run it,\n"
         . "         so JBrowse search indexes are never built. Install it in /usr/local/bin:\n"
         . "         $jb_how");
} elseif (toolExists('jbrowse') || is_file($jb_local)) {
    pass("jbrowse CLI" . (is_file($jb_local) ? " (local install)" : ""));
} else {
    warn("jbrowse CLI not found",
         "Optional — without it gene tracks get no search index (JBrowse's search box finds no genes).\n"
         . "         $jb_how");
}

// Composer — check PATH and local composer.phar
$has_composer = toolExists('composer');
$has_composer_phar = file_exists("$base/composer.phar");

if ($has_composer) {
    pass("composer");
} elseif ($has_composer_phar) {
    pass("composer (via local composer.phar)");
} else {
    fail("composer not found",
         "curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer");
}

// ── Section 3: Composer Dependencies ────────────────────────────────────────

// ── JBrowse release alignment + the genome-browser picture service ────────────────────────
// The browser app (jbrowse2/), the CLI and jb2export come from separate installs; keep them on
// ONE JBrowse release, or a picture can differ from what the browser shows (and a CLI index from
// what the app reads). jb2export runs in the moop-jbimg service, never in php-fpm: it needs
// executable memory for WebAssembly (bigWig/bgzip/BAM decoding), which SELinux denies the web
// server -- see scripts/install_jbrowse_cli.sh and lib/jbimg.php.
require_once __DIR__ . '/lib/jbimg.php';
$jb_lib     = '/usr/local/lib/jbrowse-cli/lib/node_modules/@jbrowse';
$jb_app_ver = trim((string)@file_get_contents("$base/jbrowse2/version.txt"), " \n\tv");
$jb_pkg_ver = function (string $pkg) use ($jb_lib): string {
    $j = json_decode((string)@file_get_contents("$jb_lib/$pkg/package.json"), true);
    return (string)($j['version'] ?? '');
};
$jb_cli_ver = $jb_pkg_ver('cli');
$jb_img_ver = $jb_pkg_ver('img');
$jb_node    = trim((string)@shell_exec('/usr/local/bin/jbrowse-node --version 2>/dev/null'));
$jb_rebuild = "scripts/build_jbrowse_cli.sh ~/jbrowse-cli-build   # versions follow jbrowse2/version.txt\n"
            . "         sudo scripts/install_jbrowse_cli.sh ~/jbrowse-cli-build";
if ($jb_cli_ver !== '' && $jb_app_ver !== '') {
    $mismatch = array_filter(['CLI' => $jb_cli_ver, 'jb2export' => $jb_img_ver],
                             fn($v) => $v !== '' && $v !== $jb_app_ver);
    if ($mismatch) {
        warn("JBrowse releases differ: browser app $jb_app_ver, "
             . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($mismatch), $mismatch)),
             "Rebuild the bundle after upgrading jbrowse2/, so all of them are one release:\n         $jb_rebuild");
    } else {
        pass("JBrowse $jb_app_ver: browser app, CLI" . ($jb_img_ver !== '' ? ', jb2export' : '') . " on one release");
    }
}
if ($jb_node !== '' && (int)ltrim($jb_node, 'v') < 22) {
    warn("Bundled Node $jb_node (/usr/local/bin/jbrowse-node) is out of security support",
         "Rebuild -- the build takes the current Node LTS:\n         $jb_rebuild");
}

section("Genome-browser Pictures (gene page)");
$jbimg_queue  = moop_jbimg_queue_dir(!empty($config['cache_path'])
    ? $config['cache_path'] : ($config['organism_data'] ?? "$base/organisms") . '/.cache');
$jbimg_status = moop_jbimg_service_status($jbimg_queue);
if ($jb_img_ver === '') {
    warn("jb2export not installed -- gene-page track pictures are off",
         "Optional. The bundle from scripts/build_jbrowse_cli.sh includes it:\n         $jb_rebuild");
} elseif (!$jbimg_status['ok']) {
    warn("Picture service: " . $jbimg_status['why'],
         "Install (or rerun, after adding a site to this host):\n         sudo scripts/install_jbrowse_cli.sh ~/jbrowse-cli-build");
} elseif (trim((string)@shell_exec('systemctl is-active moop-jbimg.path 2>/dev/null')) !== 'active') {
    warn("Picture service installed but moop-jbimg.path is not running",
         "sudo systemctl enable --now moop-jbimg.path ; journalctl -u moop-jbimg");
} else {
    // End to end: draw a 2 kb made-up contig with one gene, from a bgzip+tabix GFF -- that read
    // goes through WebAssembly, exactly what fails if the drawing ever runs under --jitless.
    $fx  = "$jbimg_queue/selftest-" . bin2hex(random_bytes(6));
    $bgz = moop_find_executable('bgzip');
    $tbx = moop_find_executable('tabix');
    $old_umask = umask(0007);
    $made = @mkdir($fx, 02770);
    umask($old_umask);
    if (!$made) {
        warn("Picture service: cannot write a test into $jbimg_queue",
             "Run setup-check as a member of the web server's group, or as root.");
    } elseif (!$bgz || !$tbx) {
        warn("Picture service: test skipped (bgzip/tabix not found)");
        @rmdir($fx);
    } else {
        mt_srand(7);
        $seq = '';
        for ($i = 0; $i < 2000; $i++) { $seq .= 'ACGT'[mt_rand(0, 3)]; }
        file_put_contents("$fx/ref.fa", ">ctg1\n" . chunk_split($seq, 60, "\n"));
        // .fai: name, length, offset, bases per line, bytes per line
        file_put_contents("$fx/ref.fa.fai", "ctg1\t2000\t6\t60\t61\n");
        file_put_contents("$fx/g.gff3", "ctg1\tmoop\tgene\t200\t1500\t.\t+\t.\tID=g1;Name=selfTestGene\n"
            . "ctg1\tmoop\tmRNA\t200\t1500\t.\t+\t.\tID=g1.t1;Parent=g1\n"
            . "ctg1\tmoop\texon\t200\t600\t.\t+\t.\tParent=g1.t1\n"
            . "ctg1\tmoop\texon\t900\t1500\t.\t+\t.\tParent=g1.t1\n");
        exec(escapeshellarg($bgz) . ' -f ' . escapeshellarg("$fx/g.gff3") . ' && '
             . escapeshellarg($tbx) . ' -p gff ' . escapeshellarg("$fx/g.gff3.gz") . ' 2>&1', $o, $rc);
        $loc = fn($p) => ['localPath' => $p, 'locationType' => 'LocalPathLocation'];
        $t0  = microtime(true);
        $res = $rc !== 0 ? ['ok' => false, 'error' => 'bgzip/tabix failed: ' . implode(' ', $o)]
             : moop_jbimg_render([
                'assembly' => 'selftest', 'loc' => 'ctg1:1-2000', 'width' => 600, 'format' => 'svg',
                'config'   => [
                    'assemblies' => [['name' => 'selftest', 'sequence' => [
                        'type' => 'ReferenceSequenceTrack', 'trackId' => 'selftest-ref',
                        'adapter' => ['type' => 'IndexedFastaAdapter',
                                      'fastaLocation' => $loc("$fx/ref.fa"), 'faiLocation' => $loc("$fx/ref.fa.fai")]]]],
                    'tracks' => [['type' => 'FeatureTrack', 'trackId' => 'genes', 'name' => 'Genes',
                        'assemblyNames' => ['selftest'],
                        'adapter' => ['type' => 'Gff3TabixAdapter', 'gffGzLocation' => $loc("$fx/g.gff3.gz"),
                                      'index' => ['location' => $loc("$fx/g.gff3.gz.tbi")]]]],
                ],
                'session' => ['session' => ['name' => 'selftest', 'views' => [['type' => 'LinearGenomeView',
                    'tracks' => [['type' => 'FeatureTrack', 'configuration' => 'genes',
                                  'displays' => [['type' => 'LinearBasicDisplay', 'configuration' => 'genes-LinearBasicDisplay']]]]]]]],
             ], 40, $jbimg_queue);
        $secs = round(microtime(true) - $t0, 1);
        array_map('unlink', glob("$fx/*") ?: []);
        @rmdir($fx);
        if (!empty($res['ok']) && strpos($res['data'] ?? '', 'selfTestGene') !== false) {
            pass("Picture service draws (test gene from a bgzipped GFF, {$secs} s)");
        } elseif (!empty($res['ok'])) {
            warn("Picture service drew, but the test gene is missing from the picture",
                 "journalctl -u moop-jbimg");
        } else {
            fail("Picture service: " . ($res['error'] ?? 'no result'),
                 "journalctl -u moop-jbimg   (worker log)\n"
                 . "         systemctl status moop-jbimg.path moop-jbimg.service");
        }
    }
}

section("Composer Dependencies");

if (file_exists("$base/vendor/autoload.php")) {
    pass("vendor/autoload.php exists");
} else {
    $composer_cmd = $has_composer ? 'composer install' : 'php composer.phar install';
    fail("vendor/autoload.php missing — dependencies not installed",
         $composer_cmd);
}

// ── Section 3b: Front-end vendor assets ─────────────────────────────────────
//
// These are committed, so this normally passes. It exists because it did NOT for a long time:
// js/vendor/ and css/fontawesome/ were gitignored with nothing to fetch them, so a fresh clone
// had no jQuery, Bootstrap, DataTables or icons — every page broken — and this script happily
// reported all-clear, because the check above only covers Composer's PHP packages. A missing
// file here is invisible server-side: PHP runs fine and the page 200s, it just cannot work in
// a browser.

section("Front-end Vendor Assets");

// The list is scripts/vendor_assets.txt -- the same one fetch_vendor_assets.sh downloads from
// and the dashboard's library check reads. (It was a hand-kept copy here until 2026-10-22.)
require_once "$base/lib/library_audit.php";
$vendor_assets = array_column(moop_vendor_asset_rows("$base/scripts/vendor_assets.txt"), 0);

$missing_assets = [];
foreach ($vendor_assets as $rel) {
    if (!file_exists("$base/$rel") || filesize("$base/$rel") === 0) {
        $missing_assets[] = $rel;
    }
}

if (empty($missing_assets)) {
    pass(count($vendor_assets) . " front-end vendor assets present");
} else {
    fail(count($missing_assets) . " front-end vendor asset(s) missing or empty — "
         . "pages will render but jQuery/Bootstrap/DataTables/icons will not load: "
         . implode(', ', array_slice($missing_assets, 0, 4))
         . (count($missing_assets) > 4 ? ' …' : ''),
         'scripts/fetch_vendor_assets.sh');
}
$unlisted_assets = moop_unlisted_vendor_files($base);
if ($unlisted_assets) {
    warn(count($unlisted_assets) . " third-party file(s) not in scripts/vendor_assets.txt, so never checked for vulnerabilities: "
         . implode(', ', array_slice($unlisted_assets, 0, 4)) . (count($unlisted_assets) > 4 ? ' …' : ''),
         'Add a line for each (url | sha256 | post-process | ecosystem:package@version), or delete it if unused');
}

// ── Section 4: Configuration Files ──────────────────────────────────────────

section("Configuration Files");

$example_files = [
    'config/config_editable.json',
    'metadata/annotation_config.json',
    'metadata/group_descriptions.json',
    'metadata/organism_assembly_groups.json',
    'metadata/taxonomy_tree_config.json',
];

foreach ($example_files as $target) {
    $target_path  = "$base/$target";
    $example_path = "$target_path.example";

    if (file_exists($target_path)) {
        pass($target);
    } elseif (file_exists($example_path)) {
        fail("$target missing",
             "cp $target.example $target");
    } else {
        fail("$target missing (no .example template found either)");
    }
}

// ── Section 5: Directory Structure & Permissions ────────────────────────────

section("Credentials Outside the Document Root");

// users_file and the site-data backup (which copies users.json and secrets.php) must never
// be under root_path: the web server would serve them as static files, and the no-exec
// guard blocks .php, not .json. site_data_path defaulted to INSIDE it until 2026-11-03.
$sc_docroot = rtrim((string) ($config['root_path'] ?? ''), '/');
foreach (['users_file' => 'Users file', 'site_data_path' => 'Site-data backup'] as $key => $label) {
    $p = (string) ($config[$key] ?? '');
    if ($p === '') continue;
    if ($sc_docroot !== '' && strpos(rtrim($p, '/') . '/', $sc_docroot . '/') === 0) {
        fail("$label is inside the document root ($p) — anyone can download it over HTTP",
             "Move it outside $sc_docroot (e.g. " . dirname($sc_docroot) . '/' . basename($p) . ") and set '$key' in Site Configuration");
    } else {
        pass("$label is outside the document root ($p)");
    }
}

section("Directory Structure & Permissions");

// Directories php-fpm must be able to WRITE. Mirrors the table in
// docs/SELINUX_AND_HARDENING.md §55 and RW_DIRS in scripts/fix_moop_selinux.sh — keep
// the three in step. Do NOT add a directory here just because it must exist: this list
// drives both a chmod 2775 recommendation and the SELinux label check below, so a wrong
// entry tells the admin to loosen something that should stay locked.
$writable_dirs = [
    'logs'                      => "$base/logs",
    'data/genomes'              => $config['jbrowse2']['genomes_directory'] ?? "$base/data/genomes",
    'images'                    => "$base/images",
    'metadata'                  => $config['metadata_path'] ?? "$base/metadata",
    'metadata/change_log'       => ($config['metadata_path'] ?? "$base/metadata") . '/change_log',
    'metadata/jbrowse2-configs' => ($config['metadata_path'] ?? "$base/metadata") . '/jbrowse2-configs',
    'config'                    => "$base/config",
    'organisms'                 => $config['organism_data'] ?? "$base/organisms",
];
if (!empty($config['cache_path'])) {
    $writable_dirs['cache_path'] = $config['cache_path'];
}
if (!empty($config['site_data_path'])) {
    $writable_dirs['site_data_path'] = $config['site_data_path'];
}
// The cache grows with use (thumbnails, BLAST queue, ontology files): it belongs on the big disk.
$__cache_dir = !empty($config['cache_path']) ? $config['cache_path'] : ($config['organism_data'] ?? "$base/organisms") . '/.cache';
if ($__why = moop_cache_disk_problem($__cache_dir, $config['organism_data'] ?? "$base/organisms")) {
    warn("Cache folder disk: $__why ($__cache_dir)",
         "Move it to the big disk, keeping its path: sudo scripts/move_cache_to_data_disk.sh $__cache_dir <folder-on-the-big-disk> (docs/INSTALL.md, \"Cache on the big disk\")");
}

// Directories that must EXIST but are read-only to the web server. Verified 2026-07-16:
// neither contains a single apache-owned file, the §55 writable table lists neither, and
// permission_check.php classifies them 'data' and 'secret'. They were previously in the
// writable list, which produced two bad recommendations — most alarmingly `chmod 2775`
// on the directory holding the JWT private key.
$readonly_dirs = [
    'data/tracks' => $config['jbrowse2']['tracks_directory'] ?? "$base/data/tracks",
    'certs'       => moop_jwt_key_paths()['dir'],
];

// Normalize trailing slashes from config values
foreach ($writable_dirs as $label => &$path) {
    $path = rtrim($path, '/');
}
unset($path);
foreach ($readonly_dirs as $label => &$path) {
    $path = rtrim($path, '/');
}
unset($path);

foreach ($writable_dirs as $label => $path) {
    if (!is_dir($path)) {
        fail("$label/ does not exist ($path)",
             "mkdir -p " . escapeshellarg($path) .
             " && sudo chown $web_user:$web_group " . escapeshellarg($path) .
             " && sudo chmod 2775 " . escapeshellarg($path));
    } elseif (!webCanWrite($path, $web_user, $web_group)) {
        fail("$label/ exists but $web_user cannot write to it",
             "sudo chgrp $web_group " . escapeshellarg($path) .
             " && sudo chmod 2775 " . escapeshellarg($path));
    } else {
        pass("$label/ writable by $web_user");
    }
}

// Read-only directories: they must exist and be readable, but must NOT be loosened.
foreach ($readonly_dirs as $label => $path) {
    if (!is_dir($path)) {
        fail("$label/ does not exist ($path)", "mkdir -p " . escapeshellarg($path));
    } elseif (!is_readable($path)) {
        fail("$label/ exists but is not readable",
             "sudo chgrp $web_group " . escapeshellarg($path) . " && sudo chmod g+rX " . escapeshellarg($path));
    } else {
        pass("$label/ present (read-only — the web server only reads here)");
    }
}

// ── Section 5b: Data-tree Execution Guard ───────────────────────────────────
//
// Applies to EVERY install — any OS, any web server, SELinux or not. MOOP writes into
// directories that are also served over HTTP, which is safe only while the web server
// refuses to execute .php inside them. Without that, one file-write bug in the app
// becomes a persistent webshell.
//
// Do not assume nginx: MOOP supports Apache too (the README lists it first).

section("Data-tree Execution Guard");

$server_flavor = detectWebServer();

// [deployed path, canonical file in the repo, reload command]
// The deployed file is named per site (<site>-security.conf), so a second MOOP on this host is
// checked against ITS OWN guard. This looked only at moop-security.conf, so a second site found
// the first site's guard and reported "current" while its own was missing (found 2026-11-05).
$guard_site = basename($base);
// The default.d copy serves this site under the machine's own address (http://<ip>/<folder>/),
// so it is keyed to the folder even when the site itself is served at its domain's root -- that
// root copy is moop-sites/<site>/guard.conf, checked further down. Until 2026-11-25 the check
// and its fix command used the site's link prefix ("/"), which would write root rules into the
// shared default server (wrong paths; a duplicate /users.json location fails nginx -t).
$default_d_prefix = '/' . $guard_site;   // the folder: /var/www/html/<folder> is http://<ip>/<folder>/
$guard_cmd = "$base/scripts/nginx_site_guard.sh $guard_site $default_d_prefix";
// The deployed name must sort BEFORE php.conf (nginx reads default.d/ in name order; the first
// matching regex wins), so it comes from the one rule in nginx_site_guard.sh --deploy-name.
// "planosphere-security.conf" sorts after php.conf: its .php deny never ran (2026-11-11).
$guard_name = trim((string) shell_exec('bash ' . escapeshellarg("$base/scripts/nginx_site_guard.sh")
                                     . ' --deploy-name ' . escapeshellarg($guard_site)));
if (!preg_match('/^[A-Za-z0-9_.-]+\.conf$/', $guard_name)) $guard_name = "$guard_site-security.conf";
$guard_targets = [
    'nginx'  => [
        ["/etc/nginx/default.d/$guard_name"],
        "$base/docs/nginx/moop-security.conf",
        'sudo nginx -t && sudo systemctl reload nginx',
    ],
    'apache' => [
        ['/etc/httpd/conf.d/moop-security.conf', '/etc/apache2/conf-available/moop-security.conf'],
        "$base/docs/apache/moop-security.conf",
        'sudo apachectl configtest && sudo systemctl reload httpd   # Debian: a2enconf moop-security && systemctl reload apache2',
    ],
];

if ($server_flavor === 'unknown') {
    warn("Could not detect the web server — cannot verify the execution guard",
         "Deny .php under organisms/, data/, images/, jbrowse2/ and archived_gene_sets/.\n" .
         "         References: docs/nginx/moop-security.conf, docs/apache/moop-security.conf");
} else {
    [$deploy_paths, $canonical, $reload] = $guard_targets[$server_flavor];
    $deployed = null;
    foreach ($deploy_paths as $p) {
        if (file_exists($p)) { $deployed = $p; break; }
    }
    $target = $deploy_paths[0];

    $misnamed = $server_flavor === 'nginx' && $guard_name !== "$guard_site-security.conf"
                && file_exists("/etc/nginx/default.d/$guard_site-security.conf");
    if (!file_exists($canonical)) {
        warn("No canonical guard shipped for $server_flavor ($canonical)");
    } elseif ($deployed === null && $misnamed) {
        fail("Execution guard is deployed under a name that protects nothing ($guard_site-security.conf)",
             "nginx reads default.d/ in name order and php.conf's .php rule wins over a guard that sorts after it.\n" .
             "         sudo mv /etc/nginx/default.d/$guard_site-security.conf $target && $reload");
    } elseif ($deployed === null) {
        fail("Execution guard is not deployed ($server_flavor)",
             ($server_flavor === 'nginx'
                 ? "sudo bash -c '$guard_cmd > $target' && sudo chmod 644 $target\n"
                 : "sudo cp $canonical $target && sudo chmod 644 $target\n") .
             "         $reload\n" .
             "         (Without it, an uploaded .php in a served data tree will execute.)");
    } elseif (($expected = $server_flavor === 'nginx'
                   ? (string) shell_exec('bash ' . escapeshellarg("$base/scripts/nginx_site_guard.sh") . ' ' . escapeshellarg($guard_site) . ' ' . escapeshellarg($default_d_prefix))
                   : (string) file_get_contents($canonical)) === ''
               // Rules only: comment and blank lines do not change what nginx does, and comparing
               // them made a documentation edit to the template read as an outdated guard on every
               // site until re-deployed as root (2026-11-05). The same rule is in fix_moop_selinux.sh.
               || md5(preg_replace('/^[ \t]*(#.*)?\R/m', '', (string) @file_get_contents($deployed)))
                  !== md5(preg_replace('/^[ \t]*(#.*)?\R/m', '', $expected))) {
        // nginx: this site's guard is the template re-keyed to its own prefix
        // (scripts/nginx_site_guard.sh, the one definition shared with fix_moop_selinux.sh).
        warn("Deployed guard differs from what this site needs (" . basename($deployed) . ")",
             "It may predate a rule that closes a hole. Re-deploy:\n" .
             ($server_flavor === 'nginx'
                 ? "         sudo bash -c '$guard_cmd > $deployed' && $reload"
                 : "         sudo cp $canonical $deployed && $reload"));
    } else {
        pass("Execution guard deployed and current ($server_flavor)");
    }

    // A site at its own domain's root has its own server block (conf.d/moop-sites.conf), and the
    // guard nginx applies THERE is /etc/nginx/moop-sites/<site>/guard.conf -- not the default.d
    // file compared above. Until 2026-11-25 nothing compared it, so a new rule in the template
    // (the code/notes deny list) would never have been reported as missing from the live sites.
    $site_guard = "/etc/nginx/moop-sites/$guard_site/guard.conf";
    if ($server_flavor === 'nginx' && file_exists($site_guard)) {
        $want = (string) shell_exec('bash ' . escapeshellarg("$base/scripts/nginx_site_guard.sh") . ' '
                                    . escapeshellarg($guard_site) . ' ' . escapeshellarg($sc_prefix === '' ? '/' : $sc_prefix));
        $strip = fn(string $t) => md5(preg_replace('/^[ \t]*(#.*)?\R/m', '', $t));
        if ($want !== '' && $strip((string) @file_get_contents($site_guard)) === $strip($want)) {
            pass("Site guard current ($site_guard)");
        } else {
            warn("Site guard differs from what this site needs ($site_guard)",
                 "It may predate a rule that closes a hole. Re-deploy:\n" .
                 "         sudo bash -c '$base/scripts/nginx_site_guard.sh $guard_site " . ($sc_prefix === '' ? '/' : $sc_prefix) . " > $site_guard' && $reload");
        }
    }

    // Does it actually WORK? Comparing the file proves nothing about what nginx does with it (a
    // guard that sorted after php.conf compared "current" while .php ran). Put a .php that would
    // print a random token into images/ (served AND web-writable), ask for it over HTTP, delete it.
    // Plain http to 127.0.0.1: this machine is exempt from the https redirect. A site at its own
    // domain's root is served by its own server block, which 127.0.0.1 may not reach -- skipped.
    $probe_dir = "$base/images";
    if ($sc_prefix === '') {
        warn('Execution guard not tested over HTTP (this site is served at its own domain\'s root)',
             "Test by hand: put a .php in images/ and request it -- it must NOT run (a 404 alone proves nothing).");
    } elseif (is_dir($probe_dir) && is_writable($probe_dir) && function_exists('curl_init')) {
        $tok   = bin2hex(random_bytes(8));
        // NOT a dot-name: nginx's dotfile rule would answer 404 before the .php rule is reached,
        // and the test would pass whatever the guard does (the first version did, 2026-11-11).
        $probe = "$probe_dir/moop_guard_probe_$tok.php";
        $probe_url = "http://127.0.0.1$sc_prefix/images/" . basename($probe);
        register_shutdown_function(fn() => @unlink($probe));
        if (@file_put_contents($probe, "<?php echo 'MOOP-GUARD-' . '$tok';") !== false) {
            @chmod($probe, 0644);
            $ch = curl_init($probe_url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
            $body = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            @unlink($probe);
            if (strpos($body, "MOOP-GUARD-$tok") !== false) {
                fail("A .php file in images/ EXECUTES over HTTP -- the execution guard is not working",
                     "The guard must come before php.conf in nginx's include order. Deploy it as:\n" .
                     "         sudo bash -c '$base/scripts/nginx_site_guard.sh $guard_site > $target' && sudo chmod 644 $target\n" .
                     "         (remove any other copy of this site's guard), then $reload");
            } elseif ($code === 0) {
                warn("Execution guard not tested over HTTP (no answer from 127.0.0.1)", "Test by hand: a .php in images/ must NOT run.");
            } else {
                pass("Execution guard tested: a .php in images/ does not run (HTTP $code)");
            }
        }
    }

    if ($server_flavor === 'apache' && file_exists($canonical)) {
        warn("The Apache guard has not been verified on a live Apache host",
             "Confirm it actually blocks execution — a 404 on a missing path proves nothing:\n" .
             "         see the VERIFY block at the bottom of docs/apache/moop-security.conf");
    }
}

// ── /favicon.ico for a site at its own domain's root ───────────────────────
//
// Pages name their icon (<link rel="icon">), but many clients ask for /favicon.ico blindly -- the
// Claude desktop app did ~3,700 times a day across this host's 3 sites (2026-11-30). With no rule
// in the site's server block that falls to error_page 404 and runs tools/not_found.php each time.
// Only a site at its domain's root owns that address; under /moop/ it is the host's, not ours.
if ($sc_prefix === '' && function_exists('curl_init')) {
    $fav_public = rtrim(trim((string) ($config['public_url'] ?? '')), '/');
    $fav_icon   = '/' . trim((string) ($config['images_dir'] ?? 'images'), '/') . '/'
                . basename((string) ($config['favicon_filename'] ?? 'favicon.ico'));
    $fav_rule   = "location = /favicon.ico { rewrite ^ $fav_icon last; }";
    if ($fav_public === '' || !preg_match('#^https?://[^/]+$#', $fav_public)) {
        warn('/favicon.ico not tested (no public_url set for this site)',
             "The site's server block should have, next to its robots.txt line:\n         $fav_rule");
    } else {
        // intent: ask the real address, as a visitor would; a 3xx counts as not served.
        $ch = curl_init("$fav_public/favicon.ico");
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($ch);
        $fav_code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $fav_type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($fav_code === 200 && stripos($fav_type, 'image/') === 0) {
            pass("/favicon.ico is served ($fav_type)");
        } elseif ($fav_code === 0) {
            warn("/favicon.ico not tested (no answer from $fav_public)", "Expected in the server block: $fav_rule");
        } else {
            warn("/favicon.ico is not served (HTTP $fav_code) -- every request for it runs the PHP Not found page",
                 "Add to this site's nginx server block, next to its robots.txt line:\n" .
                 "         $fav_rule\n         then: sudo nginx -t && sudo systemctl reload nginx");
        }
    }
}

// ── Section 5c2: Git Permission Hooks ───────────────────────────────────────
//
// Git creates files honouring the umask, which on a serving host yields 640 owned by the
// admin -- unreadable to php-fpm. Any checkout, merge, rebase, cherry-pick or reset that
// writes a served .php therefore 500s the WHOLE SITE, and does it before MOOP's error
// handler is installed, so logs/error.log stays empty and the real error is in
// /var/log/php-fpm/www-error.log (root-only). It happened on 2026-09-16.
//
// The test suites cannot catch this: they run as the repo owner, who reads 640 fine.
//
// .githooks/ fixes it automatically, but git will NOT run a tracked hook without being
// pointed at it -- cloning a repo must never execute its code. So a fresh clone is
// silently unprotected, and "silently" is the whole problem. This check is the alarm.
//
// .git/config is read directly rather than shelling out to `git config`: setup-check runs
// as the web user, and git refuses to operate on a repo owned by someone else
// ("dubious ownership") unless safe.directory is set. Reading the file has no such issue.

section("Git Permission Hooks");

if (!is_dir("$base/.git")) {
    pass("Not a git working copy — hooks do not apply");
} else {
    $hook_script = "$base/.githooks/moop-fix-web-perms";
    $git_config  = "$base/.git/config";
    $hooks_path  = null;

    if (is_readable($git_config)) {
        // Match `hooksPath = .githooks` in any section, tolerating whitespace and case.
        if (preg_match('/^\s*hooksPath\s*=\s*(\S+)/mi', (string) file_get_contents($git_config), $m)) {
            $hooks_path = trim($m[1]);
        }
    }

    if (!file_exists($hook_script)) {
        fail("Permission hook script is missing (.githooks/moop-fix-web-perms)",
             "Without it, the next checkout/merge/rebase that writes a served .php\n" .
             "         will 500 the entire site. Restore it from the repo.");
    } elseif (!is_executable($hook_script)) {
        fail("Permission hook script is not executable",
             "chmod +x .githooks/moop-fix-web-perms");
    } elseif ($hooks_path === null) {
        fail("Git is not using .githooks — this clone is unprotected",
             "git config core.hooksPath .githooks\n" .
             "         Until then, any checkout/merge/rebase that writes a served .php\n" .
             "         leaves it mode 640 and 500s the whole site.");
    } elseif (rtrim($hooks_path, '/') !== '.githooks') {
        warn("Git core.hooksPath is '$hooks_path', not '.githooks'",
             "MOOP's permission hooks live in .githooks/. If that path does not chain\n" .
             "         to them, a checkout can still leave served files unreadable.");
    } else {
        pass("Git permission hooks active (core.hooksPath = .githooks)");
    }

    // The hooks fix files on the NEXT checkout -- not the ones the first clone already wrote.
    // A clone made under a 027 umask is 640/750 throughout, so the web server cannot read
    // setup.php itself and the very first step of the install fails (found by the test install
    // of 2026-11-03). Same rule as the hook: served tracked files world-readable, their
    // directories traversable.
    $unreadable_files = 0; $untraversable_dirs = [];
    $tracked = [];
    // The SAME file types as .githooks/moop-fix-web-perms: everything a browser loads. This checked
    // only .php/.js/.css, so it passed a clone whose icon fonts were all 403 (2026-11-05).
    $web_types = "'*.php' '*.js' '*.css' '*.map' '*.html' '*.json' '*.txt' '*.wasm' '*.woff' '*.woff2' '*.ttf' '*.eot' '*.otf' "
               . "'*.svg' '*.png' '*.jpg' '*.jpeg' '*.gif' '*.ico' '*.webp'";
    @exec('git -C ' . escapeshellarg($base) . " ls-files -- $web_types ':(exclude)tests/*' ':(exclude)testing/*' 2>/dev/null", $tracked);
    foreach ($tracked as $rel) {
        $path = "$base/$rel";
        if (is_file($path) && !(fileperms($path) & 0004)) $unreadable_files++;
        for ($d = dirname($rel); $d !== '.' && $d !== ''; $d = dirname($d)) {
            if (isset($untraversable_dirs[$d])) break;
            if (!(fileperms("$base/$d") & 0001)) $untraversable_dirs[$d] = true;
        }
    }
    if (!(fileperms($base) & 0001)) $untraversable_dirs['.'] = true;
    if ($tracked && !$unreadable_files && !$untraversable_dirs) {
        pass('Served files are readable by the web server (' . count($tracked) . ' tracked pages, scripts, styles, fonts and images)');
    } elseif ($tracked) {
        fail("$unreadable_files served file(s) not world-readable, " . count($untraversable_dirs) . ' director' . (count($untraversable_dirs) === 1 ? 'y' : 'ies')
             . ' not traversable — the web server cannot load them (500/403). Typical after a clone under a 027 umask',
             'cd ' . escapeshellarg($base) . ' && .githooks/moop-fix-web-perms' . (isset($untraversable_dirs['.']) ? ' && chmod o+x .' : ''));
    }
}

// ── Section 5d: Response Compression ────────────────────────────────────────
//
// Off by default on a stock nginx/Apache, and nothing else here would notice. It is an
// http-level setting, not a per-site one, so no file MOOP ships touches it; and an
// uncompressed site is completely healthy from a LAN, where transfer is ~1ms either way.
// It was off on the original deployment until 2026-08-03.
//
// It matters because MOOP's pages are mostly repeated table markup — a gene page can carry
// a thousand annotation rows of near-identical HTML — so they compress unusually hard:
// 84-91% measured across page types. That is ~1.8s per page for someone on mobile.
//
// TESTED BY FETCHING A PAGE, not by grepping a config. The directive can live in
// nginx.conf, conf.d/*, or a per-site file, and a later `gzip off;` silently wins over an
// earlier `gzip on;` — so the only thing that settles it is the response header. Same
// reasoning as the execution guard above: a config that looks right proves nothing.

section("Response Compression");

$compress_url  = "http://127.0.0.1$sc_prefix/";
$compress_ctx = stream_context_create(['http' => [
    'method'        => 'GET',
    'header'        => "Accept-Encoding: gzip\r\n",
    'timeout'       => 5,
    'ignore_errors' => true,
]]);
$compress_body = @file_get_contents($compress_url, false, $compress_ctx);

if ($compress_body === false) {
    // Not a failure: the checker often runs before the vhost answers on 127.0.0.1, or
    // where the site is only reachable by its external name.
    warn("Could not fetch $compress_url to test compression",
         "Check by hand once the site serves:\n" .
         "         curl -s -o /dev/null -D- -H 'Accept-Encoding: gzip' http://<host>$sc_prefix/ | grep -i content-encoding");
} else {
    $compress_hdrs = implode("\n", $http_response_header ?? []);
    if (stripos($compress_hdrs, 'Content-Encoding: gzip') !== false
        || stripos($compress_hdrs, 'Content-Encoding: br') !== false) {
        pass("Responses are compressed");
        if (stripos($compress_hdrs, 'Vary: Accept-Encoding') === false) {
            warn("Compression is on but `Vary: Accept-Encoding` is missing",
                 "Without it a shared cache can serve a gzipped body to a client that cannot\n" .
                 "         read it. Add `gzip_vary on;` (nginx) or mod_deflate's Header append Vary.");
        }
    } else {
        warn("Responses are NOT compressed",
             "MOOP pages are 84-91% smaller gzipped (a gene page: 786 KB -> 115 KB). Invisible\n" .
             "         on a LAN; worth ~1.8s per page on mobile. Add to the http { } block of\n" .
             "         nginx.conf, then `sudo nginx -t && sudo systemctl reload nginx`:\n" .
             "             gzip on; gzip_vary on; gzip_proxied any; gzip_comp_level 5;\n" .
             "             gzip_min_length 1024;\n" .
             "             gzip_types text/plain text/css text/javascript application/javascript\n" .
             "                        application/json application/xml image/svg+xml;\n" .
             "         Do NOT list text/html — always compressed when gzip is on, and naming it\n" .
             "         makes nginx warn. See docs/nginx/moop-site.conf.example.");
    }
}

// ── Section 5c: SELinux ─────────────────────────────────────────────────────
//
// This is how an admin finds out fix_moop_selinux.sh exists. The admin dashboard
// points at it too, but that pointer is useless in the case that matters most: a
// hardening run has just relabelled the docroot, the site is throwing 500s, and you
// cannot load the dashboard to read its advice. This check runs from a shell, so it
// still works when the web server does not.
//
// It also corrects a false-green directly above: is_writable() sees only DAC. Run as
// the owner it returns true for a directory php-fpm CANNOT write, because on an
// enforcing host the SELinux label — not the Unix mode — is the real gate. Three MOOP
// features (banner upload, organism image upload, JBrowse text-index) died silently
// that way in July 2026 and nothing reported it for three days.

$selinux_enforcing = is_readable('/sys/fs/selinux/enforce')
    && trim((string) @file_get_contents('/sys/fs/selinux/enforce')) === '1';

if ($selinux_enforcing) {
    section("SELinux (Enforcing)");

    $selinux_type = function ($path) {
        $out = [];
        @exec('ls -dZ ' . escapeshellarg($path) . ' 2>/dev/null', $out);
        if (empty($out[0]) || !preg_match('/:([a-z_]+_t):/', $out[0], $m)) return null;
        return $m[1];
    };

    // Every directory the web server writes needs the read-write type. Report the bad
    // ones as ONE finding — a list of ten identical failures is noise, and the remedy
    // is a single command regardless of how many paths are wrong.
    $mislabelled = [];
    foreach ($writable_dirs as $label => $path) {
        if (!is_dir($path)) continue;
        $type = $selinux_type($path);
        if ($type !== null && $type !== 'httpd_sys_rw_content_t') {
            $mislabelled[] = "$label ($type)";
        }
    }

    if ($mislabelled) {
        fail("SELinux label blocks writes to: " . implode(', ', $mislabelled),
             "sudo $base/scripts/fix_moop_selinux.sh\n" .
             "         (These directories look writable to `ls` but php-fpm cannot write them.\n" .
             "          The label is the real gate — chmod will NOT fix this.)");
    } else {
        pass("Writable directories carry httpd_sys_rw_content_t");
    }

    if (toolExists('getsebool')) {
        $out = [];
        @exec('getsebool httpd_can_network_connect 2>/dev/null', $out);
        if (!empty($out[0]) && strpos($out[0], 'on') !== false) {
            pass("httpd_can_network_connect is on");
        } else {
            fail("httpd_can_network_connect is off — php-fpm cannot make outbound connections",
                 "sudo setsebool -P httpd_can_network_connect on\n" .
                 "         (Blocks the Google Sheets track sync with errors that look nothing\n" .
                 "          like a permissions problem.)");
        }
    }
}

// ── Section 6: JWT Authentication Keys ──────────────────────────────────────

section("Security Update Report");

// The dashboard's OS Security Updates card reads a report root writes daily: the web server is
// not allowed to query the package manager itself under SELinux. Without the timer the card can
// only say "needs setup" -- which nobody sees until they look.
$sec_cache  = !empty($config['cache_path']) ? rtrim($config['cache_path'], '/') : "$base/organisms";
$sec_report = "$sec_cache/security_updates.txt";
$sec_timer  = '/etc/systemd/system/moop-security-report.timer';
if (!is_file($sec_timer) && !is_file($sec_report)) {
    warn("Daily security-update report is not set up — the dashboard cannot list pending OS security updates",
         'sudo scripts/install_security_report.sh   (once; installs a daily systemd timer)');
} elseif (!is_file($sec_report)) {
    warn("The report timer is installed but $sec_report does not exist yet",
         'sudo systemctl start moop-security-report.service');
} else {
    $sec_age = time() - (int) filemtime($sec_report);
    if ($sec_age > 3 * 86400) {
        warn('Security-update report is ' . (int) floor($sec_age / 86400) . ' days old — the daily timer is not running',
             'systemctl status moop-security-report.timer');
    } else {
        pass('Security-update report written ' . ($sec_age < 3600 ? (int) round($sec_age / 60) . ' min' : (int) floor($sec_age / 3600) . ' h') . ' ago'
             . (is_file($sec_timer) ? ' (daily timer installed)' : ' (no timer found — written by hand?)'));
    }
}

section("Protection & System Monitor");

// README Quick Start step 7: scripts/install_monitor.sh installs the security headers + CSP,
// per-address rate limits + robots.txt, and the System Monitor's root collector (a timer that
// writes monitor_now.json into the cache directory every minute). nginx only for now.
$mon_now   = "$sec_cache/monitor_now.json";
$mon_timer = '/etc/systemd/system/moop-monitor.timer';
$mon_cmd   = 'sudo scripts/install_monitor.sh   (once; safe to re-run)';
if (detectWebServer() === 'apache') {
    warn('Rate limits, security headers and the System Monitor are nginx configuration — not set up on Apache',
         'See docs/security/BOT_PROTECTION.md; the Apache equivalents are not written yet.');
} else {
    // One collector per server (/etc/moop-monitor.conf). On a second site it serves the first one:
    // that is the design, not a fault -- and its leftovers in this cache are not a stopped timer.
    $mon_owner = preg_match('/^SITE=(.+)$/m', (string) @file_get_contents('/etc/moop-monitor.conf'), $mo) ? trim($mo[1]) : '';
    if ($mon_owner !== '' && (realpath($mon_owner) ?: $mon_owner) !== (realpath($base) ?: $base)) {
        pass('System Monitor runs from ' . $mon_owner . ' (one per server; it watches this server too)');
    } elseif (!is_file($mon_timer) && !is_file($mon_now)) {
        warn('System Monitor collector is not installed — no CPU/RAM/traffic figures, and the rate limits do not follow IP-range changes',
             $mon_cmd);
    } else {
        $mon = json_decode((string) @file_get_contents($mon_now), true);
        $mon_age = is_array($mon) ? time() - (int) ($mon['generated'] ?? 0) : PHP_INT_MAX;
        if ($mon_age > 300) {
            warn('System Monitor has not written a sample for ' . ($mon_age === PHP_INT_MAX ? 'ever' : (int) floor($mon_age / 60) . ' min') . ' — the timer is not running',
                 'systemctl status moop-monitor.timer');
        } else {
            pass('System Monitor sampling (last ' . $mon_age . ' s ago)');
            $sync = $mon['nginx_sync'] ?? [];
            if (($sync['state'] ?? '') === 'error') {
                fail('nginx rate-limit sync failed: ' . ($sync['message'] ?? 'unknown'), 'Check the monitor page; the previous nginx config is still in use.');
            } elseif (($sync['state'] ?? '') === 'in_sync') {
                pass('nginx rate limits follow the auto-login IP ranges');
            }
        }
    }
    // These two are root-owned nginx files, readable by everyone on a stock install.
    is_file('/etc/nginx/conf.d/moop-ratelimit.conf')
        ? pass('Per-address rate limits installed')
        : warn('No per-address rate limits — one client can take every php-fpm worker', $mon_cmd);
    $hdr = false;
    foreach (array_merge(['/etc/nginx/nginx.conf'], glob('/etc/nginx/conf.d/*.conf') ?: [], glob('/etc/nginx/default.d/*.conf') ?: []) as $f) {
        if (is_readable($f) && strpos((string) file_get_contents($f), 'Content-Security-Policy') !== false) { $hdr = true; break; }
    }
    $hdr ? pass('Security headers / Content-Security-Policy set in nginx')
         : warn('No Content-Security-Policy found in nginx (or its file is not readable to this check)', $mon_cmd);

    // HTTPS: until http:// redirects, logins and session cookies can cross the network in
    // cleartext (the cookie is Secure only on an https request -- includes/session_init.php).
    $ngx = '';
    foreach (array_merge(['/etc/nginx/nginx.conf'], glob('/etc/nginx/conf.d/*.conf') ?: [], glob('/etc/nginx/default.d/*.conf') ?: []) as $f) {
        if (is_readable($f)) $ngx .= (string) file_get_contents($f) . "\n";
    }
    if (preg_match('~return\s+30[18]\s+https://([^\s$;/]+)~', $ngx, $hm)) {
        pass('http:// redirects to https://' . $hm[1]);
    } elseif (strpos($ngx, 'ssl_certificate') !== false) {
        warn('HTTPS is configured, but http:// still serves pages — logins can cross the network in cleartext',
             'Once https://<your name>/ answers with a valid certificate: sudo scripts/install_https_redirect.sh <your name>');
    } else {
        warn('No HTTPS in nginx (or its config is not readable to this check) — logins cross the network in cleartext',
             'Add a certificate (docs/INSTALL.md), then: sudo scripts/install_https_redirect.sh <your name>');
    }
}

section("Load Resilience");

// Both found by the 2026-10-23 capacity test (docs/security/LOAD_RESILIENCE.md), both root
// steps that lived only on the first host until 2026-11-03 -- a new machine built from the
// README had neither. Root-owned files under /etc, readable by everyone on a stock install.
$fpm_dropins = glob('/etc/systemd/system/php*-fpm.service.d/moop-resilience.conf') ?: [];
$fpm_dropins
    ? pass('php-fpm survives an out-of-memory BLAST (' . basename(dirname($fpm_dropins[0]), '.d') . ': OOMPolicy=continue, Restart=always)')
    : warn('php-fpm uses systemd\'s defaults: ONE search that runs out of memory stops the whole site until someone restarts it',
           'sudo scripts/install_php_fpm_resilience.sh   (once; safe to re-run)');

if (detectWebServer() === 'nginx') {
    // The wait in the BLAST queue plus the longest run must fit inside nginx's patience, or the
    // user gets a 504 while the search carries on for nobody. Overrides come from the admin's
    // Site Configuration (config_editable.json), defaults from site_config.php.
    $edit = json_decode((string) @file_get_contents("$base/config/config_editable.json"), true) ?: [];
    $need = (int) ($edit['blast_queue_max_wait'] ?? $config['blast_queue_max_wait'] ?? 120)
          + (int) ($edit['blast_max_runtime'] ?? $config['blast_max_runtime'] ?? 150);
    $read_timeout = null;
    $unreadable   = [];
    foreach (array_merge(['/etc/nginx/nginx.conf'], glob('/etc/nginx/conf.d/*.conf') ?: [], glob('/etc/nginx/default.d/*.conf') ?: []) as $f) {
        if (!is_readable($f)) { $unreadable[] = $f; continue; }
        if (preg_match('/^\s*fastcgi_read_timeout\s+(\d+)s?\s*;/m', (string) file_get_contents($f), $m)) {
            $read_timeout = max($read_timeout ?? 0, (int) $m[1]);
        }
    }
    if ($read_timeout !== null && $read_timeout > $need) {
        pass("nginx waits {$read_timeout} s for PHP — longer than a queued BLAST's wait + run ({$need} s)");
    } elseif ($read_timeout === null && in_array('/etc/nginx/default.d/moop-timeouts.conf', $unreadable, true)) {
        // Not "missing": a check that cannot read a file must not report it absent.
        warn('moop-timeouts.conf is installed but only root can read it, so its timeout cannot be confirmed',
             'sudo chmod 644 /etc/nginx/default.d/moop-timeouts.conf   (or re-run scripts/install_nginx_timeouts.sh)');
    } else {
        warn('nginx gives up on PHP after ' . ($read_timeout ?? 60) . " s, but a queued BLAST may take {$need} s — users get a 504 while it still runs",
             'sudo scripts/install_nginx_timeouts.sh   (once; safe to re-run)');
    }
}

// Downloads sent by nginx (X-Accel-Redirect, lib/send_file.php, 2026-12-16): PHP checks access, nginx
// sends the bytes -- no php-fpm worker held per download, and Range works. Tested for real, the same
// way the download handlers will meet it, and the result SAVED: that record is what switches the
// handlers over, so a pass here takes effect at once (housekeeping re-tests hourly).
if (detectWebServer() === 'nginx') {
    require_once "$base/lib/send_file.php";
    $sf_host = (string) (parse_url(trim((string) ($config['public_url'] ?? '')), PHP_URL_HOST) ?? '');
    $sf = moop_sendfile_probe_run("$base/organisms", $sc_prefix, $sf_host);
    moop_sendfile_save_record($sf, "$__cache_dir/nginx_sendfile.json");
    if ($sf['ok']) {
        pass('Downloads are sent by nginx: ' . $sf['detail']);
    } else {
        // Which user nginx runs as, and is it in the group that owns the data?
        $ngx_user = preg_match('/^\s*user\s+([A-Za-z0-9_-]+)/m', (string) @file_get_contents('/etc/nginx/nginx.conf'), $m) ? $m[1] : 'nginx';
        $grp = function_exists('posix_getgrnam') ? @posix_getgrnam($web_group) : false;
        if ($grp === false && preg_match('/^' . preg_quote($web_group, '/') . ':[^:]*:\d+:(.*)$/m', (string) @file_get_contents('/etc/group'), $gm)) {
            $grp = ['members' => array_filter(explode(',', trim($gm[1])))];
        }
        $in_group = is_array($grp) && in_array($ngx_user, $grp['members'] ?? [], true);
        $fix = $in_group ? '' : "sudo usermod -aG $web_group $ngx_user && sudo systemctl restart nginx\n         ";
        $fix .= 'Re-deploy the site guard if it differs (see "Data-tree Execution Guard" above), then re-run this check.';
        warn('Downloads are sent by PHP, one php-fpm worker each, not resumable -- ' . $sf['detail'], $fix);
    }
}

section("JWT Authentication Keys");

$jwt_priv = moop_jwt_key_paths()['private'];
$jwt_pub  = moop_jwt_key_paths()['public'];

$jwt_gen_cmd = "mkdir -p certs && openssl genrsa -out certs/jwt_private_key.pem 2048 " .
               "&& openssl rsa -in certs/jwt_private_key.pem -pubout -out certs/jwt_public_key.pem " .
               "&& sudo chmod 640 certs/*.pem";

$priv_ok = false;
$pub_ok  = false;

// JWT keys are typically owned by the deploy user (e.g. ubuntu) with group set to
// the web server group (e.g. www-data), perms 640. The web server reads via group.
// When running this script as a different user, the keys may not be directly readable
// but that's fine as long as the group is correct.
foreach ([['Private', $jwt_priv], ['Public', $jwt_pub]] as [$key_label, $key_path]) {
    if (!file_exists($key_path)) {
        continue; // handled below in the "missing keys" check
    }
    if (is_readable($key_path)) {
        pass("$key_label key: " . basename($key_path));
    } else {
        // Not readable by CLI user — check if web server group has access
        $file_group = function_exists('posix_getgrgid')
            ? (posix_getgrgid(filegroup($key_path))['name'] ?? 'unknown')
            : 'unknown';
        if ($file_group === $web_group) {
            pass("$key_label key: " . basename($key_path) . " (group $web_group has read access)");
        } else {
            fail("$key_label key not readable by web server (group is $file_group, expected $web_group)",
                 "sudo chgrp $web_group " . escapeshellarg($key_path) . " && sudo chmod 640 " . escapeshellarg($key_path));
        }
    }
}

// If either key is completely missing, show the generation command once
if (!file_exists($jwt_priv) || !file_exists($jwt_pub)) {
    $missing = [];
    if (!file_exists($jwt_priv)) $missing[] = basename($jwt_priv);
    if (!file_exists($jwt_pub))  $missing[] = basename($jwt_pub);
    fail("Missing JWT key(s): " . implode(', ', $missing), $jwt_gen_cmd);
}

// ── Section 7: Tracks Security ──────────────────────────────────────────────

section("Tracks Security");

$tracks_dir = rtrim($config['jbrowse2']['tracks_directory'] ?? "$base/data/tracks", '/');
$htaccess   = "$tracks_dir/.htaccess";

// Detect which web server is installed
$has_apache = toolExists('apache2') || toolExists('httpd') || toolExists('apachectl');
$has_nginx  = toolExists('nginx');

if (file_exists($htaccess)) {
    pass(".htaccess exists in data/tracks/");
} else {
    fail(".htaccess missing from data/tracks/ — track files are accessible without authentication",
         "See README.md Step 6 \"Set up the tracks security file\" for the required content");
}

if ($has_nginx && !$has_apache) {
    warn("Nginx detected — .htaccess files have no effect on Nginx",
         "Add this to your Nginx server block to protect track files:\n" .
         "         location ~ ^$sc_prefix/data/tracks/ { deny all; return 403; }");
} elseif ($has_nginx && $has_apache) {
    warn("Both Apache and Nginx detected — if using Nginx, .htaccess has no effect",
         "Add this to your Nginx server block to protect track files:\n" .
         "         location ~ ^$sc_prefix/data/tracks/ { deny all; return 403; }");
}

// Remote track files without a token (tracks_server.session_auth_path, 2026-12-16): once set, EVERY
// remote track goes through nginx's tracks-auth location, so a missing location must be a failure
// here, not a browser full of empty tracks. Run in a child process: it needs the runtime config.
$ta_out = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$base/scripts/tracks_auth_probe.php") . ' 2>/dev/null', $ta_out);
$ta = json_decode((string) end($ta_out), true);
if (!is_array($ta)) {
    warn('Could not test the tracks-auth location (scripts/tracks_auth_probe.php gave no answer)');
} elseif ($ta['ok'] === true) {
    pass('Remote track files are checked against the visitor\'s login: ' . $ta['detail']);
} elseif ($ta['ok'] === false) {
    fail('Remote track files without a token: ' . $ta['detail'],
         "Deploy docs/nginx/moop-tracks-auth.conf.example in this site's server block (nginx -t, reload),\n" .
         "         or clear tracks_server.session_auth_path in config_editable.json to go back to token addresses.");
} else {
    pass('Remote track files without a token: ' . $ta['detail']);
}

// ── Section 8: Users File ───────────────────────────────────────────────────

section("Users File");

$users_file = $config['users_file'] ?? "$base/../users.json";

if (file_exists($users_file)) {
    if (is_readable($users_file)) {
        pass("Users file: $users_file");
    } else {
        // File exists but current user can't read it — check if owned by web server user
        // (that's correct: www-data owns it with 600 so the web app can manage users)
        $file_owner = 'unknown';
        $file_uid = fileowner($users_file);
        if (function_exists('posix_getpwuid')) {
            $pw = posix_getpwuid($file_uid);
            $file_owner = $pw['name'] ?? 'unknown';
        } else {
            // Fallback: match UID against known web server user
            $id_output = [];
            @exec("id -u " . escapeshellarg($web_user) . " 2>/dev/null", $id_output);
            if (!empty($id_output[0]) && (int)$id_output[0] === $file_uid) {
                $file_owner = $web_user;
            }
        }

        if ($file_owner === $web_user) {
            // Owned by web server — this is the expected production state
            pass("Users file: $users_file (owned by $web_user, not readable by CLI user — correct)");
        } else {
            fail("Users file exists but is not readable and not owned by web server user: $users_file",
                 "sudo chown $web_user " . escapeshellarg($users_file) .
                 " && sudo chmod 600 " . escapeshellarg($users_file));
        }
    }
} else {
    fail("Users file not found: $users_file",
         "sudo php setup-admin.php");
}

// ── Summary ─────────────────────────────────────────────────────────────────

echo "\n" . str_repeat('=', 40) . "\n";

$total = $passes + $fails + $warns;
echo C_GREEN  . "  $passes passed" . C_RESET;
if ($fails > 0) {
    echo "  " . C_RED . "$fails failed" . C_RESET;
}
if ($warns > 0) {
    echo "  " . C_YELLOW . "$warns warnings" . C_RESET;
}
echo "\n" . str_repeat('=', 40) . "\n\n";

if ($fails > 0) {
    echo C_RED . "Some checks failed. Fix the issues above and re-run:" . C_RESET . "\n";
    echo "  php setup-check.php\n\n";
    exit(1);
} else {
    echo C_GREEN . "All checks passed! MOOP is ready to run." . C_RESET . "\n\n";
    echo "Next steps:\n";
    echo "  1. Visit " . C_CYAN . "http://your-server-hostname$sc_prefix/" . C_RESET . " in your browser\n";
    echo "  2. Log in with your admin account\n";
    echo "  3. Go to Admin > Manage Site Configuration to customize your site\n\n";
    exit(0);
}
