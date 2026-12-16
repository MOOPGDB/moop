<?php
/**
 * Crosswalk -- ID mappings between transcriptomes, microarrays, ESTs and reference genes, one
 * read-only SQLite file per organism:   organisms/<organism>/crosswalk.sqlite
 * On simrbase this is Planosphere's Rosetta Stone; the visible name is per site ('name' below).
 * Plan: docs/plans/archive/PLANOSPHERE_PAGE_ROSETTA_PLAN.md (step 3).
 *
 * MODEL: every accession maps to one or more REFERENCE genes (the hubs: schMedS3 h1 genes and h2
 * genes). Two accessions are "the same gene" when they reach the same reference gene. Hubs whose
 * genes are loaded in this MOOP ('gene_set' set below) become gene-page links; the others (h2,
 * not in simrbase) show as ids linking to WormBase ParaSite.
 *
 * SOURCE: the 3-column mapping files (seq_id, ref_id, seq_id_source) made on the compute side by
 * the planosphere/RosettaStone method (pblat, >=95% identity). Only the gene-level hub files are
 * loaded: they also carry the transcript and smed_20140614 rows, i.e. everything the old Rosetta
 * page queried, at a fifth of the size of all mapping files.
 *
 * READ-ONLY for visitors; built only by the CLI (same rules as lib/ontologies.php: temp file,
 * checks, rename; a failed build leaves the previous file).
 */

/** docs/CROSSWALK_FORMAT.md -- what scripts/build_crosswalk.php writes. */
const MOOP_CROSSWALK_FORMAT = 'crosswalk/1';
/**
 * Every format pages can read; a shipped file with another 'format' in meta is refused.
 * crosswalk/2 (compute, 2026-12-08): `map` holds each source's PRIMARY ids only; other names are in
 * `alias` with kind 'synonym' (another name for one id) or 'group' (a name over several ids: a dd locus,
 * an array contig over its probes). Both are read until every organism is rebuilt.
 */
const MOOP_CROSSWALK_FORMATS = ['crosswalk/1', 'crosswalk/2'];

/**
 * Organisms with a crosswalk configured: [organism => ['hubs' => [hub => [file?, gene_set?, assembly?, transcripts?]],
 * 'name', 'sources', 'always_show', 'folder'?]]. 'folder' (and each hub's 'file') is needed ONLY to build
 * crosswalk.sqlite on this server (scripts/build_crosswalk.php); when the compute side ships the
 * built file, leave it out -- the pages read only the .sqlite.
 */
function moop_crosswalk_sources(): array {
    $cm = ConfigManager::getInstance();
    $base    = rtrim($cm->getPath('organism_data'), '/');
    $legacy  = $cm->getArray('crosswalk', []);
    $raw_display = $cm->getArray('crosswalk_display', []);
    // Called many times per page (gene pages, search): built once per request and config.
    static $memo = [];
    $key = md5(serialize([$base, $legacy, $raw_display]));
    if (isset($memo[$key])) return $memo[$key];

    // 1. What each file says about itself (meta.sources, written by compute's builder since 2026-12-08):
    //    hubs, each source's MOOP gene set, id type and default label. This is the normal case.
    // 2. A site_config 'crosswalk' entry: only for a file WITHOUT meta.sources, or for a local build
    //    ('folder', scripts/build_crosswalk.php). The file's own description wins.
    // 3. What people see -- title, groups, names, links, the every-gene column -- can be changed on
    //    Admin -> Rosetta Stone, saved as 'crosswalk_display' (site data), laid over 1 or 2.
    $out = [];
    foreach ($legacy as $org => $s) {
        if (is_array($s) && !empty($s['hubs']) && moop_plain_name((string) $org)) $out[(string) $org] = $s;
    }
    foreach (glob("$base/*/crosswalk.sqlite") ?: [] as $f) {
        $org = basename(dirname($f));
        if (!moop_plain_name($org)) continue;
        $e = moop_crosswalk_file_entry($f);
        if ($e !== null) $out[$org] = $e + (isset($out[$org]['folder']) ? ['folder' => $out[$org]['folder']] : []);
    }
    ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
    $display = moop_crosswalk_display_check($raw_display);
    if (is_string($display)) $display = [];
    foreach ($out as $org => $s) if (isset($display[$org])) $out[$org] = moop_crosswalk_apply_display($s, $display[$org]);
    return $memo[$key] = $out;
}

/**
 * A crosswalk entry built from the file's own meta.sources (docs/CROSSWALK_FORMAT.md, "meta.sources"),
 * or null when the file has none (or is not a crosswalk). Hubs in meta.hubs order; sources: each hub's
 * own source then its transcripts, then gene sets on this site, then the rest, by name. Groups default
 * to "Gene sets on this site" / "Microarrays"; anything else is the admin's (crosswalk_display).
 */
function moop_crosswalk_file_entry(string $file): ?array {
    try {
        $db = new PDO('sqlite:' . $file, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $m  = $db->query("SELECT key, value FROM meta WHERE key IN ('format', 'hubs', 'sources', 'ambiguous_ids')")
                 ->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) { return null; }
    $src = json_decode((string) ($m['sources'] ?? ''), true);
    if (!in_array($m['format'] ?? '', MOOP_CROSSWALK_FORMATS, true) || !is_array($src) || !$src) return null;
    $name_ok = fn($v) => is_string($v) && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $v);

    $order = array_keys((array) json_decode((string) ($m['hubs'] ?? ''), true));
    foreach ($src as $k => $x) if (!empty($x['hub']) && !in_array($k, $order, true)) $order[] = $k;
    $hubs = [];
    foreach ($order as $h) {
        $x = (array) ($src[$h] ?? []);
        if (!$name_ok((string) $h) || empty($x['hub'])) continue;
        $hubs[$h] = [];
        if ($name_ok($x['assembly'] ?? null) && $name_ok($x['gene_set'] ?? null)) $hubs[$h] += ['assembly' => $x['assembly'], 'gene_set' => $x['gene_set']];
        if ($name_ok($x['transcripts'] ?? null)) $hubs[$h]['transcripts'] = $x['transcripts'];
    }
    if (!$hubs) return null;

    $first = [];
    foreach ($hubs as $h => $c) { $first[] = $h; if (isset($c['transcripts'])) $first[] = $c['transcripts']; }
    $names = array_keys($src);
    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    $on_site = array_filter($names, fn($k) => !empty($src[$k]['gene_set']));
    $names = array_values(array_unique(array_merge(array_intersect($first, $names), $on_site, $names)));

    $sources = []; $groups = [];
    foreach ($names as $k) {
        $x = (array) $src[$k];
        if (!$name_ok((string) $k)) continue;
        $e = ['label' => trim((string) ($x['label'] ?? '')) ?: (string) $k];
        if ($name_ok($x['assembly'] ?? null) && $name_ok($x['gene_set'] ?? null)) {
            $e += ['assembly' => $x['assembly'], 'gene_set' => $x['gene_set'], 'group' => 'site'];
            $groups['site'] = 'Gene sets on this site';
        } elseif (($x['ids'] ?? '') === 'probes') {
            $e['group'] = 'array';
            $groups['array'] = 'Microarrays';
        }
        if (is_string($x['ids'] ?? null)) $e['ids'] = $x['ids'];
        $sources[(string) $k] = $e;
    }
    $out = ['name' => 'Rosetta Stone', 'hubs' => $hubs, 'source_groups' => $groups, 'sources' => $sources];
    $amb = json_decode((string) ($m['ambiguous_ids'] ?? ''), true);
    if (is_array($amb) && $amb) $out['ambiguous_ids'] = $amb;
    return $out;
}

/**
 * Lay saved admin settings over an entry: title, groups and every-gene column replace; sources merge
 * per source (a source keeps what the file says unless the admin set it), in the admin's order, with
 * any source the admin has not seen yet (a rebuild added it) after them. The file's gene set is never
 * dropped: it says which MOOP gene set the ids belong to, and a private set's ids are hidden by it
 * (moop_crosswalk_entry_visible). A gene set links to its gene pages; an outside link is used only by a
 * source that is not on this site (moop_crosswalk_id_link checks gene_set first).
 */
function moop_crosswalk_apply_display(array $entry, array $d): array {
    foreach (['name', 'source_groups', 'always_show'] as $k) if (array_key_exists($k, $d)) $entry[$k] = $d[$k];
    if (isset($d['sources'])) {
        $base = (array) ($entry['sources'] ?? []);
        $merged = [];
        foreach ($d['sources'] as $k => $x) {
            $e = (array) ($base[$k] ?? []);
            unset($e['group']);   // the admin's group (or none = "Other") once the admin has saved this source
            $merged[$k] = array_merge($e, $x);
        }
        $entry['sources'] = $merged + $base;
    }
    return $entry;
}

/** Keys of a crosswalk entry that Admin -> Rosetta Stone may change (everything else is site_config.php). */
const MOOP_CROSSWALK_DISPLAY_KEYS = ['name', 'source_groups', 'sources', 'always_show'];

/**
 * Check a 'crosswalk_display' value: [organism => [name, source_groups, sources, always_show]].
 * Returns the cleaned value, or a string saying what is wrong (nothing is saved then). Pure.
 * Links: outside pages over https only, with {id}; a MOOP gene page by gene_set + assembly names.
 */
function moop_crosswalk_display_check($in) {
    if (!is_array($in)) return 'not a list';
    $name_re = '/^[A-Za-z0-9_.-]{1,100}$/';
    $https   = fn($u) => is_string($u) && strlen($u) <= 400 && preg_match('#^https://[^\s"<>\\\\]+$#', $u);
    $out = [];
    foreach ($in as $org => $d) {
        if (!preg_match($name_re, (string) $org) || !is_array($d)) return 'an organism name is not valid';
        if (array_diff(array_keys($d), MOOP_CROSSWALK_DISPLAY_KEYS)) return "$org: only the title, groups, sources and the every-gene column can be set here";
        $c = [];
        if (array_key_exists('name', $d)) {
            $n = trim((string) $d['name']);
            if ($n === '' || mb_strlen($n) > 100) return "$org: the title must be 1 to 100 characters";
            $c['name'] = $n;
        }
        if (array_key_exists('source_groups', $d)) {
            if (!is_array($d['source_groups']) || count($d['source_groups']) > 30) return "$org: at most 30 groups";
            $c['source_groups'] = [];
            foreach ($d['source_groups'] as $k => $l) {
                $l = trim((string) $l);
                if (!preg_match('/^[a-z0-9_]{1,30}$/', (string) $k) || $k === '_other') return "$org: a group key is not valid";
                if ($l === '' || mb_strlen($l) > 60) return "$org: every group needs a name of up to 60 characters";
                $c['source_groups'][(string) $k] = $l;
            }
        }
        if (array_key_exists('sources', $d)) {
            if (!is_array($d['sources']) || count($d['sources']) > 500) return "$org: at most 500 sources";
            $groups = $c['source_groups'] ?? null;
            $c['sources'] = [];
            foreach ($d['sources'] as $src => $x) {
                if (!preg_match($name_re, (string) $src) || !is_array($x)) return "$org: a source name is not valid";
                $e = [];
                $label = trim((string) ($x['label'] ?? ''));
                if (mb_strlen($label) > 200) return "$org, $src: the name is longer than 200 characters";
                if ($label !== '') $e['label'] = $label;
                $g = (string) ($x['group'] ?? '');
                if ($g !== '') {
                    if ($groups !== null && !isset($groups[$g])) return "$org, $src: its group no longer exists";
                    $e['group'] = $g;
                }
                $gs = (string) ($x['gene_set'] ?? ''); $as = (string) ($x['assembly'] ?? '');
                $url = (string) ($x['url'] ?? '');
                if ($gs !== '' || $as !== '') {
                    if (!preg_match($name_re, $gs) || !preg_match($name_re, $as)) return "$org, $src: the gene set is not valid";
                    if ($url !== '') return "$org, $src: choose a gene page OR an outside link, not both";
                    $e['gene_set'] = $gs; $e['assembly'] = $as;
                }
                if ($url !== '') {
                    if (!$https($url) || strpos($url, '{id}') === false) return "$org, $src: an outside link must start with https:// and contain {id} where the ID goes";
                    $e['url'] = $url;
                }
                $about = (string) ($x['about'] ?? '');
                if ($about !== '') {
                    if (!$https($about)) return "$org, $src: the \"about\" page must start with https://";
                    $e['about'] = $about;
                }
                $c['sources'][(string) $src] = $e;
            }
        }
        if (array_key_exists('always_show', $d)) {
            if (!is_array($d['always_show']) || count($d['always_show']) > 5) return "$org: at most 5 every-gene columns";
            foreach ($d['always_show'] as $src) if (!preg_match($name_re, (string) $src)) return "$org: an every-gene column is not valid";
            $c['always_show'] = array_values(array_unique(array_map('strval', $d['always_show'])));
        }
        $out[(string) $org] = $c;
    }
    return $out;
}

function moop_crosswalk_file(string $organism): string {
    return rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/'
         . preg_replace('/[^A-Za-z0-9_.-]/', '', $organism) . '/crosswalk.sqlite';
}

function moop_crosswalk_open(string $organism): ?PDO {
    return moop_crosswalk_check($organism) === '' ? moop_crosswalk_connect($organism) : null;
}

function moop_crosswalk_connect(string $organism): ?PDO {
    $f = moop_crosswalk_file($organism);
    if (!is_file($f)) return null;
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $db;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Is this organism's crosswalk.sqlite in the format MOOP expects (docs/CROSSWALK_FORMAT.md)?
 * '' = yes, or no file at all (nothing to use); otherwise the reason -- for the admin view.
 * The compute pipeline usually builds the file, so this is the check that a shipped file is right.
 * Remembered per request (pages ask once per row).
 */
function moop_crosswalk_check(string $organism): string {
    static $seen = [];
    if (isset($seen[$organism])) return $seen[$organism];
    if (!is_file(moop_crosswalk_file($organism))) return $seen[$organism] = '';
    $db = moop_crosswalk_connect($organism);
    if (!$db) return $seen[$organism] = 'cannot be opened';
    try {
        $cols = array_column($db->query('PRAGMA table_info(map)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['accession', 'accession_lc', 'source', 'ref_id', 'hub'] as $c) {
            if (!in_array($c, $cols, true)) return $seen[$organism] = "table map has no column $c";
        }
        $idx = $db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'map'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['m_acc', 'm_ref'] as $i) if (!in_array($i, $idx, true)) return $seen[$organism] = "index $i is missing (lookups would be slow)";
        $fmt = $db->query("SELECT value FROM meta WHERE key = 'format'")->fetchColumn();
        if (!in_array($fmt, MOOP_CROSSWALK_FORMATS, true)) return $seen[$organism] = "meta 'format' is " . var_export($fmt, true) . ', expected one of ' . implode(', ', MOOP_CROSSWALK_FORMATS);
        if ($fmt === 'crosswalk/2') {
            $cols = array_column($db->query('PRAGMA table_info(alias)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['alias', 'alias_lc', 'accession', 'source', 'kind'] as $c) {
                if (!in_array($c, $cols, true)) return $seen[$organism] = "table alias has no column $c";
            }
            $idx = $db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'alias'")->fetchAll(PDO::FETCH_COLUMN);
            foreach (['a_alias', 'a_acc'] as $i) if (!in_array($i, $idx, true)) return $seen[$organism] = "index $i is missing (lookups would be slow)";
        }
    } catch (PDOException $e) {
        return $seen[$organism] = 'not a crosswalk file (' . $e->getMessage() . ')';
    }
    return $seen[$organism] = '';
}

/**
 * Build from local mapping files: $hubs = [hub => path]. Returns ['ok', 'error', 'counts', 'skipped'].
 */
function moop_crosswalk_build_from_files(string $organism, array $hubs, ?string $out_file = null): array {
    $out_file = $out_file ?? moop_crosswalk_file($organism);
    $tmp = $out_file . '.tmp-' . getmypid();
    @unlink($tmp);
    $skipped = 0;
    try {
        $db = new PDO('sqlite:' . $tmp);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF; PRAGMA cache_size = -200000;');
        $db->exec('CREATE TABLE map (accession TEXT NOT NULL, accession_lc TEXT NOT NULL, source TEXT NOT NULL,
                                     ref_id TEXT NOT NULL, hub TEXT NOT NULL)');
        $db->exec('CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT)');
        $db->beginTransaction();
        $ins = $db->prepare('INSERT INTO map (accession, accession_lc, source, ref_id, hub) VALUES (?,?,?,?,?)');
        $per_hub = [];
        foreach ($hubs as $hub => $path) {
            if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $hub)) throw new RuntimeException("bad hub name $hub");
            $fh = @fopen($path, 'r');
            if (!$fh) throw new RuntimeException("cannot read $path");
            if (trim((string) fgets($fh)) !== "seq_id\tref_id\tseq_id_source") throw new RuntimeException("$path: header is not seq_id ref_id seq_id_source");
            $n = 0;
            while (($line = fgets($fh)) !== false) {
                $c = explode("\t", rtrim($line, "\r\n"));
                if (count($c) !== 3 || $c[1] === '"NA"' || $c[0] === '' || $c[1] === ''
                    || strlen($c[0]) > 200 || strlen($c[1]) > 100 || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/', $c[2])) { $skipped++; continue; }
                $ins->execute([$c[0], mb_strtolower($c[0]), $c[2], $c[1], $hub]);
                $n++;
            }
            fclose($fh);
            $per_hub[$hub] = $n;
        }
        $db->commit();
        $db->exec('CREATE INDEX m_acc ON map (accession_lc)');
        $db->exec('CREATE INDEX m_ref ON map (ref_id, hub)');
        $db->exec('ANALYZE');
        $counts = [
            'rows'       => (int) $db->query('SELECT COUNT(*) FROM map')->fetchColumn(),
            'accessions' => (int) $db->query('SELECT COUNT(DISTINCT accession_lc) FROM map')->fetchColumn(),
            'genes'      => (int) $db->query('SELECT COUNT(DISTINCT ref_id) FROM map')->fetchColumn(),
            'sources'    => (int) $db->query('SELECT COUNT(DISTINCT source) FROM map')->fetchColumn(),
        ];
        if ($counts['rows'] === 0) throw new RuntimeException('no mappings -- refusing to replace the live file');
        $meta = $db->prepare('INSERT INTO meta (key, value) VALUES (?, ?)');
        foreach (['format' => MOOP_CROSSWALK_FORMAT, 'organism' => $organism, 'built_at' => date('c'), 'skipped_rows' => (string) $skipped,
                  'hubs' => json_encode($per_hub)] + array_map('strval', $counts) as $k => $v) $meta->execute([$k, $v]);
        if ((string) $db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') throw new RuntimeException('integrity check failed');
        $db = null;
        @chmod($tmp, 0664);
        if (!@rename($tmp, $out_file)) throw new RuntimeException("cannot move the new file into place: $out_file");
        return ['ok' => true, 'error' => '', 'counts' => $counts, 'skipped' => $skipped];
    } catch (Throwable $e) {
        $db = null;
        @unlink($tmp);
        return ['ok' => false, 'error' => $e->getMessage(), 'counts' => [], 'skipped' => $skipped];
    }
}

/** Build one organism's crosswalk from its configured folder (the CLI calls this). */
function moop_crosswalk_build(string $organism): array {
    $src = moop_crosswalk_sources()[$organism] ?? null;
    if (!$src) return ['ok' => false, 'error' => "no crosswalk configured for $organism", 'counts' => [], 'skipped' => 0];
    if (empty($src['folder'])) return ['ok' => false, 'error' => "no 'folder' configured for $organism: its crosswalk.sqlite is built elsewhere (compute side)", 'counts' => [], 'skipped' => 0];
    $hubs = [];
    foreach ($src['hubs'] as $hub => $h) {
        $file = basename((string) ($h['file'] ?? ''));   // a file NAME inside the folder, never a path
        if ($file === '') return ['ok' => false, 'error' => "hub $hub has no file", 'counts' => [], 'skipped' => 0];
        $hubs[$hub] = rtrim($src['folder'], '/') . '/' . $file;
    }
    return moop_crosswalk_build_from_files($organism, $hubs);
}

/**
 * May the viewer see crosswalk rows reached through this hub or source? The ONE access rule for
 * everything read from crosswalk.sqlite (docs/security/DATA_ACCESS_RULES.md, "Crosswalk rows"): a row is shown only when
 * both its hub (the reference gene's gene set) and its source (where the id comes from) are visible.
 *
 * - A hub/source that is a gene set loaded on this site follows that gene set (moop_dataset_visible):
 *   a private gene set's ids, and every mapping THROUGH a private reference gene, are left out --
 *   not merely unlinked, since even an id or a mapping says the data set exists.
 * - Anything else (ESTs, arrays, old transcriptomes, a gene set not loaded here) follows the organism:
 *   visible when the organism has no genome data on this site (Planosphere: the crosswalk is
 *   standalone published data), else when the viewer may see some of the organism.
 *
 * $c is the hub's or source's config entry ([] for a name the config does not know).
 */
function moop_crosswalk_entry_visible(string $organism, array $c): bool {
    static $memo = [];
    $gs  = (string) ($c['gene_set'] ?? '');
    $asm = (string) ($c['assembly'] ?? '');
    $key = "$organism\0$asm\0$gs\0" . get_access_level() . "\0" . (get_username() ?? '');
    if (isset($memo[$key])) return $memo[$key];
    $base = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/' . $organism;
    if ($gs !== '' && moop_plain_name($organism) && moop_plain_name($asm) && moop_plain_name($gs) && is_dir("$base/$asm/$gs")) {
        return $memo[$key] = moop_dataset_visible($organism, $asm, $gs);
    }
    if (!is_file("$base/organism.sqlite")) return $memo[$key] = true;
    return $memo[$key] = (moop_session_is_admin() || is_public_organism($organism) || has_access('COLLABORATOR', $organism));
}

/** A map row's visibility: its hub AND its source (moop_crosswalk_entry_visible). $source null = hub only. */
function moop_crosswalk_row_visible(string $organism, string $hub, ?string $source = null): bool {
    $cfg = moop_crosswalk_sources()[$organism] ?? [];
    if (!moop_crosswalk_entry_visible($organism, (array) ($cfg['hubs'][$hub] ?? []))) return false;
    return $source === null || moop_crosswalk_entry_visible($organism, (array) ($cfg['sources'][$source] ?? []));
}

/**
 * The reference genes each accession maps to: [accession_lc => [['ref_id', 'hub'], ...]].
 * Case-insensitive, like the old Rosetta page. Read-only. Only rows the viewer may see.
 * $only_sources: use only these crosswalk sources (a record whose id is ambiguous across assemblies,
 * moop_crosswalk_record_sources()); null = every source.
 */
/** The crosswalk file's meta 'format' ('' = no usable file). Remembered per request. */
function moop_crosswalk_format(string $organism): string {
    static $memo = [];
    if (array_key_exists($organism, $memo)) return $memo[$organism];
    $db = moop_crosswalk_open($organism);
    if (!$db) return $memo[$organism] = '';
    try {
        return $memo[$organism] = (string) $db->query("SELECT value FROM meta WHERE key = 'format'")->fetchColumn();
    } catch (PDOException $e) {
        return $memo[$organism] = '';
    }
}

/** True for a crosswalk/2 file: other names live in `alias`, not in `map`. */
function moop_crosswalk_has_aliases(string $organism): bool {
    return moop_crosswalk_format($organism) === 'crosswalk/2';
}

/**
 * crosswalk/2 -- the alias rows for these ids: [alias_lc => [['alias', 'accession', 'source', 'kind'], ...]],
 * one per (alias, primary id it names). 'kind': 'synonym' (names one id) or 'group' (names several: a
 * locus, a contig over its probes -- NOT one gene: 10% of dd_Smed_v4 loci span separate h1 genes).
 * Only sources the viewer may see; $only_sources narrows further. crosswalk/1: [] (its aliases are map rows).
 */
function moop_crosswalk_alias_lookup(string $organism, array $accessions, ?array $only_sources = null): array {
    if (!moop_crosswalk_has_aliases($organism)) return [];
    $db = moop_crosswalk_open($organism);
    $lc = array_values(array_unique(array_map('mb_strtolower', array_filter(array_map('strval', $accessions), 'strlen'))));
    if (!$db || !$lc) return [];
    $conf = moop_crosswalk_sources()[$organism]['sources'] ?? [];
    $out = [];
    foreach (array_chunk($lc, 500) as $chunk) {
        $st = $db->prepare('SELECT DISTINCT alias, alias_lc, accession, source, kind FROM alias WHERE alias_lc IN ('
                           . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY source, accession');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($only_sources !== null && !in_array($r['source'], $only_sources, true)) continue;
            if (!moop_crosswalk_entry_visible($organism, (array) ($conf[$r['source']] ?? []))) continue;
            $out[$r['alias_lc']][] = ['alias' => $r['alias'], 'accession' => $r['accession'], 'source' => $r['source'],
                                      'kind' => $r['kind'] === 'group' ? 'group' : 'synonym'];
        }
    }
    return $out;
}

/**
 * crosswalk/2, the other direction -- the other names of these PRIMARY ids (exact spelling, as `map`
 * stores them): [accession => [['alias', 'source', 'kind'], ...]]. crosswalk/1: [].
 */
function moop_crosswalk_aliases_of(string $organism, array $accessions): array {
    if (!moop_crosswalk_has_aliases($organism)) return [];
    $db  = moop_crosswalk_open($organism);
    $ids = array_values(array_unique(array_filter(array_map('strval', $accessions), 'strlen')));
    if (!$db || !$ids) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $db->prepare('SELECT DISTINCT alias, accession, source, kind FROM alias WHERE accession IN ('
                           . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['accession']][] = ['alias' => $r['alias'], 'source' => $r['source'], 'kind' => $r['kind'] === 'group' ? 'group' : 'synonym'];
        }
    }
    return $out;
}

/** Map rows for these lower-cased ids, as stored: [accession_lc => [['accession', 'source', 'ref_id', 'hub'], ...]] (visible rows only). */
function moop_crosswalk_map_rows(string $organism, array $lc, ?array $only_sources = null): array {
    $db = moop_crosswalk_open($organism);
    $lc = array_values(array_unique(array_filter(array_map('strval', $lc), 'strlen')));
    if (!$db || !$lc) return [];
    $out = [];
    foreach (array_chunk($lc, 500) as $chunk) {
        $st = $db->prepare('SELECT DISTINCT accession_lc, accession, source, ref_id, hub FROM map WHERE accession_lc IN ('
                           . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY hub, ref_id');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!moop_crosswalk_row_visible($organism, $r['hub'], $r['source'])) continue;
            if ($only_sources !== null && !in_array($r['source'], $only_sources, true)) continue;
            $out[$r['accession_lc']][] = ['accession' => $r['accession'], 'source' => $r['source'], 'ref_id' => $r['ref_id'], 'hub' => $r['hub']];
        }
    }
    return $out;
}

function moop_crosswalk_genes(string $organism, array $accessions, ?array $only_sources = null): array {
    $lc = array_values(array_unique(array_map('mb_strtolower', array_filter($accessions, 'strlen'))));
    if (!$lc || !moop_crosswalk_open($organism)) return [];
    // crosswalk/2: an alias reaches the genes of the id(s) it names (a group: all of them, as the
    // flattened crosswalk/1 did -- records citing a locus name keep reaching every gene of the locus).
    $alias = moop_crosswalk_alias_lookup($organism, $lc, $only_sources);
    $want  = $lc;
    foreach ($alias as $rows) foreach ($rows as $a) $want[] = mb_strtolower($a['accession']);
    $found = moop_crosswalk_map_rows($organism, $want, $only_sources);
    $out = [];
    foreach ($lc as $l) {
        $rows = $found[$l] ?? [];
        foreach ($alias[$l] ?? [] as $a) $rows = array_merge($rows, $found[mb_strtolower($a['accession'])] ?? []);
        foreach ($rows as $r) {
            // One accession under two sources (or two members on one gene) must not repeat the gene.
            $row = ['ref_id' => $r['ref_id'], 'hub' => $r['hub']];
            if (!in_array($row, $out[$l] ?? [], true)) $out[$l][] = $row;
        }
        if (isset($out[$l])) usort($out[$l], fn($a, $b) => [$a['hub'], $a['ref_id']] <=> [$b['hub'], $b['ref_id']]);
    }
    return $out;
}

/**
 * WHY ids reach no gene, from the crosswalk's `unlinked` table (compute, 2026-11-19): [accession_lc =>
 * ['accession', 'source', 'reason', 'assembly', 'seqid', 'start', 'end', 'strand']] -- one row per id,
 * the one with a genome location first, on the first hub's assembly first. An id in neither `map` nor
 * `unlinked` is absent here: the caller says "not in the reference data". Same access rule as `map`:
 * the source must be visible, and the assembly the alignment is on (via the hub there, else the
 * organism). An older crosswalk without the table returns [].
 * A GENE id here (dd_Smed_v6_101_0) whose transcripts are unlinked gets its best transcript's row, with
 * 'via' => that transcript -- the crosswalk aligns transcripts, so a gene id is never in the table
 * itself; without this 170 Smed anatomy genes were called "not in the reference data" (2026-11-19).
 * Mirrors moop_crosswalk_gene_links(), which does the same for `map`.
 */
function moop_crosswalk_unlinked(string $organism, array $accessions, bool $via_transcripts = true): array {
    $db = moop_crosswalk_open($organism);
    $lc = array_values(array_unique(array_map('mb_strtolower', array_filter(array_map('strval', $accessions), 'strlen'))));
    if (!$db || !$lc) return [];
    try {
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='unlinked'")->fetchColumn()) return [];
    } catch (PDOException $e) { return []; }
    $cfg  = moop_crosswalk_sources()[$organism] ?? [];
    $hub_on = [];   // assembly => hub config, first hub wins
    foreach ((array) ($cfg['hubs'] ?? []) as $h) if (!empty($h['assembly']) && !isset($hub_on[$h['assembly']])) $hub_on[$h['assembly']] = $h;
    $rank = array_flip(array_keys($hub_on));
    $out = [];
    foreach (array_chunk($lc, 500) as $chunk) {
        $st = $db->prepare('SELECT accession, accession_lc, source, reason, assembly, seqid, start, "end", strand FROM unlinked WHERE accession_lc IN ('
                           . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!moop_crosswalk_entry_visible($organism, (array) ($cfg['sources'][$r['source']] ?? []))) continue;
            $asm = (string) ($r['assembly'] ?? '');
            if ($asm !== '' && !moop_crosswalk_entry_visible($organism, $hub_on[$asm] ?? ['assembly' => $asm])) continue;
            $score = [($r['seqid'] ?? '') === '' ? 1 : 0, $rank[$asm] ?? 99];
            $k = $r['accession_lc'];
            if (!isset($out[$k]) || $score < $out[$k]['_score']) $out[$k] = $r + ['_score' => $score];
        }
    }
    // crosswalk/2: `unlinked` holds primary ids; an alias takes its id's row (a group: the best member's).
    if ($via_transcripts && ($missing = array_values(array_filter(array_map('strval', $accessions), fn($a) => $a !== '' && !isset($out[mb_strtolower($a)]))))
        && ($alias = moop_crosswalk_alias_lookup($organism, $missing))) {
        $members = [];
        foreach ($alias as $rows) foreach ($rows as $a) $members[] = $a['accession'];
        $mrow = moop_crosswalk_unlinked($organism, $members, false);
        foreach ($alias as $k => $rows) {
            foreach ($rows as $a) {
                $r = $mrow[mb_strtolower($a['accession'])] ?? null;
                if ($r === null) continue;
                $score = [($r['seqid'] ?? '') === '' ? 1 : 0, $rank[(string) ($r['assembly'] ?? '')] ?? 99];
                if (!isset($out[$k]) || $score < $out[$k]['_score']) $out[$k] = ['via' => $r['accession'], 'alias_kind' => $a['kind']] + $r + ['_score' => $score];
            }
        }
    }
    if ($via_transcripts && ($missing = array_values(array_filter(array_map('strval', $accessions), fn($a) => $a !== '' && !isset($out[mb_strtolower($a)]))))) {
        $kids = moop_crosswalk_child_transcripts($organism, $missing);
        $tx   = $kids ? moop_crosswalk_unlinked($organism, array_merge(...array_values($kids)), false) : [];
        foreach ($kids as $gene => $list) {
            foreach ($list as $t) {
                $r = $tx[mb_strtolower($t)] ?? null;
                if ($r === null) continue;
                $k = mb_strtolower((string) $gene);
                $score = [($r['seqid'] ?? '') === '' ? 1 : 0, $rank[(string) ($r['assembly'] ?? '')] ?? 99];
                if (!isset($out[$k]) || $score < $out[$k]['_score']) $out[$k] = ['via' => $r['accession']] + $r + ['_score' => $score];
            }
        }
    }
    foreach ($out as &$r) unset($r['_score']);
    return $out;
}

/**
 * The plain-English reason an id is not linked to a reference gene ($row from moop_crosswalk_unlinked,
 * or null). "Not linked", never "no gene": the id may be a gene on this site in its own right (a MAKER
 * gene with no matching Helixer gene -- Sofia found LPT_00000050's gene page, 2026-12-11).
 */
function moop_crosswalk_unlinked_reason(?array $row): string {
    $why = [
        'no_gene_at_locus'  => t_plain('It aligns to the genome where no gene is annotated.'),
        'not_coding'        => t_plain('It looks non-coding; only protein-coding genes are linked.'),
        'did_not_align'     => t_plain('It did not align to the genome.'),
        'cds_overlap_short' => t_plain('Its coding sequence overlaps a gene by less than 100 bp.'),
        'no_cds'            => t_plain('It aligns over exons or UTR only, with no coding sequence.'),
        'cds_not_aligned'   => t_plain('Its coding sequence did not align to the genome.'),
    ];
    if ($row === null) return t_plain('It is not in the reference data used to link IDs to genes.');
    $text = $why[$row['reason']] ?? t_plain('It does not map to a gene in the current reference genomes.');
    if (($row['via'] ?? '') !== '') $text = t_plain('Its transcript %s is not linked to a reference gene.', $row['via']) . ' ' . $text;
    if (($row['seqid'] ?? '') !== '' && $row['start'] !== null) {
        $text .= ' ' . t_plain('Aligned at %s.', $row['seqid'] . ':' . number_format((int) $row['start']) . '-' . number_format((int) $row['end'])
                               . (in_array($row['strand'], ['+', '-'], true) ? ' (' . $row['strand'] . ')' : ''));
    }
    return $text;
}

/**
 * "not linked ⓘ" (reason on hover); a link to the id's own gene page when its source is a gene set on
 * this site (crosswalk meta: assembly + gene_set; the gene page resolves a transcript to its gene and
 * checks access itself); and, when the id aligned, a genome-browser link to that spot.
 * Shared by the anatomy table and the Rosetta Stone page. $sources defaults to the organism's
 * crosswalk sources (a parameter for the tests). Returns HTML.
 */
function moop_crosswalk_no_gene_html(string $organism, ?array $row, ?array $sources = null): string {
    $h = fn($x) => htmlspecialchars((string) $x, ENT_QUOTES);
    $html = '<span class="text-muted text-nowrap" style="cursor:help" title="' . $h(moop_crosswalk_unlinked_reason($row)) . '">'
          . $h(t_plain('not linked')) . ' <i class="fa fa-info-circle small"></i></span>';
    $sources = $sources ?? (array) (moop_crosswalk_sources()[$organism]['sources'] ?? []);
    $src = $row ? (array) ($sources[(string) ($row['source'] ?? '')] ?? []) : [];
    if ($row && ($row['accession'] ?? '') !== '' && ($src['assembly'] ?? '') !== '' && ($src['gene_set'] ?? '') !== '') {
        $url = moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism, 'uniquename' => $row['accession'],
               'assembly' => $src['assembly'], 'gene_set' => $src['gene_set']]);
        $html .= ' <a class="small text-nowrap" href="' . $h($url) . '" title="' . $h(t_plain('Its own gene page on this site')) . '">'
               . '<i class="fa fa-file-alt"></i> ' . $h(t_plain('gene page')) . '</a>';
    }
    if ($row && ($row['seqid'] ?? '') !== '' && ($row['assembly'] ?? '') !== '' && $row['start'] !== null) {
        $url = moop_url('jbrowse2.php') . '?' . http_build_query(['organism' => $organism, 'assembly' => $row['assembly'],
               'loc' => $row['seqid'] . ':' . (int) $row['start'] . '-' . (int) $row['end']]);
        $html .= ' <a class="small text-nowrap" href="' . $h($url) . '" title="' . $h(t_plain('See where it aligns in the genome browser')) . '">'
               . '<i class="fa fa-map-marker-alt"></i> ' . $h(t_plain('genome')) . '</a>';
    }
    return $html;
}

/**
 * The Rosetta Stone mapping tracks this viewer may see on one hub, as [source => JBrowse trackId].
 * Registered from the rosettastone workflow as `rosettastone_<hub gene set>_<source>`, in the hub
 * assembly's track folder (the folder gives the assembly, so two assemblies' gene sets may share a
 * name). The hub's GENE SET, not its crosswalk key: they differ for Entosphenus
 * (hub GCA_014621495.2_HELIXER_2026, gene set HELIXER_2026).
 */
function moop_crosswalk_mapping_tracks(string $organism, string $hub): array {
    static $memo = [];
    $h = moop_crosswalk_sources()[$organism]['hubs'][$hub] ?? [];
    $asm = (string) ($h['assembly'] ?? ''); $gs = (string) ($h['gene_set'] ?? '');
    if ($asm === '' || $gs === '') return [];
    $k = "$organism\t$hub\t" . get_access_level();
    if (isset($memo[$k])) return $memo[$k];
    require_once __DIR__ . '/jbrowse/config_functions.php';
    $dir = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . "/jbrowse2-configs/tracks/$organism/$asm";
    $prefix = "rosettastone_{$gs}_";
    $out = [];
    foreach (glob("$dir/*/*.json") ?: [] as $f) {
        if (strpos(basename($f), $prefix) !== 0) continue;
        $def = json_decode((string) @file_get_contents($f), true);
        $mid = (string) ($def['metadata']['management_track_id'] ?? '');
        if (!is_array($def) || empty($def['trackId']) || strpos($mid, $prefix) !== 0) continue;
        if (!moop_jbrowse_track_visible($organism, $asm, $def, get_access_level())) continue;
        $out[substr($mid, strlen($prefix))] = (string) $def['trackId'];
    }
    return $memo[$k] = $out;
}

/**
 * For each translation row, a genome-browser link that shows HOW the two IDs were matched: the
 * reference gene, with the "from" and "to" IDs' alignment tracks turned on. '' when the viewer
 * could not see all of that (a missing or restricted mapping track, a gene set they may not open,
 * a gene with no coordinates) -- a half-empty view would say "no alignment" when there is one.
 * An ID of the hub's own gene set or transcripts needs no track: the gene track shows it.
 *
 * @return array<int, string>  row index => URL or ''
 */
function moop_crosswalk_browser_links(string $organism, array $rows): array {
    $out = array_fill_keys(array_keys($rows), '');
    $hubs = moop_crosswalk_sources()[$organism]['hubs'] ?? [];
    require_once __DIR__ . '/jbrowse/config_functions.php';
    require_once __DIR__ . '/feature_coords.php';
    $by_hub = [];
    foreach ($rows as $i => $r) $by_hub[(string) $r['hub']][$i] = $r;
    $base = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/' . $organism;
    foreach ($by_hub as $hub => $hub_rows) {
        $h = $hubs[$hub] ?? [];
        $asm = (string) ($h['assembly'] ?? ''); $gs = (string) ($h['gene_set'] ?? '');
        // The same visibility as the row itself; the coordinates below exist only for a gene set
        // registered in the genome browser (feature_coords.tsv is written at registration).
        if ($asm === '' || $gs === '' || !moop_crosswalk_row_visible($organism, $hub)) continue;
        $tracks = moop_crosswalk_mapping_tracks($organism, $hub);
        if (!$tracks) continue;   // no mapping tracks on this hub: nothing to show beyond the gene page
        $own = array_filter([$gs, (string) ($h['transcripts'] ?? '')], 'strlen');
        $refs = array_values(array_unique(array_column($hub_rows, 'ref_id')));
        $loc = moop_feature_coords_by_gene("$base/$asm/$gs", $refs);
        $left = array_values(array_diff($refs, array_keys($loc)));
        if ($left) foreach (moop_feature_coords_by_feature("$base/$asm/$gs", $left) as $id => $c) $loc[$id] = $c;
        foreach ($hub_rows as $i => $r) {
            $c = $loc[$r['ref_id']] ?? null;
            if (!$c) continue;
            $ids = [];
            foreach (array_filter([(string) $r['query_source'], (string) ($r['mapped_source'] ?? '')], 'strlen') as $src) {
                if (in_array($src, $own, true)) continue;
                if (!isset($tracks[$src])) continue 2;
                $ids[] = $tracks[$src];
            }
            if (!$ids) continue;   // both sides are the reference gene set itself: the gene page says it all
            // A margin on each side: a mapped transcript often runs past the gene's ends.
            $pad = max(500, (int) round(($c['end'] - $c['start']) * 0.2));
            $out[$i] = moop_url('jbrowse2.php') . '?' . http_build_query([
                'organism' => $organism, 'assembly' => $asm,
                'loc' => $c['chr'] . ':' . max(1, $c['start'] - $pad) . '-' . ($c['end'] + $pad),
                'sessionTrackId' => implode(',', array_values(array_unique($ids))),
            ]);
        }
    }
    return $out;
}

/** A reference gene as a link target: gene page if its hub's genes are in this MOOP, else ''. */
function moop_crosswalk_gene_url(string $organism, string $ref_id, string $hub): string {
    $h = moop_crosswalk_sources()[$organism]['hubs'][$hub] ?? [];
    if (empty($h['gene_set'])) return '';
    return moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism, 'uniquename' => $ref_id,
           'assembly' => (string) ($h['assembly'] ?? ''), 'gene_set' => (string) $h['gene_set']]);
}

/**
 * For results tables: each accession's best reference genes, as display-ready links.
 * Order of preference = the order the hubs are configured (h1 genes, then smed_20140614, then h2):
 * the first hub with a match is shown; 'all' lists every match for a tooltip.
 * Returns [accession_lc => ['show' => [['id', 'url', 'external', 'hub']...], 'all' => [ids]]].
 */
function moop_crosswalk_gene_links(string $organism, array $accessions, ?array $only_sources = null): array {
    $hubs  = array_keys(moop_crosswalk_sources()[$organism]['hubs'] ?? []);
    $found = moop_crosswalk_genes($organism, $accessions, $only_sources);
    // An id the crosswalk does not know may be a GENE here whose TRANSCRIPTS it maps: Plass 2018's
    // anatomy records name dd_v6 genes (dd_Smed_v6_100_0) while the crosswalk maps dd_v6 by
    // transcript (dd_Smed_v6_100_0_1) -- 172 gut records showed no gene (2026-11-19).
    $missing = array_values(array_filter($accessions, fn($a) => !isset($found[mb_strtolower((string) $a)])));
    if ($missing && $only_sources === null) {
        $kids = moop_crosswalk_child_transcripts($organism, $missing);
        if ($kids) {
            $via = moop_crosswalk_genes($organism, array_merge(...array_values($kids)));
            foreach ($kids as $gene => $tx) {
                $rows = [];
                foreach ($tx as $t) foreach ($via[mb_strtolower($t)] ?? [] as $r) $rows[$r['hub'] . "\t" . $r['ref_id']] = $r;
                if ($rows) $found[mb_strtolower($gene)] = array_values($rows);
            }
        }
    }
    $out   = [];
    foreach ($found as $acc => $rows) {
        $by_hub = [];
        foreach ($rows as $r) $by_hub[$r['hub']][] = $r['ref_id'];
        $show = [];
        foreach ($hubs as $hub) {
            if (empty($by_hub[$hub])) continue;
            foreach (array_unique($by_hub[$hub]) as $id) {
                $url = moop_crosswalk_gene_url($organism, $id, $hub);
                $show[] = ['id' => $id, 'url' => $url ?: 'https://parasite.wormbase.org/Multi/Search/Results?species=all;idx=;q=' . rawurlencode($id),
                           'external' => $url === '', 'hub' => $hub];
            }
            break;
        }
        $out[$acc] = ['show' => $show, 'all' => array_values(array_unique(array_column($rows, 'ref_id')))];
    }
    return $out;
}

/**
 * The main search's fallback (annotation_search_ajax.php): a search that found NOTHING in an
 * organism, for one ID-like word, may be an ID this crosswalk maps -- a transcript from a
 * transcriptome MOOP does not load, a GenBank accession. Returns the gene(s) it maps to, as
 * moop_crosswalk_gene_links() shows them, or [] (no crosswalk, not one word, no mapping).
 *
 * Access: moop_crosswalk_gene_links() reads through moop_crosswalk_genes(), which drops every row
 * whose hub or source the viewer may not see (moop_crosswalk_row_visible -> moop_dataset_visible),
 * so the hint never names a gene the viewer could not open. One check, no caller-supplied scope.
 */
function moop_crosswalk_search_hint(string $organism, string $keywords): array {
    $term = trim(trim($keywords), '"\'');
    if (!isset(moop_crosswalk_sources()[$organism]) || strlen($term) < 3 || strlen($term) > 100
        || preg_match('/\s/', $term)) return [];
    $show = moop_crosswalk_gene_links($organism, [$term])[mb_strtolower($term)]['show'] ?? [];
    // Each gene's name beside its id (2026-11-30): a bare RefSeq number tells a biologist nothing,
    // and an id that maps to two genes (a merged model in an old draft) is plain only with names.
    $names = moop_crosswalk_gene_names($organism, $show);
    foreach ($show as &$g) $g['name'] = $names[$g['hub'] . "\t" . $g['id']] ?? '';
    unset($g);
    return $show;
}

/**
 * Names of crosswalk genes in their gene set on this site: ["hub\tid" => name], name = the gene's
 * description without its naming tag, else its symbol. Genes outside this site (external hubs) and any
 * read failure simply get no name -- a hint without names is still right.
 */
function moop_crosswalk_gene_names(string $organism, array $genes): array {
    $hubs = moop_crosswalk_sources()[$organism]['hubs'] ?? [];
    $want = [];
    foreach ($genes as $g) {
        $h  = $hubs[$g['hub']] ?? [];
        $gs = (string) ($h['gene_set'] ?? '');
        if ($gs !== '' && empty($g['external'])) $want[(string) ($h['assembly'] ?? '') . "\t" . $gs][] = (string) $g['id'];
    }
    if (!$want) return [];
    require_once __DIR__ . '/functions_database.php';
    require_once __DIR__ . '/functions_display.php';
    $out = [];
    try {
        $db = getDbConnection(organism_db_path($organism));
        foreach ($want as $key => $ids) {
            [$asm, $gs] = explode("\t", $key, 2);
            $ids = array_slice(array_values(array_unique($ids)), 0, 50);
            $st  = $db->prepare('SELECT f.feature_uniquename, f.feature_name, f.feature_description FROM feature f
                                 JOIN gene_set s ON s.gene_set_id = f.gene_set_id JOIN genome g ON g.genome_id = s.genome_id
                                 WHERE s.gene_set_name = ? AND g.genome_accession = ?
                                   AND f.feature_uniquename IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute(array_merge([$gs, $asm], $ids));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $name = trim(moop_strip_naming_tag((string) $r['feature_description']));
                if ($name === '') $name = trim((string) $r['feature_name']);
                foreach ($hubs as $hub => $h) {
                    if ((string) ($h['gene_set'] ?? '') === $gs && (string) ($h['assembly'] ?? '') === $asm) $out[$hub . "\t" . $r['feature_uniquename']] = $name;
                }
            }
        }
    } catch (Throwable $e) {
        return $out;
    }
    return $out;
}

// ============================================================================
// IDs that name DIFFERENT sequences in different sources (2026-11-20). Schmidtea's `Contig…` ids come
// from two EST assemblies: "Contig1038" is one gene in the Newmark ESTs and another in the SE3
// microarray assembly (they agree on 0 genes for the same name). A name-only lookup gave a record
// both genes, and listed a record on the wrong gene's page. Which assembly a RECORD means follows
// from its paper: config 'crosswalk' -> organism -> 'ambiguous_ids' (config/site_config.php).
// The crosswalk itself is right -- every row carries its source; only the lookup by name was not.
// ============================================================================

/** The organism's ambiguous-id rule, or null: ['pattern', 'assemblies' => [name => [sources]], 'papers' => [pmid => name]]. */
function moop_crosswalk_ambiguous_rule(string $organism): ?array {
    $r = moop_crosswalk_sources()[$organism]['ambiguous_ids'] ?? null;
    if (!is_array($r) || empty($r['pattern']) || empty($r['assemblies']) || empty($r['papers'])) return null;
    return $r;
}

/**
 * The crosswalk sources a RECORD's accession may be looked up in: null = any (not an ambiguous id, or
 * a paper the rule does not place), else the sources of the assembly the record's paper used.
 */
function moop_crosswalk_record_sources(string $organism, string $accession, $pmid): ?array {
    $r = moop_crosswalk_ambiguous_rule($organism);
    if (!$r || !preg_match($r['pattern'], $accession)) return null;
    $asm = $r['papers'][(string) $pmid] ?? null;
    return $asm !== null ? array_values($r['assemblies'][$asm] ?? []) : null;
}

/** One record's key in the moop_crosswalk_record_* results: lower-cased accession, tab, pmid. */
function moop_crosswalk_record_key(string $accession, $pmid): string {
    return mb_strtolower($accession) . "\t" . (string) $pmid;
}

/**
 * moop_crosswalk_gene_links() for RECORDS ([['accession', 'pmid'], ...]): each looked up in its own
 * paper's sources when its id is ambiguous. Returns [record key => links] for records that reach a gene.
 */
function moop_crosswalk_record_gene_links(string $organism, array $rows): array {
    $groups = [];   // sources (json) => [accession => [keys]]
    foreach ($rows as $row) {
        $src = moop_crosswalk_record_sources($organism, (string) $row['accession'], $row['pmid'] ?? '');
        $groups[json_encode($src)][(string) $row['accession']][] = moop_crosswalk_record_key((string) $row['accession'], $row['pmid'] ?? '');
    }
    $out = [];
    foreach ($groups as $src => $accs) {
        $links = moop_crosswalk_gene_links($organism, array_map('strval', array_keys($accs)), json_decode($src, true));
        foreach ($accs as $acc => $keys) {
            $l = $links[mb_strtolower((string) $acc)] ?? null;
            if ($l) foreach ($keys as $k) $out[$k] = $l;
        }
    }
    return $out;
}

/** moop_crosswalk_genes() for RECORDS, as moop_crosswalk_record_gene_links(): [record key => [['ref_id', 'hub'], ...]]. */
function moop_crosswalk_record_genes(string $organism, array $rows): array {
    $groups = [];
    foreach ($rows as $row) {
        $src = moop_crosswalk_record_sources($organism, (string) $row['accession'], $row['pmid'] ?? '');
        $groups[json_encode($src)][(string) $row['accession']][] = moop_crosswalk_record_key((string) $row['accession'], $row['pmid'] ?? '');
    }
    $out = [];
    foreach ($groups as $src => $accs) {
        $genes = moop_crosswalk_genes($organism, array_map('strval', array_keys($accs)), json_decode($src, true));
        foreach ($accs as $acc => $keys) {
            $g = $genes[mb_strtolower((string) $acc)] ?? null;
            if ($g) foreach ($keys as $k) $out[$k] = $g;
        }
    }
    return $out;
}

/**
 * The other direction -- a gene's records. An accession reached from a gene THROUGH some crosswalk
 * sources ($reached; '*' = it is the gene's own or the typed id) must not bring the records of papers
 * that used another assembly. Returns those papers' pmids ([] = keep every record of $accession).
 */
function moop_crosswalk_excluded_papers(string $organism, string $accession, array $reached): array {
    $r = moop_crosswalk_ambiguous_rule($organism);
    if (!$r || in_array('*', $reached, true) || !preg_match($r['pattern'], $accession)) return [];
    $ok = [];
    foreach ($r['assemblies'] as $asm => $sources) if (array_intersect($reached, $sources)) $ok[$asm] = true;
    $out = [];
    foreach ($r['papers'] as $pmid => $asm) if (!isset($ok[$asm])) $out[] = (string) $pmid;
    return $out;
}

/**
 * For the gene -> records paths: [accession_lc => [pmids to exclude]] from crosswalk member rows
 * (moop_crosswalk_members) plus the ids that count as the gene's own ($own: never excluded).
 * Only accessions with something to exclude are returned.
 */
function moop_crosswalk_exclusions(string $organism, array $members, array $own = []): array {
    if (!moop_crosswalk_ambiguous_rule($organism)) return [];
    $reached = [];
    foreach ($own as $id) $reached[mb_strtolower((string) $id)]['*'] = true;
    foreach ($members as $m) $reached[mb_strtolower((string) $m['accession'])][(string) $m['source']] = true;
    $out = [];
    foreach ($reached as $acc => $src) {
        $x = moop_crosswalk_excluded_papers($organism, (string) $acc, array_keys($src));
        if ($x) $out[$acc] = $x;
    }
    return $out;
}

/**
 * Reverse lookup for a gene page: every accession mapped to any of $ref_ids (the gene and its
 * transcripts), [['accession', 'source', 'ref_id', 'hub'], ...] sorted by source then accession.
 * crosswalk/2 with $with_aliases (the default): each id's other names too, as rows with 'alias_of'
 * (the primary id) and 'kind' -- curated records, images and anatomy data cite `Contig1` or `dd_3_0_1`,
 * which a crosswalk/1 map held as plain rows. The ID Translator passes false: primary ids only.
 */
function moop_crosswalk_members(string $organism, array $ref_ids, bool $with_aliases = true): array {
    $db = moop_crosswalk_open($organism);
    $ids = array_values(array_unique(array_filter($ref_ids, 'strlen')));
    if (!$db || !$ids) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $db->prepare('SELECT DISTINCT accession, source, ref_id, hub FROM map WHERE ref_id IN ('
                           . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (moop_crosswalk_row_visible($organism, $r['hub'], $r['source'])) $out[] = $r;
    }
    if ($with_aliases && $out && ($names = moop_crosswalk_aliases_of($organism, array_column($out, 'accession')))) {
        $seen = [];
        foreach ($out as $r) $seen[$r['accession'] . "\t" . $r['source'] . "\t" . $r['ref_id'] . "\t" . $r['hub']] = true;
        foreach ($out as $r) {
            foreach ($names[$r['accession']] ?? [] as $a) {
                // An alias is filed under ITS OWN source: the same as the id's for a spelling (dd_35379 ->
                // dd_Smed_v4), another data set for a link (SMU15032517, an SMU protein built from it).
                $k = $a['alias'] . "\t" . $a['source'] . "\t" . $r['ref_id'] . "\t" . $r['hub'];
                if (isset($seen[$k])) continue;   // a group name over several ids of one gene: once
                $seen[$k] = true;
                $out[] = ['accession' => $a['alias'], 'source' => $a['source'], 'ref_id' => $r['ref_id'], 'hub' => $r['hub'],
                          'alias_of' => $r['accession'], 'alias_of_source' => $r['source'], 'kind' => $a['kind']];
            }
        }
    }
    usort($out, fn($a, $b) => [$a['source'], $a['accession']] <=> [$b['source'], $b['accession']]);
    return $out;
}

/**
 * The parent GENE ids of the given accessions that are transcripts in organism.sqlite.
 *
 * Why: a crosswalk may map a gene set through its TRANSCRIPTS (Nematostella NV2: 29,034 NV2t ids, no
 * NV2g ids), while data about that gene set -- pictures, curations -- can be filed under its GENE id
 * (the 87 EndoAtlas in situs are on NV2g ids). Without this step, the RefSeq gene page reached
 * NV2t017667001.1 but never its gene NV2g017667000.1, and showed no picture (2026-11-18).
 * Accessions that are not transcripts here (other sources' ids, genes) add nothing.
 */
function moop_crosswalk_parent_genes(string $organism, array $accessions): array {
    $ids = array_values(array_unique(array_filter($accessions, 'strlen')));
    $f = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/'
       . preg_replace('/[^A-Za-z0-9_.-]/', '', $organism) . '/organism.sqlite';
    if (!$ids || !is_file($f)) return [];
    $out = [];
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $db->prepare("SELECT DISTINCT p.feature_uniquename FROM feature c JOIN feature p ON p.feature_id = c.parent_feature_id
                                 WHERE p.feature_type = 'gene' AND c.feature_uniquename IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $out[$g] = true;
        }
    } catch (PDOException $e) {
        return [];   // organism.sqlite unreadable: the transcript ids are still looked up as they are
    }
    return array_keys($out);
}

/**
 * The transcripts of the given accessions that are GENES in organism.sqlite: [gene id as given =>
 * [transcript ids]]. The reverse of moop_crosswalk_parent_genes(), for a crosswalk that maps a gene
 * set by its transcripts while a record names the gene. Accessions that are not genes add nothing.
 */
function moop_crosswalk_child_transcripts(string $organism, array $accessions): array {
    $ids = array_values(array_unique(array_filter(array_map('strval', $accessions), 'strlen')));
    $f = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/'
       . preg_replace('/[^A-Za-z0-9_.-]/', '', $organism) . '/organism.sqlite';
    if (!$ids || !is_file($f)) return [];
    $out = [];
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $db->prepare("SELECT p.feature_uniquename, c.feature_uniquename FROM feature p JOIN feature c ON c.parent_feature_id = p.feature_id
                                 WHERE +p.feature_type = 'gene' AND p.feature_uniquename IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$g, $t]) $out[$g][] = $t;
        }
    } catch (PDOException $e) {
        return [];
    }
    return $out;
}
// The unary + above keeps SQLite off feature_type_idx: without it the planner walked EVERY gene by
// type (0.08 s for 3 ids on Schmidtea) instead of seeking the few named ones (0.00 s).

/** The sources in this organism's crosswalk file, with the configured name: [source => label], config order first. */
/**
 * Every source name in the crosswalk's map, for ANY viewer (callers filter by visibility), or null
 * without a crosswalk. `SELECT DISTINCT source` reads all ~3.7M rows (~0.5 s, no index on source),
 * and it ran on every Smed gene page and twice per Rosetta Stone load; the list changes only when
 * the file is rebuilt, so it is kept in the cache directory keyed on the file's date (2026-11-20).
 *
 * @return list<string>|null
 */
function moop_crosswalk_sources_present(string $organism): ?array {
    static $memo = [];
    if (array_key_exists($organism, $memo)) return $memo[$organism];
    $file = moop_crosswalk_file($organism);
    $db   = moop_crosswalk_open($organism);
    if (!$db || !is_file($file)) return $memo[$organism] = null;
    require_once __DIR__ . '/cache_paths.php';
    require_once __DIR__ . '/functions_json.php';
    $cache_file = moop_cache_root() . '/crosswalk_sources.json';
    $stamp      = filemtime($file) . '|2';   // |2: alias-only sources counted too (2026-12-08)
    $cached     = is_file($cache_file) ? loadJsonFile($cache_file, []) : [];
    if (($cached[$organism]['stamp'] ?? null) === $stamp && is_array($cached[$organism]['sources'] ?? null)) {
        return $memo[$organism] = array_values(array_map('strval', $cached[$organism]['sources']));
    }
    $all = array_map('strval', $db->query('SELECT DISTINCT source FROM map')->fetchAll(PDO::FETCH_COLUMN));
    // crosswalk/2: a source can exist only in `alias` (SMU proteins: no sequence of their own to map).
    if (moop_crosswalk_has_aliases($organism)) {
        $all = array_values(array_unique(array_merge($all, array_map('strval', $db->query('SELECT DISTINCT source FROM alias')->fetchAll(PDO::FETCH_COLUMN)))));
    }
    // A cache we cannot write is a performance problem, never a correctness one.
    $cached[$organism] = ['stamp' => $stamp, 'sources' => $all];
    if (moop_ensure_cache_dir(dirname($cache_file))) {
        @file_put_contents($cache_file, json_encode($cached, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $memo[$organism] = $all;
}

function moop_crosswalk_source_list(string $organism): array {
    $all = moop_crosswalk_sources_present($organism);
    if ($all === null) return [];
    $conf = moop_crosswalk_sources()[$organism]['sources'] ?? [];
    // A private gene set's name is not even offered as a choice.
    $have = array_values(array_filter($all,
                         fn($s) => moop_crosswalk_entry_visible($organism, (array) ($conf[$s] ?? []))));
    $out = [];
    foreach ($conf as $name => $c) if (in_array($name, $have, true)) $out[$name] = (string) ($c['label'] ?? $name);
    $rest = array_diff($have, array_keys($out));
    sort($rest, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($rest as $name) $out[$name] = $name;
    return $out;
}

/**
 * The source list in its configured groups ('source_groups', in that order; a source with no or an
 * unknown group goes under "Other", last): [['key', 'label', 'sources' => [name => label]], ...].
 * Empty groups are left out.
 */
function moop_crosswalk_source_groups(string $organism): array {
    $cfg    = moop_crosswalk_sources()[$organism] ?? [];
    $labels = array_map('strval', (array) ($cfg['source_groups'] ?? []));
    $out = [];
    foreach ($labels as $k => $l) $out[$k] = ['key' => (string) $k, 'label' => $l, 'sources' => []];
    $out['_other'] = ['key' => '_other', 'label' => 'Other', 'sources' => []];
    foreach (moop_crosswalk_source_list($organism) as $name => $label) {
        $g = (string) ($cfg['sources'][$name]['group'] ?? '');
        $out[isset($out[$g]) && $g !== '_other' ? $g : '_other']['sources'][$name] = $label;
    }
    return array_values(array_filter($out, fn($g) => $g['sources']));
}

/**
 * Where an id from a source opens: a MOOP gene page when the source's gene set is loaded here AND
 * the viewer may see it (moop_crosswalk_entry_visible -- the same check every crosswalk read uses),
 * else the source's outside 'url' ({id} replaced), else ''. Returns ['url', 'external'].
 * The reads already drop a private source's ids; this check is the second wall, not the only one.
 */
function moop_crosswalk_id_link(string $organism, string $source, string $id): array {
    $c = moop_crosswalk_sources()[$organism]['sources'][$source] ?? [];
    if (!empty($c['gene_set'])) {
        if (moop_crosswalk_entry_visible($organism, (array) $c)) return ['url' => moop_url('tools/parent.php') . '?' . http_build_query(['organism' => $organism, 'uniquename' => $id,
                         'assembly' => (string) ($c['assembly'] ?? ''), 'gene_set' => (string) $c['gene_set']]), 'external' => false];
        return ['url' => '', 'external' => false];
    }
    if (!empty($c['url']) && preg_match('#^https://#', (string) $c['url'])) {
        return ['url' => str_replace('{id}', rawurlencode($id), (string) $c['url']), 'external' => true];
    }
    return ['url' => '', 'external' => false];
}

/**
 * The translation tool: each typed id -> its reference gene(s) -> the ids of the same gene in the
 * $into sources. One row per (typed id, its source, reference gene, mapped id); with no $into, one
 * row per (typed id, source, reference gene). Every reference gene also carries its own transcripts
 * (the hub's 'transcripts' source), the 'always_show' sources' ids, and its description from the
 * organism database. Read-only. Returns ['rows', 'not_found' => [typed ids], 'capped' => bool].
 */
function moop_crosswalk_translate(string $organism, array $typed, array $into, int $max_rows = 5000): array {
    $res = moop_crosswalk_translate_rows($organism, $typed, $into, $max_rows);
    // Each row also carries 'zfin': the ZFIN disagreements on its pairs ([] = none; see below).
    $flags = moop_crosswalk_zfin_flags($organism, $res['rows']);
    foreach ($res['rows'] as $i => &$r) $r['zfin'] = $flags[$i] ?? [];
    unset($r);
    return $res;
}

/**
 * ZFIN disagreements on translator rows (crosswalk table `zfin_mismatch`, Danio only so far; compute
 * 2026-12-11). A row is a pair -- an id of one source, mapped to a reference gene -- where the two
 * sources link their genes to DIFFERENT ZFIN records (ZDB-GENE ids): ZFIN keeps the id when it
 * renames a gene, so a different id means a merged record or a different gene, never just a newer
 * name. The page and downloads say so without guessing which source is right (that call is parked).
 *
 * @return array<int, list<array{id: string, gene: string, name: string, zdb: string, ref_id: string, hub_name: string, hub_zdb: list<string>}>>
 */
function moop_crosswalk_zfin_flags(string $organism, array $rows): array {
    $by = $rows ? moop_crosswalk_zfin_index($organism) : [];
    if (!$by) return [];
    $out = [];
    foreach ($rows as $i => $r) {
        $hit = [];
        foreach ([[$r['query'], $r['query_source']], [$r['mapped']['id'] ?? '', (string) ($r['mapped_source'] ?? '')]] as [$acc, $src]) {
            foreach ($by[$acc . "\t" . $src . "\t" . $r['ref_id'] . "\t" . $r['hub']] ?? [] as $m) {
                // One line per gene pair: two transcripts of the same gene say the same thing.
                $hit[$m['gene'] . "\t" . $m['zdb'] . "\t" . implode(',', $m['hub_zdb'])] = $m;
            }
        }
        if ($hit) $out[$i] = array_values($hit);
    }
    return $out;
}

/**
 * The organism's zfin_mismatch rows, keyed "accession \t source \t ref_id \t hub" (a crosswalk pair) =>
 * list of ['id', 'gene', 'name', 'zdb', 'ref_id', 'hub_name', 'hub_zdb' => list]. [] = no ZFIN check.
 */
function moop_crosswalk_zfin_index(string $organism): array {
    static $memo = [];
    if (array_key_exists($organism, $memo)) return $memo[$organism];
    $by = [];
    if (moop_crosswalk_has_zfin_check($organism) && ($db = moop_crosswalk_open($organism))) {
        try {
            foreach ($db->query('SELECT accession, source, ref_id, hub, ensembl_gene, name_this_source, zfin_this_source, name_hub, zfin_hub FROM zfin_mismatch') as $m) {
                $by[$m['accession'] . "\t" . $m['source'] . "\t" . $m['ref_id'] . "\t" . $m['hub']][] = [
                    'id' => (string) $m['accession'], 'gene' => (string) $m['ensembl_gene'],
                    'name' => (string) $m['name_this_source'], 'zdb' => (string) $m['zfin_this_source'],
                    'ref_id' => (string) $m['ref_id'], 'hub_name' => (string) $m['name_hub'],
                    'hub_zdb' => array_values(array_filter(array_map('trim', explode(',', (string) $m['zfin_hub'])), 'strlen')),
                ];
            }
        } catch (PDOException $e) {
            $by = [];   // an older crosswalk: nothing to flag
        }
    }
    return $memo[$organism] = $by;
}

/**
 * The ZFIN disagreements among a gene's crosswalk pairs (moop_crosswalk_members() rows) -- the gene
 * page's Rosetta Stone block. One entry per gene pair, however many transcripts repeat it.
 */
function moop_crosswalk_zfin_for_members(string $organism, array $members): array {
    $by = moop_crosswalk_zfin_index($organism);
    if (!$by) return [];
    $out = [];
    foreach ($members as $m) {
        foreach ($by[$m['accession'] . "\t" . $m['source'] . "\t" . $m['ref_id'] . "\t" . $m['hub']] ?? [] as $z) {
            $out[$z['ref_id'] . "\t" . $z['gene'] . "\t" . $z['zdb'] . "\t" . implode(',', $z['hub_zdb'])] = $z;
        }
    }
    return array_values($out);
}

/** Does this organism's crosswalk carry the ZFIN check (table zfin_mismatch)? */
function moop_crosswalk_has_zfin_check(string $organism): bool {
    static $memo = [];
    if (!array_key_exists($organism, $memo)) {
        $db = moop_crosswalk_open($organism);
        try {
            $memo[$organism] = $db && (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'zfin_mismatch'")->fetchColumn();
        } catch (PDOException $e) {
            $memo[$organism] = false;
        }
    }
    return $memo[$organism];
}

/** One ZFIN disagreement as HTML, both ZFIN records linked (ID Translator rows, gene page Rosetta Stone block). */
function moop_crosswalk_zfin_html(array $m): string {
    $rec = fn(string $name, string $zdb) => ($name !== '' ? htmlspecialchars($name) . ' ' : '')
        . '(<a href="https://zfin.org/' . rawurlencode($zdb) . '" target="_blank" rel="noopener">' . htmlspecialchars($zdb) . '</a>)';
    return t_markup('ZFIN does not match: %s is linked to ZFIN gene %s, but %s is linked to a different ZFIN gene, %s. Check ZFIN before treating them as the same gene.',
                    htmlspecialchars($m['gene']), $rec($m['name'], $m['zdb']), htmlspecialchars($m['ref_id']),
                    implode(' / ', array_map(fn($z) => $rec($m['hub_name'], $z), $m['hub_zdb'])));
}

/** One ZFIN disagreement as a plain sentence (downloads, API). The page builds the same sentence with links. */
function moop_crosswalk_zfin_sentence(array $m): string {
    $rec = fn(string $name, string $zdb) => $name !== '' ? "$name ($zdb)" : $zdb;
    $hub = implode(' / ', array_map(fn($z) => $rec($m['hub_name'], $z), $m['hub_zdb']));
    return t_plain('ZFIN does not match: %s is linked to ZFIN gene %s, but %s is linked to a different ZFIN gene, %s. Check ZFIN before treating them as the same gene.',
                   $m['gene'], $rec($m['name'], $m['zdb']), $m['ref_id'], $hub);
}

/** The translator's rows before the ZFIN check (moop_crosswalk_translate() adds it). */
function moop_crosswalk_translate_rows(string $organism, array $typed, array $into, int $max_rows = 5000): array {
    $res = ['rows' => [], 'not_found' => [], 'capped' => false, 'aliases' => []];
    $db  = moop_crosswalk_open($organism);
    if (!$db) return $res;
    $typed = array_values(array_unique(array_filter(array_map('trim', $typed), 'strlen')));
    $cfg   = moop_crosswalk_sources()[$organism];
    $hubs  = $cfg['hubs'];
    $always = array_values(array_filter((array) ($cfg['always_show'] ?? []), 'is_string'));
    $into  = array_values(array_unique(array_filter($into, 'is_string')));

    // 1. The typed ids, as stored (their source), and the reference genes they reach. crosswalk/2: a
    //    typed name may also be an ALIAS -- then each id it names is looked up (a group: each member).
    $typed_lc = array_map('mb_strtolower', $typed);
    $alias    = moop_crosswalk_alias_lookup($organism, $typed_lc);
    $want     = $typed_lc;
    foreach ($alias as $rows) foreach ($rows as $a) $want[] = mb_strtolower($a['accession']);
    $found = moop_crosswalk_map_rows($organism, $want);
    // Gene hubs (with a 'transcripts' source: h1, h2) are the reference genes. Another hub
    // (smed_20140614) is used only for an id that reaches no gene hub -- that is why it is a hub;
    // otherwise it would repeat what the always_show column already says. Decided per stored id, so
    // one member of a locus that reaches only SMED3 is not dropped because another reaches a gene.
    $is_gene_hub = fn(string $hub) => !empty($hubs[$hub]['transcripts']);
    foreach ($found as $lc => $rows) {
        $genes = array_values(array_filter($rows, fn($r) => $is_gene_hub($r['hub'])));
        if ($genes) $found[$lc] = $genes;
    }
    $query = [];   // typed lc => [[accession, source, ref_id, hub, via], ...]; via = null or the alias row
    foreach ($typed_lc as $lc) {
        foreach ($found[$lc] ?? [] as $r) $query[$lc][] = $r + ['via' => null];
        foreach ($alias[$lc] ?? [] as $a) foreach ($found[mb_strtolower($a['accession'])] ?? [] as $r) $query[$lc][] = $r + ['via' => $a];
    }
    foreach ($typed as $t) if (!isset($query[mb_strtolower($t)])) $res['not_found'][] = $t;
    // What each alias stood for, for the page's note: [typed => [['alias', 'source', 'kind', 'ids', 'genes' => [hub => n]], ...]].
    foreach ($typed as $t) {
        $by = [];
        foreach ($alias[mb_strtolower($t)] ?? [] as $a) {
            $k = $a['source'] . "\t" . $a['alias'];
            $by[$k] = ($by[$k] ?? ['alias' => $a['alias'], 'source' => $a['source'], 'kind' => $a['kind'], 'ids' => [], 'genes' => []]);
            $by[$k]['ids'][] = $a['accession'];
        }
        foreach ($query[mb_strtolower($t)] ?? [] as $q) {
            if ($q['via'] === null) continue;
            $k = $q['via']['source'] . "\t" . $q['via']['alias'];
            if (isset($by[$k])) $by[$k]['genes'][$q['hub']][$q['ref_id']] = true;
        }
        foreach ($by as &$b) { $b['ids'] = array_values(array_unique($b['ids'])); $b['genes'] = array_map('count', $b['genes']); }
        unset($b);
        if ($by) $res['aliases'][$t] = array_values($by);
    }
    if (!$query) return $res;

    // 2. Everything else mapped to those reference genes.
    $refs = [];
    foreach ($query as $rows) foreach ($rows as $r) $refs[$r['ref_id']] = true;
    $members = [];   // ref_id \t hub => source => [accessions]
    $prim = moop_crosswalk_members($organism, array_keys($refs), false);
    foreach ($prim as $m) $members[$m['ref_id'] . "\t" . $m['hub']][$m['source']][] = $m['accession'];
    // A ticked source whose ids are only LINKS to other sources' ids (crosswalk/2 aliases in another
    // source: SMU proteins, built from Dresden v4 transcripts) has no map rows; its ids come from the
    // alias table. Spellings within one source stay out: the "to" side shows each id once, as stored.
    if ($into && $prim && moop_crosswalk_has_aliases($organism)) {
        $names = moop_crosswalk_aliases_of($organism, array_values(array_unique(array_column($prim, 'accession'))));
        foreach ($prim as $m) foreach ($names[$m['accession']] ?? [] as $a) {
            if ($a['source'] === $m['source'] || !in_array($a['source'], $into, true)) continue;
            $key = $m['ref_id'] . "\t" . $m['hub'];
            if (!in_array($a['alias'], $members[$key][$a['source']] ?? [], true)) $members[$key][$a['source']][] = $a['alias'];
        }
    }

    // 3. Descriptions of the reference genes that are features here.
    $desc = [];
    $orgdb = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/' . $organism . '/organism.sqlite';
    if (is_file($orgdb)) {
        try {
            $o = new PDO('sqlite:' . $orgdb, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            foreach (array_chunk(array_keys($refs), 500) as $chunk) {
                $st = $o->prepare('SELECT feature_uniquename, feature_description FROM feature WHERE feature_uniquename IN ('
                                  . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $st->execute($chunk);
                // A "description" with no space is an id copied in by the loader
                // (h1SMcG0008802 -> "h1SMcT0008802.2"), not a description.
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (preg_match('/\S\s+\S/', (string) $r['feature_description'])) $desc[$r['feature_uniquename']] = trim((string) $r['feature_description']);
            }
        } catch (PDOException $e) { /* descriptions are a nicety: the table still works without them */ }
    }

    $link = fn(string $source, string $id) => ['id' => $id] + moop_crosswalk_id_link($organism, $source, $id);
    foreach ($typed as $t) {
        foreach ($query[mb_strtolower($t)] ?? [] as $q) {
            $key  = $q['ref_id'] . "\t" . $q['hub'];
            $ts_src = (string) ($hubs[$q['hub']]['transcripts'] ?? '');
            $base = [
                'query' => $q['accession'], 'query_source' => $q['source'], 'query_link' => $link($q['source'], $q['accession']),
                // What was typed, and how it led here ('' = it is the stored id; 'synonym' / 'group' = an alias).
                'typed' => $t, 'typed_as' => $q['via']['kind'] ?? '',
                // The typed alias's own source: another data set when it only LINKS to the stored id
                // (SMU unigenes -> Dresden v4), the same source when it is another name for it.
                'typed_source' => (string) ($q['via']['source'] ?? $q['source']),
                'ref_id' => $q['ref_id'], 'hub' => $q['hub'], 'ref_link' => $link($q['hub'], $q['ref_id']),
                'transcripts' => $ts_src !== '' ? array_map(fn($a) => $link($ts_src, $a), $members[$key][$ts_src] ?? []) : [],
                'always' => [],
                'description' => $desc[$q['ref_id']] ?? '',
            ];
            foreach ($always as $s) $base['always'][$s] = array_map(fn($a) => $link($s, $a), $members[$key][$s] ?? []);
            // No ticked source, or a gene that has none of them: one row with the "to" side empty.
            // Without the second case an id on such a gene vanished from table and file alike
            // (82 of 38,633 dd_Smed_v4 ids into dd_Smes_v2 + h2, 2026-12-08).
            $has_to = false;
            foreach ($into as $s) if (!empty($members[$key][$s])) { $has_to = true; break; }
            if (!$has_to) { $res['rows'][] = $base + ['mapped_source' => '', 'mapped' => null]; }
            foreach ($into as $s) {
                foreach ($members[$key][$s] ?? [] as $a) {
                    if (count($res['rows']) >= $max_rows) { $res['capped'] = true; return $res; }
                    $row = $base + ['mapped_source' => $s, 'mapped' => $link($s, $a)];
                    $res['rows'][] = $row;
                }
            }
            if (count($res['rows']) >= $max_rows) { $res['capped'] = true; return $res; }
        }
    }
    return $res;
}

/**
 * The organisms with a crosswalk this visitor may see -- the ID Translator's organism list, shared by
 * the page (tools/crosswalk.php) and its whole-list download (tools/crosswalk_bulk.php).
 */
function moop_crosswalk_visible_organisms(): array {
    $out = [];
    foreach (array_keys(moop_crosswalk_sources()) as $o) {
        if (is_file(moop_crosswalk_file($o)) && (moop_session_is_admin() || is_public_organism($o) || has_access('COLLABORATOR', $o))) $out[] = $o;
    }
    return $out;
}

/**
 * A moop_crosswalk_translate() result as TSV -- the ONE writer for both the ID Translator's download
 * and the gene page's "Same gene in this species" download, so they never read differently:
 *
 *   organism, from_source, from_assembly, from_gene_set, from_id,
 *   reference_assembly, reference_gene_set, reference_gene, reference_transcripts,
 *   <each always-shown source>, description, to_source, to_assembly, to_gene_set, to_id
 *
 * from = the id asked about (typed into the tool, or the gene page's gene); to = the same gene in
 * another source. A source's assembly + gene set are filled only when it is a gene set on this site
 * (arrays, ESTs, old transcriptomes have none); the source code always says where an id comes from.
 * Several ids in one cell are space-separated, as on screen. No to_ columns when nothing was mapped.
 * zfin_disagrees (after description; only for a crosswalk with the zfin_mismatch table, i.e. Danio):
 * the ZFIN warning in words, '' when the two sources agree.
 * crosswalk/2 adds typed_id + typed_id_kind after from_id: what was typed, and '' (it is the stored id),
 * 'synonym' or 'group' (an alias; from_id is then the id it names -- a group gives one row per member).
 *
 * $opt (the ID Translator's downloads, 2026-12-08):
 *   'not_found' => [typed id => moop_crosswalk_unlinked() row or null]: adds no_gene_reason, and one
 *                  row per such id (gene columns empty), so the file accounts for every id asked about.
 *   'header'    => false: rows only (the bulk download writes the header once, then batch after batch).
 */
function moop_crosswalk_pairs_tsv_head(bool $with_mapped): array {
    return array_merge(['your_id', 'from_source'], $with_mapped ? ['to_source', 'to_id'] : [], ['mapped_through', 'description', 'note']);
}

/**
 * The ID Translator's DOWNLOAD (page, whole-list download, gene page; 2026-12-08, Sofia): one row per
 * PAIR of ids -- what you typed and an id of the same gene in a source you ticked -- with the reference
 * genes that join them last. The API keeps the full columns (moop_crosswalk_translate_tsv below).
 *
 *   your_id         what was typed (a locus or contig name stays as typed; the note names the member)
 *   from_source     its source
 *   to_source/to_id an id of the same gene in a ticked source (columns left out when nothing was ticked)
 *   mapped_through  every reference gene both ids map to (S3: h1 and/or h2 -- the ids say which), so one
 *                   pair is one row however many haplotypes join it; nothing ticked: the id's own genes
 *   description     MOOP's description of the first of those genes
 *   note            plain words: another name for the id, a member of a locus, no id in the ticked sources, or
 *                   why the id reaches no gene. Never a blank that could be read as "none exists".
 * $opt as for moop_crosswalk_translate_tsv ('not_found', 'header').
 */
function moop_crosswalk_pairs_tsv(string $organism, array $result, bool $with_mapped, array $opt = []): string {
    $cell = fn($s) => str_replace(["\t", "\r", "\n"], ' ', (string) $s);
    $pairs = [];   // key => row being built, in first-seen order
    foreach ($result['rows'] as $r) {
        $typed = (string) ($r['typed'] ?? $r['query']);
        $to    = $with_mapped ? (string) ($r['mapped']['id'] ?? '') : '';
        $as = (string) ($r['typed_as'] ?? '');
        // A locus/contig name (alias 'group') is one id to the reader: its members' matches merge into one
        // row per target id, and the note names the members it came through.
        $k = $typed . "\0" . ($as === 'group' ? '' : $r['query']) . "\0" . ($with_mapped ? $r['mapped_source'] . "\0" . $to : '');
        if (!isset($pairs[$k])) {
            $pairs[$k] = ['typed' => $typed, 'src' => (string) ($r['typed_source'] ?? $r['query_source']), 'stored_src' => $r['query_source'], 'to_src' => $with_mapped ? (string) $r['mapped_source'] : '',
                          'to' => $to, 'genes' => [], 'desc' => '', 'as' => $as, 'stored' => [], 'none' => $with_mapped && $to === ''];
        }
        $pairs[$k]['genes'][$r['ref_id']] = true;
        $pairs[$k]['stored'][$r['query']] = true;
        if ($pairs[$k]['desc'] === '' && $r['description'] !== '') $pairs[$k]['desc'] = $r['description'];
        foreach ($r['zfin'] ?? [] as $z) $pairs[$k]['zfin'][moop_crosswalk_zfin_sentence($z)] = true;
    }
    // "None of the chosen sources" only when the id found NO match at all: a gene without one (say its
    // h1 copy) is no news when the same id matches through another gene (its h2 copy) -- the pairs are
    // collected through every reference gene.
    $matched = [];
    foreach ($pairs as $p) if (!$p['none']) $matched[$p['typed'] . "\0" . ($p['as'] === 'group' ? '' : implode(' ', array_keys($p['stored'])))] = true;
    $pairs = array_filter($pairs, fn($p) => !$p['none']
        || !isset($matched[$p['typed'] . "\0" . ($p['as'] === 'group' ? '' : implode(' ', array_keys($p['stored'])))]));
    $out = ($opt['header'] ?? true) ? implode("\t", moop_crosswalk_pairs_tsv_head($with_mapped)) . "\n" : '';
    foreach ($pairs as $p) {
        $stored = implode(', ', array_keys($p['stored']));
        $linked = $p['as'] !== '' && $p['src'] !== $p['stored_src'];
        $note = $linked ? t_plain('%s is linked to %s (%s).', $p['typed'], $stored, $p['stored_src'])
              : ($p['as'] === 'synonym' ? t_plain('= %s (another name for the same ID).', $stored)
              : ($p['as'] === 'group' ? t_plain('%s stands for several IDs; this match is through %s.', $p['typed'], $stored) : ''));
        if ($p['none']) $note = trim($note . ' ' . t_plain('None of the chosen sources has an ID on these genes.'));
        if (!empty($p['zfin'])) $note = trim($note . ' ' . implode(' ', array_keys($p['zfin'])));
        $row = array_merge([$p['typed'], $p['src']], $with_mapped ? [$p['to_src'], $p['to']] : [],
                           [implode(' ', array_keys($p['genes'])), $p['desc'], $note]);
        $out .= implode("\t", array_map($cell, $row)) . "\n";
    }
    // The ids that reach no gene: one row each, the reason in the note.
    foreach ((array) ($opt['not_found'] ?? []) as $id => $u) {
        $row = array_merge([(string) $id, (string) ($u['source'] ?? '')], $with_mapped ? ['', ''] : [],
                           ['', '', ($u === null ? t_plain('Not found:') : t_plain('No gene:')) . ' ' . moop_crosswalk_unlinked_reason($u)]);
        $out .= implode("\t", array_map($cell, $row)) . "\n";
    }
    return $out;
}

function moop_crosswalk_translate_tsv(string $organism, array $result, array $always, bool $with_mapped, array $opt = []): string {
    $cfg  = moop_crosswalk_sources()[$organism]['sources'] ?? [];
    $site = fn(string $src) => !empty($cfg[$src]['gene_set']) ? [(string) ($cfg[$src]['assembly'] ?? ''), (string) $cfg[$src]['gene_set']] : ['', ''];
    $cell = fn($s) => str_replace(["\t", "\r", "\n"], ' ', (string) $s);
    $ids  = fn(array $links) => implode(' ', array_column($links, 'id'));
    $why    = array_key_exists('not_found', $opt);
    $v2   = moop_crosswalk_has_aliases($organism);
    $zfin = moop_crosswalk_has_zfin_check($organism);
    $head = array_merge(['organism', 'from_source', 'from_assembly', 'from_gene_set', 'from_id'],
                        $v2 ? ['typed_id', 'typed_id_kind'] : [],
                        ['reference_assembly', 'reference_gene_set', 'reference_gene', 'reference_transcripts'],
                        $always, ['description'], $zfin ? ['zfin_disagrees'] : [],
                        $with_mapped ? ['to_source', 'to_assembly', 'to_gene_set', 'to_id'] : [],
                        $why ? ['no_gene_reason'] : []);
    $out = ($opt['header'] ?? true) ? implode("\t", array_map($cell, $head)) . "\n" : '';
    foreach ($result['rows'] as $r) {
        $row = array_merge([$organism, $r['query_source']], $site($r['query_source']), [$r['query']],
                           $v2 ? [$r['typed'] ?? $r['query'], $r['typed_as'] ?? ''] : [],
                           $site($r['hub']), [$r['ref_id'], $ids($r['transcripts'])]);
        foreach ($always as $s) $row[] = $ids($r['always'][$s] ?? []);
        $row[] = $r['description'];
        if ($zfin) $row[] = implode(' ', array_unique(array_map('moop_crosswalk_zfin_sentence', $r['zfin'] ?? [])));
        if ($with_mapped) $row = array_merge($row, [$r['mapped_source']], $site((string) $r['mapped_source']), [$r['mapped']['id'] ?? '']);
        if ($why) $row[] = '';
        $out .= implode("\t", array_map($cell, $row)) . "\n";
    }
    // The ids that reach no gene: their own row each, with the reason (and where they aligned).
    if ($why) {
        $width = count($head);
        foreach ((array) $opt['not_found'] as $id => $u) {
            $row = array_fill(0, $width, '');
            $row[0] = $organism; $row[1] = (string) ($u['source'] ?? ''); $row[4] = (string) (isset($u['alias_kind']) ? $u['via'] : $id);
            if ($v2) { $row[5] = (string) $id; $row[6] = (string) ($u['alias_kind'] ?? ''); }
            $row[$width - 1] = moop_crosswalk_unlinked_reason($u);
            $out .= implode("\t", array_map($cell, $row)) . "\n";
        }
    }
    return $out;
}
