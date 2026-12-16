<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
/**
 * Writes scripts/sql/site_columns.tsv: the columns of compute's organism.sqlite schema that
 * this site's code reads.
 *
 * Why: compute owns the schema (MOOPGDB/moop-pipeline, data_loaders/create_schema_sqlite.sql);
 * the site only reads it. A rename on their side used to surface as a broken page here. With
 * this list published, compute's CI builds an empty database from their schema and FAILS on any
 * listed table/column that is missing -- the break is caught where it is made.
 *
 * The list belongs to the SITE CODE, not to the schema. Compute's schema is used for two things
 * only: to SUGGEST new lines (a schema column the code now names), and to CHECK the list. It
 * never removes a line. A line stays for as long as the code names its table and column, even
 * when the schema no longer has it -- otherwise a rename on compute's side would simply drop off
 * the list on the next regeneration and the check would go green on a broken site.
 * A line comes off only when the code stops naming that column. A column the schema lacks can
 * also be added by hand; it is kept by the same rule.
 *
 * "Names" = the word appears whole in the site's tracked PHP/JS. That is a SUPERSET of what the
 * queries really read -- deliberately: a listed column the site does not need costs compute a
 * one-line web change when they rename it; a needed column missing from the list costs a
 * broken site.
 *
 * Usage:
 *   php scripts/sql/build_site_columns.php            # fetch compute's schema from GitHub
 *   php scripts/sql/build_site_columns.php FILE.sql   # use a local copy (offline / testing)
 *   ... --check                                      # write nothing; report only
 * Exit: 0 ok; 1 list out of date (rerun + commit); 2 schema could not be fetched/loaded;
 *       3 compute's schema breaks the contract: the site reads a column it lacks. Compute must
 *       restore it; rerunning cannot clear it. 3 wins over 1. CI runs it with --check (.github/workflows/ci.yml).
 */

const SCHEMA_URL = 'https://raw.githubusercontent.com/MOOPGDB/moop-pipeline/main/data_loaders/create_schema_sqlite.sql';

$root = dirname(__DIR__, 2);
$out_file = __DIR__ . '/site_columns.tsv';
$args = array_slice($argv, 1);
$check = in_array('--check', $args, true);
$files = array_values(array_filter($args, fn($a) => $a !== '--check'));

// 1. Compute's schema -> every table and its columns.
$src = $files[0] ?? SCHEMA_URL;
$ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'moop-site-columns']]);
$sql = @file_get_contents($src, false, $ctx);
if ($sql === false || trim($sql) === '') {
    fwrite(STDERR, "Could not read compute's schema: $src\n");
    exit(2);
}
try {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec($sql);
} catch (PDOException $e) {
    fwrite(STDERR, "Compute's schema did not load into SQLite: " . $e->getMessage() . "\n");
    exit(2);
}
$schema = [];   // table => [column, ...]
$tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
             ->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    $schema[$t] = array_column($db->query('PRAGMA table_info(' . $db->quote($t) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
}

// 2. The site's own code: tracked PHP and JS, minus third-party code, tests and this directory
//    (git ls-files, so an untracked scratch file cannot change the answer).
$list = shell_exec('git -C ' . escapeshellarg($root) . " ls-files -z -- '*.php' '*.js'");
if (!$list) {
    fwrite(STDERR, "git ls-files found nothing under $root\n");
    exit(2);
}
$words = [];    // every identifier-like word in the site's code, as a set
foreach (explode("\0", rtrim($list, "\0")) as $rel) {
    if (preg_match('#^(vendor|js/vendor|jbrowse2|tests|docs|scripts/sql)/#', $rel)) {
        continue;
    }
    $text = @file_get_contents("$root/$rel");
    if ($text === false) {
        continue;
    }
    preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $text, $m);
    foreach ($m[0] as $w) {
        $words[strtolower($w)] = true;   // SQLite identifiers are case-insensitive
    }
}

// 3. The list: lines already on it that the code still names (sticky -- the schema is NOT
//    consulted), plus schema columns the code now names.
$named = fn($t, $c) => isset($words[strtolower($t)]) && isset($words[strtolower($c)]);
$old_rows = [];
if (is_file($out_file)) {
    foreach (file($out_file, FILE_IGNORE_NEW_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || $line === "table\tcolumn") {
            continue;
        }
        $old_rows[$line] = true;
    }
}
$rows = [];
foreach (array_keys($old_rows) as $line) {
    [$t, $c] = array_pad(explode("\t", $line, 2), 2, '');
    if ($named($t, $c)) {
        $rows[$line] = true;
    }
}
foreach ($schema as $t => $cols) {
    foreach ($cols as $c) {
        if ($named($t, $c)) {
            $rows["$t\t$c"] = true;
        }
    }
}
$rows = array_keys($rows);
sort($rows, SORT_STRING);

// 4. The check: every line must exist in compute's schema (case-insensitive, as SQLite is).
$have = [];
foreach ($schema as $t => $cols) {
    foreach ($cols as $c) {
        $have[strtolower("$t\t$c")] = true;
    }
}
$missing = array_values(array_filter($rows, fn($r) => !isset($have[strtolower($r)])));
$added   = array_values(array_diff($rows, array_keys($old_rows)));
$dropped = array_values(array_diff(array_keys($old_rows), $rows));

$body = "# Columns of compute's organism.sqlite schema that the MOOP site reads.\n"
      . "# GENERATED by scripts/sql/build_site_columns.php -- rerun it and commit. A line stays while the\n"
      . "# site code names it, even if the schema lost it; it comes off only when the code stops using it.\n"
      . "# Compute's CI fails when a table/column listed here is missing from their schema.\n"
      . "# A new column: add it to compute's schema FIRST, then use it in the site and regenerate.\n"
      . "table\tcolumn\n"
      . implode("\n", $rows) . "\n";

$report_missing = function () use ($missing) {
    if (!$missing) {
        return;
    }
    fwrite(STDERR, "\nCompute's schema BREAKS THE SITE CONTRACT -- the site reads columns it does not have:\n");
    foreach ($missing as $r) {
        fwrite(STDERR, '  ' . str_replace("\t", '.', $r) . "\n");
    }
    fwrite(STDERR, "site_columns.tsv is the contract; compute's schema must satisfy it. Compute must restore these\n"
        . "(moop-notes to_compute/). Rerunning this script will NOT clear it. The site follows a rename only\n"
        . "if WEB decides to: change the site code, then regenerate.\n");
};

if ($check) {
    $stale = $added || $dropped;
    if ($stale) {
        fwrite(STDERR, "site_columns.tsv is out of date. Run: php scripts/sql/build_site_columns.php  -- and commit it.\n");
        foreach ($added as $r)   fwrite(STDERR, '  the site now reads ' . str_replace("\t", '.', $r) . " (not on the list)\n");
        foreach ($dropped as $r) fwrite(STDERR, '  the site no longer names ' . str_replace("\t", '.', $r) . " (still on the list)\n");
    }
    $report_missing();
    if ($missing) exit(3);
    if ($stale)   exit(1);
    echo "site_columns.tsv is current (" . count($rows) . " columns, all in compute's schema).\n";
    exit(0);
}

file_put_contents($out_file, $body);
echo "Wrote " . count($rows) . " columns to scripts/sql/site_columns.tsv"
   . ($added ? ' (+' . count($added) . ')' : '') . ($dropped ? ' (-' . count($dropped) . ')' : '') . "\n";
$report_missing();
exit($missing ? 3 : 0);
