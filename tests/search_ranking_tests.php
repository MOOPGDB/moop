<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }   // never run from a URL (CLAUDE.md §8b)
/**
 * MOOP search RANKING tests — does the right gene come first? And WHAT MATCHES: is it found
 * at all (word endings, word starts, quotes) — see the section near the end.
 *
 * Every relevance metric used during development counts string matches, and none of them
 * can see a TIE. That is exactly where the bugs live. Three separate metrics passed a
 * result set that was visibly wrong to a biologist:
 *
 *   - "100 of the top 100 contain the term" is blind to quality: it scored a clean 100/100
 *     on a result set that had silently dropped an entire annotation source.
 *   - "whole word" penalises correct results: it counts PAX3 as a miss for "pax".
 *   - "literal substring" penalises correct stemming: a plural search matching singular
 *     records scores 1/100, which is the behaviour the porter tokenizer exists to provide.
 *
 * The failure that prompted this file: searching "nexin" returned CYTIP, cytohesin 1
 * interacting protein, ABOVE SNX17, "sorting nexin 17". CYTIP matched on one ortholog call
 * and has nothing to do with nexins. Every tier tied, so an ALPHABETICAL tiebreak on the
 * feature id decided it. All three metrics above scored that result 100/100.
 *
 * So these tests assert ORDERINGS on a hand-built fixture, not counts. Each case isolates
 * one tier, and every case runs TWICE -- once against an index carrying
 * annotation_type_code (the quota pool) and once without it (the bm25 fallback) -- because
 * the two paths must not disagree about what is most relevant.
 *
 * Hermetic: builds its own SQLite file in the system temp dir, touches no site data.
 *
 * Run:  php tests/search_ranking_tests.php    (exit 0 = all pass)
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$BASE = dirname(__DIR__);
$_SESSION = [];
require_once "$BASE/includes/access_control.php";
require_once "$BASE/lib/functions_database.php";   // moop_annotation_date_expr(), getDbConnection()
require_once "$BASE/lib/functions_json.php";       // loadJsonFile(), used by the curated type order
require_once "$BASE/lib/database_queries.php";

// The search index script the site owns (compute's pipeline keeps a byte-identical twin).
const FTS_SQL = __DIR__ . '/../scripts/sql/build_fts_index.sql';
// Its PRAGMA user_version stamp. Raise BOTH together when the index layout changes, and tell compute.
const FTS_VERSION = 1;

$PASS = 0; $FAIL = 0; $FAILURES = [];
function group($name) { echo "\n== $name ==\n"; }
function ok($cond, $label) {
    global $PASS, $FAIL, $FAILURES;
    if ($cond) { $PASS++; echo "  PASS  $label\n"; }
    else       { $FAIL++; $FAILURES[] = $label; echo "  FAIL  $label\n"; }
}

/**
 * Build a throwaway organism database.
 *
 * $with_type_code selects which search path the query planner will take:
 *   true  -> feature_annotation_search carries annotation_type_code, so the quota pool runs
 *   false -> it does not, so the code must fall back to the bm25 pool
 * Both must produce the same ordering; that is the point of running every case twice.
 */
function build_fixture(array $genes, $with_type_code) {
    $path = tempnam(sys_get_temp_dir(), 'moop_rank_') . '.sqlite';
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $db->exec("CREATE TABLE organism (organism_id INTEGER PRIMARY KEY, genus TEXT, species TEXT,
                                      common_name TEXT, subtype TEXT)");
    $db->exec("CREATE TABLE genome (genome_id INTEGER PRIMARY KEY, genome_accession TEXT, genome_name TEXT)");
    $db->exec("CREATE TABLE gene_set (gene_set_id INTEGER PRIMARY KEY, gene_set_name TEXT, genome_id INTEGER)");
    $db->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT,
                                     feature_name TEXT, feature_description TEXT, feature_type TEXT,
                                     organism_id INTEGER, gene_set_id INTEGER)");
    $db->exec("CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY,
                                     annotation_source_name TEXT, annotation_type TEXT, annotation_date DATE)");
    $db->exec("CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER,
                                     annotation_accession TEXT, annotation_description TEXT)");
    $db->exec("CREATE TABLE feature_annotation (feature_annotation_id INTEGER PRIMARY KEY,
                                     feature_id INTEGER, annotation_id INTEGER, score REAL)");

    $db->exec("INSERT INTO organism VALUES (1,'Testus','organismus','Test bat','')");
    $db->exec("INSERT INTO genome   VALUES (1,'GCA_000000001.1','testAsm1')");
    $db->exec("INSERT INTO gene_set VALUES (1,'testGeneSet',1)");
    // Two sources of DIFFERENT types, so the quota pool has more than one bucket to fill.
    $db->exec("INSERT INTO annotation_source VALUES (1,'TestOrthologs','Orthologs','2026-01-01')");
    $db->exec("INSERT INTO annotation_source VALUES (2,'TestDomains','Domains','2026-01-01')");

    $fid = $aid = $faid = 0;
    foreach ($genes as $g) {
        $fid++;
        $ins = $db->prepare("INSERT INTO feature VALUES (?,?,?,?,'mRNA',1,1)");
        $ins->execute([$fid, $g['uniquename'], $g['name'], $g['description']]);
        foreach ($g['annotations'] as $i => $text) {
            $aid++; $faid++;
            $src = ($i % 2) + 1;
            $db->prepare("INSERT INTO annotation VALUES (?,?,?,?)")
               ->execute([$aid, $src, 'ACC' . $aid, $text]);
            $db->prepare("INSERT INTO feature_annotation VALUES (?,?,?,NULL)")
               ->execute([$faid, $fid, $aid]);
        }
    }

    if ($with_type_code) {
        // The REAL index script -- the same file compute's builds must match byte for byte
        // (scripts/sql/build_fts_index.sql). A hand-made copy here could drift from it unseen.
        $db->exec(file_get_contents(FTS_SQL));
    } else {
        // The OLD layout (before annotation_type_code, 2026-07-31): kept so the bm25 fallback
        // for not-yet-rebuilt databases stays tested.
        $db->exec("CREATE VIRTUAL TABLE feature_annotation_search USING fts5(feature_name,
                       feature_description, annotation_description, annotation_accession,
                       content='', tokenize='porter unicode61')");
        $db->exec("INSERT INTO feature_annotation_search(rowid, feature_name, feature_description,
                       annotation_description, annotation_accession)
                   SELECT fa.feature_annotation_id, f.feature_name, f.feature_description,
                          a.annotation_description, a.annotation_accession
                   FROM feature_annotation fa
                   JOIN feature f ON f.feature_id = fa.feature_id
                   JOIN annotation a ON a.annotation_id = fa.annotation_id");
        $db->exec("CREATE VIRTUAL TABLE feature_search USING fts5(feature_name, feature_description,
                       content='', tokenize='porter unicode61')");
        $db->exec("INSERT INTO feature_search(rowid, feature_name, feature_description)
                   SELECT feature_id, feature_name, feature_description FROM feature");
    }
    $db = null;
    return $path;
}

/** Distinct gene uniquenames, in the order the search returned them. */
function ranked($term, $path) {
    $res = searchFeaturesAndAnnotations($term, false, $path);
    $seen = [];
    foreach ($res['results'] as $row) {
        $seen[$row['feature_uniquename']] = true;
    }
    return array_keys($seen);
}

/** Assert $a appears before $b, on BOTH search paths. */
function ranks_above($term, $genes, $a, $b, $label) {
    foreach ([true => 'quota pool', false => 'bm25 fallback'] as $with => $path_name) {
        $path = build_fixture($genes, (bool)$with);
        $order = ranked($term, $path);
        $ia = array_search($a, $order, true);
        $ib = array_search($b, $order, true);
        $good = $ia !== false && $ib !== false && $ia < $ib;
        ok($good, "$label [$path_name]"
            . ($good ? '' : "  (got: " . implode(' , ', array_slice($order, 0, 4)) . ")"));
        unlink($path);
    }
}

// ---------------------------------------------------------------------------------------
group('the nexin case — the gene\'s own description beats an annotation mentioning the term');

// CYTIP is not a nexin. It carries ONE ortholog call that names one. SNX17 IS a nexin and
// says so in its description. Before the feature_description tier existed, every tier tied
// and the alphabetical uniquename decided it -- so CYTIP won purely by sorting first.
$nexin = [
    ['uniquename' => 'AAA_013_000004', 'name' => 'CYTIP', 'description' => 'cytohesin 1 interacting protein',
     'annotations' => ['Snx27: Sorting nexin 27']],
    ['uniquename' => 'AAA_043_000010', 'name' => 'SNX17', 'description' => 'sorting nexin 17',
     'annotations' => ['SNX31: sorting nexin 31', 'snx17: sorting nexin 17', 'sorting nexin 17']],
];
ranks_above('nexin', $nexin, 'AAA_043_000010', 'AAA_013_000004',
    'SNX17 ("sorting nexin 17") outranks CYTIP, which only has a nexin ORTHOLOG');

// ---------------------------------------------------------------------------------------
group('tier order — name beats description beats annotation');

$tiers = [
    ['uniquename' => 'G_ANNOT', 'name' => 'AAA1', 'description' => 'unrelated protein',
     'annotations' => ['widget binding factor']],
    ['uniquename' => 'G_DESC',  'name' => 'BBB1', 'description' => 'widget associated protein',
     'annotations' => ['unrelated domain']],
    ['uniquename' => 'G_NAME',  'name' => 'WIDGET1', 'description' => 'unrelated protein',
     'annotations' => ['unrelated domain']],
];
ranks_above('widget', $tiers, 'G_NAME', 'G_DESC', 'a gene NAMED with the term outranks one described with it');
ranks_above('widget', $tiers, 'G_DESC', 'G_ANNOT', 'a gene DESCRIBED with the term outranks an annotation-only match');

// ---------------------------------------------------------------------------------------
group('tie-break — among equal matches, the gene that carries a name');

// Both match identically via the same annotation text; only one has a name. The named one
// must come first, because a reader can identify it -- but this is a TIE-BREAK, so it must
// never outrank a genuinely better match (asserted in the tier test above).
$named = [
    ['uniquename' => 'H_UNNAMED', 'name' => '',      'description' => '', 'annotations' => ['sprocket domain protein']],
    ['uniquename' => 'H_NAMED',   'name' => 'SPRK1', 'description' => '', 'annotations' => ['sprocket domain protein']],
];
ranks_above('sprocket', $named, 'H_NAMED', 'H_UNNAMED', 'a named gene outranks an unnamed one on an equal match');

// ---------------------------------------------------------------------------------------
group('literal beats stem-only — the porter tokenizer stems the QUERY too');

// "transpos" stems toward "transpo" and so also matches TRANSPORT. Rows literally
// containing what the user typed must outrank rows reached only through the stem.
$stem = [
    ['uniquename' => 'S_STEM',    'name' => 'TRNS1', 'description' => 'transport associated protein',
     'annotations' => ['solute transport domain']],
    ['uniquename' => 'S_LITERAL', 'name' => 'TPS1',  'description' => 'transposase family protein',
     'annotations' => ['transposase domain']],
];
ranks_above('transpos', $stem, 'S_LITERAL', 'S_STEM', 'a literal "transpos" match outranks a stem-only TRANSPORT match');

// =======================================================================================
// WHAT MATCHES — the behaviour the help text promises (includes/search_help_modal.php, and
// the Data Exporter's own copy in tools/pages/moopmart.php, which uses the same matcher).
// Ranking above decides ORDER; these decide whether a gene is found AT ALL. If one of these
// has to change, the help text changes with it -- in both places.
//
// Two of them guard decisions that were made on purpose and will look like bugs to someone:
//   - plurals: the porter stemmer stays. Dropping it was tested 2026-07-28 and rejected --
//     "kinases" lost 98% of its hits, "transposons" found 1 row of 3,082.
//   - never from the middle of a word: "inase" finds nothing. Accepted trade-off.
// =======================================================================================

$match_genes = [
    ['uniquename' => 'M_KINASE',  'name' => 'KIN1',      'description' => 'serine kinase',
     'annotations' => ['protein kinase domain']],
    ['uniquename' => 'M_KINASES', 'name' => 'KIN2',      'description' => '',
     'annotations' => ['family of kinases']],
    ['uniquename' => 'M_WNT',     'name' => 'WNT8B',     'description' => 'wingless type 8b',
     'annotations' => ['Smed-wnt1 homolog']],
    ['uniquename' => 'M_RETRO',   'name' => 'RTP1',      'description' => 'retrotransposase',
     'annotations' => ['retrotransposase domain']],
    ['uniquename' => 'M_ABC',     'name' => 'ABCB1',     'description' => '',
     'annotations' => ['ABC transporter family']],
    ['uniquename' => 'M_ABC_REV', 'name' => 'TRP9',      'description' => '',
     'annotations' => ['transporter of the ABC class']],
];

/** Genes found for $term, on BOTH search paths; asserts the two paths agree. */
function found($term, $quoted = false) {
    global $match_genes;
    $sets = [];
    foreach ([true, false] as $with) {
        $path = build_fixture($match_genes, $with);
        $res  = searchFeaturesAndAnnotations($term, $quoted, $path);
        $ids  = array_values(array_unique(array_column($res['results'], 'feature_uniquename')));
        sort($ids);
        $sets[] = $ids;
        unlink($path);
    }
    ok($sets[0] === $sets[1], "\"$term\": quota pool and bm25 fallback find the same genes"
        . ($sets[0] === $sets[1] ? '' : ' (' . implode(',', $sets[0]) . ' vs ' . implode(',', $sets[1]) . ')'));
    return $sets[0];
}
function finds($term, $want, $label, $quoted = false) {
    $got = found($term, $quoted);
    $miss = array_diff((array)$want, $got);
    ok(!$miss, $label . ($miss ? '  (got: ' . implode(',', $got) . ')' : ''));
}
function misses($term, $unwanted, $label, $quoted = false) {
    $got = found($term, $quoted);
    $hit = array_intersect((array)$unwanted, $got);
    ok(!$hit, $label . ($hit ? '  (got: ' . implode(',', $got) . ')' : ''));
}

group('what matches — word endings (the porter stemmer stays)');
finds('kinases', ['M_KINASE', 'M_KINASES'], 'a plural finds the singular: "kinases" finds "protein kinase domain"');
finds('kinase',  ['M_KINASE', 'M_KINASES'], 'a singular finds the plural: "kinase" finds "family of kinases"');

group('what matches — from the start of a word, never the middle');
finds('wnt',  'M_WNT', 'a word start finds the gene: "wnt" finds WNT8B');
finds('wnt1', 'M_WNT', 'a hyphenated name splits into words: "wnt1" finds "Smed-wnt1"');
misses('inase', ['M_KINASE', 'M_KINASES'], 'never from the middle: "inase" does not find kinase');
misses('transposase', 'M_RETRO', 'never from the middle: "transposase" does not find retrotransposase');

group('what matches — case, several words, quotes');
finds('KINASE', ['M_KINASE', 'M_KINASES'], 'case does not matter: "KINASE" finds kinase');
finds('kinase protein', 'M_KINASE', 'several words: all of them, any order ("kinase protein")');
misses('kinase protein', 'M_KINASES', 'several words: a record with only one of them is not found');
finds('transporter ABC', ['M_ABC', 'M_ABC_REV'], 'several words in any order: "transporter ABC" finds both orders');
finds('ABC transporter', 'M_ABC', 'quotes: "ABC transporter" finds those words side by side', true);
misses('ABC transporter', 'M_ABC_REV', 'quotes: the same words apart, or reversed, are not found', true);

group('what matches — which inputs are searched at all');
ok(moop_search_input_is_usable('AR', false), 'a two-letter gene symbol is searchable (AR, C3, F8)');
ok(!moop_search_input_is_usable('a', false), 'a single letter is refused, not run against every record');
ok(!moop_search_input_is_usable('!!', false), 'punctuation alone is refused');


// =======================================================================================
// INDEX FORMAT -- scripts/sql/build_fts_index.sql and the search code must agree.
// Compute builds every organism.sqlite with a twin of that file (their builds stop if the
// twin differs), so this is where a change to EITHER side gets caught: the columns the
// queries read, the type token moop_fts_type_code() must reproduce, and the version stamp.
// =======================================================================================
group('index format -- build_fts_index.sql matches the search code');
$fmt_types = ['Orthologs', 'Homologs', 'RBBH_Homolog', 'Gene Ontology', 'Signal-P', 'ProtNLM'];
$fpath = tempnam(sys_get_temp_dir(), 'moop_fmt_') . '.sqlite';
$fdb = new PDO('sqlite:' . $fpath);
$fdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$fdb->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_name TEXT,
                                  feature_description TEXT, feature_type TEXT, organism_id INTEGER, gene_set_id INTEGER)");
$fdb->exec("CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY, annotation_source_name TEXT,
                                  annotation_type TEXT, annotation_date DATE)");
$fdb->exec("CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER,
                                  annotation_accession TEXT, annotation_description TEXT)");
$fdb->exec("CREATE TABLE feature_annotation (feature_annotation_id INTEGER PRIMARY KEY, feature_id INTEGER,
                                  annotation_id INTEGER, score REAL)");
$fdb->exec("INSERT INTO feature VALUES (1,'G1','GENE1','first gene','mRNA',1,1), (2,'G2','GENE2','','mRNA',1,1),
                                       (3,'G3','GENE3','no annotations','mRNA',1,1)");
foreach ($fmt_types as $i => $t) {       // type i: one annotation on G1, i+1 more on G2 -> distinct counts
    $sid = $i + 1;
    $fdb->prepare("INSERT INTO annotation_source VALUES (?,?,?,'2026-01-01')")->execute([$sid, "src$sid", $t]);
    for ($k = 0; $k <= $i + 1; $k++) {
        $fdb->prepare("INSERT INTO annotation (annotation_source_id, annotation_accession, annotation_description)
                       VALUES (?,?,?)")->execute([$sid, "A$sid.$k", "annotation $k of $t"]);
        $aid = $fdb->lastInsertId();
        $fdb->prepare("INSERT INTO feature_annotation (feature_id, annotation_id) VALUES (?,?)")
            ->execute([$k === 0 ? 1 : 2, $aid]);
    }
}
$built = true;
try { $fdb->exec(file_get_contents(FTS_SQL)); } catch (Throwable $e) { $built = false; echo "    " . $e->getMessage() . "\n"; }
ok($built, 'scripts/sql/build_fts_index.sql runs on a database with the loader\'s tables');
$cols = function ($table) use ($fdb) {
    $st = $fdb->query("SELECT * FROM $table LIMIT 0");
    $out = [];
    for ($i = 0; $i < $st->columnCount(); $i++) $out[] = $st->getColumnMeta($i)['name'];
    return $out;
};
ok($cols('feature_annotation_search') === ['feature_name', 'feature_description', 'annotation_description',
                                            'annotation_accession', 'annotation_type_code'],
   'feature_annotation_search has the columns searchFeaturesAndAnnotations() reads, in order');
ok($cols('feature_search') === ['feature_name', 'feature_description'],
   'feature_search has the columns searchFeaturesByNameDescription() reads');
$n = fn($sql) => (int)$fdb->query($sql)->fetchColumn();
ok($n("SELECT count(*) FROM feature_annotation_search") === $n("SELECT count(*) FROM feature_annotation"),
   'one annotation-search row per feature_annotation row');
ok($n("SELECT count(*) FROM feature_search") === 3, 'every feature is in feature_search, unannotated ones too');
foreach ($fmt_types as $t) {
    $want = $n("SELECT count(*) FROM feature_annotation fa JOIN annotation a USING (annotation_id)
                JOIN annotation_source s USING (annotation_source_id) WHERE s.annotation_type = " . $fdb->quote($t));
    $st = $fdb->prepare("SELECT count(*) FROM feature_annotation_search WHERE annotation_type_code MATCH ?");
    $st->execute([moop_fts_type_code($t)]);
    $got = (int)$st->fetchColumn();
    ok($got === $want, "moop_fts_type_code('$t') finds exactly that type's $want rows in the index (got $got)");
}
ok($n("PRAGMA user_version") === FTS_VERSION,
   'the script stamps PRAGMA user_version = ' . FTS_VERSION . ' (raise both together; tell compute)');
$fdb = null;
ok(moop_fts_has_type_column($fpath), 'moop_fts_has_type_column() sees the type column, so the quota pool is used');
@unlink($fpath);

// ---------------------------------------------------------------------------------------
echo "\n" . str_repeat('-', 60) . "\n";
echo "Search ranking tests: $PASS passed, $FAIL failed\n";
if ($FAIL) {
    foreach ($FAILURES as $f) echo "  FAILED: $f\n";
    echo "SOME RANKING TESTS FAILED\n";
    exit(1);
}
echo "ALL RANKING TESTS PASSED\n";
exit(0);
