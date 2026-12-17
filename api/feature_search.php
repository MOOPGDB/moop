<?php
/**
 * Feature ID Search
 *
 * Exact-match search on feature_uniquename across all SQLite databases
 * the current user has access to.  Databases are queried in batches of
 * 10 using SQLite ATTACH so each batch is a single round-trip.
 *
 * GET parameters:
 *   q  - exact feature uniquename to search for (required)
 *
 * Returns JSON: { results: [{uniquename, type, organism, assembly, gene_set, url}] }
 *           or: { error: "message" }
 */

include_once __DIR__ . '/../tools/tool_init.php';
include_once __DIR__ . '/../lib/extract_search_helpers.php';

// Required outright rather than relied on transitively: the hit resolution below calls
// moop_annotation_levels() and moop_hierarchy_nearest_of_type(), and an undefined function
// is a fatal Error. database_queries.php itself require_once's parent_functions.php (for
// MOOP_HIERARCHY_MAX_DEPTH and the walker), so this one line brings in both. Same reasoning
// as lib/moopmart_functions.php:20.
require_once __DIR__ . '/../lib/database_queries.php';

header('Content-Type: application/json');

$q = moop_clean_typed_text($_GET['q'] ?? '');   // invisible pasted characters (lib/functions_validation.php)
if ($q === '') {
    echo json_encode(['error' => 'Query required']);
    exit;
}

$config        = ConfigManager::getInstance();
$site          = $config->getString('site', 'moop');
$organism_data = $config->getPath('organism_data');

// Flat list of every source the current user can access
$accessible = flattenSourcesList(getAccessibleGeneSets());

if (empty($accessible)) {
    echo json_encode(['results' => []]);
    exit;
}

// Deduplicate by SQLite path; collect accessible gene_set_ids per organism db
$db_map = [];
foreach ($accessible as $src) {
    $path = "$organism_data/{$src['organism']}/organism.sqlite";
    if (!file_exists($path)) continue;
    if (!isset($db_map[$path])) {
        $db_map[$path] = ['organism' => $src['organism'], 'path' => $path, 'gene_set_ids' => []];
    }
    if (!empty($src['gene_set_id'])) {
        $db_map[$path]['gene_set_ids'][] = (int)$src['gene_set_id'];
    }
}

$db_entries    = array_values($db_map);
$batches       = array_chunk($db_entries, 10);
// No feature-type filter (2026-11-13): this is an exact-ID lookup, so ANY feature with that id is
// the right hit, and moop_resolve_feature_search_hits() lifts it to its gene. It used to allow only
// gene/mRNA/protein/polypeptide, written before gene sets that call their transcripts 'transcript'
// (6 organisms, 307,926 features, e.g. smed_20140614's SMED30004304) and with CDS left out --
// all invisible here, while the box's help promised "a gene, transcript, CDS or protein".

/**
 * Run the cross-organism ID lookup for one needle, in one match mode.
 *
 * $mode is 'exact' (feature_uniquename = ?) or 'version' (GLOB 'needle.*', i.e. the same
 * ID carrying any version suffix).
 *
 * ⚠️ GLOB, deliberately, NOT LIKE. Both express "starts with"; only GLOB keeps the index.
 * SQLite's LIKE is case-insensitive by default, so it cannot use the BINARY-collated
 * feature_uniquename_idx and degrades to a full covering-index SCAN. Measured on
 * Nematostella:
 *     = 'NV2t021704001.1'      SEARCH ... (feature_uniquename=?)      0.00s
 *     GLOB 'NV2t021704001.*'   SEARCH ... (uniquename>? AND <?)       0.00s
 *     LIKE 'NV2t021704001.%'   SCAN  ...                              0.01s
 * That gap is small for one database and is the whole cost model for this endpoint, which
 * UNION ALLs across EVERY accessible database: a seek stays a seek 85 times over, a scan
 * becomes 85 full index scans. Do not "simplify" this to LIKE.
 */
function moop_feature_id_lookup(array $batches, string $needle, string $mode, string $site): array {
    $results = [];

    foreach ($batches as $batch) {
    try {
        // In-memory coordinator DB for batched cross-organism ATTACH — still routed
        // through the one door so it gets strict error mode consistently.
        $pdo = getDbConnection(':memory:');

        $parts  = [];
        $params = [];

        // Every branch binds a single placeholder, so the parameter list is identical.
        // 'nocase' cannot use the BINARY index (see above) -- it scans; it is the LAST rung.
        $match_sql = ['version' => 'GLOB ?', 'nocase' => '= ? COLLATE NOCASE'][$mode] ?? '= ?';
        $match_val = ($mode === 'version') ? $needle . '.*' : $needle;

        foreach ($batch as $i => $entry) {
            $alias = "db$i";
            // Attach READ-ONLY via a file: URI so the attached organism DB opens O_RDONLY
            // (no O_RDWR write-open → no SELinux { write } denial once organisms/ is
            // read-only). Enabled by the URI flag on the :memory: coordinator (see
            // getDbConnection). Organism paths are controlled (no spaces/URI-special chars).
            $ro_uri = 'file:' . $entry['path'] . '?mode=ro';
            $pdo->exec('ATTACH DATABASE ' . $pdo->quote($ro_uri) . " AS $alias");

            $gs_ids   = implode(',', array_map('intval', $entry['gene_set_ids'] ?: [0]));

            $parts[] =
                "SELECT ? AS organism,
                        f.feature_uniquename,
                        f.feature_type,
                        g.genome_accession,
                        gs.gene_set_name
                 FROM   {$alias}.feature   f
                 JOIN   {$alias}.gene_set  gs ON f.gene_set_id = gs.gene_set_id
                 JOIN   {$alias}.genome    g  ON gs.genome_id  = g.genome_id
                 WHERE  f.feature_uniquename $match_sql
                 AND    f.gene_set_id  IN ($gs_ids)";

            array_push($params, $entry['organism'], $match_val);
        }

        $stmt = $pdo->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = [
                'uniquename' => $row['feature_uniquename'],
                'type'       => $row['feature_type'],
                'organism'   => $row['organism'],
                'assembly'   => $row['genome_accession'],
                'gene_set'   => $row['gene_set_name'],
                'url'        => moop_url_base() . "/tools/parent.php"
                              . '?organism='  . urlencode($row['organism'])
                              . '&uniquename=' . urlencode($row['feature_uniquename'])
                              . '&assembly='  . urlencode($row['genome_accession'])
                              . '&gene_set='  . urlencode($row['gene_set_name']),
            ];
        }

        $pdo = null;

        } catch (Exception $e) {
            error_log('feature_search batch error: ' . $e->getMessage());
        }
    }

    return $results;
}

// Version-tolerant ladder. Each rung runs ONLY if the one above found nothing, so the
// common case — a user pasting the exact ID that MOOP itself displayed — is still a single
// index seek per database and costs exactly what it did before.
//
// The rungs exist because MOOP shows versioned accessions (NV2t021704001.1) while users
// paste IDs from papers, spreadsheets and older releases, where the version is routinely
// absent or stale. Before this, "NV2t021704001" returned NOTHING from the index search box
// even though the feature is right there — an exact-match endpoint reporting a real gene as
// missing, which reads as "the site does not have my gene".
//
// Order matters: exact-as-typed always wins, so an ID that genuinely exists unversioned is
// never shadowed by a versioned near-match.
$results = moop_feature_id_lookup($batches, $q, 'exact', $site);

if (empty($results)) {
    // Typed unversioned, stored versioned: NV2t021704001 -> NV2t021704001.1
    $results = moop_feature_id_lookup($batches, $q, 'version', $site);
}

if (empty($results) && preg_match('/^(.+)\.\d+$/', $q, $m)) {
    // Typed versioned, stored unversioned or stored at a DIFFERENT version:
    // NV2t021704001.1 -> NV2t021704001, then -> NV2t021704001.<any>
    $base    = $m[1];
    $results = moop_feature_id_lookup($batches, $base, 'exact', $site);

    if (empty($results)) {
        $results = moop_feature_id_lookup($batches, $base, 'version', $site);
    }
}

if (empty($results)) {
    // Typed in a different case: smed30003001 -> SMED30003001 (2026-11-19). The menu-bar box
    // missed it and fell through to the full search. Last rung, because it SCANS each database's
    // feature_uniquename index instead of seeking it: ~1.6 s warm over 82 databases, measured.
    // It runs only when every exact rung found nothing -- i.e. when the slower full search is
    // the alternative anyway. Not combined with the version rungs (that would be a LIKE scan too).
    $results = moop_feature_id_lookup($batches, $q, 'nocase', $site);
}

// Collapse to one row per gene, exactly as the search page does — same shared walker, same
// per-database level derivation, so the index box and the search page cannot disagree about
// how many rows one gene is.
//
// The batched UNION above cannot do this itself: it runs against many ATTACHed databases at
// once, while the walk is per-database (parent_feature_id is only meaningful inside one).
// So the walk runs AFTER, once per organism that actually returned hits — which for an ID
// lookup is normally one. That is why "cross-organism with ATTACH" does not block reuse: it
// only decides WHERE the helper is called, not whether it can be.
$results = moop_resolve_feature_search_hits($results, $db_map, $site);

// No feature has this ID: it may be one the ID Translator (crosswalk) maps -- a transcriptome MOOP does
// not load, a GenBank accession, an older gene set. Say which gene it is, as Annotation Search does on
// zero hits (moop_crosswalk_search_hint). Only on zero results, so ordinary lookups never pay for it.
// Only organisms this visitor can open, and gene links only into gene sets they can open.
$crosswalk = [];
if (empty($results)) {
    require_once __DIR__ . '/../lib/crosswalk.php';
    $visible_gs = [];
    foreach ($accessible as $src) $visible_gs[$src['organism'] . '|' . ($src['gene_set'] ?? '')] = true;
    $hubs_cfg = moop_crosswalk_sources();
    foreach (array_unique(array_column($accessible, 'organism')) as $org) {
        if (!isset($hubs_cfg[$org])) continue;
        foreach (moop_crosswalk_search_hint($org, $q) as $l) {
            $gs = (string) ($hubs_cfg[$org]['hubs'][$l['hub']]['gene_set'] ?? '');
            if (!$l['external'] && !isset($visible_gs[$org . '|' . $gs])) continue;
            $crosswalk[] = ['organism' => $org, 'id' => $l['id'], 'name' => $l['name'] ?? '', 'url' => $l['url'], 'external' => $l['external'],
                            'translator' => moop_url('tools/crosswalk.php') . '?' . http_build_query(['organism' => $org, 'ids' => $q])];
        }
    }
}

// Still nothing: the ID may be a gene of the genome browser with no gene page (lncRNA, tRNA,
// pseudogene...). The search page says so (e60dc204); here too, from the genome browser's own search
// index of every gene set this visitor may open -- one seek per gene set (moop_browser_only_everywhere).
$browser_only = [];
if (empty($results) && !$crosswalk) {
    require_once __DIR__ . '/../lib/gene_lookup.php';
    $browser_only = moop_browser_only_everywhere($q);
}

echo json_encode(['results' => $results] + ($crosswalk ? ['crosswalk' => $crosswalk] : [])
                 + ($browser_only ? ['browser_only' => $browser_only] : []));

/**
 * Lift ID-search hits to one row per gene, per organism.
 *
 * Mirrors moop_resolve_hits_to_level() in lib/database_queries.php — same stop condition
 * (nearest ancestor whose type carries annotations in THAT database) and the same
 * never-drop rule: a hit whose climb finds nothing is kept exactly as it was.
 */
function moop_resolve_feature_search_hits(array $results, array $db_map, string $site): array {
    if (count($results) < 2) return $results;

    // organism => sqlite path, from the map already built for the ATTACH batches.
    $path_for = [];
    foreach ($db_map as $entry) $path_for[$entry['organism']] = $entry['path'];

    // Group by organism: the hierarchy only exists inside one database.
    $by_org = [];
    foreach ($results as $i => $r) $by_org[$r['organism']][] = $i;

    $lift = [];
    foreach ($by_org as $org => $idxs) {
        $db = $path_for[$org] ?? '';
        if ($db === '' || !file_exists($db)) continue;

        $levels   = moop_annotation_levels($db, $org);
        $at_level = array_flip(array_map('strtolower', $levels));

        $need = [];
        foreach ($idxs as $i) {
            if (!isset($at_level[strtolower((string)$results[$i]['type'])])) {
                $need[$results[$i]['uniquename']] = true;
            }
        }
        if (empty($need)) continue;

        foreach (moop_hierarchy_nearest_of_type(array_keys($need), $db, $levels) as $from => $to) {
            $lift[$org . "\0" . $from] = $to;
        }
    }
    if (empty($lift)) return $results;

    // Rebuild, de-duplicating on organism + surviving uniquename.
    $out = [];
    foreach ($results as $r) {
        $matched = (string)$r['uniquename'];
        $key     = $r['organism'] . "\0" . $matched;
        $row     = $r;

        if (isset($lift[$key]) && $lift[$key] !== $matched) {
            $target = $lift[$key];
            // Reuse a row for the target if the search already returned one; otherwise
            // carry the hit's own scope forward — same organism, assembly and gene set.
            $found = null;
            foreach ($results as $cand) {
                if ($cand['organism'] === $r['organism'] && $cand['uniquename'] === $target) { $found = $cand; break; }
            }
            $row = $found ?? [
                'uniquename' => $target,
                'type'       => '',
                'organism'   => $r['organism'],
                'assembly'   => $r['assembly'],
                'gene_set'   => $r['gene_set'],
                'url'        => moop_url_base() . "/tools/parent.php"
                              . '?organism='    . urlencode($r['organism'])
                              . '&uniquename='  . urlencode($target)
                              . '&assembly='    . urlencode($r['assembly'])
                              . '&gene_set='    . urlencode($r['gene_set']),
            ];
        }

        $k = $row['organism'] . "\0" . $row['uniquename'];
        if (!isset($out[$k])) {
            $row['matched_uniquename'] = ($row['uniquename'] === $matched) ? '' : $matched;
            $out[$k] = $row;
        } elseif ($row['uniquename'] === $matched) {
            $out[$k]['matched_uniquename'] = '';
        }
    }
    return array_values($out);
}
