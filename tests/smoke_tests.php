<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }   // never run from a URL (CLAUDE.md §8b)
/**
 * MOOP smoke tests — fast, dependency-free assertions over the critical paths.
 *
 *   access control      — has_access() level hierarchy + per-resource checks
 *   search-query build   — buildFtsMatchExpr() / ftsPrimaryTerm() / appendScopeFilters()
 *   cache invalidation   — buildPerOrganismFingerprints() / buildConfigFingerprint()
 *
 * These are intentionally plain PHP (no PHPUnit) to match this repo's near-zero-dep
 * philosophy. They use only hermetic inputs (mocked $_SESSION, temp files) so they
 * pass on any deployment without touching real site data.
 *
 * Run:  php tests/smoke_tests.php     (exit 0 = all pass, 1 = one or more failed)
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$BASE = dirname(__DIR__);

// Pre-set $_SESSION so access_control.php does NOT call session_start() under CLI.
$_SESSION = [];

require_once "$BASE/includes/access_control.php";   // also bootstraps ConfigManager via config_init.php
require_once "$BASE/lib/database_queries.php";
require_once "$BASE/lib/functions_database.php";  // validateDatabaseIntegrity() + getDbConnection()
require_once "$BASE/lib/functions_data.php";
require_once "$BASE/lib/functions_access.php";  // getTaxonomyTreeUserAccess()

// ----------------------------------------------------------------------------
// Tiny test harness
// ----------------------------------------------------------------------------
$PASS = 0; $FAIL = 0; $FAILURES = [];
function group($name) { echo "\n== $name ==\n"; }
function ok($cond, $label) {
    global $PASS, $FAIL, $FAILURES;
    if ($cond) { $PASS++; echo "  PASS  $label\n"; }
    else       { $FAIL++; $FAILURES[] = $label; echo "  FAIL  $label\n"; }
}

// ----------------------------------------------------------------------------
group('access control — has_access() hierarchy');

$_SESSION = ['access_level' => 'PUBLIC', 'access' => [], 'logged_in' => false];
ok(has_access('PUBLIC') === true,              'PUBLIC visitor is granted PUBLIC');
ok(has_access('COLLABORATOR') === false,       'PUBLIC visitor is denied COLLABORATOR');
ok(has_access('ADMIN') === false,              'PUBLIC visitor is denied ADMIN');

$_SESSION = ['access_level' => 'ADMIN', 'access' => []];
ok(has_access('ADMIN') === true,               'ADMIN is granted ADMIN');
ok(has_access('COLLABORATOR') === true,        'ADMIN satisfies the COLLABORATOR requirement');

$_SESSION = ['access_level' => 'COLLABORATOR', 'access' => ['OrgA' => ['GCA_1' => true]]];
ok(has_access('COLLABORATOR') === true,        'COLLABORATOR with no named resource is granted');
ok(has_access('COLLABORATOR', 'OrgA') === true,'COLLABORATOR is granted a resource in its access list');
ok(has_access('COLLABORATOR', 'OrgZ') === false,'COLLABORATOR is denied a resource NOT in its list');
ok(has_access('ADMIN') === false,              'COLLABORATOR is denied ADMIN (no privilege escalation)');

// IP_IN_RANGE (trusted subnet): full DATA access, but NOT admin.
$_SESSION = ['access_level' => 'IP_IN_RANGE', 'access' => []];
ok(has_access('COLLABORATOR') === true,        'IP_IN_RANGE satisfies the COLLABORATOR requirement');
ok(has_access('COLLABORATOR', 'AnyOrg') === true,'IP_IN_RANGE reaches any organism resource');
ok(has_access('ADMIN') === false,              'IP_IN_RANGE is denied ADMIN (trusted subnet is not admin)');

// has_assembly_access(): ADMIN short-circuit + collaborator per-assembly list.
// Uses a made-up organism so is_public_assembly() reads the real groups file and returns false.
$_SESSION = ['access_level' => 'ADMIN', 'access' => []];
ok(has_assembly_access('Made_Up_Org', 'GCA_x') === true,  'ADMIN can access any assembly');
$_SESSION = ['access_level' => 'COLLABORATOR', 'access' => ['Made_Up_Org' => ['GCA_x' => true]]];
ok(has_assembly_access('Made_Up_Org', 'GCA_x') === true,  'COLLABORATOR can access an assembly in its list');
ok(has_assembly_access('Made_Up_Org', 'GCA_y') === false, 'COLLABORATOR cannot access an assembly not in its list');

// moop_older_version_access(): organism-level, for download-only older versions (2026-12-11).
$_SESSION = ['access_level' => 'COLLABORATOR', 'access' => ['Made_Up_Org' => ['GCA_x' => ['gs_alpha']]]];
ok(moop_older_version_access('Made_Up_Org') === true,  'older versions: a collaborator with any assembly of the organism may download them');
ok(moop_older_version_access('Other_Made_Up_Org') === false, 'older versions: a collaborator without that organism may not');
$_SESSION = ['access_level' => 'PUBLIC', 'access' => []];
ok(moop_older_version_access('Made_Up_Org') === false, 'older versions: an anonymous visitor may not, when nothing of the organism is public');
$_SESSION = ['access_level' => 'IP_IN_RANGE', 'access' => []];
ok(moop_older_version_access('Made_Up_Org') === true,  'older versions: institute addresses may');

// has_gene_set_access(): the finer check, and the ways it must differ from the one above.
//
// These two disagree, and the direction matters: has_assembly_access() is satisfied by the
// assembly KEY EXISTING, so a collaborator granted one gene set passes it for every gene set
// on that assembly. Anything deciding what a user may see has to use the gene-set check --
// getAccessibleOrganismsInGroup() used the assembly one until 2026-07-30 because it predates
// the gene-set layer.
group('gene-set access is finer than assembly access');
$_SESSION = ['access_level' => 'COLLABORATOR',
             'access' => ['Made_Up_Org' => ['GCA_x' => ['gs_alpha']]]];
ok(has_gene_set_access('Made_Up_Org', 'GCA_x', 'gs_alpha') === true,
   'COLLABORATOR reaches a gene set that was granted');
ok(has_gene_set_access('Made_Up_Org', 'GCA_x', 'gs_beta') === false,
   'COLLABORATOR is denied a gene set on the SAME assembly that was not granted');
ok(has_assembly_access('Made_Up_Org', 'GCA_x') === true,
   'the assembly check passes for that same user -- which is why it is the wrong check');

$_SESSION = ['access_level' => 'COLLABORATOR',
             'access' => ['Made_Up_Org' => ['GCA_x' => ['*']]]];
ok(has_gene_set_access('Made_Up_Org', 'GCA_x', 'anything_at_all') === true,
   "'*' grants every gene set on the assembly");

// Legacy shapes must DENY or GRANT, never fatal. in_array() on a non-array is a
// TypeError in PHP 8, i.e. a 500 on every page that resolves access.
$_SESSION = ['access_level' => 'COLLABORATOR',
             'access' => ['Made_Up_Org' => ['GCA_x' => true]]];
ok(has_gene_set_access('Made_Up_Org', 'GCA_x', 'gs_alpha') === true,
   'legacy {asm: true} means the whole assembly, and does not throw');

$_SESSION = ['access_level' => 'COLLABORATOR',
             'access' => ['Made_Up_Org' => ['GCA_1', 'GCA_2']]];
ok(has_gene_set_access('Made_Up_Org', 'GCA_1', 'gs_alpha') === false,
   'legacy {org: [asm,...]} list shape denies rather than throwing');

// ----------------------------------------------------------------------------
group('organism directories: one lister, hidden directories never count');
require_once "$BASE/lib/functions_filesystem.php";
$_od = sys_get_temp_dir() . '/moop_orgdirs_' . getmypid();
foreach (['Zeta_one', 'Alpha_two', '.retired/20261029_Old_org', '.hidden'] as $_d) @mkdir("$_od/$_d", 0777, true);
file_put_contents("$_od/README.md", 'x');
ok(moop_organism_dirs($_od) === ['Alpha_two', 'Zeta_one'],
   'directories only, sorted, and never .retired/ (the Retire button\'s holding area) or any dot-directory');
ok(moop_organism_dirs("$_od/missing") === [], 'a missing data directory lists nothing, no warning');
require_once "$BASE/lib/retire.php";
ok(moop_retired_root($_od) === "$_od/.retired", 'retired bundles live inside organisms/ — same volume, so a retire is a rename');
ok(moop_retire_valid_name('Danio_rerio') && moop_retire_valid_name('20261029-174805_Danio_rerio')
   && !moop_retire_valid_name('../config') && !moop_retire_valid_name('.retired') && !moop_retire_valid_name('a/b') && !moop_retire_valid_name(''),
   'retire/restore take directory names only: never a path, never a hidden directory');
// The switch to this lister (00ab12df) left housekeeping_refresh_annotation_caches() passing
// a removed $entries to its two per-gene-set refreshes: a TypeError on every background run.
// Organisms without a database here, so nothing is built and no cache directory is created.
require_once "$BASE/lib/housekeeping.php";
try {
    housekeeping_refresh_annotation_caches($_od);
    $_hk_err = '';
} catch (Throwable $e) {
    $_hk_err = $e->getMessage();
}
ok($_hk_err === '', 'housekeeping: the annotation-cache task runs to the end over a tree of organisms' . ($_hk_err ? " — $_hk_err" : ''));
@rmdir("$_od/.retired/20261029_Old_org"); foreach (['.retired', '.hidden', 'Zeta_one', 'Alpha_two'] as $_d) @rmdir("$_od/$_d");
@unlink("$_od/README.md"); @rmdir($_od);

// ----------------------------------------------------------------------------
group('gene page: paralogs link to their own gene page on MOOP');
require_once "$BASE/lib/parent_functions.php";
$_ctx = ['site' => 'moop', 'organism' => 'Danio_rerio', 'assembly' => 'GCF_049306965.2', 'gene_set' => 'RS_2025_04'];
// Links start with moop_url_base() -- this site's prefix ("" at a domain's root, "/moop" under it),
// never a typed "/moop": the test must pass wherever the checkout is served (2026-11-19).
ok(moop_same_organism_hit_url($_ctx, ' NP_570983.2 ') === moop_url_base() . '/tools/parent.php?organism=Danio_rerio&assembly=GCF_049306965.2&gene_set=RS_2025_04&uniquename=NP_570983.2',
   'same organism, assembly and gene set as the page — gene sets of one organism can share IDs');
ok(moop_same_organism_hit_url([], 'NP_1') === null && moop_same_organism_hit_url($_ctx, ' ') === null,
   'no context or no ID → no link (plain text, as before)');
$_par = [['annotation_accession' => 'NP_570983.2', 'annotation_description' => 'sox19a', 'score' => '5', 'annotation_source_name' => 'OMA HOG paralogs (DANRER)',
          'annotation_accession_url' => null, 'annotation_type' => 'Paralogs'],
         ['annotation_accession' => 'PF00505', 'annotation_description' => 'HMG box', 'score' => '', 'annotation_source_name' => 'InterProScan (Pfam)',
          'annotation_accession_url' => null, 'annotation_type' => 'Domains']];
$_html = generateAnnotationTableHTML($_par, 'NM_213118.1', 'mRNA', 1, 'Paralogs', '', 'warning', 'Danio_rerio', 'Paralogs', $_ctx);
ok(strpos($_html, 'href="' . moop_url_base() . '/tools/parent.php?organism=Danio_rerio&amp;assembly=GCF_049306965.2&amp;gene_set=RS_2025_04&amp;uniquename=NP_570983.2"') !== false
   && strpos($_html, 'target="_blank">NP_570983.2') === false,
   'a paralog with no link pattern links to its gene page, in the same tab');
ok(strpos($_html, '>PF00505</a>') === false, 'other sections with no link pattern stay plain text');

// ----------------------------------------------------------------------------
group('error log — one row per problem, trimmed to 30 days, rewritten in place');
require_once "$BASE/lib/functions_errorlog.php";
$_mem = fn($n, $line, $ts) => ['timestamp' => $ts, 'error' => "Allowed memory size of 134217728 bytes exhausted (tried to allocate $n bytes)",
                               'context' => 'php_fatal', 'details' => ['file' => "$BASE/tools/pages/parent.php", 'line' => $line]];
$_ents = [$_mem(19017728, 534, '2026-10-06 16:58:24'), $_mem(31522816, 432, '2026-10-01 22:30:09'),
          ['timestamp' => '2026-09-01 00:00:00', 'error' => 'Database not found for organism', 'context' => 'Made_Up_Org', 'details' => []]];
$_g = moop_error_log_groups($_ents);
ok(count($_g) === 2 && $_g[0]['count'] === 2 && $_g[0]['kind'] === 'crash' && $_g[0]['where'] === 'tools/pages/parent.php:534'
   && $_g[0]['first'] === '2026-10-01 22:30:09' && $_g[0]['last'] === '2026-10-06 16:58:24',
   'the same crash at different sizes and lines is ONE problem, with its count, first and last seen');
ok($_g[1]['kind'] === 'reported' && $_g[1]['where'] === '', 'a logError() entry is "reported by MOOP"');
$_lf = tempnam(sys_get_temp_dir(), 'moop_errlog_');
file_put_contents($_lf, implode("\n", array_map('json_encode', array_reverse($_ents))) . "\nnot json\n");
ok(moop_error_log_remove_group($_g[0]['key'], $_lf) === 2 && count(file($_lf)) === 2,
   '"Fixed — remove" drops every entry of that problem and nothing else');
ok(moop_error_log_prune(strtotime('2026-10-15'), $_lf) === 1 && trim(file_get_contents($_lf)) === 'not json',
   'entries older than 30 days are trimmed; an unreadable line is kept, never silently dropped');
ok(moop_error_log_prune(null, $_lf) === 0, 'nothing to remove → the file is not rewritten');
@unlink($_lf);

// ----------------------------------------------------------------------------
group('assembly and gene-set labels — a placeholder name is no name');
// Three genomes were loaded with the literal name "NA" and showed as "NA (GCF_013753865.1)"
// on six pages (2026-10-29). Same rule as resultAssemblyLabel() in the JS suite.
ok(assembly_label('NA', 'GCF_013753865.1') === 'GCF_013753865.1' && assembly_label('n/a', 'X') === 'X'
   && assembly_label('', 'X') === 'X' && assembly_label('X', 'X') === 'X',
   'no real name (blank, NA, N/A, the accession itself) → the bare accession, no parentheses');
ok(assembly_label('Nvec200', 'GCA_033964005.1') === 'Nvec200 (GCA_033964005.1)', 'a real name keeps "Name (Accession)"');
ok(gene_set_label('Nematostella_vectensis', 'Nvec200', 'GCA_033964005.1', 'NV2') === "Nematostella vectensis \u{00B7} Nvec200 (GCA_033964005.1) \u{203A} NV2"
   && gene_set_label('Acropora_millepora', 'NA', 'GCF_013753865.1', 'RS_101') === "Acropora millepora \u{00B7} GCF_013753865.1 \u{203A} RS_101",
   'gene-set label: "Genus species · Name (Accession) › gene set", placeholder dropped');
ok(strpos(gene_set_label('A_b<x>', '', 'G', 'g&s', true), '<x>') === false
   && strpos(gene_set_label('A_b', '', 'G', 'NV2', true), '<em class="sci-name">A b</em>') === 0,
   'HTML form: species in italics, every part escaped');

// ----------------------------------------------------------------------------
group('home page: built from the gene sets the viewer may see, not by organism');
// One organism, one PUBLIC gene set and one PRIVATE one -- the case the home page got
// wrong: it filtered by organism, so a visitor would have seen the private assembly's
// accession, gene-set name and private-only group in quick search and the counts.
$_mixed = [
    ['organism' => 'Mix_Org', 'assembly' => 'GCA_pub',  'gene_set' => 'gs_pub',  'groups' => ['Shared'],     'public' => true],
    ['organism' => 'Mix_Org', 'assembly' => 'GCA_priv', 'gene_set' => 'gs_priv', 'groups' => ['SecretGroup']],
    ['organism' => 'Hidden_Org', 'assembly' => 'GCA_h', 'gene_set' => 'gs_h',    'groups' => ['Shared']],
];
$_qs_for = function () use ($_mixed) {
    $vis  = moop_visible_group_entries($_mixed);
    $orgs = [];
    foreach (array_keys(getTaxonomyTreeUserAccess($_mixed)) as $o) {
        $orgs[] = ['organism' => $o, 'display_name' => $o, 'common_name' => '', 'groups' => [], 'taxon_chain' => []];
    }
    $qs = buildHomeQuickSearch($vis, $orgs, 'moop');
    return ['labels' => array_column($qs['items'], 'label'), 'asm' => $qs['assembly_count'],
            'cards' => array_keys(getIndexDisplayCards($_mixed)), 'orgs' => array_column($orgs, 'organism')];
};
$_SESSION = ['access_level' => 'PUBLIC', 'access' => [], 'logged_in' => false];
$_r = $_qs_for();
ok(!array_intersect(['GCA_priv', 'gs_priv', 'SecretGroup'], $_r['labels']),
   'a visitor\'s quick search lists no private assembly, gene set or private-only group');
ok($_r['asm'] === 1 && $_r['orgs'] === ['Mix_Org'], 'a visitor counts 1 assembly and sees only the organism with a public gene set');
ok($_r['cards'] === ['Shared'], 'a visitor gets only the group holding the public gene set');
$_SESSION = ['access_level' => 'COLLABORATOR', 'logged_in' => true, 'access' => ['Mix_Org' => ['GCA_priv' => ['gs_priv']]]];
$_r = $_qs_for();
ok(in_array('gs_priv', $_r['labels'], true) && !in_array('Hidden_Org', $_r['orgs'], true),
   'a collaborator sees the gene set granted to them, and not an ungranted organism');
$_SESSION = ['access_level' => 'COLLABORATOR', 'logged_in' => true, 'access' => ['Hidden_Org' => ['GCA_other' => ['*']]]];
ok(!in_array('Hidden_Org', getTaxonomyTreeUserAccess($_mixed) ? array_keys(getTaxonomyTreeUserAccess($_mixed)) : [], true),
   'access to a DIFFERENT assembly of an organism does not reveal this one');
$_SESSION = ['access_level' => 'IP_IN_RANGE', 'access' => []];
ok(count(moop_visible_group_entries($_mixed)) === 3, 'the lab network sees every entry');

// The tree sent to the browser: the home page sent the WHOLE tree and hid the rest in JS,
// so an anonymous visitor's page source named all 85 organisms.
$_tree = ['name' => 'Life', 'children' => [
    ['name' => 'Cnidaria', 'children' => [['name' => 'Nv', 'organism' => 'Mix_Org']]],
    ['name' => 'Chiroptera', 'children' => [['name' => 'Bat', 'organism' => 'Hidden_Org']]],
]];
$_p = pruneTaxonomyTreeForAccess($_tree, ['Mix_Org' => true]);
ok(json_encode($_p) === json_encode(['name' => 'Life', 'children' => [['name' => 'Cnidaria', 'children' => [['name' => 'Nv', 'organism' => 'Mix_Org']]]]]),
   'the pruned tree keeps only visible organisms and drops the branch left empty');
ok(strpos(json_encode($_p), 'Hidden_Org') === false && strpos(json_encode($_p), 'Chiroptera') === false,
   'neither a hidden organism nor its lineage reaches the browser');
ok(pruneTaxonomyTreeForAccess($_tree, []) === null, 'nothing visible: no tree at all');

// ----------------------------------------------------------------------------
group('search-query building — FTS expression + scope filters');

ok(buildFtsMatchExpr('wnt8b', false) === '"wnt8b"*',           'single term becomes a quoted prefix query');
ok(buildFtsMatchExpr('hox gene', false) === '"hox"* AND "gene"*','multiple terms AND together as prefixes');
ok(buildFtsMatchExpr('hox gene', true) === '"hox gene"',        'quoted search is a phrase (no prefix star)');
ok(buildFtsMatchExpr('a"b', true) === '"a""b"',                 'embedded double-quote is escaped ("")');
// A one-character last word is exact, never a prefix: "1"* expanded to 42,795 words and took 21 s (2026-11-25).
ok(buildFtsMatchExpr('sFRP-1', false) === '"sFRP-1"',           'one-character last word (sFRP-1) is exact, no prefix star');
ok(buildFtsMatchExpr('histone deacetylase 1', false) === '"histone"* AND "deacetylase"* AND "1"', 'a lone one-character term is exact');
ok(buildFtsMatchExpr('sFRP-12', false) === '"sFRP-12"*',        'a two-character last word keeps the prefix star');
ok(buildFtsMatchExpr('Pax-6a', false) === '"Pax-6a"*',          'last word 6a (two characters) keeps the prefix star');
ok(buildFtsMatchExpr('!!!', false) === '',                      'punctuation-only term yields empty (no FTS injection)');
ok(buildFtsMatchExpr('   ', true) === '',                       'blank quoted search yields empty');
ok(ftsPrimaryTerm('hox gene', false) === 'hox',                 'primary ranking term is the first token');

$sql = 'BASE'; $params = [];
appendScopeFilters($sql, $params, 'GCA_1', 'v1', []);
ok(strpos($sql, 'g.genome_accession = ?') !== false
   && strpos($sql, 'gs.gene_set_name = ?') !== false
   && $params === ['GCA_1', 'v1'],                              'single assembly+gene_set binds two params');

$sql = 'BASE'; $params = [];
appendScopeFilters($sql, $params, '', '', [
    ['assembly' => 'A', 'gene_set' => 'g1'],
    ['assembly' => 'B', 'gene_set' => 'g2'],
]);
ok(substr_count($sql, ' OR ') === 1 && $params === ['A', 'g1', 'B', 'g2'],
                                                                'scope_pairs OR the clauses and bind each pair');

// ----------------------------------------------------------------------------
group('cache invalidation — change fingerprints (hermetic temp files)');

$tmp = sys_get_temp_dir() . '/moop_smoke_' . getmypid();
@mkdir("$tmp/OrgA", 0777, true);
$db = "$tmp/OrgA/organism.sqlite";
file_put_contents($db, str_repeat('x', 100));

$fp1 = buildPerOrganismFingerprints($tmp);
ok(isset($fp1['OrgA']),                         'a fingerprint is produced for an organism dir');
ok(buildPerOrganismFingerprints($tmp) === $fp1, 'fingerprint is deterministic for unchanged files');

// The Phase-2 guarantee: a size change with the SAME mtime must still flip the hash
// (rsync -a / cp -p / tar / restore all preserve timestamps).
$mtime = filemtime($db);
file_put_contents($db, str_repeat('x', 200));   // different size
touch($db, $mtime);                              // ...but reset mtime to the old value
clearstatcache();
$fp2 = buildPerOrganismFingerprints($tmp);
ok($fp2['OrgA'] !== $fp1['OrgA'],               'size change with unchanged mtime flips the organism fingerprint');

// Same guarantee for the config (groups) fingerprint.
$groups = "$tmp/groups.json";
file_put_contents($groups, '[]');
$cfp1  = buildConfigFingerprint(null, $groups);
$gmt   = filemtime($groups);
file_put_contents($groups, '[{"organism":"x","assembly":"y","groups":["PUBLIC"]}]');
touch($groups, $gmt);
clearstatcache();
$cfp2  = buildConfigFingerprint(null, $groups);
ok($cfp1 !== $cfp2,                              'groups-file size change (same mtime) flips the config fingerprint');
ok(buildConfigFingerprint(null, $groups) === $cfp2, 'config fingerprint is deterministic for an unchanged file');

// cleanup
@unlink($db); @unlink($groups); @rmdir("$tmp/OrgA"); @rmdir($tmp);

// ----------------------------------------------------------------------------
group('function registries — each watches its own language, not the other');

// A registry's staleness is only meaningful if it watches exactly the files its generator
// reads. Both registries used to share one *.php-only scan, so the JavaScript registry
// reported staleness from PHP timestamps: a .js edit left it claiming to be up to date,
// and any .php edit made it claim JavaScript had changed. Hermetic: a synthetic tree.
require_once "$BASE/lib/registry_sources.php";

$rt = sys_get_temp_dir() . '/moop_regsrc_' . getmypid();
foreach (['js/modules', 'js/vendor', 'lib/jbrowse', 'includes', 'admin/api', 'api/jbrowse2', 'docs'] as $d) {
    @mkdir("$rt/$d", 0777, true);
}
file_put_contents("$rt/js/app.js", '//');              // in
file_put_contents("$rt/js/modules/mod.js", '//');      // in
file_put_contents("$rt/js/vendor/jquery.js", '//');    // out — not recursive, third-party
file_put_contents("$rt/js/thing.min.js", '//');        // out — minified
file_put_contents("$rt/lib/helper.php", '<?php');      // in
file_put_contents("$rt/lib/jbrowse/deep.php", '<?php');// in — recursion matters
file_put_contents("$rt/includes/inc.php", '<?php');    // in
file_put_contents("$rt/admin/api/ep.php", '<?php');    // in
file_put_contents("$rt/api/jbrowse2/pub.php", '<?php'); // in — public endpoints (missing until 2026-10-29)
file_put_contents("$rt/root.php", '<?php');            // in — top-level script
file_put_contents("$rt/docs/function_registry.json", '{}'); // out — generated output

$js_files  = array_map('basename', moop_registry_source_files('js',  $rt));
$php_files = array_map('basename', moop_registry_source_files('php', $rt));
sort($js_files);

ok($js_files === ['app.js', 'mod.js'],
   'JS registry watches js/ and js/modules/ only — not vendor/, not *.min.js');
ok(in_array('deep.php', $php_files) && in_array('inc.php', $php_files) && in_array('ep.php', $php_files),
   'PHP registry recurses lib/, includes/ and admin/api/');
ok(in_array('pub.php', $php_files), 'PHP registry scans api/ — a function used only by an endpoint is not "unused"');
ok(in_array('root.php', $php_files), 'PHP registry includes top-level scripts');
ok(!in_array('function_registry.json', $php_files), 'PHP registry excludes its own generated output');

// The bug this whole group exists for: the two sets must not bleed into each other.
$js_has_php  = array_filter($js_files,  fn($f) => substr($f, -4) === '.php');
$php_has_js  = array_filter($php_files, fn($f) => substr($f, -3) === '.js');
ok(empty($js_has_php), 'no PHP file can make the JavaScript registry look stale');
ok(empty($php_has_js), 'no JavaScript file can make the PHP registry look stale');

// Depth-first cleanup: files first, then directories from the deepest up.
foreach (["$rt/*/*/*", "$rt/*/*", "$rt/*"] as $pattern) {
    foreach (glob($pattern) ?: [] as $path) {
        if (is_file($path)) unlink($path);
    }
}
foreach (['js/modules','js/vendor','lib/jbrowse','admin/api','api/jbrowse2','js','lib','includes','admin','api','docs'] as $d) {
    @rmdir("$rt/$d");
}
@rmdir($rt);

// ----------------------------------------------------------------------------
group('JBrowse reconciliation — orphan detection vs. an unavailable data directory');

// getOrphanedJBrowseRegistrations() walks the derived JBrowse artifacts back to their
// source. It takes the organisms path as an argument, so an unreachable data directory
// can be simulated without touching the real one.
$_jb_total = countJBrowseRegistrations();
if ($_jb_total < 2) {
    ok(true, 'skipped — needs at least 2 JBrowse registrations on this deployment');
} else {
    $_org_path = ConfigManager::getInstance()->getPath('organism_data');

    // Healthy: source data present. Any orphan here is a real finding, not a false positive.
    $_orphans_ok = getOrphanedJBrowseRegistrations($_org_path);
    ok(count($_orphans_ok) < $_jb_total,
       'with data present, not every registration is reported orphaned');

    // Unavailable data directory (unmounted share, wrong organism_data path): every
    // registration looks broken at once. That is ONE infrastructure problem, and the
    // systemic flag is what stops the UI offering to unregister all of them.
    $_orphans_gone = getOrphanedJBrowseRegistrations('/nonexistent/mount/organisms');
    ok(count($_orphans_gone) === $_jb_total,
       'with the data directory unavailable, every registration is detected');
    ok(($_jb_total > 1 && count($_orphans_gone) === $_jb_total) === true,
       'that case is flagged as systemic, not as N separate broken assemblies');
    ok(($_jb_total > 1 && count($_orphans_ok) === $_jb_total) === false,
       'the healthy case is NOT flagged as systemic');
}

// ----------------------------------------------------------------------------
group('editable config — admin-page settings actually reach the app');

// ConfigManager merges config_editable.json over site_config.php defaults, but ONLY for
// keys in its $editableConfigKeys whitelist. A settings page whose key is missing from
// that list writes to disk and is then silently ignored — the page reports a clean save
// while nothing changes. That is exactly what happened to blast_linkouts.
$cfgtmp = sys_get_temp_dir() . '/moop_cfgtest_' . getmypid();
@mkdir($cfgtmp);
copy("$BASE/config/site_config.php",  "$cfgtmp/site_config.php");
copy("$BASE/config/tools_config.php", "$cfgtmp/tools_config.php");
file_put_contents("$cfgtmp/config_editable.json", json_encode([
    'blast_linkouts' => [
        'gene_page_label' => 'SMOKE_LABEL',
        'external'        => [['label' => 'SmokeLink', 'url_template' => 'https://example.org/{fasta_id}']],
    ],
], JSON_PRETTY_PRINT));

// A second, non-singleton instance so the live config loaded above is left untouched.
$cm2 = (new ReflectionClass('ConfigManager'))->newInstanceWithoutConstructor();
$cm2->initialize("$cfgtmp/site_config.php", "$cfgtmp/tools_config.php");
$bl = $cm2->getArray('blast_linkouts', []);

ok(($bl['gene_page_label'] ?? null) === 'SMOKE_LABEL',
   'a saved blast_linkouts label overrides the site_config default');
ok(count($bl['external'] ?? []) === 1,
   'saved external BLAST linkouts are loaded, not discarded');
ok(($bl['jbrowse_hsp_max_link'] ?? null) === 10,
   'sub-keys the admin never saved keep their site_config default (deep merge)');

// BLAST's limits, measured 2026-10-27: 12.7 MB of XML was a 502 (the results page needs ~4x the
// XML), so the refusal threshold is 5 MB, not the 20 that let it through; Maximum Hits has a ceiling.
ok($cm2->getInt('blast_max_output_mb') === 5 && $cm2->getInt('blast_max_hits') === 1000,
   'BLAST defaults: results over 5 MB of XML refused (20 crashed the page), at most 1,000 hits');

// The BLAST queue settings (Site Configuration -> BLAST Queue) must survive the whitelist.
$_qsave = $cm2->saveEditableConfig(['blast_max_runtime' => 99, 'blast_queue_max_wait' => 33,
    'blast_memory_budget_mb' => 2048, 'blast_max_concurrent' => 3, 'blast_max_output_mb' => 15, 'blast_max_hits' => 250], $cfgtmp);
$cm3 = (new ReflectionClass('ConfigManager'))->newInstanceWithoutConstructor();
$cm3->initialize("$cfgtmp/site_config.php", "$cfgtmp/tools_config.php");
ok(($_qsave['success'] ?? false)
   && $cm3->getInt('blast_max_runtime') === 99 && $cm3->getInt('blast_queue_max_wait') === 33
   && $cm3->getInt('blast_memory_budget_mb') === 2048 && $cm3->getInt('blast_max_concurrent') === 3
   && $cm3->getInt('blast_max_output_mb') === 15 && $cm3->getInt('blast_max_hits') === 250,
   'saved BLAST queue settings are loaded back, not dropped by the whitelist');

require_once "$BASE/lib/functions_tools.php";
// Tools switched off per site (cuttingclass step 1). OPT-IN: a site that never sets
// tools_disabled must get every tool, exactly as before.
$_td = sys_get_temp_dir() . '/moop_tooltest_' . getmypid();
@mkdir($_td);
copy("$BASE/config/site_config.php",  "$_td/site_config.php");
copy("$BASE/config/tools_config.php", "$_td/tools_config.php");
file_put_contents("$_td/config_editable.json", '{}');
$_tnew = function () use ($_td) {
    $c = (new ReflectionClass('ConfigManager'))->newInstanceWithoutConstructor();
    $c->initialize("$_td/site_config.php", "$_td/tools_config.php");
    return $c;
};
$_t0 = $_tnew();
// A tool with an 'available_if' check is hidden where the site lacks its data (the Anatomical
// Expression Search without curations) -- that is not "switched off", and it depends on the host:
// CI has no data, this server does. So: nothing switched off, and anything missing is missing for
// lack of data only.
$_tall = $_t0->getAllTools(true);
$_tmissing = array_diff_key($_tall, $_t0->getAllTools());
ok(count($_tall) > 5 && !array_filter(array_keys($_tall), fn($id) => $_t0->isToolSwitchedOff((string) $id))
   && !array_filter($_tmissing, fn($t) => empty($t['available_if']))
   && $_t0->isToolEnabled('moopmart') && $_t0->isToolEnabled('genome_browser'),
   'tools_disabled unset: every tool is offered, as shipped (except one whose data this site lacks)');
ok(moop_disabled_tool_for_script($_t0, '/' . $_t0->getString('site') . '/tools/moopmart.php') === null,
   'tools_disabled unset: no tool page is turned away');
$_tsave = $_t0->saveEditableConfig(['tools_disabled' => ['moopmart', 'genome_browser', 'moopmart']], $_td);
$_t1 = $_tnew();
$_tids = array_keys($_t1->getAllTools());
ok(($_tsave['success'] ?? false) && !in_array('moopmart', $_tids, true) && !in_array('genome_browser', $_tids, true)
   && in_array('blast_search', $_tids, true) && count($_t1->getAllTools(true)) === count($_t0->getAllTools(true)),
   'switched-off tools leave the toolbox list; the rest stay; the full registry is still there for admin');
ok($_t1->getArray('tools_disabled') === ['moopmart', 'genome_browser'], 'a repeated id is saved once');
ok(!$_t1->isToolEnabled('moopmart') && $_t1->isToolEnabled('blast_search') && $_t1->isToolEnabled('no_such_tool'),
   'isToolEnabled: false only for a listed id (an unknown id is not "off")');
$_tsite = '/' . $_t1->getString('site');
ok(moop_disabled_tool_for_script($_t1, "$_tsite/tools/moopmart.php") === 'moopmart'
   && moop_disabled_tool_for_script($_t1, "$_tsite/jbrowse2.php") === 'genome_browser',
   "a switched-off tool's own page is turned away (404)");
$_t2 = $_tnew(); $_t0->saveEditableConfig(['tools_disabled' => ['anatomy_search', 'ontology_browser']], $_td); $_t2 = $_tnew();
// "On where it is on" must not depend on this host's data: both tools with also_paths also carry
// an 'available_if' data check, and on a bare checkout (CI) there are no ontologies, so the tool
// is off for lack of data and its scripts are rightly turned away. Drop the data check on $_t1 so
// the case tests what it names -- switched on -> served. (The data gate is tested above.)
$_tprop = new ReflectionProperty('ConfigManager', 'tools'); $_tprop->setAccessible(true);
$_tlist = $_tprop->getValue($_t1); unset($_tlist['ontology_browser']['available_if']); $_tprop->setValue($_t1, $_tlist);
ok(moop_disabled_tool_for_script($_t2, "$_tsite/api/anatomy_records.php") === 'anatomy_search'
   && moop_disabled_tool_for_script($_t2, "$_tsite/api/anatomy_records_download.php") === 'anatomy_search'
   && moop_disabled_tool_for_script($_t2, "$_tsite/tools/ontology_term.php") === 'ontology_browser'
   && moop_disabled_tool_for_script($_t2, "$_tsite/api/ontology_children.php") === 'ontology_browser'
   && moop_disabled_tool_for_script($_t1, "$_tsite/tools/ontology_term.php") === null,
   "a switched-off tool's other scripts (also_paths: its API, term pages) are turned away too; on where it is on");
$_t0->saveEditableConfig(['tools_disabled' => ['moopmart', 'genome_browser']], $_td);
ok(moop_disabled_tool_for_script($_t1, "$_tsite/tools/blast.php") === null
   && moop_disabled_tool_for_script($_t1, "$_tsite/api/moopmart_export.php") === null
   && moop_disabled_tool_for_script($_t1, "/elsewhere/tools/moopmart.php") === null,
   'other tools, endpoints that are no tool\'s page, and another site\'s path are untouched');
ok(($_t1->saveEditableConfig(['tools_disabled' => ['moopmart', 'rm -rf']], $_td)['success'] ?? true) === false
   && $_tnew()->getArray('tools_disabled') === ['moopmart', 'genome_browser'],
   'an unknown tool id is refused and nothing is saved');

// The settings change log (2026-12-08): every save appends a line to <metadata_path>/change_log/
// site_config.log -- site data, beside Manage Groups' log -- and a log that cannot be written is SAID,
// not silenced. It used to go into the code folder (<site>/change_log), where simrbase's web server
// cannot write: no save there was ever logged, and nothing showed it.
$_lg = $_tnew(); $_lgp = new ReflectionProperty($_lg, 'config'); $_lgp->setAccessible(true);
$_lgc = $_lgp->getValue($_lg); $_lgc['metadata_path'] = "$_td/meta"; $_lgp->setValue($_lg, $_lgc);
$_lgold = dirname($_td) . '/change_log/site_config.log';   // where the old code wrote (dirname of the config folder)
$_lgsz = is_file($_lgold) ? filesize($_lgold) : -1;
$_lgr = $_lg->saveEditableConfig(['tools_disabled' => ['moopmart']], $_td);
$_lgf = "$_td/meta/change_log/site_config.log";
clearstatcache();
ok(($_lgr['success'] ?? false) && ($_lgr['log_warning'] ?? 'x') === '' && is_file($_lgf)
   && preg_match('/UPDATE by \S+ \| Changed: tools_disabled \(1 entries\)$/', trim((string) file_get_contents($_lgf)))
   && (fileperms($_lgf) & 0007) === 0 && (is_file($_lgold) ? filesize($_lgold) : -1) === $_lgsz,
   'settings change log: written under metadata_path (not the code folder), says who, not world-readable');
$_lgc['metadata_path'] = "$_td/meta/change_log/site_config.log/not_a_dir"; $_lgp->setValue($_lg, $_lgc);
$_lgel = ini_set('error_log', '/dev/null');   // the failure is also sent to the error log -- expected here
$_lgr = $_lg->saveEditableConfig(['tools_disabled' => ['genome_browser']], $_td);
ini_set('error_log', (string) $_lgel);
ok(($_lgr['success'] ?? false) && ($_lgr['log_warning'] ?? '') !== '' && strpos($_lgr['message'], 'change log could not be written') !== false,
   'settings change log: when it cannot be written the save still succeeds, and the message SAYS the log failed');

// Search-results columns: the admin page's list (moop_result_columns) must match the browser's
// (RESULT_COLUMNS in js/modules/shared-results-table.js) -- same keys, same shipped defaults.
$_js = (string) file_get_contents(dirname(__DIR__) . '/js/modules/shared-results-table.js');
$_js = substr($_js, strpos($_js, 'const RESULT_COLUMNS = ['));
$_js = substr($_js, 0, strpos($_js, "\n];"));
$_jscols = [];
foreach (preg_split("/\n    \{/", $_js) as $_blk) {
    if (preg_match("/key: '([a-z_]+)'/", $_blk, $_m)) $_jscols[$_m[1]] = !preg_match('/hidden: true/', $_blk);
}
unset($_jscols['select'], $_jscols['feature_id']);
$_phpcols = array_map(fn($c) => $c[1], moop_result_columns());
ok($_jscols === $_phpcols, 'moop_result_columns() matches the JS column registry (keys, order and shipped defaults)'
   . ($_jscols === $_phpcols ? '' : ': JS ' . json_encode($_jscols) . ' vs PHP ' . json_encode($_phpcols)));
$_cs = $_tnew()->saveEditableConfig(['search_results_columns' => ['assembly' => false, 'species' => true, 'name' => true, 'bogus' => false, 'type' => 'no']], $_td);
$_cm = $_tnew();
$_rr = new ReflectionProperty(ConfigManager::class, 'instance'); $_rr->setAccessible(true); $_prev = $_rr->getValue(); $_rr->setValue(null, $_cm);
ok(($_cs['success'] ?? false) && moop_result_column_overrides() === ['assembly' => false, 'species' => true],
   'column overrides keep only real changes: unknown keys, non-booleans and same-as-default are dropped');
$_rr->setValue(null, $_prev);

// Site-data backup: copies of items no longer on the site move to archived/, never deleted (2026-11-06).
require_once dirname(__DIR__) . '/lib/housekeeping.php';
$_bk = sys_get_temp_dir() . '/moop_bk_' . getmypid();
foreach (['organisms/Kept', 'organisms/Retired', 'metadata/pages', 'config'] as $_dd) @mkdir("$_bk/$_dd", 0750, true);
foreach (['organisms/Kept/organism.json', 'organisms/Retired/organism.json', 'metadata/pages/welcome.json',
          'metadata/pages/old.json', 'config/config_editable.json'] as $_ff) file_put_contents("$_bk/$_ff", '{}');
$_wanted = ['organisms/Kept/organism.json', 'metadata/pages/welcome.json', 'config/config_editable.json'];
$_r = housekeeping_archive_stale_backups($_bk, $_wanted, ['organisms/*/organism.json' => 1, 'metadata/pages/*.json' => 1]);
sort($_r['archived']);
ok($_r['archived'] === ['metadata/pages/old.json', 'organisms/Retired/organism.json'] && !$_r['failed'],
   'backup: a retired organism and a deleted page move to archived/');
ok(is_file("$_bk/archived/organisms/Retired/organism.json") && !is_dir("$_bk/organisms/Retired")
   && is_file("$_bk/organisms/Kept/organism.json") && is_file("$_bk/config/config_editable.json"),
   'backup: moved, not deleted; what the site still has stays put');
file_put_contents("$_bk/metadata/pages/old.json", '{"again":1}');
housekeeping_archive_stale_backups($_bk, $_wanted, ['metadata/pages/*.json' => 1]);
ok(count(glob("$_bk/archived/metadata/pages/old*.json")) === 2, 'backup: a second archived copy gets a date, the first is kept');
$_r = housekeeping_archive_stale_backups($_bk, [], ['organisms/*/organism.json' => 0]);
ok($_r['archived'] === [] && is_file("$_bk/organisms/Kept/organism.json"),
   'backup: when no organisms were found this run (folder unreadable), nothing is archived');
@mkdir("$_bk/images/banners", 0750, true);
file_put_contents("$_bk/images/banners/gone.png", 'x'); file_put_contents("$_bk/images/banners/kept.png", 'x'); file_put_contents("$_bk/images/keep.png", 'x');
$_r = housekeeping_archive_stale_backups($_bk, ['images/keep.png', 'images/banners/kept.png'], ['images/*' => 1, 'images/*/*' => 1]);
ok($_r['archived'] === ['images/banners/gone.png'] && is_file("$_bk/images/keep.png") && is_file("$_bk/images/banners/kept.png"),
   'backup: a removed image is archived; a folder is never moved, only files');
exec('rm -rf ' . escapeshellarg($_bk));

// Site Configuration stores only what differs from the shipped default (2026-11-06): saving the
// form used to store every field it showed, freezing the defaults of the day into the site.
$_d = $_tnew();
ok($_d->isShippedDefault('blast_max_runtime', '150') && $_d->isShippedDefault('blast_max_runtime', 150)
   && !$_d->isShippedDefault('blast_max_runtime', '151'), 'isShippedDefault: "150" and 150 are the shipped default, 151 is not');
ok($_d->isShippedDefault('theme_colors', []) && $_d->isShippedDefault('technical_panels', 'show')
   && !$_d->isShippedDefault('no_such_key', ''), 'empty list and text defaults match; a key that ships nothing never does');
[$_keep, $_drop] = $_d->pruneShippedDefaults(['blast_max_runtime' => '150', 'blast_max_hits' => '2000',
                                               'theme_colors' => [], 'turnstile' => $_d->getArray('turnstile')]);
ok(array_keys($_keep) === ['blast_max_hits', 'turnstile'] && $_drop === ['blast_max_runtime', 'theme_colors'],
   'prune: defaults dropped, real changes kept, merged settings (turnstile) never pruned');
// Turnstile: an EMPTY site key saved from the form must not blank one kept in secrets.php
// (cuttingclass 2026-11-09: the key was in secrets.php, the saved box was "", and the empty value
// won -- Turnstile would have checked no one once switched on). A key typed in the box still wins.
$_tsav = file_get_contents("$_td/config_editable.json");
file_put_contents("$_td/secrets.php", "<?php return ['turnstile' => ['site_key' => '0xFROMSECRETS', 'secret_key' => '0xSECRET']];");
file_put_contents("$_td/config_editable.json", '{"turnstile":{"enabled":false,"site_key":""}}');
$_tsc = $_tnew()->getArray('turnstile');
ok(($_tsc['site_key'] ?? '') === '0xFROMSECRETS' && ($_tsc['secret_key'] ?? '') === '0xSECRET',
   'Turnstile: an empty site-key box keeps the key from secrets.php');
file_put_contents("$_td/config_editable.json", '{"turnstile":{"enabled":false,"site_key":"0xFROMBOX","secret_key":"0xSTALE"}}');
$_tsc = $_tnew()->getArray('turnstile');
ok(($_tsc['site_key'] ?? '') === '0xFROMBOX' && ($_tsc['secret_key'] ?? '') === '0xSECRET',
   'Turnstile: a site key typed in the box wins; the secret only ever comes from secrets.php');
unlink("$_td/secrets.php"); file_put_contents("$_td/config_editable.json", $_tsav);
file_put_contents("$_td/config_editable.json", json_encode(['blast_max_runtime' => '150', 'blast_max_hits' => '2000', 'tools_disabled' => ['moopmart', 'genome_browser']]));
$_d->saveEditableConfig($_keep, $_td, $_drop);
$_onfile = json_decode((string) file_get_contents("$_td/config_editable.json"), true);
ok(!array_key_exists('blast_max_runtime', $_onfile) && ($_onfile['blast_max_hits'] ?? '') === '2000'
   && ($_onfile['tools_disabled'] ?? null) === ['moopmart', 'genome_browser'],
   'save: a value back at its default leaves the file (follows the default again); other keys untouched');
ok($_tnew()->getInt('blast_max_runtime', 0) === 150, 'and reading it gives the shipped default');

// A structured setting not in saveEditableConfig's hand-kept list must still save. 'primer_maker'
// (Admin -> Primer Maker) crashed every save with trim(array) on 2026-11-06.
$_pm = ['cards_off' => ['qpcr'], 'default' => 'c_wish', 'order' => [], 'custom' => [['id' => 'c_wish', 'label' => ['en' => 'WISH'], 'size_range' => '1000-2500']]];
$_pmsave = $_tnew()->saveEditableConfig(['primer_maker' => $_pm], $_td);
ok(($_pmsave['success'] ?? false) && $_tnew()->getArray('primer_maker') === $_pm,
   'a structured setting (primer_maker) saves and reads back unchanged');
ok($_tnew()->getArray('tools_disabled') === ['moopmart', 'genome_browser'],
   'saving one setting leaves the others as they were');

// Menu and toolbox from the registry, ordered and labelled per site (cuttingclass step 1c).
// OPT-IN: no tools_layout = today's menu exactly (the render comparison checks the HTML).
$_t2 = $_tnew();   // tools_disabled = moopmart, genome_browser (saved above)
$_menu = fn($c) => array_map(fn($i) => $i['type'] === 'divider' ? '|' : $i['id'] . '=' . $i['label'], $c->getToolsMenu());
ok($_t2->defaultToolsMenuOrder() === ['genome_browser', '|', 'annotation_search', 'moopmart', 'expression', 'anatomy_search', 'crosswalk', 'ontology_browser', 'blast_search',
                                      'primer_blast', 'primer_maker', 'download_fasta', 'downloads'],
   'default menu = the hand-written one it replaced: Genome Browser, a divider, then the rest in order');
// A menu link can point at a TOOL (planosphere's "Our Tools" -> Ontology Browser, 2026-11-11): its
// address comes from the registry, so it follows the link prefix; a malformed id is refused.
ok(ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'Browse'], 'to' => ['tool' => 'ontology_browser']]]) === null
   && ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'X'], 'to' => ['tool' => '../evil']]]) !== null,
   'menu: a link to a tool is valid; a malformed tool id is refused');
$_ml = new ReflectionMethod($_t2, 'menuLink'); $_ml->setAccessible(true);
ok(($_ml->invoke($_t2, ['type' => 'link', 'label' => ['en' => 'B'], 'to' => ['tool' => 'blast_search']], 'en')['href'] ?? '') === moop_url_base() . '/tools/blast.php'
   && $_ml->invoke($_t2, ['type' => 'link', 'label' => ['en' => 'M'], 'to' => ['tool' => 'moopmart']], 'en') === null
   && $_ml->invoke($_t2, ['type' => 'link', 'label' => ['en' => 'N'], 'to' => ['tool' => 'no_such_tool']], 'en') === null,
   'menu: a tool link resolves to its page; a switched-off or unknown tool is not shown');
// A menu link can name another site the way content pages do ({simrbase}/...), so that site moving is
// one setting (2026-11-16: planosphere's Ontology Browser link was a typed-out simrbase-dev address).
$_tls = $_tnew(); $_tls->saveEditableConfig(['linked_sites' => ['simrbase' => 'https://sb.example.org/moop/']], $_td);
$_tls = $_tnew();
ok(ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'O'], 'to' => ['url' => '{simrbase}/tools/ontology_browser.php?o=PLANA']]]) === null
   && ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'O'], 'to' => ['url' => '{simrbase}']]]) === null
   && ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'O'], 'to' => ['url' => '{sim rbase}/x']]]) !== null
   && ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'O'], 'to' => ['url' => '{simrbase}x']]]) !== null,
   'menu: a {site} link is valid only as {name} then / ? # or nothing');
$_lk = $_ml->invoke($_tls, ['type' => 'link', 'label' => ['en' => 'O'], 'to' => ['url' => '{SimrBase}/tools/ontology_browser.php?o=PLANA']], 'en');
ok(($_lk['href'] ?? '') === 'https://sb.example.org/moop/tools/ontology_browser.php?o=PLANA' && $_lk['external'] === true
   && $_ml->invoke($_tls, ['type' => 'link', 'label' => ['en' => 'X'], 'to' => ['url' => '{nosuch}/x']], 'en') === null,
   'menu: {simrbase} becomes the Linked sites address (trailing slash dropped); an unknown site drops the link');
ok(($_menu($_t2)[0] ?? '') === 'annotation_search=Annotation Search' && !in_array('|', $_menu($_t2), true),
   'a switched-off tool leaves the menu, and its divider does not lead it');
$_lsave = $_t2->saveEditableConfig(['tools_layout' => [
    'menu' => ['blast_search', '|', '|', 'primer_maker', '|'], 'toolbox' => ['primer_maker', 'blast_search'],
    'labels' => ['blast_search' => ['menu' => 'BLAST', 'toolbox' => 'Run BLAST']]]], $_td);
$_t3 = $_tnew();
ok(($_lsave['success'] ?? false) && $_menu($_t3) === ['blast_search=BLAST', '|', 'primer_maker=Primer Maker'],
   'a saved menu: its order, its labels, and dividers never doubled or trailing');
foreach ([['mode' => 'page'], ['mode' => 'page', 'page' => '../users'], ['mode' => 'carousel', 'page' => 'x'], 'home'] as $_badh) {
    ok(($_t3->saveEditableConfig(['home' => $_badh], $_td)['success'] ?? true) === false, 'home refused: ' . json_encode($_badh));
}
ok(($_t3->saveEditableConfig(['home' => ['mode' => 'page', 'page' => 'about-us']], $_td)['success'] ?? false), 'home: a page instead, saved');
ok($_t3->toolboxOrder() === ['primer_maker', 'blast_search'] && $_t3->toolLabel('blast_search', 'toolbox') === 'Run BLAST'
   && $_t3->toolLabel('primer_maker', 'toolbox') === $_t3->getAllTools(true)['primer_maker']['name'],
   'a saved toolbox order and label; a tool without one keeps its registry name');
foreach ([['menu' => ['no_such_tool']], ['menu' => ['blast_search', 'blast_search']], ['toolbox' => ['|']],
          ['labels' => ['blast_search' => ['menu' => str_repeat('x', 61)]]], ['colour' => 'red']] as $_bad) {
    ok(($_t3->saveEditableConfig(['tools_layout' => $_bad], $_td)['success'] ?? true) === false,
       'tools_layout refused: ' . json_encode($_bad));
}
ok($_menu($_tnew()) === ['blast_search=BLAST', '|', 'primer_maker=Primer Maker'], 'and a refused layout changed nothing');
// Grouped menu (2026-11-19): '#Text' headings + a line of text per tool, both OPT-IN. A heading
// with nothing under it (its tools switched off) is dropped, and replaces a divider just before it.
$_menu2 = fn($c) => array_map(fn($i) => $i['type'] === 'divider' ? '|' : ($i['type'] === 'heading' ? '#' . $i['label'] : $i['id'] . ($i['blurb'] !== '' ? '+' : '')), $c->getToolsMenu());
ok(!array_filter($_t3->getToolsMenu(), fn($i) => ($i['blurb'] ?? '') !== '' || $i['type'] === 'heading'),
   'grouped menu: a site that never turned it on gets no headings and no lines of text');
$_gsave = $_t3->saveEditableConfig(['tools_layout' => ['menu_blurbs' => true,
    'menu' => ['#Browse', 'genome_browser', 'moopmart', '|', '#Sequences', 'blast_search', '#Empty', '#Export', 'downloads']]], $_td);
ok(($_gsave['success'] ?? false) && $_menu2($_tnew()) === ['#Sequences', 'blast_search+', '#Export', 'downloads+'],
   'grouped menu: headings and lines of text; a heading whose tools are all off (Browse, Empty) is dropped, and so is the divider before a heading');
ok(count($_tnew()->suggestedGroupedMenuOrder()) > 0 && ($_tnew()->suggestedGroupedMenuOrder()[0] ?? '') === '#Browse & search'
   && !array_diff(array_filter($_t2->defaultToolsMenuOrder(), fn($x) => $x !== '|'), $_tnew()->suggestedGroupedMenuOrder()),
   'suggested groups start with a heading and keep every tool of the default menu');
foreach ([['menu' => ['#']], ['menu' => ['#' . str_repeat('x', 41)]], ['menu' => ['#<b>x</b>']], ['menu_blurbs' => 'yes'], ['toolbox' => ['#Seq']]] as $_bad) {
    ok(($_t3->saveEditableConfig(['tools_layout' => $_bad], $_td)['success'] ?? true) === false,
       'tools_layout refused: ' . json_encode($_bad));
}
$_t3->saveEditableConfig(['tools_layout' => []], $_td);
$_t4 = $_tnew();
ok($_t4->toolsMenuOrder() === $_t4->defaultToolsMenuOrder() && $_t4->toolboxOrder() === null,
   'saving an empty layout = back to the shipped defaults');
exec('rm -rf ' . escapeshellarg($_td));

// saveEditableConfig() rebuilds the file from the same whitelist, so an unlisted key is
// deleted the next time any other admin settings page is saved.
$saved = $cm2->saveEditableConfig(['siteTitle' => 'Smoke Title'], $cfgtmp);
$after = json_decode(file_get_contents("$cfgtmp/config_editable.json"), true);
ok(!empty($saved['success']),
   'saving unrelated site settings succeeds');
ok(($after['blast_linkouts']['gene_page_label'] ?? null) === 'SMOKE_LABEL',
   'saving unrelated site settings preserves blast_linkouts');

array_map('unlink', glob("$cfgtmp/*") ?: []); @rmdir($cfgtmp);

// ----------------------------------------------------------------------------
group('BLAST programs — the dropdown and the JS filter must know the same set');

require_once dirname(__DIR__) . '/lib/blast_functions.php';

$programs = blast_programs();
ok(count($programs) >= 6, 'blast_programs() defines the program list');

foreach ($programs as $pid => $prog) {
    ok(!empty($prog['label']) && !empty($prog['summary']) && !empty($prog['when'])
       && !empty($prog['query']) && !empty($prog['db']),
       "$pid declares label, summary, query, db and when");
}

// js/modules/utilities.js partitions the programs by the query type they accept, and
// filterBlastPrograms() disables everything not in the matching list. A program in
// NEITHER list is therefore disabled for protein AND for nucleotide — permanently
// unreachable. That is not hypothetical: it is exactly how blastn-short was greyed
// out for the nucleotide queries it exists to serve, per the comment in that file.
//
// Adding a program is now a one-line edit to blast_programs(), which makes it EASIER
// to reintroduce, so the invariant is asserted rather than trusted.
$utils = file_get_contents(dirname(__DIR__) . '/js/modules/utilities.js');
$list = function ($name) use ($utils) {
    if (!preg_match('/const ' . $name . '\s*=\s*\[([^\]]*)\]/', $utils, $m)) {
        return null;
    }
    return array_values(array_filter(array_map(
        fn($s) => trim($s, " \t'\"" ),
        explode(',', $m[1])
    ), fn($s) => $s !== ''));
};

$protein_progs    = $list('proteinPrograms');
$nucleotide_progs = $list('nucleotidePrograms');

ok(is_array($protein_progs) && is_array($nucleotide_progs),
   'both program lists are found in js/modules/utilities.js');

foreach (array_keys($programs) as $pid) {
    $in = (int)in_array($pid, $protein_progs ?? [], true)
        + (int)in_array($pid, $nucleotide_progs ?? [], true);
    ok($in === 1, "$pid appears in exactly one JS query-type list (found in $in)");
}

// The reverse direction too: a JS list naming a program the page no longer offers is
// dead weight, and hides the fact that the real one was never added.
foreach (array_merge($protein_progs ?? [], $nucleotide_progs ?? []) as $pid) {
    ok(isset($programs[$pid]), "JS list entry '$pid' is a program the page actually offers");
}

// A SECOND partition, in updateDatabaseList() (js/blast-manager.js), splits the same programs by the kind of
// DATABASE they can search — which is not the same split as the query type above
// (tblastn takes a protein query but a nucleotide database, and sits on opposite sides
// of the two lists). Its fallback is `return true`, so a program in neither list is not
// disabled: it silently offers every database including the incompatible ones. That
// fails quietly rather than loudly, which is why it is worth asserting.
// updateDatabaseList() lives in js/blast-manager.js (moved from utilities.js 2026-11-16).
$blast_mgr = file_get_contents(dirname(__DIR__) . '/js/blast-manager.js');
$db_protein = null; $db_nucleotide = null;
if (preg_match('/\[([^\]]*)\]\.includes\(program\)\)\s*return db\.type === \x27protein\x27/', $blast_mgr, $m)) {
    $db_protein = array_map(fn($s) => trim($s, " \t'\""), explode(',', $m[1]));
}
if (preg_match('/\[([^\]]*)\]\.includes\(program\)\)\s*return db\.type === \x27nucleotide\x27/', $blast_mgr, $m)) {
    $db_nucleotide = array_map(fn($s) => trim($s, " \t'\""), explode(',', $m[1]));
}

ok(is_array($db_protein) && is_array($db_nucleotide),
   'both database-compatibility lists are found in updateDatabaseList()');

foreach (array_keys($programs) as $pid) {
    $in = (int)in_array($pid, $db_protein ?? [], true)
        + (int)in_array($pid, $db_nucleotide ?? [], true);
    ok($in === 1, "$pid appears in exactly one JS database-type list (found in $in)");
}

// ----------------------------------------------------------------------------
group('group/taxonomy suggestions — curated groups drifting from the tree');

require_once "$BASE/lib/group_taxonomy_check.php";

// Hermetic fixture: 3 "bats" under Chiroptera, 2 anemones under Actiniaria, all inside
// Metazoa. No site data is read.
$gt_tree = ['name' => 'Life', 'children' => [
    ['name' => 'Metazoa', 'children' => [
        ['name' => 'Chordata', 'children' => [
            ['name' => 'Chiroptera', 'children' => [
                ['name' => 'Bat one',   'organism' => 'Bat_one'],
                ['name' => 'Bat two',   'organism' => 'Bat_two'],
                ['name' => 'Bat three', 'organism' => 'Bat_three'],
            ]],
        ]],
        ['name' => 'Cnidaria', 'children' => [
            ['name' => 'Actiniaria', 'children' => [
                ['name' => 'Anemone one', 'organism' => 'Anemone_one'],
                ['name' => 'Anemone two', 'organism' => 'Anemone_two'],
            ]],
        ]],
    ]],
]];

$mk = function ($org, $groups) {
    return ['organism' => $org, 'assembly' => 'GCA_1', 'gene_set' => 'gs1', 'groups' => $groups];
};

// All three bats tagged: nothing to suggest.
$gt_clean = [
    $mk('Bat_one', ['Bats']), $mk('Bat_two', ['Bats']), $mk('Bat_three', ['Bats']),
    $mk('Anemone_one', ['Cnidaria']), $mk('Anemone_two', ['Cnidaria']),
];
$r = moop_gt_compute($gt_clean, $gt_tree);
ok(count($r['suggestions']) === 0,          'a consistent set produces no suggestions');
ok(isset($r['groups_checked']['Bats']) && $r['groups_checked']['Bats']['rank'] === 'Chiroptera',
                                            'informal group "Bats" is matched to the Chiroptera rank by cover');
ok(($r['groups_checked']['Bats']['basis'] ?? '') === 'cover',
                                            'that match is recorded as basis=cover, not name');

// One bat left untagged — the case a NAME-based check can never see, because no group
// is called "Chiroptera".
$gt_missing = [
    $mk('Bat_one', ['Bats']), $mk('Bat_two', ['Bats']), $mk('Bat_three', ['Bats']),
    $mk('Bat_four', []),
];
$gt_tree_4 = $gt_tree;
$gt_tree_4['children'][0]['children'][0]['children'][0]['children'][] =
    ['name' => 'Bat four', 'organism' => 'Bat_four'];
$r = moop_gt_compute($gt_missing, $gt_tree_4);
ok(count($r['suggestions']) === 1,          'an untagged organism under the cover rank is suggested');
ok(($r['suggestions'][0]['group'] ?? '') === 'Bats',
                                            'the suggestion names the GROUP (Bats), never the rank');
ok(($r['suggestions'][0]['organism'] ?? '') === 'Bat_four',
                                            'the suggestion names the untagged organism');

// A group whose name IS a rank: the Scolanthus/Cnidaria shape.
$gt_name = [
    $mk('Anemone_one', ['Cnidaria']),
    $mk('Anemone_two', []),
];
$r = moop_gt_compute($gt_name, $gt_tree);
$named = array_values(array_filter($r['suggestions'], function ($s) { return $s['group'] === 'Cnidaria'; }));
ok(count($named) === 1 && $named[0]['basis'] === 'name',
                                            'a group named after a rank is checked by name');

// Guard: a small, polyphyletic group must NOT drag in its whole containing rank.
// "Odd pair" = one bat + one anemone, jointly contained only by Metazoa (5 organisms).
$gt_poly = [
    $mk('Bat_one', ['Odd pair']), $mk('Anemone_one', ['Odd pair']),
    $mk('Bat_two', []), $mk('Bat_three', []), $mk('Anemone_two', []),
];
$r = moop_gt_compute($gt_poly, $gt_tree);
$poly = array_filter($r['suggestions'], function ($s) { return $s['group'] === 'Odd pair'; });
ok(count($poly) === 0,                      'a 2-member polyphyletic group suggests nothing (Fish/Chordata guard)');
ok(!isset($r['groups_checked']['Odd pair']),'…and that group is not claimed as taxonomic at all');

// Guard: a single-member group must not adopt a broad rank as its cover.
$gt_single = [
    $mk('Bat_one', ['Solo']),
    $mk('Bat_two', []), $mk('Bat_three', []),
];
$r = moop_gt_compute($gt_single, $gt_tree);
$solo = array_filter($r['suggestions'], function ($s) { return $s['group'] === 'Solo'; });
ok(count($solo) === 0,                      'a 1-member group produces no cover suggestions');

// Dismissals suppress a suggestion without touching membership.
$ex = [['organism' => 'Bat_four', 'group' => 'Bats', 'reason' => 'deliberate', 'by' => 't', 'at' => 'now']];
$r  = moop_gt_compute($gt_missing, $gt_tree_4, $ex);
ok(count($r['suggestions']) === 0,          'a dismissed suggestion stops being suggested');
ok(count($r['dismissed']) === 1,            '…and is still listed as an accepted difference');
ok(($r['dismissed'][0]['reason'] ?? '') === 'deliberate',
                                            '…carrying the reason it was dismissed for');

// A suggestion must never name a group that does not exist, or the chip would ask the
// admin to tick a checkbox that is not there.
$r = moop_gt_compute($gt_missing, $gt_tree_4);
$existing = [];
foreach ($gt_missing as $e) { foreach ($e['groups'] as $g) { $existing[$g] = true; } }
$phantom = array_filter($r['suggestions'], function ($s) use ($existing) { return !isset($existing[$s['group']]); });
ok(count($phantom) === 0,                   'every suggested group already exists in the groups file');

// ----------------------------------------------------------------------------
group('track sheet → track JSON — no metadata column is dropped on the way');

// Registration reads a Google Sheet, GoogleSheetsParser turns each row into track data, and a
// track type copies the metadata fields it publishes into the track JSON. Until 2026-09-14 the
// parser silently lost six of them for EVERY track: headers were only lowercased, so
// "developmental-stage" became a key nothing read, and cleanTrackData() returned a fixed
// eight-field list without citation, project, accession, date or analyst. Nvec's sheet had
// 1,138 stage values and not one reached a track.
require_once dirname(__DIR__) . '/lib/jbrowse/GoogleSheetsParser.php';
require_once dirname(__DIR__) . '/lib/jbrowse/TrackTypes/BigWigTrack.php';

// Headers as the real sheet has them: mixed case, one hyphenated, Windows line endings.
$_ts_header = ['TRACK_ID', 'NAME', 'technique', 'CATEGORY', 'institute', 'source', 'experiment',
               'developmental-stage', 'tissue', 'condition', 'summary', 'citation', 'project',
               'accession', 'date', 'analyst', 'SCIPRJ', 'ACCESS', 'biosample', 'NGS_file', 'MLONG',
               'TRACK_PATH', 'Notes'];
$_ts_row    = ['t1.pos.bw', 'sample-1 +', 'RNASeq', 'Gene Expression', 'Institute A', 'Lab A',
               'Experiment A', '0hpf', '', 'time post fertilization', 'Summary A', 'PMID:1', 'PRJNA1',
               'SRR1', '2019-01-01', 'analyst-a', 'SCI-1', 'Public', 'SAMN1', 'ngs-1', 'MOLNG-1',
               'https://tracks.example.org/t1.pos.bw', ''];
$_ts_tsv    = implode("\t", $_ts_header) . "\r\n" . implode("\t", $_ts_row) . "\r\n";
$_ts_expect = [
    'technique' => 'RNASeq', 'institute' => 'Institute A', 'source' => 'Lab A',
    'experiment' => 'Experiment A', 'developmental_stage' => '0hpf',
    'condition' => 'time post fertilization', 'summary' => 'Summary A', 'citation' => 'PMID:1',
    'project' => 'PRJNA1', 'accession' => 'SRR1', 'date' => '2019-01-01', 'analyst' => 'analyst-a',
];

$_ts_parser = new GoogleSheetsParser();
$_ts_tracks = $_ts_parser->parseTracks($_ts_tsv, 'OrgA', 'GCA_1');
$_ts_track  = $_ts_tracks['regular'][0] ?? [];
ok(count($_ts_tracks['regular']) === 1, 'the sheet row parses to one track');
foreach ($_ts_expect as $_ts_f => $_ts_v) {
    ok(($_ts_track[$_ts_f] ?? null) === $_ts_v, "parser carries $_ts_f to the track data");
}

// parseTSV() is the other header path (column validation); it must normalize the same way.
$_ts_rows = $_ts_parser->parseTSV($_ts_tsv);
ok(array_key_exists('developmental_stage', $_ts_rows[0] ?? []),
   'parseTSV() reads the hyphenated header as developmental_stage too');

// End to end for the track type that matters most today, RNA-seq bigWigs: the fields must reach
// google_sheets_metadata in the JSON, and an empty cell must not be written at all. A stub
// resolver and dry_run keep it hermetic — no network, no file written.
$_ts_resolver = new class {
    public function isRemote($path) { return true; }
    public function toWebUri($path) { return $path; }
    public function toFilesystemPath($path) { return $path; }
    public function fileExists($path) { return false; }
};
ob_start();
(new BigWigTrack($_ts_resolver, ConfigManager::getInstance()))
    ->generate($_ts_track, 'OrgA', 'GCA_1', ['dry_run' => true]);
$_ts_out  = ob_get_clean();
$_ts_json = preg_match('/Metadata: (\{.*\})\s*$/s', $_ts_out, $_ts_m) ? json_decode($_ts_m[1], true) : null;
$_ts_gsm  = $_ts_json['metadata']['google_sheets_metadata'] ?? [];
ok(is_array($_ts_json), 'a BigWigTrack dry run emits the track JSON');
foreach (['developmental_stage', 'citation', 'project', 'accession', 'date', 'analyst'] as $_ts_f) {
    ok(($_ts_gsm[$_ts_f] ?? null) === $_ts_expect[$_ts_f], "the bigWig track JSON gets $_ts_f");
}
ok(!array_key_exists('tissue', $_ts_gsm), 'an empty sheet cell is not written as an empty field');

// Any column, any order, empty columns ignored. Until 2026-10-23 eleven track types each kept
// their own list of column names (three different lists), so a NEW column was silently dropped.
// Now every column that is not a control column is kept, by its header name.
$_nc_tsv = "Chip-Target\tTRACK_PATH\tUnused Empty\tNAME\tTRACK_ID\tStage\tAccess\tTechnique\n"
         . "H3K4me3\thttps://tracks.example.org/c1.bw\t\tChIP one\tc1\tembryo\tPublic\tChIPSeq\n";
$_nc = ($_ts_parser->parseTracks($_nc_tsv, 'OrgA', 'GCA_1')['regular'][0] ?? []);
ok(($_nc['sheet_metadata'] ?? null) === ['chip_target' => 'H3K4me3', 'stage' => 'embryo', 'technique' => 'ChIPSeq'],
   'a new column is kept by name, columns in any order, an empty column adds nothing');
ok(GoogleSheetsParser::sheetMetadata($_nc) === $_nc['sheet_metadata'], 'sheetMetadata() returns exactly those fields');
ok(!array_intersect(array_keys($_nc['sheet_metadata'] ?? []), GoogleSheetsParser::CONTROL_COLUMNS),
   'control columns (track id, name, path, access...) are not repeated as description');
ob_start();
(new BigWigTrack($_ts_resolver, ConfigManager::getInstance()))->generate($_nc, 'OrgA', 'GCA_1', ['dry_run' => true]);
$_nc_out = ob_get_clean();
$_nc_json = preg_match('/Metadata: (\{.*\})\s*$/s', $_nc_out, $_nc_m) ? json_decode($_nc_m[1], true) : null;
ok(($_nc_json['metadata']['google_sheets_metadata']['chip_target'] ?? null) === 'H3K4me3',
   'the new column reaches the track JSON with no code change');

// MAF tracks must be a flat JBrowse track config, like every other type. Until 2026-12-16 the
// builder wrapped type + adapter in a "config" key: JBrowse threw "TrackType 'undefined' not found"
// on every view of the assembly and the track never loaded (Petromyzon, Nothobranchius).
require_once dirname(__DIR__) . '/lib/jbrowse/TrackTypes/MAFTrack.php';
$_maf = (new MAFTrack(new PathResolver(ConfigManager::getInstance()), ConfigManager::getInstance()))->buildMetadata('https://tracks.example.org/OrgA/GCA_1/x.maf.bb', [
    'organism' => 'OrgA', 'assembly' => 'GCA_1', 'track_id' => 'x.maf.bb', 'browser_track_id' => 'track_x',
    'name' => 'Cactus', 'access_level' => 'PUBLIC', 'maf' => 'OrgA,Org A;OrgB,Org B',
]);
ok(!isset($_maf['config']) && ($_maf['type'] ?? null) === 'MafTrack' && ($_maf['adapter']['type'] ?? null) === 'BigMafAdapter'
   && ($_maf['trackId'] ?? null) === 'track_x' && ($_maf['assemblyNames'] ?? null) === ['OrgA_GCA_1'],
   'a MAF track is a flat JBrowse config: top-level type, adapter, trackId, assemblyNames');
ok(array_column($_maf['adapter']['samples'] ?? [], 'id') === ['OrgA', 'OrgB'] && ($_maf['metadata']['access_level'] ?? null) === 'PUBLIC',
   'the sheet\'s maf column becomes the species rows; access level kept in metadata');

$_mafrow = ($_ts_parser->parseTracks("TRACK_ID\tNAME\tACCESS\tTRACK_PATH\tmaf\n"
    . "x.maf.bb\tCactus\tPublic\thttps://tracks.example.org/x.maf.bb\tOrgA,Org A;OrgB,Org B\n", 'OrgA', 'GCA_1')['regular'][0] ?? []);
ok(($_mafrow['maf'] ?? null) === 'OrgA,Org A;OrgB,Org B' && !isset($_mafrow['sheet_metadata']['maf']),
   'the sheet\'s maf column reaches the track data (not as description) -- it was dropped until 2026-12-16');

// CATEGORY may be a folder path: "A / B / C" is three nested folders in JBrowse's track list.
ok(GoogleSheetsParser::categoryPath('Gene Expression / Reitzel Lab /  Light removal 2019') === ['Gene Expression', 'Reitzel Lab', 'Light removal 2019'],
   'a CATEGORY path becomes one folder per level, spaces tidied');
ok(GoogleSheetsParser::categoryPath('Gene Expression') === ['Gene Expression'], 'a plain category stays one folder, as before');
ok(GoogleSheetsParser::categoryPath('A //B/ ') === ['A', 'B'] && GoogleSheetsParser::categoryPath('', 'Quantitative') === ['Quantitative'],
   'empty levels are dropped; an empty cell gets the track type\'s default');
$_cp = $_nc; $_cp['category'] = 'Gene Expression / Reitzel Lab / Light removal 2019';
ob_start();
(new BigWigTrack($_ts_resolver, ConfigManager::getInstance()))->generate($_cp, 'OrgA', 'GCA_1', ['dry_run' => true]);
$_cp_out = ob_get_clean();
$_cp_json = preg_match('/Metadata: (\{.*\})\s*$/s', $_cp_out, $_cp_m) ? json_decode($_cp_m[1], true) : null;
ok(($_cp_json['category'] ?? null) === ['Gene Expression', 'Reitzel Lab', 'Light removal 2019'], 'a bigWig track gets the nested category');

// A combo sits in the deepest folder its members share, and carries the fields they all agree on.
require_once dirname(__DIR__) . '/lib/jbrowse/TrackTypes/ComboTrack.php';
$_m1 = ['track_id' => 'a', 'category' => 'Gene Expression / Reitzel Lab / Light removal', 'sheet_metadata' => ['source' => 'Reitzel Lab', 'stage' => 'adult', 'accession' => 'SRR1']];
$_m2 = ['track_id' => 'b', 'category' => 'Gene Expression / Reitzel Lab / Light removal', 'sheet_metadata' => ['source' => 'Reitzel Lab', 'stage' => 'adult', 'accession' => 'SRR2']];
$_m3 = ['track_id' => 'c', 'category' => 'Gene Expression / Reitzel Lab / Colour', 'sheet_metadata' => ['source' => 'Reitzel Lab']];
$_d = ComboTrack::describe(['groups' => ['g1' => ['tracks' => [$_m1]], 'g2' => ['tracks' => [$_m2]]]]);
ok($_d['category'] === ['Gene Expression', 'Reitzel Lab', 'Light removal', 'Grouped tracks'], 'a combo of one study goes in a "Grouped tracks" folder inside that study\'s folder');
ok($_d['sheet'] === ['source' => 'Reitzel Lab', 'stage' => 'adult'], 'it carries the fields its members agree on, not ones that differ (accession)');
ok(ComboTrack::describe(['groups' => ['g' => ['tracks' => [$_m1, $_m3]]]])['category'] === ['Gene Expression', 'Reitzel Lab', 'Grouped tracks'],
   'members from two studies put it in their shared folder');
$_m4 = ['track_id' => 'd', 'category' => 'Epigenetics', 'sheet_metadata' => []];
ok(ComboTrack::describe(['groups' => ['g' => ['tracks' => [$_m1, $_m4]]]])['category'] === ['Grouped tracks'],
   'members with no folder in common leave it in a top-level Grouped tracks folder');

// Track list order: each study's "Grouped tracks" folder comes first; lab and study folders keep sheet order.
require_once "$BASE/lib/jbrowse/config_functions.php";
$_ot = fn($name, $cat, $type = 'QuantitativeTrack') => ['name' => $name, 'type' => $type, 'category' => $cat];
$_ord = moop_jbrowse_order_tracks([
    $_ot('genes', ['Gene Models']),
    $_ot('g1', ['Gene Expression', 'Gibson Lab', 'Sex']),
    $_ot('r1', ['Gene Expression', 'Reitzel Lab', 'Light']),
    $_ot('r2', ['Gene Expression', 'Reitzel Lab', 'Light']),
    $_ot('a-combo', ['Gene Expression', 'Reitzel Lab', 'Light', 'Grouped tracks'], 'MultiQuantitativeTrack'),
    $_ot('z-combo', ['Gene Expression', 'Gibson Lab', 'Sex', 'Grouped tracks'], 'MultiQuantitativeTrack'),
], ['Gene Models' => 0, 'Gene Expression' => 1]);
ok(array_column($_ord, 'name') === ['genes', 'z-combo', 'g1', 'a-combo', 'r1', 'r2'],
   'grouped tracks lead their own study folder; Gibson stays before Reitzel, as in the sheet');
$_sp = moop_jbrowse_split_individual_tracks([
    $_ot('genes', ['Gene Models']),
    $_ot('g1', ['Gene Expression', 'Gibson Lab', 'Sex']),
    $_ot('lone', ['Gene Expression', 'Smith Lab', 'Hourly']),
    $_ot('z-combo', ['Gene Expression', 'Gibson Lab', 'Sex', 'Grouped tracks'], 'MultiQuantitativeTrack'),
]);
ok(array_column($_sp, 'category', 'name') === [
       'genes' => ['Gene Models'],
       'g1' => ['Gene Expression', 'Gibson Lab', 'Sex', 'Individual tracks'],
       'lone' => ['Gene Expression', 'Smith Lab', 'Hourly'],
       'z-combo' => ['Gene Expression', 'Gibson Lab', 'Sex', 'Grouped tracks']],
   'single tracks beside grouped ones go in "Individual tracks"; folders without grouped tracks are left alone');
ok(array_column(moop_jbrowse_order_tracks($_sp, ['Gene Models' => 0, 'Gene Expression' => 1]), 'name') === ['genes', 'z-combo', 'g1', 'lone'],
   'Grouped tracks is listed before Individual tracks');

// Tabix index (2026-12-08): a .tbi if there is one, else a .csi (made for a sequence over 512 Mb, the
// tammar wallaby's chr1). Every sheet track type used to write .tbi whatever was there.
require_once dirname(__DIR__) . '/lib/jbrowse/TrackTypes/GFFTrack.php';
require_once dirname(__DIR__) . '/lib/jbrowse/TrackTypes/BEDTrack.php';
$_ix = sys_get_temp_dir() . '/moop_ix_' . getmypid(); @mkdir($_ix);
foreach (['both.gff3.gz', 'both.gff3.gz.tbi', 'both.gff3.gz.csi', 'csi.gff3.gz', 'csi.gff3.gz.csi', 'none.gff3.gz', 'b.bed.gz', 'b.bed.gz.csi'] as $_f) touch("$_ix/$_f");
$_gff = new GFFTrack($_ts_resolver, ConfigManager::getInstance());
$_ixm = fn($h, $f) => $h->buildMetadata("$_ix/$f", ['organism' => 'OrgA', 'assembly' => 'GCA_1', 'track_id' => 't'])['adapter']['index'];
try { $_i1 = $_ixm($_gff, 'both.gff3.gz'); $_i2 = $_ixm($_gff, 'csi.gff3.gz'); } catch (Exception $e) { $_i1 = $_i2 = ['indexType' => 'threw: ' . $e->getMessage()]; }
ok($_i1['indexType'] === 'TBI' && substr($_i1['location']['uri'], -4) === '.tbi'
   && $_i2['indexType'] === 'CSI' && substr($_i2['location']['uri'], -4) === '.csi',
   'track index: .tbi when there is one, else the .csi (and the config says which)');
$_ie = ''; try { $_ixm($_gff, 'none.gff3.gz'); } catch (Exception $e) { $_ie = $e->getMessage(); }
ok(strpos($_ie, 'No index beside') === 0, 'track index: no .tbi and no .csi is an error, never a guessed .tbi');
ok($_gff->validate(['track_id' => 't', 'name' => 'n', 'TRACK_PATH' => "$_ix/csi.gff3.gz"])['valid'] === true,
   'track index: a GFF with only a .csi passes the check before registration');
try { $_ib = $_ixm(new BEDTrack($_ts_resolver, ConfigManager::getInstance()), 'b.bed.gz')['indexType']; } catch (Exception $e) { $_ib = 'threw'; }
ok($_ib === 'CSI',
   'track index: the same rule for every tabix track type (BED here)');
array_map('unlink', glob("$_ix/*")); @rmdir($_ix);

// A column name twice in a sheet: refused, never read (the copies overwrite each other; a tab synced to 0 tracks, 2026-12-08).
ok(GoogleSheetsParser::columnLetter(0) === 'A' && GoogleSheetsParser::columnLetter(25) === 'Z' && GoogleSheetsParser::columnLetter(28) === 'AC'
   && GoogleSheetsParser::columnLetter(702) === 'AAA', 'column letters: A, Z, AC, AAA');
$_dup = GoogleSheetsParser::duplicateColumns("TRACK_ID\tNAME\tTRACK_PATH\tNotes\ttrack path\t#x\t#x\t\t\nt1\tn\thttps://x/a.bw\t\t\n");
ok($_dup === ['TRACK_PATH appears 2 times (columns C, E)'],
   'duplicate columns: found by the name the code reads ("track path" = TRACK_PATH); "#" and blank columns are not counted');
ok(GoogleSheetsParser::duplicateColumnsError("TRACK_ID\tNAME\tTRACK_PATH\nt\tn\tp\n") === ''
   && strpos(GoogleSheetsParser::duplicateColumnsError("A\tA\n"), 'Delete the extra columns') !== false,
   'duplicate columns: no message for a clean header; a message that says what to do for a doubled one');

// And no track type may grow its own list again.
$_ts_lists = [];
foreach (glob(dirname(__DIR__) . '/lib/jbrowse/TrackTypes/*.php') as $_ts_file) {
    if (preg_match("/\[\s*'technique'\s*,\s*'institute'/", file_get_contents($_ts_file))) $_ts_lists[] = basename($_ts_file);
}
ok($_ts_lists === [], 'no track type keeps its own list of sheet columns'
   . ($_ts_lists ? ' -- ' . implode(', ', $_ts_lists) : ''));

// ----------------------------------------------------------------------------
group('sheet sync refreshes what the sheet says about existing tracks');
// A sync skips tracks that already have a JSON file, so before 2026-10-23 an edited NAME,
// CATEGORY, DESCRIPTION or descriptive column never reached them without "force".
require_once dirname(__DIR__) . '/lib/jbrowse/TrackGenerator.php';
$_sd_gen  = new TrackGenerator(ConfigManager::getInstance());
$_sd_file = sys_get_temp_dir() . '/moop_sd_' . getmypid() . '.json';
$_sd_def  = ['trackId' => 'track_abc', 'name' => 'old name', 'category' => ['Gene Expression'],
             'adapter' => ['type' => 'BigWigAdapter', 'bigWigLocation' => ['uri' => 'https://t/x.bw']],
             'metadata' => ['access_level' => 'PUBLIC', 'description' => '', 'file_size' => 'remote',
                            'google_sheets_metadata' => ['technique' => 'RNASeq', 'tissue' => 'whole']]];
file_put_contents($_sd_file, json_encode($_sd_def));
$_sd_row = ['track_id' => 't1', 'name' => 'new name', 'category' => 'Gene Expression',
            'description' => 'now described', 'sheet_metadata' => ['technique' => 'RNASeq', 'tissue' => 'whole animal', 'stage' => 'adult']];
ok($_sd_gen->syncExistingDescription($_sd_file, $_sd_row, true) === ['name', 'description', 'metadata']
   && json_decode(file_get_contents($_sd_file), true) === $_sd_def, 'dry run reports the changes and writes nothing');
ok($_sd_gen->syncExistingDescription($_sd_file, $_sd_row) === ['name', 'description', 'metadata'], 'a real sync applies them');
$_sd_new = json_decode(file_get_contents($_sd_file), true);
ok($_sd_new['name'] === 'new name' && $_sd_new['metadata']['description'] === 'now described'
   && $_sd_new['metadata']['google_sheets_metadata'] === ['technique' => 'RNASeq', 'tissue' => 'whole animal', 'stage' => 'adult'],
   'name, description and the descriptive columns follow the sheet');
ok($_sd_new['adapter'] === $_sd_def['adapter'] && $_sd_new['metadata']['file_size'] === 'remote'
   && $_sd_new['metadata']['access_level'] === 'PUBLIC' && $_sd_new['trackId'] === 'track_abc',
   'the file location, generated facts and access are left alone');
ok($_sd_gen->syncExistingDescription($_sd_file, $_sd_row) === [], 'a second sync changes nothing');
$_sd_row['category'] = 'Gene Expression / Reitzel Lab';
ok($_sd_gen->syncExistingDescription($_sd_file, $_sd_row) === ['category']
   && json_decode(file_get_contents($_sd_file), true)['category'] === ['Gene Expression', 'Reitzel Lab'],
   'a CATEGORY changed to a folder path reaches an existing track');
$_sd_row['sheet_metadata'] = [];
$_sd_gen->syncExistingDescription($_sd_file, $_sd_row);
ok(array_key_exists('google_sheets_metadata', json_decode(file_get_contents($_sd_file), true)['metadata']),
   'emptied descriptive cells keep the sheet-track marker, so clean still recognises the track');
file_put_contents($_sd_file, json_encode(['name' => 'Genes', 'metadata' => ['gene_set' => 'NV2']]));
ok($_sd_gen->syncExistingDescription($_sd_file, $_sd_row) === [], 'a gene set track is never touched');
@unlink($_sd_file);

// ----------------------------------------------------------------------------
group('sheet sync clean — only removes tracks a sheet wrote');

// On 2026-10-01 a sheet was registered for Congeria and synced with the page defaults. The
// clean step unlinked every track JSON whose id was not a sheet row — including
// COKUS1KC_genes.json, which gene-set registration writes into the same gff/ directory and
// which is never in a sheet. The gene models vanished from the browser with no error. The
// same comparison ignored combo ids, so a sync deleted every combo it had just created.
require_once dirname(__DIR__) . '/lib/jbrowse/TrackGenerator.php';

$_cl_gene  = ['metadata' => ['gene_set' => 'GS1', 'is_primary_gene_track' => true]];
$_cl_sheet = ['metadata' => ['google_sheets_metadata' => ['technique' => 'RNASeq']]];
ok(TrackGenerator::isSheetOriginTrack('gff', $_cl_gene) === false,   'a gene-set track is not sheet-origin');
ok(TrackGenerator::isSheetOriginTrack('gff', $_cl_sheet) === true,   'a gff track with sheet metadata is sheet-origin');
ok(TrackGenerator::isSheetOriginTrack('bigwig', []) === false,       'a track of unknown origin is kept, not assumed to be from a sheet');
ok(TrackGenerator::isSheetOriginTrack('combo', []) === true,         'combo tracks only ever come from a sheet');

$_cl_existing = [
    ['track_id' => 'GS1_genes',  'type' => 'gff',    'file' => 'a', 'sheet_origin' => false],
    ['track_id' => 'kept.bw',    'type' => 'bigwig', 'file' => 'b', 'sheet_origin' => true],
    ['track_id' => 'gone.bw',    'type' => 'bigwig', 'file' => 'c', 'sheet_origin' => true],
    ['track_id' => 'my_combo',   'type' => 'combo',  'file' => 'd', 'sheet_origin' => true],
    ['track_id' => 'old_combo',  'type' => 'combo',  'file' => 'e', 'sheet_origin' => true],
];
$_cl_orphans = array_column(TrackGenerator::selectOrphanedTracks($_cl_existing, ['kept.bw', 'My_Combo']), 'track_id');
ok(!in_array('GS1_genes', $_cl_orphans, true), 'clean never selects the gene annotation track');
ok(!in_array('kept.bw', $_cl_orphans, true),   'clean keeps a sheet track still in the sheet');
ok(!in_array('my_combo', $_cl_orphans, true),  'clean keeps a combo still in the sheet (file name is the lowercased id)');
ok($_cl_orphans === ['gone.bw', 'old_combo'],  'clean selects exactly the sheet tracks that left the sheet');

// The script must hand clean the combo ids and the dry-run flag; both were missing.
$_cl_script = file_get_contents(dirname(__DIR__) . '/scripts/generate_tracks_from_sheet.php');
ok(preg_match('/cleanOrphanedTracks\([^;]*\$options\[\'dry_run\'\]\)/s', $_cl_script) === 1,
   'the sync script passes --dry-run through to clean');
ok(strpos($_cl_script, "array_column(\$tracks['combo'], 'track_id')") !== false,
   'the sync script counts combo ids as being in the sheet');

// Force and clean are separate choices in the endpoint; one ticked-by-default box used to mean both.
$_cl_sync = file_get_contents(dirname(__DIR__) . '/admin/api/jbrowse_sync_tracks.php');
ok(strpos($_cl_sync, '--force --clean') === false, 'the sync endpoint no longer ties --clean to force');

// A sheet can only be registered or synced for an assembly JBrowse knows.
require_once dirname(__DIR__) . '/lib/functions_data.php';
ok(isJBrowseAssemblyRegistered('../../etc', 'x') === false,         'a traversal name is never a registered assembly');
ok(isJBrowseAssemblyRegistered('No_such_organism', 'GCA_0') === false, 'an unregistered assembly is refused');
foreach (['jbrowse_register_sheet.php', 'jbrowse_sync_tracks.php'] as $_cl_ep) {
    ok(strpos(file_get_contents(dirname(__DIR__) . "/admin/api/$_cl_ep"), 'isJBrowseAssemblyRegistered(') !== false,
       "$_cl_ep refuses an assembly that is not registered in JBrowse");
}

// ----------------------------------------------------------------------------
group('annotation sources — a source with no annotations is not listed');

// A database can hold an annotation_source row with nothing loaded under it (10 of 85 did
// on 2026-10-01). The pickers offered it with a count of 0, and every empty TYPE took an
// equal slice of the search pool away from the types that have results.
$_as_db = sys_get_temp_dir() . '/moop_as_' . getmypid() . '.sqlite';
@unlink($_as_db);
$_as_pdo = new PDO('sqlite:' . $_as_db);
$_as_pdo->exec("CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY, annotation_source_name TEXT, annotation_type TEXT);
                CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER, annotation_accession TEXT, annotation_description TEXT);
                CREATE TABLE feature_annotation (feature_annotation_id INTEGER PRIMARY KEY, feature_id INTEGER, annotation_id INTEGER);
                INSERT INTO annotation_source VALUES (1, 'InterPro', 'Domains'), (2, 'EggNOG', 'Orthologs');
                INSERT INTO annotation VALUES (1, 1, 'IPR000436', 'Sushi');
                INSERT INTO feature_annotation VALUES (1, 10, 1);");
$_as_pdo = null;

$_as_names = array_column(getAnnotationSources($_as_db), 'name');
ok($_as_names === ['InterPro'],                       'getAnnotationSources() leaves out a source with no annotations');
$_as_types = getAnnotationTypesFromDB($_as_db);
ok(isset($_as_types['Domains']),                      'a type with annotations is reported');
ok(!isset($_as_types['Orthologs']),                   'a type whose only source is empty is not reported');
@unlink($_as_db);

// Cache files written before the fix still list empty sources; every reader filters.
$_as_cache = ['Orthologs' => [['name' => 'EggNOG', 'count' => '0']],
              'Domains'   => [['name' => 'InterPro', 'count' => '8'], ['name' => 'Pfam', 'count' => 0]]];
$_as_kept = moop_drop_empty_annotation_sources($_as_cache);
ok(array_keys($_as_kept) === ['Domains'],             'a type left with no sources is dropped from the cache view');
ok(array_column($_as_kept['Domains'], 'name') === ['InterPro'], 'an empty source is dropped, its siblings kept');

// The search type list narrows to types that have annotations — but never to nothing.
$_as_present = ['Domains' => true, 'Orthologs' => true];
ok(array_keys(moop_types_with_annotations($_as_present, ['Domains'])) === ['Domains'],
   'search drops a type the cache says is empty');
ok(moop_types_with_annotations($_as_present, ['Something else']) === $_as_present,
   'a cache naming none of the declared types does not leave search with no types');

// ----------------------------------------------------------------------------
group('gene page — no GFF means no gene structure, not a fatal error');

// The Gene Structure help reuses a legend defined inside the Gene Structure card, which is
// drawn only when a gene model exists. Outside that condition the help read an undefined
// variable and the page died — for every gene of a gene set with no GFF (15 organisms).
$_gp_src   = file_get_contents(dirname(__DIR__) . '/tools/pages/parent.php');
// Anchored on the help_modal() CALL, not the id alone: the id also appears earlier, on the
// trigger button inside the card.
$_gp_call  = strpos($_gp_src, "help_modal(\n        'gene-model-help'");
$_gp_guard = $_gp_call === false ? false : strrpos(substr($_gp_src, 0, $_gp_call), 'if (!empty($gene_model)) {');
ok($_gp_call !== false && $_gp_guard !== false, 'the gene structure help call and a gene-model guard before it are both present');
ok($_gp_call !== false && $_gp_guard !== false
   && strpos(substr($_gp_src, $_gp_guard, $_gp_call - $_gp_guard), "\n}\n") === false,
   'the gene structure help is built only when there is a gene model');

// ----------------------------------------------------------------------------
group('time zone setting — applied when valid, ignored when not');

// PHP with no date.timezone runs in UTC whatever the machine clock says, which showed every
// admin time five hours ahead on a Central-time host. The site setting fixes that; a blank
// or mistyped value must leave PHP's own zone alone rather than break the site.
$_tz_before = date_default_timezone_get();
ok(moop_is_valid_timezone('America/Chicago') && !moop_is_valid_timezone('Mars/Olympus') && !moop_is_valid_timezone(''),
   'only real time zone identifiers are accepted');
ok(moop_apply_timezone('Mars/Olympus') === false && date_default_timezone_get() === $_tz_before,
   'an unknown time zone changes nothing');
ok(moop_apply_timezone('') === false && date_default_timezone_get() === $_tz_before,
   'an empty setting leaves the server default in place');
ok(moop_apply_timezone('America/Chicago') === true && date_default_timezone_get() === 'America/Chicago',
   'a valid time zone is applied');
date_default_timezone_set($_tz_before);

// ----------------------------------------------------------------------------
group('permission checker — a cache not written yet is not a problem, and a missing file gets no chmod');
require_once dirname(__DIR__) . '/lib/permission_check.php';
// cuttingclass, 2026-11-05: .gene_set_identity.json did not exist yet (no gene set had been
// resolved), and the page told the admin to chgrp + chmod it -- both fail on a missing file.
$_gone = sys_get_temp_dir() . '/moop_no_such_cache_' . getmypid() . '.json';
$_r = performPermissionCheck($_gone, ['name' => 'Gene Set Identity Cache', 'type' => 'file', 'created_on_demand' => true], 'apache');
ok($_r['issues'] === [] && !empty($_r['note']), 'an on-demand cache that is not there yet passes, with a note');
$_r = performPermissionCheck($_gone, ['name' => 'Something required', 'type' => 'file'], 'apache');
ok($_r['issues'] === ['Path does not exist'], 'any other missing path is still reported');
ok(moop_permission_fix_commands(['path' => $_gone, 'exists' => false, 'type' => 'file', 'check_mode' => 'writable',
       'required_group' => 'apache', 'issues' => ['Path does not exist']], 'smr') === [],
   'a missing FILE gets no chgrp/chmod advice');
ok(moop_permission_fix_commands(['path' => $_gone, 'exists' => false, 'type' => 'directory', 'check_mode' => 'writable',
       'required_group' => 'apache', 'issues' => ['Path does not exist']], 'smr')[0] === 'sudo mkdir -p ' . escapeshellarg($_gone),
   'a missing directory is still created first');

// ----------------------------------------------------------------------------
group('permission checker — credentials must not be readable by other users');

// On 2026-09-16 /var/www/moop-site-data/users.json was mode 664 in a world-traversable
// directory: every local user on the host could read the bcrypt hashes. The checker
// reported NO issue, for two compounding reasons — no rule covered the file at all, and
// the 'writable' branch tests world-WRITE (0002) and never world-READ. These assertions
// fail against the code as it stood before the 'sensitive' axis was added.
require_once dirname(__DIR__) . '/lib/permission_check.php';

$_pc_dir  = sys_get_temp_dir() . '/moop_pc_' . getmypid();
@mkdir($_pc_dir, 0777, true);
$_pc_file = $_pc_dir . '/users.json';
file_put_contents($_pc_file, '{}');

// A credential file the web server also writes — exactly users.json's situation.
$_pc_item = [
    'name' => 'Credential Files (web-written)',
    'type' => 'file',
    'check_mode' => 'writable',
    'sensitive' => true,
    'required_perms' => '640',
    'required_group' => 'apache',
];

chmod($_pc_file, 0664); clearstatcache(true, $_pc_file);   // group-writable AND world-readable
$_pc = performPermissionCheck($_pc_file, $_pc_item, 'apache');
$_pc_world = array_filter($_pc['issues'], function ($i) {
    return stripos($i, 'other users on the host') !== false;
});
ok(!empty($_pc_world),          'a world-readable credential file is flagged (664)');
ok($_pc['severity'] === 'high', 'and it is high severity, not a footnote');

chmod($_pc_file, 0660); clearstatcache(true, $_pc_file);   // same file, world bits cleared
$_pc_ok = performPermissionCheck($_pc_file, $_pc_item, 'apache');
$_pc_ok_world = array_filter($_pc_ok['issues'], function ($i) {
    return stripos($i, 'other users on the host') !== false;
});
ok(empty($_pc_ok_world),        'the same file at 660 is not flagged — the check is world-access, not an exact mode');

// A non-sensitive writable file at 664 must stay clean: 664 is normal for site data.
$_pc_plain = ['name' => 'Site Data Backup Files', 'type' => 'file', 'required_perms' => '664',
              'required_group' => 'apache'];
chmod($_pc_file, 0664); clearstatcache(true, $_pc_file);
$_pc_p = performPermissionCheck($_pc_file, $_pc_plain, 'apache');
$_pc_p_world = array_filter($_pc_p['issues'], function ($i) {
    return stripos($i, 'other users on the host') !== false;
});
ok(empty($_pc_p_world),         'a NON-sensitive 664 file is still fine — no blanket tightening');

// The advice. A world-open sensitive DIRECTORY must be told 2770, never 640: `chmod 640`
// on a directory strips the traverse bit and locks the web server out of the keys it
// exists to read. The old 'secret' branch printed 640 regardless of type.
$_pc_fix_dir = moop_permission_fix_commands([
    'path' => '/tmp/moop_certs', 'type' => 'directory', 'check_mode' => 'secret',
    'sensitive' => true, 'current_perms' => '2755', 'exists' => true, 'is_readable' => true,
], 'smr');
ok(in_array('sudo chmod 2770 ' . escapeshellarg('/tmp/moop_certs'), $_pc_fix_dir, true),
   'a world-open sensitive directory is told 2770');
ok(!in_array('sudo chmod 640 ' . escapeshellarg('/tmp/moop_certs'), $_pc_fix_dir, true),
   'and is NOT told 640, which would strip its traverse bit');

$_pc_fix_file = moop_permission_fix_commands([
    'path' => $_pc_file, 'type' => 'file', 'check_mode' => 'writable', 'sensitive' => true,
    'current_perms' => '664', 'exists' => true, 'is_readable' => true, 'is_writable' => true,
], 'smr');
ok(in_array('sudo chmod 640 ' . escapeshellarg($_pc_file), $_pc_fix_file, true),
   'a world-readable sensitive file is told 640');

// Consolidation: the permissions page shows one block per distinct problem, not per path.
// Executable (770) and (775) are the same problem; organisms are bucketed by first segment.
$_pc_exec = fn($p, $m) => ['path' => $p, 'type' => 'file', 'check_mode' => 'data', 'exists' => true,
    'is_readable' => true, 'current_perms' => $m, 'issues' => ["Marked executable ($m) — data files should not be executable"]];
$_pc_items = [
    $_pc_exec('/o/Bat/a/protein.aa.fa', '770'),
    $_pc_exec('/o/Bat/a/cds.nt.fa', '775'),
    $_pc_exec('/o/Fly/b/protein.aa.fa', '770'),
    ['path' => '/o/Fly', 'issues' => ['Not writable']],
    ['path' => '/o/Fly/ok.fa', 'issues' => []],
];
$_pc_groups = moop_permission_consolidate($_pc_items, '/o');
ok(count($_pc_groups) === 2, 'consolidate: two distinct problems, passing paths dropped');
ok($_pc_groups[0]['count'] === 3 && $_pc_groups[0]['perms'] === ['770' => 2, '775' => 1],
   'consolidate: modes differing only in the octal merge, biggest group first, modes counted');
ok(array_map('count', $_pc_groups[0]['by_organism']) === ['Bat' => 2, 'Fly' => 1],
   'consolidate: paths bucketed by organism');
$_pc_merged = moop_permission_merged_fix_commands(array_slice($_pc_items, 0, 3), 'smr');
ok($_pc_merged === ["sudo chmod a-x '/o/Bat/a/protein.aa.fa' '/o/Bat/a/cds.nt.fa' '/o/Fly/b/protein.aa.fa'"],
   'merged fix: the same chmod over three paths is ONE command, not three');

// moop_permission_dir_mode: the dashboard's number, derived not hardcoded.
$_pc_sens = ['/var/www/moop-site-data' => true, '/var/www/html/moop/config/secrets.php' => true];
ok(moop_permission_dir_mode('/var/www/moop-site-data', $_pc_sens) === '2770',
   'the site-data backup directory is advised 2770, not 2775');
ok(moop_permission_dir_mode('/var/www/html/moop/config', $_pc_sens) === '2770',
   'a directory CONTAINING a credential file is advised 2770 too');
ok(moop_permission_dir_mode('/var/www/html/moop/logs', $_pc_sens) === '2775',
   'an ordinary writable directory is still advised 2775');

// An explicit check_mode on a rule must win over the name lookup, in BOTH places that ask.
ok(moop_permission_item_mode(['name' => 'Credential Files (web-written)', 'check_mode' => 'writable']) === 'writable',
   "an explicit check_mode wins over the rule's name");
ok(moop_permission_item_mode(['name' => 'Logs Directory']) === 'writable',
   'and a rule without one still resolves by name');

@unlink($_pc_file);
@rmdir($_pc_dir);

// ----------------------------------------------------------------------------
group('organism severity — graded by impact, not by count');

// The bug this guards: severity used to be `all_pass ? complete : (pass_count > 0 ?
// incomplete : critical)`, which made 'critical' unreachable -- it needed ALL TEN checks
// to fail at once. Measured on the real site, the minimum pass_count was 9 and 'critical'
// fired for 0 of 85 organisms, so an empty database wore the same amber badge as a missing
// .fai index. These assertions fail against that old expression.
$_sev_all = ['has_assemblies'=>true,'has_fasta'=>true,'has_blast_indexes'=>true,
             'has_fai_index'=>true,'has_database'=>true,'database_valid'=>true,
             'directories_match_db'=>true,'assemblies_in_groups'=>true,
             'in_taxonomy_tree'=>true,'metadata_complete'=>true];
$_sev = function(array $overrides) use ($_sev_all) {
    $c = array_merge($_sev_all, $overrides);
    return ['checks' => $c, 'all_pass' => !in_array(false, $c, true),
            'pass_count' => count(array_filter($c)), 'total_count' => count($c)];
};

ok(moop_organism_severity($_sev([])) === 'complete',
   'every check passing is complete');
ok(moop_organism_severity($_sev(['database_valid' => false])) === 'critical',
   'an invalid/empty database is CRITICAL even at 9 of 10 passing');
ok(moop_organism_severity($_sev(['has_database' => false])) === 'critical',
   'no database at all is critical');
ok(moop_organism_severity($_sev(['has_assemblies' => false])) === 'critical',
   'no assemblies is critical');
ok(moop_organism_severity($_sev(['has_fasta' => false])) === 'critical',
   'no FASTA is critical');
ok(moop_organism_severity($_sev(['has_fai_index' => false])) === 'incomplete',
   'a missing .fai index is only incomplete -- it does not stop the organism serving data');
ok(moop_organism_severity($_sev(['has_blast_indexes' => false])) === 'incomplete',
   'a missing BLAST index is only incomplete');
ok(moop_organism_severity($_sev(['in_taxonomy_tree' => false, 'assemblies_in_groups' => false])) === 'incomplete',
   'group/tree membership is admin config, not a data failure');
// All three states must be reachable -- that is the whole point of the change.
ok(count(array_unique([
       moop_organism_severity($_sev([])),
       moop_organism_severity($_sev(['database_valid' => false])),
       moop_organism_severity($_sev(['has_fai_index' => false])),
   ])) === 3, 'all three severity states are reachable');
// A check the caller never supplied is not a failure.
ok(moop_organism_severity(['checks' => ['has_fai_index' => false], 'all_pass' => false]) === 'incomplete',
   'an ABSENT critical check is not treated as failed');

// ----------------------------------------------------------------------------
group('database integrity — emptiness is a data issue');

// Hermetic: a temp SQLite database with the real table names and no rows. Guards the
// class where BOTH halves of the data load and the join table stays empty, which every
// count on every admin page reported as healthy.
$_db_dir  = sys_get_temp_dir() . '/moop_dbtest_' . getmypid();
@mkdir($_db_dir, 0700, true);
$_mk = function(string $name, callable $fill) use ($_db_dir) {
    $f = "$_db_dir/$name.sqlite";
    @unlink($f);
    $h = new PDO('sqlite:' . $f);
    foreach ([
        'organism'    => 'organism_id INTEGER PRIMARY KEY',
        'genome'      => 'genome_id INTEGER PRIMARY KEY',
        'gene_set'    => 'gene_set_id INTEGER PRIMARY KEY, genome_id INTEGER',
        'feature'     => 'feature_id INTEGER PRIMARY KEY, feature_type TEXT, organism_id INTEGER, gene_set_id INTEGER',
        'annotation_source' => 'annotation_source_id INTEGER PRIMARY KEY',
        'annotation'  => 'annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER, annotation_accession TEXT',
        'feature_annotation' => 'feature_id INTEGER, annotation_id INTEGER',
    ] as $t => $cols) $h->exec("CREATE TABLE $t ($cols)");
    $fill($h);
    $h = null;
    return $f;
};

// A database where everything loaded.
$_healthy = $_mk('healthy', function (PDO $h) {
    $h->exec("INSERT INTO organism (organism_id) VALUES (1)");
    $h->exec("INSERT INTO genome (genome_id) VALUES (1)");
    $h->exec("INSERT INTO gene_set (gene_set_id, genome_id) VALUES (1, 1)");
    $h->exec("INSERT INTO feature (feature_id, feature_type, organism_id, gene_set_id) VALUES (1,'gene',1,1)");
    $h->exec("INSERT INTO annotation_source (annotation_source_id) VALUES (1)");
    $h->exec("INSERT INTO annotation (annotation_id, annotation_source_id, annotation_accession) VALUES (1,1,'GO:1')");
    $h->exec("INSERT INTO feature_annotation (feature_id, annotation_id) VALUES (1,1)");
});
$_r = validateDatabaseIntegrity($_healthy);
ok($_r['valid'] === true, 'a fully populated database is valid');
ok($_r['data_issue_codes'] === [], 'and reports no issue codes');

// Annotations loaded, join table empty -- the silent case.
$_unlinked = $_mk('unlinked', function (PDO $h) {
    $h->exec("INSERT INTO organism (organism_id) VALUES (1)");
    $h->exec("INSERT INTO genome (genome_id) VALUES (1)");
    $h->exec("INSERT INTO gene_set (gene_set_id, genome_id) VALUES (1, 1)");
    $h->exec("INSERT INTO feature (feature_id, feature_type, organism_id, gene_set_id) VALUES (1,'gene',1,1)");
    $h->exec("INSERT INTO annotation_source (annotation_source_id) VALUES (1)");
    $h->exec("INSERT INTO annotation (annotation_id, annotation_source_id, annotation_accession) VALUES (1,1,'GO:1')");
});
$_r = validateDatabaseIntegrity($_unlinked);
ok(in_array('annotations-unlinked', $_r['data_issue_codes'], true),
   'annotations with an empty feature_annotation are flagged');
ok($_r['valid'] === false, 'and that makes the database invalid');

// No features at all.
$_nofeat = $_mk('nofeat', function (PDO $h) {
    $h->exec("INSERT INTO organism (organism_id) VALUES (1)");
    $h->exec("INSERT INTO genome (genome_id) VALUES (1)");
    $h->exec("INSERT INTO gene_set (gene_set_id, genome_id) VALUES (1, 1)");
    $h->exec("INSERT INTO annotation_source (annotation_source_id) VALUES (1)");
    $h->exec("INSERT INTO annotation (annotation_id, annotation_source_id, annotation_accession) VALUES (1,1,'GO:1')");
});
$_r = validateDatabaseIntegrity($_nofeat);
ok(in_array('empty-feature', $_r['data_issue_codes'], true), 'a database with no features is flagged');

// The twin arrays must stay index-aligned -- the dashboard picks a message BY the index
// its code matched, so a drift here would attribute the wrong message to an organism.
foreach ([$_healthy, $_unlinked, $_nofeat] as $_f) {
    $_r = validateDatabaseIntegrity($_f);
    ok(count($_r['data_issues']) === count($_r['data_issue_codes']),
       'data_issues and data_issue_codes stay the same length (' . basename($_f) . ')');
}

array_map('unlink', glob("$_db_dir/*.sqlite"));
@rmdir($_db_dir);

// ----------------------------------------------------------------------------
group('Gene naming: the isoform a name was taken from');
require_once dirname(__DIR__) . '/lib/extract_search_helpers.php';
require_once dirname(__DIR__) . '/lib/parent_functions.php';
// gene 1 -> mRNA 2 (G-RA) -> cds 3 -> protein 4 (P1:pep); mRNA 5 (G-RB) -> cds 6 -> protein 7 (P2:pep).
// Protein ids deliberately unlike their mRNA ids -- they often are, and a bare protein id that
// happened to equal its mRNA id would pass through the mRNA path and hide a broken match.
$_kids = [
    ['feature_id' => 2, 'feature_uniquename' => 'G-RA',     'feature_type' => 'mRNA',    'parent_feature_id' => 1],
    ['feature_id' => 3, 'feature_uniquename' => 'G-RA:cds', 'feature_type' => 'cds',     'parent_feature_id' => 2],
    ['feature_id' => 4, 'feature_uniquename' => 'P1:pep',   'feature_type' => 'protein', 'parent_feature_id' => 3],
    ['feature_id' => 5, 'feature_uniquename' => 'G-RB',     'feature_type' => 'mRNA',    'parent_feature_id' => 1],
    ['feature_id' => 6, 'feature_uniquename' => 'G-RB:cds', 'feature_type' => 'cds',     'parent_feature_id' => 5],
    ['feature_id' => 7, 'feature_uniquename' => 'P2:pep',   'feature_type' => 'protein', 'parent_feature_id' => 6],
];
$_want = ['protein' => 'P2:pep', 'mrna' => 'G-RB'];
ok(moop_resolve_naming_protein('P2:pep', $_kids, 1) === $_want, 'MOOP protein id resolves to its protein and transcript');
// The pipeline reads the DEPOSITOR's FASTA, whose ids carry no ':pep'.
ok(moop_resolve_naming_protein('P2', $_kids, 1) === $_want, 'a bare id resolves to the same isoform, not to nothing');
ok(moop_resolve_naming_protein('P1', $_kids, 1)['mrna'] === 'G-RA', 'the other isoform is not confused with it');
ok(moop_resolve_naming_protein('G-RB', $_kids, 1) === $_want, 'an mRNA id resolves to the protein beneath it');
ok(moop_resolve_naming_protein('G-RC', $_kids, 1) === null, 'an id not on the page resolves to null');
ok(moop_resolve_naming_protein('P2:pep', $_kids, 99) === null, 'a protein of another gene resolves to null');
ok(moop_gene_naming_label('protein') !== 'Protein', 'the naming-protein label does not repeat the overview\'s Protein line');

// ----------------------------------------------------------------------------
group('Sequence Retrieval: ID ranges -- every request kept, bad ones reported');
// Each entry the user typed is one request. Two ranges on one ID used to collapse to the
// first, and a reversed range vanished with only "No valid feature IDs found".
$_p = parseFeatureIds("T-RA:1-30\nT-RA:31-40");
ok($_p['valid'] && $_p['requests'] === [
        ['id' => 'T-RA', 'start' => 1,  'end' => 30],
        ['id' => 'T-RA', 'start' => 31, 'end' => 40]],
   'two ranges on one ID are two requests');
$_same = array_map(fn($s) => parseFeatureIds($s)['requests'], ['T-RA:1-30', 'T-RA:1..30', 'T-RA 1-30', 'T-RA 1..30']);
ok(array_unique(array_map('json_encode', $_same)) === [json_encode([['id' => 'T-RA', 'start' => 1, 'end' => 30]])],
   'the four documented range forms are equivalent');
ok(parseFeatureIds('P1:pep:5-9')['requests'] === [['id' => 'P1:pep', 'start' => 5, 'end' => 9]],
   'an ID containing a colon keeps it; only the trailing range is split off');
ok(parseFeatureIds('G, T-RA')['requests'] === [['id' => 'G', 'start' => null, 'end' => null], ['id' => 'T-RA', 'start' => null, 'end' => null]],
   'plain IDs are requests with no range');
$_p = parseFeatureIds("G\nT-RA:30-1");
ok(!$_p['valid'] && strpos($_p['error'], 'T-RA:30-1') !== false, 'a reversed range is an error that names the entry');
$_p = parseFeatureIds('T-RA:0-10');
ok(!$_p['valid'] && strpos($_p['error'], 'T-RA:0-10') !== false, 'positions start at 1: a 0 start is an error');

// The batch handed to blastdbcmd for ONE FASTA: each request applied to the ID and to its
// descendants, keeping only IDs that live in this FASTA.
$_kids = ['G' => ['G-RA', 'G-RA:cds', 'P1:pep']];
ok(buildSequenceBatch([['id' => 'G', 'start' => 1, 'end' => 30]], ['P1:pep'], $_kids) === ['P1:pep 1-30'],
   'a gene\'s range reaches its protein; the gene itself has no sequence here');
ok(buildSequenceBatch(parseFeatureIds("G-RA:1-30\nG-RA:31-40\nG-RA")['requests'], ['G-RA'], $_kids)
       === ['G-RA 1-30', 'G-RA 31-40', 'G-RA'],
   'two ranges and a whole sequence of one ID are all extracted');
ok(buildSequenceBatch(parseFeatureIds("G\nG-RA")['requests'], ['G-RA', 'G-RB'], ['G' => ['G-RA', 'G-RB']])
       === ['G-RA', 'G-RB'],
   'an ID asked for twice (directly and via its gene) is extracted once');

// ----------------------------------------------------------------------------
group('Genomic regions: one definition for gene page, Data Exporter and Sequence Retrieval');
require_once dirname(__DIR__) . '/lib/genomic_regions.php';
$_plus  = ['chr' => 'c1', 'start' => 1001, 'end' => 2000, 'strand' => '+'];
$_minus = ['chr' => 'c1', 'start' => 1001, 'end' => 2000, 'strand' => '-'];
$_rg = fn($r) => $r === null ? null : [$r['start'], $r['end'], $r['strand']];
ok($_rg(moop_genomic_region($_plus, 'body')) === [1001, 2000, '+'], 'body is the locus');
ok($_rg(moop_genomic_region($_plus, 'upstream', 100)) === [901, 1000, '+'], '+ strand: upstream is before the start');
ok($_rg(moop_genomic_region($_plus, 'downstream', 100)) === [2001, 2100, '+'], '+ strand: downstream is after the end');
ok($_rg(moop_genomic_region($_minus, 'upstream', 100)) === [2001, 2100, '-'], '- strand: upstream lies at HIGHER coordinates');
ok($_rg(moop_genomic_region($_minus, 'downstream', 100)) === [901, 1000, '-'], '- strand: downstream lies at lower coordinates');
ok($_rg(moop_genomic_region($_plus, 'body', 0, 1, 60)) === [1001, 1060, '+'], '+ strand: range 1-60 is the first 60 bases');
ok($_rg(moop_genomic_region($_minus, 'body', 0, 1, 60)) === [1941, 2000, '-'], '- strand: range 1-60 counts from the 5\' end (the high coordinate)');
ok($_rg(moop_genomic_region($_plus, 'body', 0, 990, 5000)) === [1990, 2000, '+'], 'a range past the end stops at the end');
ok(moop_genomic_region($_plus, 'body', 0, 1001, 1100) === null, 'a range starting past the end is empty');
$_edge = ['chr' => 'c1', 'start' => 50, 'end' => 80, 'strand' => '+'];
ok($_rg(moop_genomic_region($_edge, 'upstream', 100)) === [1, 49, '+'], 'upstream stops at position 1');
ok(moop_genomic_region(['start' => 1] + $_edge, 'upstream', 100) === null, 'nothing upstream of position 1');
ok(moop_genomic_region($_plus, 'upstream', 0) === null, 'a 0 bp flank is no record');

// Where a feature sits: a transcript's OWN span, never its gene's (feature_coords.tsv rows
// all carry the gene's span, which is exactly the trap).
$_gsd = sys_get_temp_dir() . '/moop_loci_' . getmypid();
@mkdir($_gsd);
file_put_contents("$_gsd/feature_coords.tsv", "G-RA\tG\tc1\t100\t900\t-\nG-RB\tG\tc1\t100\t900\t-\n");
file_put_contents("$_gsd/exon_coords.tsv", "G-RA\tc1\t-\t100,500\t100,200;400,500\nG-RB\tc1\t-\t300,900\t300,900\n");
$_l = moop_feature_loci($_gsd, ['G', 'G-RA', 'G-RB', 'nope']);
ok([$_l['G']['start'], $_l['G']['end'], $_l['G']['kind']] === [100, 900, 'gene'], 'a gene\'s locus comes from feature_coords.tsv');
ok([$_l['G-RA']['start'], $_l['G-RA']['end'], $_l['G-RA']['kind']] === [100, 500, 'transcript'], 'a transcript\'s span is its own, from exon_coords.tsv');
ok(!isset($_l['nope']), 'an ID in neither file has no locus');
array_map('unlink', glob("$_gsd/*")); @rmdir($_gsd);

// One letter case everywhere: a soft-masked (lowercase) source comes out uppercase from the
// direct .fai reader too, as it already did from blastdbcmd and extractFastaRegion().
require_once dirname(__DIR__) . '/lib/fasta_index.php';
$_fa = sys_get_temp_dir() . '/moop_case_' . getmypid() . '.fa';
file_put_contents($_fa, ">T1 desc\nACGTacgtAC\nGT\n");
file_put_contents("$_fa.fai", "T1\t12\t9\t10\t11\n");
$_got = moop_fasta_fetch_with_headers($_fa, ['T1']);
ok(($_got['T1']['seq'] ?? null) === 'ACGTACGTACGT', 'soft-masked lowercase is uppercased by the .fai reader');
ok(extractFastaRegion($_fa, "$_fa.fai", 'T1', 5, 8) === 'ACGT', '...and by the region reader');
@unlink($_fa); @unlink("$_fa.fai");

ok(moop_genomic_fasta_record('G', 'upstream', 500, ['chr' => 'c1', 'start' => 1, 'end' => 3, 'strand' => '-'], 'ACG')
       === ">G upstream_500bp c1:1-3(-)\nACG\n", 'header: ID, part, location and strand');

// A gene set that names chromosomes differently from its genome (Ensembl "2L" vs RefSeq
// "NC_004354.4") got empty genomic output with no word why. Now each skip is said.
$_ad = sys_get_temp_dir() . '/moop_chr_' . getmypid();
@mkdir($_ad); @mkdir("$_ad/gs");
file_put_contents("$_ad/genome.fa", ">c1\nACGTACGTAC\n");
file_put_contents("$_ad/genome.fa.fai", "c1\t10\t4\t10\t11\n");
file_put_contents("$_ad/gs/feature_coords.tsv", "G1\tG1\tc1\t2\t5\t+\nG2\tG2\t2L\t2\t5\t+\nG3\tG3\t2L\t1\t3\t-\n");
ok(moop_genome_missing_seqnames($_ad, ['c1', '2L', '2L', '']) === ['2L'], 'a sequence name not in the genome is found, once; a blank is not a name');
$_r = moop_retrieve_genomic([['id' => 'G1', 'start' => null, 'end' => null], ['id' => 'G2', 'start' => null, 'end' => null],
                             ['id' => 'G3', 'start' => null, 'end' => null]], "$_ad/gs", $_ad);
ok(strpos($_r['fasta'], '>G1 genomic c1:2-5(+)') === 0 && strpos($_r['fasta'], 'G2') === false, 'Sequence Retrieval: the matching gene is cut, the others are not');
ok(count($_r['notes']) === 1 && strpos($_r['notes'][0], "2 features skipped: sequence '2L' is not in this assembly's genome") === 0,
   'Sequence Retrieval: the skipped genes are reported, not dropped silently');
$_n = moop_genomic_skip_notes(['no_coords' => ['A', 'B', 'C', 'D'], 'no_exons' => ['E']]);
ok($_n === ['4 features skipped: no genome coordinates in this gene set (e.g. A, B, C, …).',
            "1 feature skipped: no exons found for them in the gene set's GFF (e.g. E)."], 'no coordinates and no exons are reported too');
ok(moop_genomic_skip_notes([]) === [], 'nothing skipped -> no notes');

// Sequence Retrieval flanks for a protein, CDS or transcript ID: the ISOFORM's own span, with
// the gene named in the header. A protein ID used to give nothing at all, silently.
$_adb = "$_ad/organism.sqlite";
$_p = new PDO("sqlite:$_adb");
$_p->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_name TEXT,
           feature_description TEXT, feature_type TEXT, parent_feature_id INTEGER, gene_set_id INTEGER)");
$_p->exec("INSERT INTO feature VALUES (1,'G1','Abc1','','gene',NULL,1),(2,'T1','T1','','mRNA',1,1),
           (3,'T1:cds','','','CDS',2,1),(4,'T1:pep','','','protein',3,1),
           (5,'B1','B1','','gene',NULL,1),(6,'B1p','','','protein',5,1),(7,'Z9','','','mRNA',NULL,1)");
$_p = null;
$_an = moop_genomic_anchors(['G1', 'T1', 'T1:pep', 'T1:cds', 'B1p', 'nope'], $_adb, [1]);
ok($_an['T1:pep'] === ['locus' => 'T1', 'gene' => 'G1', 'gene_name' => 'Abc1', 'transcript' => 'T1'], 'a protein is cut at its transcript, under its gene');
ok($_an['T1:cds']['locus'] === 'T1' && $_an['T1']['locus'] === 'T1', 'a CDS and a transcript: the transcript');
ok($_an['G1']['locus'] === 'G1' && $_an['G1']['transcript'] === null, 'a gene: itself');
ok($_an['B1p']['locus'] === 'B1' && $_an['B1p']['gene_name'] === null, 'a bacterial protein -> gene chain: the gene; a name that is just its ID is not repeated');
ok(!isset($_an['nope']), 'an ID not in the database has no anchor');

// The header standard, in one place (moop_header_context / moop_fasta_with_context): context
// after the ID, the source's own description kept, nothing that repeats the ID, and a record
// with no context left exactly as it was.
$_in  = ">T1:pep translocon subunit [Org]\nMAAA\n>T1:pep:1-2 translocon\nMA\n>T1:cds\nATG\n>T1 mRNA one\nACGT\n>G1 the gene\nACGT\n>nope kept as is\nAC\n";
$_out = moop_fasta_with_context($_in, $_an);
ok($_out === ">T1:pep gene=G1 gene_name=Abc1 transcript=T1 translocon subunit [Org]\nMAAA\n"
            . ">T1:pep:1-2 gene=G1 gene_name=Abc1 transcript=T1 translocon\nMA\n"
            . ">T1:cds gene=G1 gene_name=Abc1 transcript=T1\nATG\n"
            . ">T1 gene=G1 gene_name=Abc1 mRNA one\nACGT\n"
            . ">G1 gene_name=Abc1 the gene\nACGT\n>nope kept as is\nAC\n",
   'headers: ID first, then gene/gene_name/transcript, then the original description; a range is looked up without it; no transcript= on the transcript, only gene_name= on the gene, unknown IDs untouched');
ok(moop_fasta_with_context($_in, []) === $_in && moop_header_context('B1p', $_an['B1p']) === 'gene=B1',
   'no anchors -> the FASTA unchanged; a name that is only an ID is not shown (gene=B1, no gene_name)');
file_put_contents("$_ad/genome.fa", ">c1\nACGTACGTACGTACGTACGT\n");
file_put_contents("$_ad/genome.fa.fai", "c1\t20\t4\t20\t21\n");
file_put_contents("$_ad/gs/feature_coords.tsv", "T1\tG1\tc1\t5\t16\t+\n");
file_put_contents("$_ad/gs/exon_coords.tsv", "T1\tc1\t+\t8,12\t8,9;11,12\n");
$_req = fn(string $id, ?int $s = null, ?int $e = null) => ['id' => $id, 'start' => $s, 'end' => $e];
$_r = moop_retrieve_genomic([$_req('T1:pep'), $_req('Z9')], "$_ad/gs", $_ad, 2, 0, $_an + ['Z9' => ['locus' => 'Z9', 'gene' => 'Z9', 'gene_name' => null, 'transcript' => null]]);
ok(strpos($_r['fasta'], ">T1:pep gene=G1 gene_name=Abc1 transcript=T1 genomic c1:8-12(+)\n") === 0,
   'protein ID: its transcript\'s own span (not the gene\'s 5-16), gene and transcript in the header');
ok(strpos($_r['fasta'], ">T1:pep gene=G1 gene_name=Abc1 transcript=T1 upstream_2bp c1:6-7(+)\n") !== false, '...and upstream of the isoform\'s start');
ok(strpos($_r['fasta'], 'Z9') === false && ($_r['notes'][0] ?? '') === '1 feature skipped: no genome coordinates in this gene set (e.g. Z9).',
   'an ID in the database but not on the genome is reported, not dropped silently');
$_emitted = '';
$_r = moop_retrieve_genomic([$_req('T1:pep'), $_req('Z9')], "$_ad/gs", $_ad, 2, 0, $_an, function ($rec) use (&$_emitted) { $_emitted .= $rec; });
$_whole = moop_retrieve_genomic([$_req('T1:pep'), $_req('Z9')], "$_ad/gs", $_ad, 2, 0, $_an);
ok($_r['fasta'] === '' && $_emitted !== '' && $_emitted === $_whole['fasta'] && $_r['notes'] === $_whole['notes'],
   'genomic records handed out one at a time (for a download) are the records the page collects, notes and all');
$_dry = moop_retrieve_genomic([$_req('T1:pep'), $_req('Z9')], "$_ad/gs", $_ad, 2, 0, $_an + ['Z9' => ['locus' => 'Z9', 'gene' => 'Z9', 'gene_name' => null, 'transcript' => null]], null, true);
$_real = moop_retrieve_genomic([$_req('T1:pep'), $_req('Z9')], "$_ad/gs", $_ad, 2, 0, $_an + ['Z9' => ['locus' => 'Z9', 'gene' => 'Z9', 'gene_name' => null, 'transcript' => null]]);
ok($_dry['fasta'] === '' && $_dry['notes'] !== [] && $_dry['notes'] === $_real['notes'],
   'a dry run (the notes shown beside a long list\'s downloads) gives the download\'s own notes, and reads no sequence');
$_r = moop_retrieve_genomic([$_req('T1:pep', 1, 2)], "$_ad/gs", $_ad, 2, 0, $_an);
ok(strpos($_r['fasta'], ' genomic ') === false && strpos($_r['fasta'], 'upstream_2bp') !== false
   && strpos($_r['notes'][0] ?? '', 'A range on a protein or CDS ID') === 0,
   'a range on a protein is in amino acids: no genomic cut (a note says why), flanks still given');

// exon_coords.tsv is keyed for the database's ID too: an Ensembl GFF's "transcript:FBtr1"
// must be found as FBtr1. The builder had its own rna-/cds-/gene- list, which missed it, so no
// Drosophila transcript could be placed on the genome.
require_once "$BASE/lib/jbrowse/gene_set_functions.php";
$_xd = sys_get_temp_dir() . '/moop_exbuild_' . getmypid();
@mkdir($_xd);
file_put_contents("$_xd/" . genes_gff_filename(), implode("\n", [
    "c1\ts\tgene\t100\t900\t.\t+\t.\tID=gene:G1",
    "c1\ts\tmRNA\t100\t900\t.\t+\t.\tID=transcript:FBtr1;Parent=gene:G1",
    "c1\ts\texon\t100\t200\t.\t+\t.\tParent=transcript:FBtr1",
    "c1\ts\tgene\t1000\t1300\t.\t-\t.\tID=gene-X",
    "c1\ts\tmRNA\t1000\t1300\t.\t-\t.\tID=rna-XM_1;Parent=gene-X",
    "c1\ts\texon\t1000\t1300\t.\t-\t.\tParent=rna-XM_1",
]) . "\n");
generateExonCoordsIndex($_xd);
$_keys = array_map(fn($l) => explode("\t", $l)[0], file("$_xd/exon_coords.tsv", FILE_IGNORE_NEW_LINES));
ok($_keys === ['transcript:FBtr1', 'FBtr1', 'rna-XM_1', 'XM_1'], 'exon_coords.tsv: the GFF ID and the database ID, Ensembl (transcript:) and NCBI (rna-) alike');
array_map('unlink', glob("$_xd/*")); @rmdir($_xd);

// Data Exporter exon mode: exon lines usually carry only Parent= (NV2 exported no exons at all),
// and the GFF gene ID may be prefixed or a GeneID. The same id rules as the gene page.
require_once "$BASE/lib/moopmart_functions.php";
$_gff = sys_get_temp_dir() . '/moop_exons_' . getmypid() . '.gff';
file_put_contents($_gff, implode("\n", [
    "##gff-version 3",
    "c1\ts\tgene\t100\t900\t.\t+\t.\tID=gene:G1",
    "c1\ts\tmRNA\t100\t900\t.\t+\t.\tID=transcript:T1;Parent=gene:G1",
    "c1\ts\texon\t100\t200\t.\t+\t.\tParent=transcript:T1",
    "c1\ts\texon\t700\t900\t.\t+\t.\tParent=transcript:T1",
    "c1\ts\tmRNA\t100\t900\t.\t+\t.\tID=transcript:T2;Parent=gene:G1",
    "c1\ts\texon\t300\t400\t.\t+\t.\tParent=transcript:T2",
    "c1\ts\tgene\t1000\t1300\t.\t-\t.\tID=gene-B1;Dbxref=GeneID:4242",
    "c1\ts\tCDS\t1000\t1300\t.\t-\t0\tID=cds-B1;Parent=gene-B1",
    "c1\ts\tgene\t2000\t2100\t.\t+\t.\tID=Other",
    "c1\ts\texon\t2000\t2100\t.\t+\t.\tParent=Other",
]) . "\n");
$_ex = moopmartGetExonCoords($_gff, ['G1', '4242']);
ok(array_map(fn($e) => [$e['start'], $e['end']], moopmartExonList($_ex['G1'] ?? '')) === [[100, 200], [700, 900]],
   'exons with no ID= are found, for a gene: prefixed gene, first isoform only');
ok(array_map(fn($e) => [$e['type'], $e['start']], moopmartExonList($_ex['4242'] ?? '')) === [['CDS', 1000]],
   'a bacterial gene -> CDS (no transcript), matched by its GeneID');
ok(!isset($_ex['Other']), 'a gene that was not asked for is not collected');

// Exon mode numbers 5'->3' along the gene, each type on its own counter -- on the minus strand
// exon1 is the HIGHEST-coordinate exon. (It was one shared counter in coordinate order.)
$_ed = sys_get_temp_dir() . '/moop_exnum_' . getmypid();
@mkdir($_ed);
file_put_contents("$_ed/genome.fa", ">c1\nAAAAACCCCCGGGGGTTTTTACGTA\nCCCCC\n");
file_put_contents("$_ed/genome.fa.fai", "c1\t30\t4\t25\t26\n");
file_put_contents("$_ed/genes.gff", implode("\n", [
    "c1\ts\tgene\t1\t25\t.\t-\t.\tID=M1",
    "c1\ts\tmRNA\t1\t25\t.\t-\t.\tID=M1.t;Parent=M1",
    "c1\ts\texon\t1\t5\t.\t-\t.\tParent=M1.t",
    "c1\ts\texon\t11\t15\t.\t-\t.\tParent=M1.t",
    "c1\ts\tCDS\t12\t14\t.\t-\t0\tParent=M1.t",
    "c1\ts\texon\t21\t25\t.\t-\t.\tParent=M1.t",
    "c1\ts\tCDS\t22\t24\t.\t-\t0\tParent=M1.t",
]) . "\n");
$_h = fopen('php://memory', 'w+');
moopmartStreamGenomicFasta([['uniquename' => 'M1', 'chr' => 'c1', 'start' => 1, 'end' => 25, 'strand' => '-']], $_ed, "$_ed/genes.gff", 'exons', 0, $_h);
rewind($_h); $_fa_out = stream_get_contents($_h); fclose($_h);
preg_match_all('/^>(\S+) (\S+)/m', $_fa_out, $_m);
// With the gene's name: gene_name= after the ID on every exon and on the gene/flank records;
// the exon ID stays G.exonN (decision 2), and a name that is the gene's own ID is not shown.
$_h = fopen('php://memory', 'w+');
moopmartStreamGenomicFasta([['uniquename' => 'M1', 'chr' => 'c1', 'start' => 1, 'end' => 25, 'strand' => '-', 'name' => 'Abc9']], $_ed, "$_ed/genes.gff", 'exons', 0, $_h);
moopmartStreamGenomicFasta([['uniquename' => 'M1', 'chr' => 'c1', 'start' => 1, 'end' => 25, 'strand' => '-', 'name' => 'Abc9']], $_ed, "$_ed/genes.gff", 'upstream', 3, $_h);
moopmartStreamGenomicFasta([['uniquename' => 'M1', 'chr' => 'c1', 'start' => 1, 'end' => 25, 'strand' => '-', 'name' => 'M1']], $_ed, "$_ed/genes.gff", 'gene', 0, $_h);
rewind($_h); $_named = stream_get_contents($_h); fclose($_h);
ok(strpos($_named, ">M1.exon1 gene_name=Abc9 c1:21-25(-)\n") !== false && strpos($_named, ">M1 gene_name=Abc9 upstream_3bp c1:26-28(-)\n") !== false
   && strpos($_named, ">M1 genomic c1:1-25(-)\n") !== false,
   'Data Exporter genomic/exon headers: gene_name= after the ID (exon IDs unchanged); a name that is the ID itself is left out');
ok($_m[1] === ['M1.CDS1', 'M1.exon1', 'M1.CDS2', 'M1.exon2', 'M1.exon3'], "exons numbered 5'->3' on the minus strand, each type on its own counter");
ok($_m[2][1] === 'c1:21-25(-)' && strpos($_fa_out, ">M1.exon1 c1:21-25(-)\nTACGT\n") !== false, 'exon1 is the highest-coordinate exon, reverse-complemented');
// The FASTA file is pure FASTA (it used to end in "# WARNING" lines); the page asks
// moopmartFastaPreflight() what will be left out. It must name the same genes, for the same
// reasons, as the export itself, without writing any sequence.
$_genes = [['uniquename' => 'M1', 'chr' => 'c1', 'start' => 1, 'end' => 25, 'strand' => '-'],
           ['uniquename' => 'NOC', 'chr' => '', 'start' => 0, 'end' => 0, 'strand' => ''],
           ['uniquename' => 'BAD', 'chr' => 'nope', 'start' => 1, 'end' => 5, 'strand' => '+'],
           ['uniquename' => 'NOEX', 'chr' => 'c1', 'start' => 1, 'end' => 5, 'strand' => '+']];
$_h = fopen('php://memory', 'w+');
$_exported = moopmartStreamGenomicFasta($_genes, $_ed, "$_ed/genes.gff", 'exons', 0, $_h);
fclose($_h);
$_pre = moopmartFastaPreflight($_genes, $_ed, $_ed, 'exons', []);
ok($_pre['missing'] === null && $_pre['skips'] === ['no_coords' => ['NOC'], 'missing_chr' => ['nope' => ['BAD']], 'no_exons' => ['NOEX']],
   'the FASTA check names each skipped gene and why: no coordinates, chromosome not in the genome, no exons');
ok($_pre['skips'] === $_exported, 'the check and the export skip exactly the same genes, for the same reasons');
ok(moopmartFastaPreflight($_genes, $_ed, $_ed, 'gene', [])['skips'] === ['no_coords' => ['NOC'], 'missing_chr' => ['nope' => ['BAD']]],
   'genomic mode: no "no exons" reason (it does not use exons)');
ok(moopmartFastaSkipReason("$_ed/none", $_ed, 'upstream', []) === 'its genome.fa is missing'
   && moopmartFastaSkipReason($_ed, $_ed, 'protein', ['protein' => ['pattern' => 'protein.aa.fa']]) === 'its protein FASTA file is missing'
   && moopmartFastaSkipReason($_ed, $_ed, 'gene', []) === null,
   'a gene set with no genome (or no protein FASTA) is named as skipped');

// The batch reader cuts what extractFastaRegion() cuts, clipped at the contig end.
$_g = moop_genome_open($_ed, ['c1', 'nope']);
ok(moop_genome_missing($_g, ['c1', 'nope', '']) === ['nope'], 'an opened genome knows which names it lacks');
ok((moop_genomic_sequence($_g, ['chr' => 'c1', 'start' => 24, 'end' => 40, 'strand' => '+'])['seq'] ?? '') === extractFastaRegion("$_ed/genome.fa", "$_ed/genome.fa.fai", 'c1', 24, 40)
   && extractFastaRegion("$_ed/genome.fa", "$_ed/genome.fa.fai", 'c1', 24, 40) === 'TACCCCC', 'batch cut == single cut, across a line break and clipped at the end');
moop_genome_close($_g);
array_map('unlink', glob("$_ed/*")); @rmdir($_ed);
@unlink($_gff);
array_map('unlink', glob("$_ad/gs/*")); @rmdir("$_ad/gs"); array_map('unlink', glob("$_ad/*")); @rmdir($_ad);

// ----------------------------------------------------------------------------
group('moop_stream_sequences: bulk FASTA a batch at a time, nothing lost or doubled');
// The Data Exporter's protein/mRNA/CDS export built all three types for a whole gene set in
// memory (969 MB on Myotis, a 502). The batched writer must give the same records: a gene's
// isoforms never split across a batch, an ID reached twice written once, the access filter kept.
require_once "$BASE/lib/extract_search_helpers.php";
$_sd = sys_get_temp_dir() . '/moop_stream_' . getmypid();
@mkdir($_sd);
$_p = new PDO("sqlite:$_sd/organism.sqlite");
$_p->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_type TEXT,
           parent_feature_id INTEGER, gene_set_id INTEGER)");
$_p->exec("INSERT INTO feature VALUES (1,'G1','gene',NULL,1),(2,'T1a','mRNA',1,1),(3,'P1a','protein',2,1),
           (4,'T1b','mRNA',1,1),(5,'P1b','protein',4,1),(6,'G2','gene',NULL,1),(7,'T2','mRNA',6,1),(8,'P2','protein',7,1),
           (9,'G3','gene',NULL,1),(10,'T3','mRNA',9,1),(11,'P3','protein',10,1),(12,'G4','gene',NULL,1),(13,'T4','mRNA',12,1),
           (14,'P4','protein',13,1),(15,'G5','gene',NULL,2),(16,'T5','mRNA',15,2),(17,'P5','protein',16,2)");
$_p = null;
$_fa = ''; $_fai = '';
foreach (['P1a' => 'MAAA', 'P1b' => 'MCCC', 'P2' => 'MDDD', 'P3' => 'MEEE', 'P4' => 'MFFF', 'P5' => 'MGGG'] as $_id => $_seq) {
    $_fa .= ">$_id desc of $_id\n";
    $_fai .= "$_id\t" . strlen($_seq) . "\t" . strlen($_fa) . "\t" . strlen($_seq) . "\t" . (strlen($_seq) + 1) . "\n";
    $_fa .= "$_seq\n";
}
file_put_contents("$_sd/protein.aa.fa", $_fa);
file_put_contents("$_sd/protein.aa.fa.fai", $_fai);
touch("$_sd/protein.aa.fa.phr");
$_st = ['protein' => ['pattern' => 'protein.aa.fa'], 'cds' => ['pattern' => 'cds.nt.fa']];
$_so = ['db_path' => "$_sd/organism.sqlite", 'sequence_types' => $_st, 'gene_set_ids' => [1]];
$_stream = function (array $ids, string $type, int $batch) use ($_sd, $_so) {
    $h = fopen('php://memory', 'w+');
    $r = moop_stream_sequences($h, $_sd, $ids, $type, $_so + ['batch' => $batch]);
    rewind($h); $r['fasta'] = stream_get_contents($h); fclose($h);
    preg_match_all('/^>(\S+)/m', $r['fasta'], $m); $r['ids'] = $m[1];
    return $r;
};
// Batches of 2: [G1, G2] then [P1a, G3] -- P1a was already written from G1, across the boundary.
$_r = $_stream(['G1', 'G2', 'P1a', 'G3', 'G2', 'G5'], 'protein', 2);
$_got = $_r['ids']; sort($_got);
ok($_got === ['P1a', 'P1b', 'P2', 'P3'] && $_r['written'] === 4,
   'every isoform of each gene, each protein once (an ID reached twice, across a batch boundary, is not repeated)');
ok(!in_array('P5', $_r['ids'], true), 'a gene outside the allowed gene set gives nothing (the access filter holds per batch)');
ok(strpos($_r['fasta'], ">P1a desc of P1a\nMAAA\n") !== false && substr($_r['fasta'], -1) === "\n",
   'records keep their FASTA header, and the output ends in a newline (two gene sets used to run together)');
$_one = $_stream(['G1', 'G2', 'G3'], 'protein', 500);
$_old = extractSequencesForAllTypes($_sd, expandFeaturesToAllSequenceTypes(['G1', 'G2', 'G3'], "$_sd/organism.sqlite", '', '', [1]), $_st)['content']['protein'];
ok($_one['fasta'] === $_old . "\n", 'a list that fits in one batch is byte-identical to the unbatched extraction');
$_r = $_stream(['G1', 'G2', 'G3', 'G4'], 'protein', 1);
ok(count($_r['ids']) === 5 && count(array_unique($_r['ids'])) === 5, 'batch size 1: every gene its own batch, nothing lost');
$_r = $_stream(['G1'], 'cds', 500);
ok($_r['has_file'] === false && $_r['fasta'] === '', 'no FASTA of that type in the gene set -> has_file false, so the caller can say so');

// Sequence Retrieval's download (moop_retrieval_stream): the page's own expansion -- a gene
// reaches its isoforms, a typed protein only itself -- one batch at a time.
require_once "$BASE/lib/database_queries.php";
require_once "$BASE/lib/parent_functions.php";
$_p = new PDO("sqlite:$_sd/organism.sqlite");
$_p->exec("ALTER TABLE feature ADD COLUMN organism_id INTEGER DEFAULT 1;
           ALTER TABLE feature ADD COLUMN feature_name TEXT DEFAULT '';
           ALTER TABLE feature ADD COLUMN feature_description TEXT DEFAULT '';
           CREATE TABLE organism (organism_id INTEGER PRIMARY KEY, genus TEXT, species TEXT, subtype TEXT, common_name TEXT, taxon_id INTEGER);
           CREATE TABLE genome (genome_id INTEGER PRIMARY KEY, genome_accession TEXT, genome_name TEXT);
           CREATE TABLE gene_set (gene_set_id INTEGER PRIMARY KEY, genome_id INTEGER, gene_set_name TEXT);
           INSERT INTO organism VALUES (1,'G','s','','',1); INSERT INTO genome VALUES (1,'A1','A1');
           INSERT INTO gene_set VALUES (1,1,'gs1'),(2,1,'gs2');");
$_p = null;
$_rctx = ['db_path' => "$_sd/organism.sqlite", 'gene_set_ids' => [1], 'gene_set_dir' => $_sd, 'assembly_dir' => $_sd,
          'sequence_types' => $_st, 'assembly' => 'A1', 'gene_set' => 'gs1'];
$_rs = function (array $ids, int $batch) use ($_rctx) {
    $h = fopen('php://memory', 'w+');
    $n = moop_retrieval_stream($h, array_map(fn($id) => ['id' => $id, 'start' => null, 'end' => null], $ids), 'protein', $_rctx + ['batch' => $batch]);
    rewind($h); $fa = stream_get_contents($h); fclose($h);
    preg_match_all('/^>(\S+)/m', $fa, $m);
    return ['n' => $n, 'ids' => $m[1], 'fasta' => $fa];
};
$_ch = moop_retrieval_children(['G1', 'P2', 'G5'], "$_sd/organism.sqlite", [1]);
ok($_ch === ['G1' => ['T1a', 'T1b', 'P1a', 'P1b']],
   'the page\'s expansion: a gene reaches its isoforms and proteins, a protein nothing, another gene set nothing');
$_r = $_rs(['G1', 'P2', 'P1a', 'G1', 'G5'], 1);
$_got = $_r['ids']; sort($_got);
ok($_got === ['P1a', 'P1b', 'P2'] && $_r['n'] === 3,
   'Sequence Retrieval download: each protein once though G1 and P1a reach it in different batches; a typed protein gives itself; another gene set nothing');
$_one = $_rs(['G1', 'P2'], 500);
$_page = moop_content_with_context(
    extractSequencesForAllTypes($_sd, buildTypedIds(['G1', 'P2', 'T1a', 'T1b', 'P1a', 'P1b'], "$_sd/organism.sqlite", 'A1', 'gs1'), $_st, '', 'A1',
                                [['id' => 'G1', 'start' => null, 'end' => null], ['id' => 'P2', 'start' => null, 'end' => null]],
                                moop_retrieval_children(['G1', 'P2'], "$_sd/organism.sqlite", [1]))['content'],
    "$_sd/organism.sqlite", [1])['protein'];
ok($_one['fasta'] === $_page . "\n", 'a short list downloads byte-for-byte what the page shows (plus the final newline)');
ok(strpos($_one['fasta'], ">P1a gene=G1 transcript=T1a desc of P1a\n") !== false,
   'page and download headers name the gene and isoform, then the original description (the header standard)');
$_h = fopen('php://memory', 'w+');
moop_stream_sequences($_h, $_sd, ['G2'], 'protein', $_so + ['context' => true]);
rewind($_h); $_ctxfa = stream_get_contents($_h); fclose($_h);
$_h = fopen('php://memory', 'w+');
moop_stream_sequences($_h, $_sd, ['G2'], 'protein', $_so);
rewind($_h); $_rawfa = stream_get_contents($_h); fclose($_h);
ok($_ctxfa === ">P2 gene=G2 transcript=T2 desc of P2\nMDDD\n" && $_rawfa === ">P2 desc of P2\nMDDD\n",
   'with context => true (Retrieve Selected, the Data Exporter) the headers are added; without it the FASTA is unchanged');
// The Data Exporter works the context out from the family its own walk returned (no second
// lookup: that was +22-34% of the export's time). It must agree with the lookup, ID for ID.
$_fam = [];
$_typed = expandFeaturesToAllSequenceTypes(['G1', 'G2', 'G3'], "$_sd/organism.sqlite", '', '', [1], $_fam);
ok(moop_anchors_from_family(array_keys($_typed), $_fam) == moop_genomic_anchors(array_keys($_typed), "$_sd/organism.sqlite", [1])
   && count($_fam) === count($_typed),
   'context from the export\'s own walk == the separate lookup, for every gene, mRNA and protein');
ok(expandFeaturesToAllSequenceTypes(['G1', 'G2', 'G3'], "$_sd/organism.sqlite", '', '', [1]) === $_typed,
   'asking for the family does not change the expansion');
$_loop = [10 => ['feature_uniquename' => 'A', 'feature_type' => 'protein', 'feature_name' => '', 'parent_feature_id' => 11],
          11 => ['feature_uniquename' => 'B', 'feature_type' => 'mRNA', 'feature_name' => '', 'parent_feature_id' => 10]];
ok((moop_anchors_from_family(['A'], $_loop)['A']['gene'] ?? null) === 'B', 'a parent loop in the data (A -> B -> A) ends the climb at B instead of spinning');
ok(moop_fasta_with_context(">P2 x\nM\n>Q no ctx\nAC\n>P2:1-2 r\nM\n", ['P2' => ['locus' => 'T2', 'gene' => 'G2', 'gene_name' => null, 'transcript' => 'T2']])
     === ">P2 gene=G2 transcript=T2 x\nM\n>Q no ctx\nAC\n>P2:1-2 gene=G2 transcript=T2 r\nM\n"
   && moop_fasta_with_context("no header line\nAC\n", ['P2' => ['locus' => 'T2', 'gene' => 'G2', 'gene_name' => null, 'transcript' => 'T2']]) === "no header line\nAC\n",
   'the header rewrite jumps record to record: first, middle and ranged headers; text with no header untouched');
// A gene "named" after one of its transcripts (24,286 NV2 genes) has no name worth showing: the
// lookup and the family route both drop it, while a real name stays.
$_p = new PDO("sqlite:$_sd/organism.sqlite");
$_p->exec("INSERT INTO feature (feature_id, feature_uniquename, feature_type, parent_feature_id, gene_set_id, feature_name) VALUES
           (30,'G9','gene',NULL,1,'T9a'),(31,'T9a','mRNA',30,1,''),(32,'P9','protein',31,1,''),(33,'G8','gene',NULL,1,'Rad17')");
$_p = null;
ok(moop_names_that_are_ids(['T9a', 'Rad17', '', null], "$_sd/organism.sqlite", [1]) === ['T9a' => true],
   'a "name" that is some feature\'s ID is found as one; a real name is not');
$_an9 = moop_genomic_anchors(['G9', 'P9', 'G8'], "$_sd/organism.sqlite", [1]);
$_fam9 = []; expandFeaturesToAllSequenceTypes(['G9', 'G8'], "$_sd/organism.sqlite", '', '', [1], $_fam9);
$_af9 = moop_anchors_from_family(['G9', 'P9', 'G8'], $_fam9);
ok($_an9['G9']['gene_name'] === null && $_an9['P9']['gene_name'] === null && $_an9['G8']['gene_name'] === 'Rad17' && $_af9 == $_an9,
   'NV2-style names dropped on both routes (lookup and family agree); a real name kept');
ok(moop_header_context('G9', $_an9['G9']) === '' && moop_header_context('G8', $_an9['G8']) === 'gene_name=Rad17',
   'a gene\'s own record: gene_name= when it has a real name, nothing otherwise');

// The gene page builds some FASTA in the browser (gene-model-viewer.js). Its headers come from one
// helper, fed the server's moop_header_context() text, so they match every download (piece 8).
$_gmv = file_get_contents("$BASE/js/modules/gene-model-viewer.js");
ok(preg_match_all('/`>\$\{/', $_gmv) === 1 && strpos($_gmv, 'function fastaHeader(') !== false
   && strpos(file_get_contents("$BASE/tools/parent.php"), "['header_context'] = moop_header_context(") !== false,
   'the gene page\'s browser-built FASTA headers all go through fastaHeader(), with context from the PHP rule');

// Every place that serves extracted sequences adds the same headers, so the site is consistent
// (Sofia, 2026-10-27). A new page or endpoint that calls extractSequencesForAllTypes() must too.
$_plain = [];
foreach (array_merge(glob("$BASE/tools/*.php"), glob("$BASE/api/*.php")) as $_f) {
    // Real calls only, read from PHP's tokens: a comment naming the function is not a call
    $_calls = [];
    foreach (token_get_all(file_get_contents($_f)) as $_tok) {
        if (is_array($_tok) && $_tok[0] === T_STRING) $_calls[$_tok[1]] = true;
    }
    if (isset($_calls['extractSequencesForAllTypes'])
        && !isset($_calls['moop_content_with_context']) && !isset($_calls['moop_fasta_with_context'])) $_plain[] = basename($_f);
}
ok($_plain === [], 'every page and endpoint that serves sequences adds the gene=/transcript= headers'
   . ($_plain ? ' -- not: ' . implode(', ', $_plain) : ''));
ok(moop_content_with_context(['protein' => ">P2 x\nM\n", 'genome' => ">P2 genomic c1:1-2(+)\nAC\n"], "$_sd/organism.sqlite", [1])
     === ['protein' => ">P2 gene=G2 transcript=T2 x\nM\n", 'genome' => ">P2 genomic c1:1-2(+)\nAC\n"]
   && moop_content_with_context(['protein' => ">P2 x\nM\n"], "$_sd/missing.sqlite", [1]) === ['protein' => ">P2 x\nM\n"],
   'genomic records are left alone (they carry it already); no database -> the sequences unchanged, never lost');

// A long list is summarised, not drawn: which IDs are in the gene set (one query per 5,000),
// and how much sequence a short one would draw, from the .fai alone.
ok(moop_retrieval_found(['G1', 'P2', 'nope', 'G5', 'G1'], "$_sd/organism.sqlite", [1]) === ['G1' => true, 'P2' => true],
   'found: only IDs in this gene set (G5 is in another, "nope" nowhere), each once');
$_req2 = [['id' => 'G1', 'start' => null, 'end' => null], ['id' => 'P2', 'start' => 1, 'end' => 2]];
ok(moop_retrieval_estimate_bytes($_req2, moop_retrieval_children(['G1', 'P2'], "$_sd/organism.sqlite", [1]), $_sd, $_st, ['has_genome' => false]) === 10,
   'size estimate from the .fai: G1 reaches P1a + P1b (4 + 4); a range counts its own length (P2:1-2 = 2); no genome, no genomic part');
ok(MOOP_RETRIEVAL_SHOW_MAX_IDS === 50 && MOOP_RETRIEVAL_SHOW_MAX_BYTES === 5000000,
   'the show-on-page limits are the decided ones (50 IDs; 5 MB, measured): change them on purpose, with the measurements');
array_map('unlink', glob("$_sd/*")); @rmdir($_sd);

// ----------------------------------------------------------------------------
group('feature_coords.tsv: one reader, every lookup');
require_once "$BASE/lib/feature_coords.php";
$_fc = sys_get_temp_dir() . '/moop_fc_' . getmypid();
@mkdir($_fc);
file_put_contents("$_fc/feature_coords.tsv", implode("\n", [
    "G10:pep\tG10\tc2\t50\t60\t+",
    "G10-RA\tG10\tc2\t50\t60\t+",
    "G1-RA\tG1\tc1\t100\t900\t- ",
    "G1-RB\tG1\tc1\t100\t900\t-",
    "B5\tB5\tc10\t5\t9",
    "short\tG9\tc3",
]) . "\n");
ok(moop_feature_coords_by_feature($_fc, ['G1-RB', 'G10-RA', 'nope']) ===
   ['G10-RA' => ['gene_id' => 'G10', 'chr' => 'c2', 'start' => 50, 'end' => 60, 'strand' => '+'],
    'G1-RB'  => ['gene_id' => 'G1', 'chr' => 'c1', 'start' => 100, 'end' => 900, 'strand' => '-']], 'by feature id (column 1)');
ok(moop_feature_coords_by_gene($_fc, ['G1', 'B5', 'G9']) ===
   ['G1' => ['chr' => 'c1', 'start' => 100, 'end' => 900, 'strand' => '-'],
    'B5' => ['chr' => 'c10', 'start' => 5, 'end' => 9, 'strand' => '.']],
   'by gene id: first row wins, strand trimmed in every lookup, a 5-column row counts, a short row does not');
ok(moop_feature_coords_by_gene($_fc, []) === [] && moop_feature_coords_by_feature($_fc, []) === [], 'an empty list asks for nothing');
ok((moop_feature_coords_find($_fc, 'G1')['id'] ?? '') === 'G1-RA', 'find: a gene id finds its first row...');
ok((moop_feature_coords_find($_fc, 'G10-RA')['gene_id'] ?? '') === 'G10', '...a feature id finds its own row');
ok(moop_feature_coords_find($_fc, 'G') === null && moop_feature_coords_find($_fc, '1-R') === null, '...and a substring of an id is not that id');
ok((moop_feature_coords_first($_fc)['id'] ?? '') === 'G10-RA', 'first: a derived id (X:pep) is skipped');
ok(moop_feature_coords_seqnames($_fc) === ['c1', 'c2', 'c3', 'c10'], 'sequence names: distinct, natural order');
ok(moop_feature_coords_seqnames("$_fc/none") === null && moop_feature_coords_find("$_fc/none", 'G1') === null, 'no file: null, not an error');
require_once "$BASE/lib/gff_gene_model.php";
ok(moop_feature_coords_loc($_fc, 'G1') === ['seqname' => 'c1', 'start' => 100, 'end' => 900, 'strand' => '-', 'loc_string' => 'c1:100-900'],
   'the gene page\'s Location reads through it');
array_map('unlink', glob("$_fc/*")); @rmdir($_fc);

// ----------------------------------------------------------------------------
group('GFF gene model: whole-value id matching, one reader');
require_once dirname(__DIR__) . '/lib/gff_gene_model.php';
$_a = moop_gff_attrs('ID=rna-XM_1.2;Parent=gene-FHDC1;Dbxref=GeneID:102421115,Genbank:XM_1.2');
ok(moop_gff_id_matches(['ID' => 'NV2g1.1'], 'NV2g1.1'), 'an identical id matches, version included');
ok(moop_gff_id_matches($_a, 'XM_1.2'), 'an id after one source prefix (rna-) matches');
ok(moop_gff_id_matches(['ID' => 'gene:ENSG1'], 'ENSG1'), '...and after gene:');
ok(moop_gff_id_matches($_a, '102421115'), 'a RefSeq gene matches by its exact GeneID');
ok(!moop_gff_id_matches(['ID' => 'X10'], 'X1'), 'X1 does NOT match X10 (the old strpos did)');
ok(!moop_gff_id_matches(['ID' => 'g.10'], 'g.1'), 'a .1 version never matches .10');
ok(!moop_gff_id_matches(['ID' => 'gene-A', 'Dbxref' => 'GeneID:1024211150'], '102421115'), 'a GeneID must match whole');
ok(moop_gff_parents(moop_gff_attrs('ID=t1;Parent=a,b')) === ['a', 'b'], 'Parent= may list several parents');
ok(moop_gff_parents(moop_gff_attrs('ID=SlugcT1.1;geneID=SlugcG1')) === ['SlugcG1'], 'geneID= links a transcript with no Parent=');
ok(moop_gff_parents(moop_gff_attrs('ID=SlugcG1;geneID=SlugcG1')) === [], '...but not a gene to itself');

// End to end on a made-up gene set: gene X1 overlaps its neighbour X10, whose line comes FIRST.
$_od = sys_get_temp_dir() . '/moop_gm_' . getmypid();
@mkdir("$_od/OrgA/asm1/gs1", 0777, true);
file_put_contents("$_od/OrgA/asm1/gs1/genes.gff", implode("\n", [
    "c1\tx\tgene\t100\t900\t.\t+\t.\tID=X10",
    "c1\tx\tmRNA\t100\t900\t.\t+\t.\tID=X10-RA;Parent=X10",
    "c1\tx\texon\t100\t900\t.\t+\t.\tParent=X10-RA",
    "c1\tx\tgene\t200\t500\t.\t-\t.\tID=X1",
    "c1\tx\tmRNA\t200\t500\t.\t-\t.\tID=X1-RA;Parent=X1",
    "c1\tx\texon\t200\t300\t.\t-\t.\tParent=X1-RA",
    "c1\tx\tCDS\t220\t300\t.\t-\t0\tParent=X1-RA",
    "c1\tx\tgene\t1000\t2000\t.\t+\t.\tID=G2",
    "c1\tx\ttranscript\t1000\t2000\t.\t+\t.\tID=G2.1;geneID=G2",
    "c1\tx\texon\t1000\t2000\t.\t+\t.\tParent=G2.1",
]) . "\n");
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['organism_data'] = $_od; $_c['genomes_directory'] = "$_od/none"; $_rp->setValue($_cfg, $_c);
$_m = moop_gene_model('OrgA', 'asm1', 'gs1', 'X1');
ok($_m && $_m['gff_id'] === 'X1' && array_column($_m['isoforms'], 'id') === ['X1-RA'],
   'X1\'s model is X1, not its overlapping neighbour X10 that comes first');
ok($_m && $_m['isoforms'][0]['cds'] === [['start' => 220, 'end' => 300]] && $_m['loc']['strand'] === '-',
   'its exons, CDS and strand come with it');
$_m = moop_gene_model('OrgA', 'asm1', 'gs1', 'G2');
ok($_m && array_column($_m['isoforms'], 'id') === ['G2.1'], 'a geneID= transcript is drawn under its gene');
ok(moop_gene_model('OrgA', 'asm1', 'gs1', 'X') === null, 'an id that is only a PREFIX of real ids finds nothing');
$_rp->setValue($_cfg, $_saved);
array_map('unlink', glob("$_od/OrgA/asm1/gs1/*")); @rmdir("$_od/OrgA/asm1/gs1"); @rmdir("$_od/OrgA/asm1"); @rmdir("$_od/OrgA"); @rmdir($_od);

// ----------------------------------------------------------------------------
group('Annotation scores: what each source\'s Score means, from the shipped table');
require_once dirname(__DIR__) . '/lib/annotation_scores.php';
$_sc = moop_score_config_normalize(json_decode(file_get_contents(dirname(__DIR__) . '/metadata/annotation_scores.json.example'), true));
$_k = fn($type, $source) => moop_score_kind($type, $source, $_sc);
ok($_k('Orthologs', 'OMA HOG orthologs (HUMAN)') === 'oma_relation', 'an OMA ortholog score is a relationship code, for any partner species');
ok($_k('Orthologs', 'EggNOG') === 'evalue', 'EggNOG in the same table is an E-value — the meaning changes row by row');
ok($_k('Domains', 'InterProScan (ProSiteProfiles)') === 'profile_score', 'a profile score is not read as an E-value');
ok($_k('Domains', 'InterProScan (InterPro)') === 'none', 'InterPro entries carry no score');
ok($_k('Gene Ontology', 'InterProScan (InterPro2GO)') === 'none', 'GO terms carry no score');
ok($_k('Closest Gene', 'Closest human gene (HGNC)') === 'closest_human', 'closest HUMAN gene uses the 7-tier scale');
ok($_k('Closest Gene', 'Closest mouse gene') === 'closest_species', 'closest gene in another species uses its own 4-rank scale');
ok($_k('Mystery Type', 'Some New Tool') === '', 'a source no rule covers has no kind (shown raw, listed for the admin)');
$_f = fn($score, $type, $source) => moop_format_score($score, $_k($type, $source), $_sc);
$_r = $_f(4.0, 'Orthologs', 'OMA pairwise orthologs (MOUSE)');
ok($_r['display'] === 'many:many' && $_r['export'] === 'many:many' && $_r['order'] === '4', 'OMA 4 shows and exports "many:many", sorts as 4');
ok($_f(9.0, 'Orthologs', 'OMA HOG orthologs (MOUSE)')['display'] === '9', 'a code with no words is shown as stored, not hidden');
ok($_f(2.66983e-05, 'Domains', 'InterProScan (CDD)')['display'] === '2.7e-5', 'an E-value is shortened');
ok($_f(2.66983e-05, 'Domains', 'InterProScan (CDD)')['export'] === '2.66983E-5' || $_f(2.66983e-05, 'Domains', 'InterProScan (CDD)')['export'] === (string)2.66983e-05, 'a download keeps the full E-value');
ok($_f(0.999424, 'Domains', 'SignalP')['display'] === '99.9%', 'a probability of 0.9994 reads 99.9%, not a rounded-up 100%');
ok($_f(1.0, 'Domains', 'DeepTMHMM')['display'] === '1 segment' && $_f(7.0, 'Domains', 'DeepTMHMM')['display'] === '7 segments', 'counts carry their unit, singular and plural');
ok(strpos($_f(null, 'Domains', 'InterProScan (Pfam)')['display'], '—') !== false, 'no score shows a dash');
$_bad = moop_score_config_normalize(['kinds' => ['k' => ['display' => 'evalue']], 'rules' => [['kind' => 'k'], ['source' => 'X', 'kind' => 'missing'], ['source' => 'Y', 'kind' => 'k']]]);
ok(count($_bad['rules']) === 1, 'a rule matching everything, or naming a missing kind, is dropped rather than applied');
// Fallbacks (type only) are a separate, later tier: wherever one sits in the file, it cannot
// shadow a source rule. As one ordered list, "Domains -> E-value" moved above ProSite would
// have silently turned every ProSite profile score into an "E-value".
$_tier = moop_score_config_normalize(['kinds' => ['e' => ['display' => 'evalue'], 'p' => ['display' => 'number']],
    'rules' => [['type' => 'Domains', 'kind' => 'e'], ['source' => 'InterProScan (ProSiteProfiles)', 'kind' => 'p']]]);
ok(moop_score_kind('Domains', 'InterProScan (ProSiteProfiles)', $_tier) === 'p', 'a fallback listed first does not shadow a source rule');
ok(moop_score_kind('Domains', 'InterProScan (Pfam)', $_tier) === 'e', 'the fallback still catches sources no rule names');
ok(moop_score_kind('Protein Features', 'InterProScan (SignalP_EUK)', $_sc) === 'none' && moop_score_kind('Protein Features', 'SignalP', $_sc) === 'signalp',
   'InterProScan\'s SignalP runs (no score) are not confused with standalone SignalP (a probability)');

// ----------------------------------------------------------------------------
group('naming tag: stripped from descriptions (shared fixture with the JS suite)');
require_once "$BASE/lib/functions_display.php";
foreach (json_decode(file_get_contents("$BASE/tests/fixtures/naming_tags.json"), true)['cases'] as [$_in, $_want]) {
    ok(moop_strip_naming_tag($_in) === $_want, json_encode($_in));
}

ok(moop_gene_symbol('HIVEP3', 'h1SMcG0000013') === 'HIVEP3' && moop_gene_symbol(' trp-1 ', 'g') === 'trp-1', 'symbol: a real symbol is shown, trimmed');
ok(moop_gene_symbol('', 'g') === '' && moop_gene_symbol(null, 'g') === '', 'symbol: blank → none');
ok(moop_gene_symbol('COKUS1KC_0003911-RA', 'COKUS1KC_0003911') === '', 'symbol: the gene\'s own id with a transcript suffix is not a symbol (Congeria unnamed genes)');
ok(moop_gene_symbol('t1.1', 'g1', ['t1.1', 't2.1']) === '', 'symbol: a child\'s id is not a symbol');
ok(moop_gene_symbol('LOC5512485', 'g') === '' && moop_gene_symbol('LOCK1', 'g') === 'LOCK1', 'symbol: an NCBI LOC placeholder is not shown; a real name starting LOC is');

// ----------------------------------------------------------------------------
group('expression: bundles (TPM tables) → yes/no');
// ----------------------------------------------------------------------------
// docs/plans/archive/EXPRESSION_COUNT_TABLES_PLAN.md. A made-up gene set: g1 has two transcripts, g2 one,
// g3 none in the table. All on temp files; no site data.
require_once "$BASE/lib/expression_functions.php";
$_xd = sys_get_temp_dir() . '/moop_expr_test_' . getmypid();
@mkdir($_xd);
$_xw = function (string $name, string $body) use ($_xd) { file_put_contents("$_xd/$name", $body); return "$_xd/$name"; };
$_xthrows = function (callable $fn) { try { $fn(); return false; } catch (RuntimeException $e) { return true; } };

$_m = moop_expression_read_matrix($_xw('a.tsv', "transcript_id\tS1\tS2\tS3\n\"t1.1\"\t2\t0\tNA\nt2.1\t3\t0\t\nt3.1\t0.5\t0.2\t9\n"));
ok($_m['samples'] === ['S1', 'S2', 'S3'], 'matrix: the id column header is not a sample; quotes stripped');
ok($_m['rows']['t1.1'] === [2.0, 0.0, null] && $_m['rows']['t2.1'][2] === null, 'matrix: NA and empty are null, 0 stays 0 — "not measured" is not "not expressed"');
$_r = moop_expression_read_matrix($_xw('r.tsv', "S1\tS2\ng1\t1\t2\n"));
ok($_r['samples'] === ['S1', 'S2'] && $_r['rows']['g1'] === [1.0, 2.0], 'matrix: R write.table header (no id cell) — every header cell is a sample');
ok($_xthrows(fn() => moop_expression_read_matrix($_xw('d.tsv', "id\tS1\ng1\t1\ng1\t2\n"))), 'matrix: a duplicated id is refused, not overwritten');
ok($_xthrows(fn() => moop_expression_read_matrix($_xw('n.tsv', "id\tS1\ng1\t-1\n"))), 'matrix: a negative TPM is refused');
ok($_xthrows(fn() => moop_expression_read_matrix($_xw('g.tsv', "id\tS1\tS2\ng1\t1\n"))), 'matrix: a short row is refused');

$_s = moop_expression_read_samples($_xw('s.tsv', "sample_id\tgroup\treplicate\tstage\nS3\tlate\t1\t48h\nS1\tearly\t1\t2h\nS2\tearly\t2\t2h\n"), $_m['samples']);
ok(array_column($_s['samples'], 'name') === ['S3', 'S1', 'S2'], 'samples.tsv: its row order is the display order');
ok($_s['samples'][0]['attrs'] === ['stage' => '48h'], 'samples.tsv: every other column is kept as an attribute');
ok($_xthrows(fn() => moop_expression_read_samples($_xw('s2.tsv', "sample_id\tgroup\nS1\ta\nS2\ta\n"), $_m['samples'])), 'samples.tsv: a sample in the table but not listed is refused');
ok($_xthrows(fn() => moop_expression_read_samples($_xw('s3.tsv', "sample_id\tgroup\nS1\ta\nS2\ta\nS3\ta\nS9\ta\n"), $_m['samples'])), 'samples.tsv: a listed sample not in the table is refused');
$_s0 = moop_expression_read_samples(null, ['A', 'B']);
ok($_s0['samples'][1]['group'] === 'B' && $_s0['warnings'], 'no samples.tsv: each sample is its own group, with a warning');

$_genes = ['g1' => true, 'g2' => true, 'g3' => true];
$_tx    = ['t1.1' => 'g1', 't2.1' => 'g1', 't3.1' => 'g2'];
$_mt = moop_expression_match_ids(['t1.1', 't2.1', 't3', 'ERCC-1'], $_genes, $_tx);
ok($_mt['level'] === 'transcript' && $_mt['exact'] === 2 && $_mt['by_version'] === 1 && $_mt['unmatched'] === ['ERCC-1'],
   'match: transcript level detected; a missing ".1" still matches; spike-ins are reported unmatched');
ok(moop_expression_match_ids(['g1', 'g2'], $_genes, $_tx)['level'] === 'gene', 'match: gene-level table detected');
$_amb = moop_expression_match_ids(['x'], [], ['x.1' => 'g1', 'x.2' => 'g1']);
ok($_amb['map'] === [], 'match: a versionless id that could be either of two transcripts is NOT guessed');

// Experiments as moop_expression_bundle_experiments() returns them: samples in display order.
$_smp = [['name' => 'S3', 'group_name' => 'late'], ['name' => 'S1', 'group_name' => 'early'], ['name' => 'S2', 'group_name' => 'early']];
$_e3  = ['detect_threshold' => 3.0, 'samples' => $_smp];
$_e1  = ['detect_threshold' => 1.0, 'samples' => $_smp];
$_gm = moop_expression_group_means($_smp, [null, 5.0, 0.0]);
ok($_gm === [['group' => 'late', 'mean' => null, 'n' => 0], ['group' => 'early', 'mean' => 2.5, 'n' => 2]], 'group means: replicates averaged; a group with nothing measured is null, not 0');
ok(moop_expression_call($_e3, [null, 5.0, 0.0])['call'] === 'no', 'call: early mean 2.5 is below this experiment\'s threshold of 3 → no');
ok(moop_expression_call($_e1, [null, 5.0, 0.0])['call'] === 'yes', 'call: the same values pass the default 1 TPM threshold → yes');
$_c = moop_expression_call($_e3, [9.0, 0.5, 0.2]);
ok($_c['call'] === 'yes' && $_c['top_group'] === 'late' && $_c['top_mean'] === 9.0, 'call: reports the highest group');
ok(moop_expression_call($_e3, null)['call'] === 'unknown', 'call: no row is "unknown", never "no"');

// --- counts path: exon-union lengths, counts → TPM, a whole bundle, the htseq converter's reader
$_ec = $_xw('exon_coords.tsv', "t1.1\tc\t+\t1,300\t1,100;201,300\nt2.1\tc\t+\t51,250\t51,150;241,250\nt3.1\tc\t-\t1,50\t1,50\n");
$_len = moop_expression_feature_lengths($_ec, $_tx);
ok($_len['t1.1'] === 200 && $_len['t2.1'] === 110, 'lengths: a transcript is the sum of its exons');
ok($_len['g1'] === 250, 'lengths: a gene is the UNION of its transcripts\' exons (1-150 ∪ 201-300 = 250), overlap not counted twice');
$_t = moop_expression_counts_to_tpm(['a' => [10.0, null], 'b' => [30.0, 4.0], 'c' => [5.0, 5.0]], ['a' => 100, 'b' => 300]);
ok(abs($_t['rows']['a'][0] - 500000) < 1e-6 && abs($_t['rows']['b'][0] - 500000) < 1e-6, 'TPM: equal reads per base → equal TPM, whatever the gene length');
ok($_t['rows']['a'][1] === null && abs($_t['rows']['b'][1] - 1e6) < 1e-6, 'TPM: a null count stays null and is left out of the sample total');
ok($_t['no_length'] === ['c'] && !isset($_t['rows']['c']), 'TPM: a feature with no exon length gets no TPM and is reported');
ok($_xthrows(fn() => moop_expression_read_matrix($_xw('c.tsv', "gene_id\tS1\ng1\t2.5\n"), true)), 'counts.tsv: a fractional "count" is refused');

$_hd = "$_xd/htseq"; @mkdir($_hd);
file_put_contents("$_hd/s.10.counts", "g1\t5\ng2\t1\n__no_feature\t100\n");
file_put_contents("$_hd/s.2.counts",  "g1\t3\n__no_feature\t7\n__ambiguous\t2\n");
$_h = moop_expression_read_count_dir($_hd);
ok($_h['samples'] === ['s.2', 's.10'], 'htseq dir: samples in natural order (s.2 before s.10), extension dropped');
ok($_h['rows']['g2'] === [null, 1.0] && !isset($_h['rows']['__no_feature']), 'htseq dir: a gene missing from one file is null there; __ counters are not genes');
ok($_h['special']['s.2'] === ['__no_feature' => 7, '__ambiguous' => 2], 'htseq dir: __ counters kept for the QC report');

// --- the gene page's words: detected yes/no + off/low/medium/high
$_lv = fn($m, $t = 1.0) => moop_expression_level(['call' => $m === null ? 'unknown' : ($m >= $t ? 'yes' : 'no'), 'top_mean' => $m, 'threshold' => $t]);
ok($_lv(0.5) === 'off' && $_lv(1.0) === 'low' && $_lv(9.99) === 'low', 'level: below 1 TPM is off; 1 to <10 is low');
ok($_lv(10.0) === 'medium' && $_lv(99.9) === 'medium' && $_lv(100.0) === 'high', 'level: 10 to <100 is medium; 100 and up is high');
ok($_lv(2.0, 3.0) === 'off', 'level: "off" follows the experiment\'s own threshold, so it can never disagree with "not detected"');
ok($_lv(null) === 'no data', 'level: a gene missing from an experiment is "no data", never "off"');

$_sx = fn($label) => ['label' => $label, 'meta' => ['citation' => 'PMID:1'], 'detect_threshold' => 1.0,
    'samples' => [['name' => 'A', 'group_name' => 'a'], ['name' => 'B', 'group_name' => 'b']]];
$_gs = moop_expression_summarize([$_sx('hi'), $_sx('off'), $_sx('none')], [0 => [2.0, 250.0], 1 => [0.1, 0.2]]);
ok(array_column($_gs['experiments'], 'level') === ['high', 'off', 'no data'], 'summary: one word per experiment, in order');
ok($_gs['detected'] === 1 && $_gs['with_data'] === 2, 'summary: "detected in 1 of 2" — an experiment without this gene is not counted as a "no"');
ok($_gs['experiments'][0]['top_group'] === 'b' && $_gs['experiments'][0]['top_mean'] === 250.0, 'summary: names the highest condition');

// --- the gene page's "Download TSV"
$_tx3 = ['label' => 'Dev', 'slug' => 'a_dev', 'samples' => [
    ['name' => 'S2', 'group_name' => 'early', 'replicate' => '1'],
    ['name' => 'S1', 'group_name' => "la\tte", 'replicate' => '']]];
$_tsv = explode("\n", rtrim(moop_expression_gene_tsv('g1', [3 => $_tx3, 4 => $_tx3], [3 => [2.5, null]]), "\n"));
ok($_tsv[0] === "gene\texperiment\texperiment_id\tsample\tcondition\treplicate\tvalue\tunit", 'tsv: header names every column');
ok(($_tsv[1] ?? '') === "g1\tDev\ta_dev\tS2\tearly\t1\t2.5\tTPM", 'tsv: one row per sample, in display order, with the raw value and its unit (TPM when unstated)');
ok(($_tsv[2] ?? '') === "g1\tDev\ta_dev\tS1\tla te\t\tNA\tTPM", 'tsv: a missing value is NA, never 0; a tab inside a name cannot shift columns');
$_tsv = explode("\n", rtrim(moop_expression_gene_tsv('g1', [0 => ['unit' => 'CPM'] + $_tx3], [0 => [7.0, 1.0]]), "\n"));
ok(substr($_tsv[1] ?? '', -4) === "\tCPM", 'tsv: a single-cell experiment\'s rows say CPM');

// --- units: experiment.json "unit", shown beside every value
ok(moop_expression_unit([]) === 'TPM' && moop_expression_unit(['unit' => '']) === 'TPM', 'unit: absent or empty reads as TPM, the spec default');
ok(moop_expression_unit(['unit' => 'CPM']) === 'CPM' && moop_expression_unit(['unit' => ' FPKM ']) === 'FPKM', 'unit: the stated unit, trimmed');
ok(moop_expression_unit(['unit' => '<b>x</b>']) === 'TPM' && moop_expression_unit(['unit' => 'counts per million reads mapped']) === 'TPM',
   'unit: anything that is not a short unit name is not printed into the page');
ok(moop_expression_units_label([['unit' => 'TPM'], ['unit' => 'CPM'], ['unit' => 'TPM']]) === 'TPM / CPM'
   && moop_expression_units_label([['unit' => 'TPM']]) === 'TPM', 'unit: a mixed selection names each unit once');
ok(in_array('unit', MOOP_EXPRESSION_OVERRIDABLE, true), 'unit: correctable by an override, like the other experiment fields');
$_gu = moop_expression_summarize([['unit' => 'CPM'] + $_sx('sc')], [0 => [2.0, 5.0]]);
ok(($_gu['experiments'][0]['unit'] ?? null) === 'CPM', 'unit: the gene page summary carries each experiment\'s unit');
ok(count($_tsv) === 3, 'tsv: an experiment without this gene contributes no rows');

// --- bars on the gene page
$_grp = fn(array $m) => array_map(fn($k, $v) => ['group' => $k, 'mean' => $v, 'n' => 1], array_keys($m), $m);
$_sv = moop_expression_sparkline_svg($_grp(['zygote' => 1.2, 'gastrula' => 265.0, 'polyp' => 0.0]), 'high');
ok(substr_count($_sv, 'class="expr-bar"') === 3 && strpos($_sv, '<polyline') === false && strpos($_sv, '<path') === false,
   'bars: one bar per condition, never a line');
ok(strpos($_sv, '<title>gastrula: 265 TPM</title>') !== false && strpos($_sv, '<title>zygote: 1.2 TPM</title>') !== false, 'bars: each bar\'s hover names its condition and value');
ok(preg_match('/<title>polyp: 0\.0 TPM<\/title>.*?height="1"\/>/', $_sv) === 1, 'bars: a measured zero is a hairline, not missing');
ok(moop_expression_sparkline_svg($_grp(['a' => 0.1, 'b' => 0.5]), 'off') === '' && moop_expression_sparkline_svg([], 'no data') === '',
   'bars: an "off" gene draws nothing — 0.1 vs 0.5 TPM is not a pattern');
$_lo = moop_expression_sparkline_svg($_grp(['a' => 2.0, 'b' => 5.0]), 'low');
ok(preg_match('/<title>b: 5\.0 TPM<\/title>.*?height="11"\/>/', $_lo) === 1, 'bars: scale never below 10 TPM, so a low gene\'s tallest bar is half height, not full');
$_nd = moop_expression_sparkline_svg([['group' => 'x', 'mean' => null, 'n' => 0], ['group' => 'y', 'mean' => 50.0, 'n' => 1]], 'medium');
ok(strpos($_nd, 'expr-bar-none') !== false && strpos($_nd, '<title>x: no data</title>') !== false, 'bars: an unmeasured condition is marked "no data", distinct from zero');
ok(strpos(moop_expression_sparkline_svg($_grp(['<b>&' => 50.0]), 'medium'), '&lt;b&gt;&amp;: 50 TPM') !== false, 'bars: condition names are escaped once');

// --- time courses: a line with dots (2026-12-03)
ok(moop_expression_hours('12 hpf') === 12.0 && moop_expression_hours('80min') === 80 / 60 && moop_expression_hours('-20min') === -20 / 60
   && moop_expression_hours('4 dpf') === 96.0 && moop_expression_hours('2 h') === 2.0 && moop_expression_hours('1.5hpf') === 1.5,
   'time: hpf, h, min (incl. before fertilisation) and dpf are read as hours');
ok(moop_expression_hours('adult') === null && moop_expression_hours('') === null && moop_expression_hours('late gastrula') === null && moop_expression_hours('12') === null,
   'time: a word or a bare number (no unit) is not a time');
$_ts = fn(array $rows) => array_map(fn($r) => ['group_name' => $r[0], 'attrs' => $r[1] === null ? [] : ['time' => $r[1]]], $rows);
ok(moop_expression_group_times($_ts([['0h', '0 hpf'], ['1h', '50min'], ['1h', '70min'], ['6h', '6 hpf']])) === ['0h' => 0.0, '1h' => 1.0, '6h' => 6.0],
   'time course: a group\'s time is the average of its samples\' times');
ok(moop_expression_group_times($_ts([['wt 2h', '2 hpf'], ['amanitin 2h', '2 hpf'], ['wt 4h', '4 hpf']])) === null,
   'time course: two groups at the same time (two series) keep bars');
ok(moop_expression_group_times($_ts([['a', '2 hpf'], ['b', null], ['c', '6 hpf']])) === null && moop_expression_group_times($_ts([['a', '2 hpf'], ['b', '4 hpf']])) === null,
   'time course: a group without a time, or fewer than 3 time points, keeps bars');
$_tl = moop_expression_sparkline_svg($_grp(['0 hpf' => 1.0, '1 hpf' => null, '2 hpf' => 20.0, '3 hpf' => 40.0, '10 hpf' => 80.0]), 'medium', 'CPM',
                                     ['0 hpf' => 0.0, '1 hpf' => 1.0, '2 hpf' => 2.0, '3 hpf' => 3.0, '10 hpf' => 10.0]);
ok(substr_count($_tl, '<circle class="expr-dot"') === 4 && substr_count($_tl, '<polyline') === 1 && strpos($_tl, 'class="expr-bar"') === false,
   'time course: a dot per measured time point, a line through them, no bars');
ok(strpos($_tl, '<title>1 hpf: no data</title>') !== false && strpos($_tl, '<title>3 hpf: 40 CPM</title>') !== false,
   'time course: every time point has a hover with its value and unit; an unmeasured one says no data');
ok(preg_match('/cx="2\.5".*cx="25\.5".*cx="37".*cx="117\.5"/s', $_tl) === 1,
   'time course: dots are spaced by real time (0, 2, 3 and 10 h across the 120 px strip)');
$_tg = moop_expression_sparkline_svg($_grp(['0 hpf' => 5.0, '1 hpf' => 6.0, '2 hpf' => null, '3 hpf' => 40.0, '4 hpf' => 30.0]), 'medium', 'TPM',
                                     ['0 hpf' => 0.0, '1 hpf' => 1.0, '2 hpf' => 2.0, '3 hpf' => 3.0, '4 hpf' => 4.0]);
ok(substr_count($_tg, '<polyline') === 2, 'time course: the line breaks at a time point with no data (a gap, never a zero)');

// --- several series at the same times: one strip per series (2026-12-03, option C)
// rows: [group, time, attrs]
$_ss = fn(array $rows) => array_map(fn($r) => ['group_name' => $r[0], 'attrs' => ['time' => $r[1]] + $r[2]], $rows);
$_baz = $_ss([['2h wt', '2 hpf', ['treatment' => 'none (wild type)']], ['2h ama', '2 hpf', ['treatment' => 'alpha-amanitin']],
              ['4h wt', '4 hpf', ['treatment' => 'none (wild type)']], ['4h ama', '4 hpf', ['treatment' => 'alpha-amanitin']],
              ['6h wt', '6 hpf', ['treatment' => 'none (wild type)']], ['6h ama', '6 hpf', ['treatment' => 'alpha-amanitin']]]);
$_sr = moop_expression_series($_baz);
ok($_sr !== null && $_sr['column'] === 'treatment' && $_sr['names'] === ['none (wild type)', 'alpha-amanitin'] && $_sr['of']['4h ama'] === 'alpha-amanitin',
   'series: wild type and treated at the same hours are two series, named from `treatment`, in file order');
$_fox = $_ss([['48 wt', '48hpf', ['condition' => 'wild type']], ['48 m', '48hpf', ['condition' => 'foxA mutant']],
              ['72 wt', '72hpf', ['condition' => 'wild type']], ['72 m', '72hpf', ['condition' => 'foxA mutant']],
              ['96 wt', '96hpf', ['condition' => 'wild type']], ['96 m', '96hpf', ['condition' => 'foxA mutant']]]);
ok((moop_expression_series($_fox)['column'] ?? '') === 'condition', 'series: a genotype kept in `condition` (empty `treatment`) is found too');
$_fld = $_ss([['8 s', '8h', ['sample_type' => 'single animal']], ['8 p', '8h', ['sample_type' => 'pooled']], ['9 s', '9h', ['sample_type' => 'single animal']],
              ['9 p', '9h', ['sample_type' => 'pooled']], ['10 s', '10h', ['sample_type' => 'single animal']], ['10 p', '10h', ['sample_type' => 'pooled']]]);
ok((moop_expression_series($_fld)['names'] ?? []) === ['single animal', 'pooled'], 'series: single animal vs pooled kept in `sample_type` is found (field study, 12-03)');
ok(moop_expression_series($_ss([['a', '2 hpf', ['treatment' => 'x']], ['b', '4 hpf', ['treatment' => 'x']], ['c', '6 hpf', ['treatment' => 'x']]])) === null,
   'series: a plain time course (one group per time) is not a multi-series one -- it keeps its single line');
ok(moop_expression_series($_ss([['a', '72 hpf', ['treatment' => 'ctl']], ['b', '72 hpf', ['treatment' => 'sh1']], ['c', '72 hpf', ['treatment' => 'sh2']]])) === null,
   'series: one time point only (hox knockdown) is not a time course -- bars');
ok(moop_expression_series($_ss([['p', '2 hpf', ['treatment' => 'a']], ['q', '2 hpf', ['treatment' => 'a']], ['r', '4 hpf', ['treatment' => 'a']],
                                 ['s', '4 hpf', ['treatment' => 'b']], ['t', '6 hpf', ['treatment' => 'a']]])) === null,
   'series: a column that leaves two groups of one series at the same time does not split them -- bars');
ok(moop_expression_series_classes(['dark:dark', 'red light:dark', 'green light:dark', 'blue light:dark'])
   === ['dark:dark' => 'expr-s-grey', 'red light:dark' => 'expr-s-red', 'green light:dark' => 'expr-s-green', 'blue light:dark' => 'expr-s-blue'],
   'series colours: a name that says a colour gets that colour; the first other series is grey');
$_sh = moop_expression_series_html($_grp(['2h wt' => 50.0, '2h ama' => 40.0, '4h wt' => 60.0, '4h ama' => 20.0, '6h wt' => 80.0, '6h ama' => 5.0]), 'medium', $_sr, 'TPM');
ok(substr_count($_sh, 'class="expr-series-row') === 2 && substr_count($_sh, '<polyline') === 2 && substr_count($_sh, '<circle class="expr-dot"') === 6
   && strpos($_sh, '<title>6h ama: 5.0 TPM</title>') !== false && strpos($_sh, 'title="Treatment: none (wild type)">none (wild type)</span>') !== false,
   'series strips: one strip per series, each with its name, a dot per time and its value on hover');
ok(preg_match('/expr-s-blue.*?<circle class="expr-dot" cx="\d+(\.\d+)?" cy="(\d+(\.\d+)?)".*?<circle class="expr-dot" cx="\d+(\.\d+)?" cy="(\d+(\.\d+)?)"/s', $_sh, $_m) === 1
   && (float)$_m[5] > (float)$_m[2] && preg_match('/height="14"/', $_sh) === 1,
   'series strips: share one scale -- amanitin falling from 40 to 20 TPM sits lower on its 14 px strip');
ok(moop_expression_series_html($_grp(['2h wt' => 0.1, '2h ama' => 0.2]), 'off', $_sr, 'TPM') === '', 'series strips: an "off" gene draws nothing');

// --- reading bundles straight from disk (docs/EXPRESSION_BUNDLE_SPEC.md) + overrides
$_old_log = ini_set('error_log', '/dev/null');   // skipped experiments are logged; keep test output clean
$_root = "$_xd/bundles"; @mkdir($_root);
$_mk = function (string $slug, array $files) use ($_root) {
    @mkdir("$_root/$slug");
    foreach ($files as $n => $body) file_put_contents("$_root/$slug/$n", $body);
};
// tpm.tsv columns deliberately in a different order from samples.tsv
$_mk('a_dev', ['experiment.json' => '{"label":"Dev","access_level":"PUBLIC","citation":"PMID:1"}',
    'samples.tsv' => "sample_id\tgroup\treplicate\nS2\tearly\t1\nS1\tlate\t1\n",
    'tpm.tsv'     => "gene_id\tS1\tS2\ng1\t250\t2\ng2\tNA\t0\n"]);
$_mk('b_secret', ['experiment.json' => '{"label":"Secret","access_level":"COLLABORATOR","assay":"bulk_rna"}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_mk('c_broken', ['experiment.json' => '{"label":"Broken","access_level":"PUBLIC"}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\nS9\ty\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_mk('d_nolabel', ['experiment.json' => '{"access_level":"PUBLIC"}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_mk('e_half', ['experiment.json' => '{"label":"Half-copied","access_level":"PUBLIC"}']);
$_mk('f_mixedcase', ['experiment.json' => '{"label":"Mixed","access_level":"Public"}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_mk('g_typo', ['experiment.json' => '{"label":"Typo","access_level":"COLABORATOR"}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_p = 'Org/Asm/GS/';

// Who sees an experiment comes from the session now (moop_analysis_allows), not an argument.
$_bx = function (string $level, ?array $ov = []) use ($_root, $_p) {
    $keep = $_SESSION ?? [];
    $_SESSION = ['access_level' => $level, 'access' => [], 'username' => strtolower($level)];
    $r = moop_expression_bundle_experiments($_root, $_p, $ov);
    $_SESSION = $keep;
    return $r;
};
$_be = $_bx('PUBLIC');
ok(array_column($_be, 'slug') === ['a_dev', 'f_mixedcase'], 'bundles: PUBLIC sees the public, well-formed experiments ("Public" matches case-insensitively) — broken, unlabelled and half-copied ones are skipped');
ok(array_column($_bx('COLLABORATOR'), 'slug') === ['a_dev', 'b_secret', 'f_mixedcase'], 'bundles: COLLABORATOR also sees the COLLABORATOR one');
ok(!in_array('g_typo', array_column($_bx('IP_IN_RANGE'), 'slug'), true)
   && in_array('g_typo', array_column($_bx('ADMIN'), 'slug'), true), 'bundles: a misspelled access level fails closed (ADMIN only)');
$_bv = moop_expression_bundle_values($_be[0], ['g1', 'g2', 'g9']);
ok($_bv['g1'] === [2.0, 250.0], 'bundles: values come back in samples.tsv order (S2, S1), not tpm.tsv column order');
ok($_bv['g2'] === [0.0, null] && !isset($_bv['g9']), 'bundles: NA is null, 0 is 0, an absent gene is absent');

$_ov = [$_p . 'b_secret' => ['access_level' => 'PUBLIC']];
ok(array_column($_bx('PUBLIC', $_ov), 'slug') === ['a_dev', 'f_mixedcase'] && in_array('b_secret', array_column($_bx('ADMIN', $_ov), 'slug'), true),
   'override: access_level is no longer overridable (access_rules.json is) -- an override still naming it makes the experiment admins-only, never wider');
$_ov2 = [$_p . 'b_secret' => ['label' => 'Renamed', 'assay' => 'overridden']];
$_be2 = $_bx('COLLABORATOR', $_ov2);
ok(array_column($_be2, 'label') === ['Dev', 'Renamed', 'Mixed'], 'override: label replaces the bundle\'s value');
ok($_be2[1]['meta']['assay'] === 'bulk_rna', 'override: a field outside the allowlist (assay) changes nothing');
ok($_bx('PUBLIC', [$_p . 'a_dev' => ['label' => null]])[0]['label'] === 'Dev',
   'override: an empty value keeps the default (the config_editable.json convention)');
ok($_bx('ADMIN', null) === [], 'override: an unreadable overrides file shows NOTHING — fail closed, never back to the bundle default');
file_put_contents("$_xd/ov_bad.json", '{"not json');
ok(moop_expression_load_overrides("$_xd/ov_bad.json") === null && moop_expression_load_overrides("$_xd/none.json") === [],
   'override: a corrupt file loads as null (fail closed); a missing file is simply no overrides');
// Featured experiments (2026-12-02): shown first on gene pages, in the admin's order; set web-side only.
$_fe = $_bx('COLLABORATOR', [$_p . 'f_mixedcase' => ['featured' => 1], $_p . 'b_secret' => ['featured' => 2, 'label' => 'Renamed']]);
ok(array_column($_fe, 'slug') === ['f_mixedcase', 'b_secret', 'a_dev'] && array_column($_fe, 'featured') === [1, 2, 0],
   'featured: featured experiments come first, by position; the rest keep folder order');
ok(array_column($_bx('PUBLIC', [$_p . 'b_secret' => ['featured' => 1]]), 'slug') === ['a_dev', 'f_mixedcase'],
   'featured: a featured experiment the visitor may not see is still not shown');
ok($_bx('PUBLIC', [$_p . 'a_dev' => ['featured' => 'x']])[0]['featured'] === 0, 'featured: a position that is not a whole number is ignored');
$_mk('h_bundle_feat', ['experiment.json' => '{"label":"Self-featured","access_level":"PUBLIC","featured":1}',
    'samples.tsv' => "sample_id\tgroup\nS1\tx\n", 'tpm.tsv' => "gene_id\tS1\ng1\t5\n"]);
$_skip = null;
$_keep = $_SESSION ?? []; $_SESSION = ['access_level' => 'ADMIN', 'access' => [], 'username' => 'admin'];
$_hb = moop_expression_bundle_experiments($_root, $_p, [], $_skip);
$_SESSION = $_keep;
ok(array_column($_hb, 'slug')[0] === 'a_dev' && array_sum(array_column($_hb, 'featured')) === 0,
   'featured: a bundle cannot feature itself (experiment.json "featured" is ignored) -- it is a site choice');
ok(isset($_skip['c_broken'], $_skip['d_nolabel'], $_skip['e_half']) && !isset($_skip['a_dev']),
   'featured: the experiments the site cannot read are reported, with the reason, for the admin page');
$_sum = moop_expression_summarize($_fe, []);
ok(array_column($_sum['experiments'], 'featured') === [true, true, false], 'featured: the gene page summary carries the flag');
$_ovf = "$_xd/ov_feat.json";
file_put_contents($_ovf, json_encode([$_p . 'a_dev' => ['label' => 'Kept', 'featured' => 3], 'Other/A/G/x' => ['featured' => 1]]));
$_sv = moop_expression_featured_save($_ovf, $_p, ['a_dev', 'b_secret', 'f_mixedcase'], ['f_mixedcase', 'a_dev']);
$_sd = json_decode(file_get_contents($_ovf), true);
ok($_sv['ok'] && $_sd[$_p . 'f_mixedcase'] === ['featured' => 1] && $_sd[$_p . 'a_dev'] === ['label' => 'Kept', 'featured' => 2]
   && !isset($_sd[$_p . 'b_secret']) && $_sd['Other/A/G/x'] === ['featured' => 1],
   'featured save: positions follow the given order, other fields and other gene sets are kept, nothing empty is written');
moop_expression_featured_save($_ovf, $_p, ['a_dev', 'b_secret', 'f_mixedcase'], []);
ok(json_decode(file_get_contents($_ovf), true) === [$_p . 'a_dev' => ['label' => 'Kept'], 'Other/A/G/x' => ['featured' => 1]],
   'featured save: un-featuring removes only the position');
file_put_contents($_ovf, '{"broken');
ok(!moop_expression_featured_save($_ovf, $_p, ['a_dev'], ['a_dev'])['ok'] && file_get_contents($_ovf) === '{"broken',
   'featured save: an unreadable file is refused and left exactly as it was');
ok(moop_expression_override_problems([$_p . 'a_dev' => ['featured' => 1]], $_p, ['a_dev']) === [],
   'featured: the checker does not report "featured" as an unknown override field');
$_pr = moop_expression_override_problems([$_p . 'gone' => [], $_p . 'a_dev' => ['colour' => 'red'], 'Other/X/Y/z' => []], $_p, ['a_dev']);
ok(count($_pr) === 2 && strpos($_pr[0], 'no such experiment') !== false && strpos($_pr[1], "'colour'") !== false,
   'override: the checker reports a leftover entry and a field that cannot be overridden; other gene sets are not its business');

$_sum = moop_expression_summarize([0 => $_be[0]], [0 => $_bv['g1']]);
ok($_sum['experiments'][0]['level'] === 'high' && $_sum['experiments'][0]['top_group'] === 'late', 'bundles: the gene page summary works the same on bundle data');
ini_set('error_log', $_old_log === false ? '' : $_old_log);
exec('rm -rf ' . escapeshellarg($_root));

array_map('unlink', glob("$_hd/*")); @rmdir($_hd);
array_map('unlink', glob("$_xd/*")); @rmdir($_xd);

// ----------------------------------------------------------------------------
group('Sequence type -> BLAST dbtype is decided by config KEY, not filename');
// The protein FASTA used to be recognised by strpos($filename, 'protein'). A renamed
// pattern then indexed protein as nucleotide -- silently. Prove the key decides.
require_once "$BASE/lib/blast_functions.php";
ok(sequence_type_for_filename('protein.aa.fa') === 'protein', 'protein pattern maps to the protein type');
ok(sequence_type_for_filename('geneset.json') === null,       'a non-sequence file maps to no type');
ok(sequence_type_blast_dbtype('protein') === 'prot',          'protein type -> prot');
ok(sequence_type_blast_dbtype('transcript') === 'nucl',       'transcript type -> nucl');

$_cm   = ConfigManager::getInstance();
$_prop = new ReflectionProperty(ConfigManager::class, 'config');
$_prop->setAccessible(true);
$_saved = $_prop->getValue($_cm);
$_renamed = $_saved;
$_renamed['sequence_types']['protein']['pattern'] = 'peptides.fa';
$_prop->setValue($_cm, $_renamed);
ok(sequence_type_blast_dbtype((string)sequence_type_for_filename('peptides.fa')) === 'prot',
   'renamed protein pattern (no "protein" in the name) is still indexed as prot');
$_bd = sys_get_temp_dir() . '/moop_blast_smoke_' . getmypid();
@mkdir("$_bd/Org/Asm/GS", 0700, true);
file_put_contents("$_bd/Org/Asm/GS/notes.txt", "not a fasta\n");
$_r = generateBlastIndexes('Org', 'Asm', 'notes.txt', $_bd, 'GS');
ok(str_starts_with($_r['message'], 'Not a configured sequence FASTA'),
   'generateBlastIndexes refuses a file that is not a configured sequence FASTA');
exec('rm -rf ' . escapeshellarg($_bd));
$_prop->setValue($_cm, $_saved);

// ----------------------------------------------------------------------------
group('Data directories the web builds into need SGID + the web group');
// performPermissionCheck() only checked SGID/group in its 'writable' branch, and the
// organism tree is 'data' -- so only the Organism Setup Checklist's private copy of the
// rule ever enforced it. Hermetic: a temp dir, its own group standing in for the web group.
require_once "$BASE/lib/permission_check.php";
$_pd = sys_get_temp_dir() . '/moop_perm_smoke_' . getmypid();
@mkdir($_pd, 0700, true);
chmod($_pd, 0775);
// Same lookup the checker uses: posix when present, else `stat` (CLI PHP here has no posix).
$_grp = function_exists('posix_getgrgid') ? (posix_getgrgid(filegroup($_pd))['name'] ?? '')
                                          : trim((string)shell_exec('stat -c %G ' . escapeshellarg($_pd)));
foreach (['Organism Directory', 'Assembly Subdirectory: O/A', 'Gene Set Subdirectory: O/A/G'] as $_name) {
    clearstatcache();
    $_c = performPermissionCheck($_pd, ['name' => $_name, 'type' => 'directory', 'required_group' => $_grp], $_grp);
    ok((bool)preg_grep('/Missing the SGID bit/', $_c['issues']), "$_name: missing SGID is reported");
    ok(in_array("sudo find '$_pd' -type d -exec chmod g+rwxs {} +", moop_permission_fix_commands($_c, ''), true),
       "$_name: fix touches directories only (find -type d), never chmod -R");
}
$_c = performPermissionCheck($_pd, ['name' => 'Organism Directory', 'type' => 'directory', 'required_group' => 'no-such-group-xyz'], 'no-such-group-xyz');
ok((bool)preg_grep('/should be no-such-group-xyz/', $_c['issues']), 'wrong group is reported');
chmod($_pd, 02775); clearstatcache();
$_c = performPermissionCheck($_pd, ['name' => 'Organism Directory', 'type' => 'directory', 'required_group' => $_grp], $_grp);
ok(empty($_c['issues']), 'SGID + correct group: clean');
$_c = performPermissionCheck($_pd, ['name' => 'Some Other Data Directory', 'type' => 'directory'], $_grp);
ok(!preg_grep('/SGID/', $_c['issues'] ?? []), 'non-build data directories are not held to SGID');
@rmdir($_pd);

// ----------------------------------------------------------------------------
group('Organism health lists shared by the dashboard and the setup checklist');
// The checklist kept private copies of these and disagreed with the dashboard: its
// "ungrouped" passed an organism if ANY entry had a group. One ungrouped assembly is
// invisible to users, so the rule is per ASSEMBLY.
require_once "$BASE/lib/functions_data.php";
$_cache = [
    'Allgrouped' => ['assemblies' => ['A1', 'A2'], 'overall_status' => ['checks' => ['in_taxonomy_tree' => true]]],
    'Halfgrouped'=> ['assemblies' => ['B1', 'B2'], 'overall_status' => ['checks' => ['in_taxonomy_tree' => false]]],
    'Nogroups'   => ['assemblies' => ['C1'],       'overall_status' => ['checks' => []]],
];
$_groups = [
    ['organism' => 'Allgrouped',  'assembly' => 'A1', 'groups' => ['G']],
    ['organism' => 'Allgrouped',  'assembly' => 'A2', 'groups' => ['G']],
    ['organism' => 'Halfgrouped', 'assembly' => 'B1', 'groups' => ['G']],
    ['organism' => 'Halfgrouped', 'assembly' => 'B2', 'groups' => []],
];
ok(getUngroupedOrganisms($_cache, $_groups) === ['Halfgrouped', 'Nogroups'],
   'ungrouped is per assembly: one ungrouped assembly makes the organism ungrouped');
ok(getOrganismsNotInTree($_cache) === ['Halfgrouped'],
   'not-in-tree reads the cache flag; a missing flag is not reported as absent');

// ----------------------------------------------------------------------------
group('Missing FASTA is reported per gene set, by type');
// Manage Organisms said only "Missing gene-set FASTA" and tinted all 24 transcriptome-only
// assemblies as missing data (genome.fa was in the same list). assembly_fasta_gaps() names
// the missing type per gene set; genome is the assembly's, and a non-gene-set dir (Schmidtea's
// empty *_orig) is not a gene set missing everything.
require_once "$BASE/lib/functions_filesystem.php";
$_cm   = ConfigManager::getInstance();
$_prop = new ReflectionProperty(ConfigManager::class, 'config');
$_prop->setAccessible(true);
$_saved = $_prop->getValue($_cm);
$_st = ['protein'    => ['pattern' => 'protein.aa.fa',    'label' => 'Protein'],
        'transcript' => ['pattern' => 'transcript.nt.fa', 'label' => 'mRNA'],
        'cds'        => ['pattern' => 'cds.nt.fa',        'label' => 'CDS'],
        'genome'     => ['pattern' => 'genome.fa',        'label' => 'Genome']];
$_prop->setValue($_cm, array_merge($_saved, ['sequence_types' => $_st]));
$_fd = sys_get_temp_dir() . '/moop_fastagaps_' . getmypid();
@mkdir("$_fd/Full/GS", 0700, true);
@mkdir("$_fd/Full/Partial", 0700, true);
@mkdir("$_fd/Empty/old_orig", 0700, true);
foreach (['protein.aa.fa', 'transcript.nt.fa', 'cds.nt.fa'] as $_f) touch("$_fd/Full/GS/$_f");
touch("$_fd/Full/Partial/protein.aa.fa");
touch("$_fd/Full/genome.fa");
$_g = assembly_fasta_gaps("$_fd/Full", $_st);
ok($_g['has_genome'] === true, 'genome.fa at the assembly level is found');
ok($_g['gene_sets'] === ['GS' => [], 'Partial' => ['transcript', 'cds']],
   'each gene set lists exactly the types it lacks; a complete sibling does not hide them');
$_g = assembly_fasta_gaps("$_fd/Empty", $_st);
ok($_g['has_genome'] === false && $_g['gene_sets'] === [],
   'an assembly with only a non-FASTA dir has NO gene sets (not one missing everything)');
exec('rm -rf ' . escapeshellarg($_fd));
$_prop->setValue($_cm, $_saved);

// ----------------------------------------------------------------------------
group('A partial gene set grades Incomplete; issue colours have one source');
// Health said "Complete" beside a gene set with no CDS: no check asked per gene set.
// gene_sets_complete does, and it is NOT critical -- the data that is there still works.
$_asm = fn(array $gene_sets, bool $genome) => ['gaps' => ['has_genome' => $genome, 'gene_sets' => $gene_sets], 'fasta_files' => ['protein' => ['found' => true]]];
$_org = fn(array $asms) => [
    'path' => '/nonexistent', 'assemblies' => array_keys($asms), 'has_db' => false,
    'fasta_validation' => ['assemblies' => $asms],
    'blast_validation' => array_map(fn() => ['databases' => []], $asms),
    'fai_validation'   => array_map(fn() => ['genome_fa_exists' => false, 'fai_exists' => false], $asms),
    'in_taxonomy_tree' => true, 'json_validation' => [],
];
$_st = fn(array $asms) => getOrganismOverallStatus('X', $_org($asms), [], '', [])['checks']['gene_sets_complete'];
ok($_st(['A' => $_asm(['GS' => []], false)]) === true,
   'a complete gene set passes -- with no genome.fa (transcriptome-only is valid)');
ok($_st(['A' => $_asm(['GS' => []], true), 'B' => $_asm(['GS2' => ['cds']], false)]) === false,
   'one gene set lacking CDS fails the check, even beside a complete assembly');
ok($_st(['A' => $_asm(['GS' => []], true), 'B' => $_asm([], false)]) === false,
   'an assembly with no gene set fails the check');

// The checks, their issue tags and their checklist labels are ONE list (they were three, and
// a check missing from one silently did not show there).
$_cd = moop_organism_check_defs();
ok(array_keys(getOrganismOverallStatus('X', $_org(['A' => $_asm(['GS' => []], true)]), [], '', [])['checks']) === array_keys($_cd),
   'getOrganismOverallStatus() computes exactly the defined checks');
ok(!array_diff(array_column($_cd, 'issue'), array_keys(moop_organism_issue_defs())), 'every check raises an issue that has a label and severity');
// The health card decides "any issue" from the counts alone, so every count needs its alert.
$_card = file_get_contents("$BASE/admin/pages/_data_health_card.php");
ok(!array_filter(array_keys(moop_data_health_empty()['health_alerts']), fn($k) => strpos($_card, "\$health_alerts['$k']") === false),
   'every health-alert count is shown by the health card');
// Both pages that show the card must hand it the health data whole -- dropping that once left
// Manage Organisms with no health card at all, and no suite renders a page to notice.
foreach (['admin/admin.php', 'admin/manage_organisms.php'] as $_pg) {
    ok(strpos(file_get_contents("$BASE/$_pg"), '] + $_health;') !== false, "$_pg passes the health data to its page");
}
ok(moop_organism_severity($_sev(['gene_sets_complete' => false])) === 'incomplete',
   'a gene-set gap grades Incomplete (amber), never Critical');

$_defs = moop_organism_issue_defs();
ok(!array_filter($_defs, fn($d) => !in_array($d['severity'], ['critical', 'incomplete', 'info'], true)),
   'every issue has a known severity');
ok(!array_diff(array_values(moop_db_content_issue_tags()), array_keys($_defs)),
   'every database-content tag has an issue definition (else its badge vanishes)');
ok($_defs['groups']['severity'] === 'incomplete' && $_defs['no-genome']['severity'] === 'info'
   && $_defs['db-content']['severity'] === 'critical',
   'groups is amber, no-genome grey, an empty / unlinked DB red');
ok(moop_severity_color('critical') === 'danger' && moop_severity_color('incomplete') === 'warning',
   'severity -> colour: red is critical, amber incomplete');

// ----------------------------------------------------------------------------
group('Browser tab titles: "Page — Site" on every page');
// Three separators and a missing site name across ~30 hand-written titles; the layout
// now adds the suffix once, and tolerates a caller that still adds it.
require_once "$BASE/includes/layout.php";
ok(moop_tab_title('Primer BLAST', 'S M') === 'Primer BLAST — S M', 'a bare page name gets the site suffix');
ok(moop_tab_title('BLAST Search - S M', 'S M') === 'BLAST Search — S M', 'an old "-" suffix is normalised, not doubled');
ok(moop_tab_title('Search — S M', 'S M') === 'Search — S M', 'an em-dash suffix is not doubled');
ok(moop_tab_title('A &amp; B', 'S M') === 'A & B — S M', 'pre-escaped text is decoded (the layout escapes once)');
ok(moop_tab_title('', 'S M') === 'S M', 'no page name: the site name alone');

// ----------------------------------------------------------------------------
group('Missing genes.gff is flagged only where a genome exists');
// All 20 gene sets the checklist listed sat on transcriptome-only assemblies, where a GFF
// cannot exist. A gene set on an assembly WITH a genome must still be caught.
require_once "$BASE/lib/organism_checklist.php";
$_gd = sys_get_temp_dir() . '/moop_gff_' . getmypid();
$_st = ['protein' => ['pattern' => 'protein.aa.fa', 'label' => 'Protein'], 'genome' => ['pattern' => 'genome.fa', 'label' => 'Genome']];
@mkdir("$_gd/Org/WithGenome/GS1", 0700, true);
@mkdir("$_gd/Org/Transcriptome/GS2", 0700, true);
touch("$_gd/Org/WithGenome/genome.fa");
touch("$_gd/Org/WithGenome/GS1/protein.aa.fa");
touch("$_gd/Org/Transcriptome/GS2/protein.aa.fa");
$_miss = array_column(organism_checklist_gene_sets_missing_gff($_gd, ['Org'], $_st), 'path');
ok($_miss === ['Org/WithGenome/GS1'], 'flags the gene set on a genome assembly, not the transcriptome-only one');
exec('rm -rf ' . escapeshellarg($_gd));

// ----------------------------------------------------------------------------
group('home page examples: ranked by the agreed rules, never hard-coded');
require_once "$BASE/lib/home_examples.php";
$_c = fn(array $o) => $o + ['organism' => 'Z', 'assembly' => 'a', 'gene_set' => 'g', 'complete' => true,
    'gs_full' => true, 'browse' => true, 'gene_tier' => 3, 'common' => 'x', 'group_ok' => true];
ok(moop_home_examples_cmp($_c(['organism' => 'B']), $_c(['organism' => 'A', 'complete' => false])) < 0,
   'a Complete organism beats an incomplete one, whatever the name');
ok(moop_home_examples_cmp($_c(['gene_tier' => 3, 'common' => '']), $_c(['gene_tier' => 1])) < 0,
   'a rich gene (rule 4) outranks a common name (rule 5): least important rules relax first');
ok(moop_home_examples_cmp($_c(['organism' => 'A']), $_c(['organism' => 'B'])) < 0,
   'ties go alphabetically, so the examples are stable');
// The admin override: anything the audience cannot open is dropped; an empty result
// falls back to the automatic set rather than showing nothing.
$_auto = ['organisms' => [['text' => 'Auto org', 'kind' => 'organism']], 'genes' => []];
$_ent  = [['organism' => 'Pub_Org', 'assembly' => 'GCA_1', 'gene_set' => 'gs1', 'groups' => ['Fish']]];
$_r = moop_home_examples_apply_override($_auto, ['organisms' => ['Fish', 'Secret Bat', 'pub org']], $_ent);
ok(array_column($_r['organisms'], 'text') === ['Fish', 'pub org'],
   'override keeps what the audience can open, drops the rest');
$_r = moop_home_examples_apply_override($_auto, ['organisms' => ['Secret Bat']], $_ent);
ok(array_column($_r['organisms'], 'text') === ['Auto org'], 'an override with nothing openable falls back to automatic');

// ----------------------------------------------------------------------------
group('gene set page: annotation counts are the GENE SET\'s, never the organism\'s');
$_gd = sys_get_temp_dir() . '/moop_gsac_' . getmypid();
@mkdir("$_gd/OrgB", 0777, true);
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['organism_data'] = $_gd; $_c['cache_path'] = $_gd; $_rp->setValue($_cfg, $_c);
ok(moop_load_gene_set_annotation_counts('OrgB', 'A1', 'gs1') === null, 'no cache yet -> null (the page leaves the summary out)');
touch("$_gd/OrgB/organism.sqlite", time() - 100);
// A pre-2026-10-22 file: term counts, no 'count' marker. Must read as "not built", never as
// gene counts -- that is the whole reason the file was renamed and marked.
file_put_contents(moop_gene_set_annotation_counts_file('OrgB'), json_encode([
    'A1/gs1' => ['Homologs' => [['name' => 'UniProt', 'count' => 5]]],
]));
ok(moop_load_gene_set_annotation_counts('OrgB', 'A1', 'gs1') === null, 'a file without count=genes is refused');
file_put_contents(moop_gene_set_annotation_counts_file('OrgB'), json_encode([
    'count'   => 'genes',
    'sources' => [
        'A1/gs1' => ['Homologs' => [['name' => 'UniProt', 'count' => 5], ['name' => 'Empty', 'count' => 0]]],
        'A2/gs1' => ['Homologs' => [['name' => 'UniProt', 'count' => 9]]],
        'A1/gs2' => [],
    ],
    'type_genes' => ['A1/gs1' => ['Homologs' => 4, 'Domains' => 0], 'A2/gs1' => ['Homologs' => 9], 'A1/gs2' => []],
]));
ok(moop_load_gene_set_annotation_type_genes('OrgB', 'A1', 'gs1') === ['Homologs' => 4],
   'per-type gene totals read back, a zero type dropped');
ok(moop_load_gene_set_annotation_type_genes('OrgB', 'A9', 'gs1') === null, 'an unknown gene set -> null');
$_r = moop_load_gene_set_annotation_counts('OrgB', 'A1', 'gs1');
ok($_r === ['Homologs' => [['name' => 'UniProt', 'count' => 5]]], "this gene set's counts, an empty source dropped");
ok((moop_load_gene_set_annotation_counts('OrgB', 'A2', 'gs1')['Homologs'][0]['count'] ?? null) === 9,
   'two gene sets with the SAME name on different assemblies stay apart');
ok(moop_load_gene_set_annotation_counts('OrgB', 'A1', 'gs2') === [], 'a gene set with no annotations is empty, not "not built"');
touch("$_gd/OrgB/organism.sqlite", time() + 100);
ok(moop_load_gene_set_annotation_counts('OrgB', 'A1', 'gs1') === null,
   'database newer than the cache (a reload) -> null, never the old numbers');
$_rp->setValue($_cfg, $_saved);
array_map('unlink', glob("$_gd/OrgB/*")); @rmdir("$_gd/OrgB"); @rmdir($_gd);
// The grouping both builders share: config order first, counts as integers.
$_g = moop_group_annotation_sources([['name' => 'b', 'type' => 'Zeta', 'count' => '3'], ['name' => 'a', 'type' => 'Zeta', 'count' => '1']]);
ok($_g === ['Zeta' => [['name' => 'b', 'count' => 3], ['name' => 'a', 'count' => 1]]], 'rows grouped by type, counts as integers, row order kept');
// A viewer who may open only some gene sets gets THEIR sum, never the organism's figure.
$_s = moop_sum_annotation_source_counts([
    ['Homologs' => [['name' => 'UniProt', 'count' => 5], ['name' => '123', 'count' => 1]]],
    ['Homologs' => [['name' => 'UniProt', 'count' => 2], ['name' => 'Pfam', 'count' => 9]], 'GO' => [['name' => 'GO', 'count' => 4]]],
]);
ok($_s === ['Homologs' => [['name' => 'Pfam', 'count' => 9], ['name' => 'UniProt', 'count' => 7], ['name' => '123', 'count' => 1]],
            'GO' => [['name' => 'GO', 'count' => 4]]],
   'gene set counts summed per source, highest first, a numeric name stays a string');
ok(moop_sum_annotation_source_counts([]) === [], 'no gene sets -> nothing');
ok(moop_sum_type_genes([['Homologs' => 4, 'Domains' => 2], ['Homologs' => 9]]) === ['Homologs' => 13, 'Domains' => 2],
   'per-type gene totals add across gene sets (a gene belongs to one gene set)');

// ----------------------------------------------------------------------------
group('OS security updates: the report is parsed, never mistaken for "all clear"');
require_once "$BASE/lib/housekeeping.php";
$_dnf = "RHSA-2026:1 Important/Sec. nginx-2:1.20.1-28.el9_8.5.x86_64\n"
      . "RHSA-2026:1 Important/Sec. nginx-core-2:1.20.1-28.el9_8.5.x86_64\n"
      . "RHSA-2026:2 Critical/Sec.  webkit2gtk3-jsc-2.54.1-1.el9_8.x86_64\n"
      . "RHSA-2026:3 Low/Sec.       kernel-5.14.0-687.29.1.el9_8.x86_64\n"
      . "RHSA-2026:4 Important/Sec. kernel-core-5.14.0-687.30.1.el9_8.x86_64\n";
$_r = moop_parse_security_report("# generated: " . date('c') . "\n# running_kernel: k1\n# manager: dnf\n# newest_kernel: k1\n$_dnf# exit: 0\n");
ok(count($_r['advisories']) === 4 && $_r['by_severity'] === ['Critical' => 1, 'Important' => 2, 'Low' => 1],
   'counts ADVISORIES, not package lines, worst first');
ok(array_keys($_r['watched']) === ['nginx', 'Linux kernel'], 'site packages grouped by product; a desktop library is not one');
ok($_r['watched']['Linux kernel']['severity'] === 'Important', "a product is reported at its WORST advisory's severity");
ok($_r['reboot'] === false && $_r['stale'] === false && $_r['error'] === null, 'running the newest kernel, fresh report, no error');
$_r = moop_parse_security_report("# generated: 2020-01-01T00:00:00+00:00\n# running_kernel: k1\n# manager: dnf\n# newest_kernel: k2\n# exit: 0\n");
ok($_r['stale'] === true && $_r['reboot'] === true, 'an old report is stale; a newer installed kernel means a reboot is pending');
// A report written before the restart still names the old kernel: the machine's own answer wins
$_pre = "# generated: " . date('c') . "\n# running_kernel: k1\n# manager: dnf\n# newest_kernel: k2\n# exit: 0\n";
ok(moop_parse_security_report($_pre, 'k2')['reboot'] === false && moop_parse_security_report($_pre, 'k1')['reboot'] === true,
   'the LIVE running kernel decides the reboot, not the one in a report written before the restart');
ok(strpos(file_get_contents("$BASE/admin/pages/admin.php"), 'moop_read_security_report() ??') !== false,
   'the dashboard reads the report live, not only the hourly housekeeping result');
$_r = moop_parse_security_report("# generated: " . date('c') . "\n# manager: dnf\nError: rpmdb open failed\n# exit: 1\n");
ok($_r['error'] !== null && $_r['advisories'] === [] && $_r['command'] === null,
   'a failed package manager is an ERROR, never zero updates (the SELinux case)');
// After `dnf clean all` the report (dnf -C, cache only) has nothing to read: say so and how to fix it
$_r = moop_parse_security_report("# generated: " . date('c') . "\n# manager: dnf\nError: Cache-only enabled but no cache for 'epel'\n# exit: 1\n");
ok(strpos((string)$_r['error'], 'No package lists to read') === 0 && strpos((string)$_r['error'], 'sudo dnf makecache') !== false,
   'an emptied dnf cache is explained, with the command that rebuilds it and refreshes the report');
$_r = moop_parse_security_report("# generated: " . date('c') . "\n# manager: dnf\n$_dnf# exit: 0\n");
ok($_r['command'] === 'sudo dnf update --security && sudo dnf clean packages' && strpos($_r['recheck'], 'sudo dnf makecache') === 0,
   'the update command cleans up its downloaded packages (clean packages, which keeps the lists the report reads)');
$_dnfk = "RHSA-2026:90365 Important/Sec.  kernel-core-5.14.0-700.el9.x86_64\n";
$_r = moop_parse_security_report("# generated: " . date('c') . "\n# running_kernel: k1\n# manager: dnf\n# newest_kernel: k1\n$_dnfk# exit: 0\n");
$_card = file_get_contents("$BASE/admin/pages/admin.php");
ok(isset($_r['watched']['Linux kernel']) && moop_security_update_commands('dnf')['reboot'] === 'sudo systemctl reboot'
   && strpos($_card, "isset(\$su['watched']['Linux kernel'])") !== false && strpos($_card, "['reboot']") !== false,
   'a pending kernel security update is recognised, and the card then says to restart the server, with the command');
$_r = moop_parse_apt_security("Inst nginx [1.22.1-9] (1.22.1-9+deb12u1 Debian-Security:12/stable-security [amd64])\n"
      . "Inst vim [2] (3 Debian:12.5/stable [amd64])\nInst libssl3 [3.0.1] (3.0.2 Debian-Security:12/stable-security [amd64])");
ok($_r['packages'] === 2 && array_keys($_r['watched']) === ['nginx', 'OpenSSL'], 'apt: only -security origins count; libssl3 is OpenSSL');

// ----------------------------------------------------------------------------
group('third-party libraries: the version is only trusted when the file matches its checksum');
$_ld = sys_get_temp_dir() . '/moop_libaudit_' . getmypid();
@mkdir("$_ld/js", 0777, true); @mkdir("$_ld/vendor/composer", 0777, true);
file_put_contents("$_ld/js/a.js", 'A');
file_put_contents("$_ld/js/b.js", 'tampered');
$_rows = [
    ['js/a.js', 'https://x/lib-1.2.3/a.js', hash('sha256', 'A'), 'none', 'npm:lib@1.2.3'],
    ['js/b.js', 'https://x/other-2.0.0/b.js', hash('sha256', 'B'), 'none', 'npm:other@2.0.0'],
    ['js/c.js', 'https://x/third-9.9.9/c.js', hash('sha256', 'C'), 'none', 'npm:third@1.0.0'],
];
file_put_contents("$_ld/vendor/composer/installed.json", json_encode([
    'packages' => [['name' => 'firebase/php-jwt', 'version' => 'v7.0.2'], ['name' => 'phpcompatibility/php-compatibility', 'version' => '9.3.5']],
    'dev-package-names' => ['phpcompatibility/php-compatibility'],
]));
$_inv = [];
foreach (moop_library_inventory($_ld, $_rows) as $_p) $_inv["{$_p['ecosystem']}:{$_p['name']}@{$_p['version']}"] = $_p['problems'];
ok(($_inv['npm:lib@1.2.3'] ?? null) === [], 'a file matching its checksum, URL naming its version: no problem');
ok(count($_inv['npm:other@2.0.0'] ?? []) === 1 && strpos($_inv['npm:other@2.0.0'][0], 'checksum') !== false,
   'a changed file is reported unverified, not assumed to be the listed version');
ok(count($_inv['npm:third@1.0.0'] ?? []) === 2, 'a URL that does not name the version, and a missing file, are both reported');
ok(isset($_inv['Packagist:firebase/php-jwt@7.0.2']) && !isset($_inv['Packagist:phpcompatibility/php-compatibility@9.3.5']),
   'Composer runtime packages are checked ("v" dropped); dev-only tools are not -- they never ship');
array_map('unlink', glob("$_ld/js/*")); @unlink("$_ld/vendor/composer/installed.json");
@rmdir("$_ld/js"); @rmdir("$_ld/vendor/composer"); @rmdir("$_ld/vendor"); @rmdir($_ld);
// Unlisted third-party files: a fixture proves the scan finds one, the real tree must have none.
$_ud = sys_get_temp_dir() . '/moop_unlisted_' . getmypid();
@mkdir("$_ud/js/vendor", 0777, true); @mkdir("$_ud/css", 0777, true);
file_put_contents("$_ud/js/vendor/listed.js", 'x'); file_put_contents("$_ud/js/vendor/new-lib.js", 'x');
file_put_contents("$_ud/css/other.min.css", 'x'); file_put_contents("$_ud/css/ours.css", 'x');
ok(moop_unlisted_vendor_files($_ud, [['js/vendor/listed.js', '', '', '', '']]) === ['css/other.min.css', 'js/vendor/new-lib.js'],
   'a vendor-folder file or a stray .min.css that is not listed is found; our own .css is not');
array_map('unlink', array_merge(glob("$_ud/js/vendor/*"), glob("$_ud/css/*"))); @rmdir("$_ud/js/vendor"); @rmdir("$_ud/js"); @rmdir("$_ud/css"); @rmdir($_ud);
ok(moop_unlisted_vendor_files($BASE) === [],
   'every third-party file in this checkout is in scripts/vendor_assets.txt (add a line when adding a library)');
ok(moop_external_asset_refs($BASE) === [],
   'no page loads a script or stylesheet from another site (self-host it and list it in scripts/vendor_assets.txt)');
$_vr = moop_vendor_asset_rows();
ok(count($_vr) > 0 && count(array_filter($_vr, fn($r) => !preg_match('/^\w+:.+@[^@]+$/', $r[4]))) === 0,
   'every line of scripts/vendor_assets.txt names its ecosystem:package@version');

// ----------------------------------------------------------------------------
group('search: annotation source filter carries names exactly (JSON, no trim, commas survive)');
require_once "$BASE/lib/functions_validation.php";
$_names = ['Closest human gene (Ensembl, no HGNC record)', 'Ensembl Danio rerio ', 'Say "hi" <b>', 'UniProt'];
ok(moop_parse_source_names(json_encode($_names)) === $_names,
   'a JSON list round-trips: the comma, the trailing space, quotes and angle brackets are all kept');
ok(moop_parse_source_names('') === [] && moop_parse_source_names(null) === [] && moop_parse_source_names('[not json') === [],
   'empty, missing or malformed -> no filter, not an error');
ok(moop_parse_source_names(json_encode(['A', '', 3, ['x'], 'B'])) === ['A', 'B'], 'only non-empty strings are names');
$_old = ini_set('error_log', '/dev/null');
ok(moop_parse_source_names('UniProt,Ensembl Danio rerio ') === ['UniProt', 'Ensembl Danio rerio '],
   'the old comma string is still accepted (a page open from before), and not trimmed');
ini_set('error_log', $_old === false ? '' : $_old);

// ----------------------------------------------------------------------------
group('old-address redirects: ontology term links may go to another site (build_legacy_redirects.php)');
// Planosphere's term pages are switched off; its old /ontology/PLANA_x links go to SIMRbase (2026-12-02).
$_lr = sys_get_temp_dir() . '/moop_lr_' . getmypid();
@mkdir("$_lr/site/metadata", 0700, true); @mkdir("$_lr/out", 0700, true);
$_lr_run = function (array $table) use ($_lr, $BASE) {
    file_put_contents("$_lr/site/metadata/legacy_redirects.json", json_encode($table));
    exec(PHP_BINARY . ' ' . escapeshellarg("$BASE/scripts/build_legacy_redirects.php") . ' '
        . escapeshellarg("$_lr/site") . ' ' . escapeshellarg("$_lr/out") . ' 2>/dev/null', $_o, $code);
    return [$code, (string) @file_get_contents("$_lr/out/legacy-map.conf")];
};
[$_c, $_m] = $_lr_run(['home' => '/', 'ontology_terms' => ['path' => 'ontology', 'target' => 'https://simrbase.stowers.org/tools/ontology_term.php?id=']]);
ok($_c === 0 && strpos($_m, 'https://simrbase.stowers.org/tools/ontology_term.php?id=$ont_prefix:$ont_num;') !== false,
   'an https target on another site is accepted and gets the term id appended');
[$_c] = $_lr_run(['home' => '/', 'ontology_terms' => ['path' => 'ontology', 'target' => '/tools/ontology_term.php?id=']]);
ok($_c === 0, 'a path on this site is still accepted');
[$_c] = $_lr_run(['home' => '/', 'ontology_terms' => ['path' => 'ontology', 'target' => 'http://simrbase.stowers.org/x?id=']]);
ok($_c !== 0, 'plain http is refused');
[$_c] = $_lr_run(['home' => '/', 'ontology_terms' => ['path' => 'ontology', 'target' => 'https://evil.example/x?id=$host']]);
ok($_c !== 0, 'a target with nginx variables or odd characters is refused');
array_map('unlink', glob("$_lr/out/*") ?: []); @unlink("$_lr/site/metadata/legacy_redirects.json");
@rmdir("$_lr/out"); @rmdir("$_lr/site/metadata"); @rmdir("$_lr/site"); @rmdir($_lr);

// ----------------------------------------------------------------------------
group('search: invisible characters pasted with an ID are dropped (moop_clean_typed_text)');
// An outside visitor's "SMED300007704" + zero-width spaces found nothing (2026-12-02).
ok(sanitize_search_input("SMED300007704\u{200B}  \u{200B}") === 'SMED300007704', 'zero-width spaces around an ID are removed');
ok(sanitize_search_input("\u{FEFF}wnt1\u{00A0}notum") === 'wnt1 notum', 'byte-order mark dropped; a non-breaking space becomes a plain space');
ok(moop_clean_typed_text("so\u{00AD}x2\u{2060}") === 'sox2', 'soft hyphen and word joiner go');
ok(moop_clean_typed_text("id1\nid2\tid3") === "id1\nid2\tid3", 'newlines and tabs survive (the ID translator splits on them)');
ok(moop_clean_typed_text("bad\xFF utf8 ") === "bad\xFF utf8", 'invalid UTF-8 is trimmed, not turned into an empty string');

// ----------------------------------------------------------------------------
group('organism page gene set comparison: assembly stats from a .fai, formatted sizes');
require_once "$BASE/lib/gene_set_summary.php";
$_fai = tempnam(sys_get_temp_dir(), 'fai');
// lengths 50,30,10,5,5 (total 100): the running sum first reaches 50 at the first sequence.
file_put_contents($_fai, "s1\t50\t0\t60\t61\ns2\t30\t0\t60\t61\ns3\t10\t0\t60\t61\ns4\t5\t0\t60\t61\ns5\t5\t0\t60\t61\n");
ok(moop_fai_stats($_fai) === ['sequences' => 5, 'total_length' => 100, 'n50' => 50, 'l50' => 1], 'N50 is the length where half the total is reached; L50 how many it took');
file_put_contents($_fai, "a\t40\t0\t60\t61\nb\t30\t0\t60\t61\nc\t30\t0\t60\t61\n");
ok((moop_fai_stats($_fai)['n50'] ?? null) === 30 && (moop_fai_stats($_fai)['l50'] ?? null) === 2, 'N50/L50 when the half-way point falls in the second sequence');
// The pipeline's assembly_stats.json: the scaffold four required, the rest optional.
$_ad = sys_get_temp_dir() . '/moop_as_' . getmypid(); @mkdir($_ad);
file_put_contents("$_ad/assembly_stats.json", json_encode(['version' => 1, 'sequences' => 30, 'total_length' => 252273000,
    'n50' => 16735929, 'l50' => 7, 'contig_n50' => 803730, 'gap_bases' => 114400, 'gap_pct' => 0, 'gc_pct' => 41]));
$_as = moop_load_assembly_stats($_ad);
ok(($_as['l50'] ?? null) === 7 && ($_as['contig_n50'] ?? null) === 803730 && ($_as['gc_pct'] ?? null) === 41.0,
   'assembly_stats.json read: scaffold + contig figures, GC accepted as a whole number');
ok(moop_format_small_pct($_as['gap_pct']) === '0.05%', 'gap share from gap_bases (0.045%), not the rounded 0 in the file');
ok(moop_format_small_pct(0.0042) === '<0.01%' && moop_format_small_pct(0.0) === '0.0%' && moop_format_small_pct(2.34) === '2.3%',
   'a gap share too small to show reads <0.01%, never 0.00%');
file_put_contents("$_ad/assembly_stats.json", json_encode(['sequences' => 30, 'total_length' => 1, 'n50' => '16735929', 'l50' => 7]));
ok(moop_load_assembly_stats($_ad) === null, 'a required figure missing or not an integer -> null (the .fai fallback is used)');
@unlink("$_ad/assembly_stats.json"); @rmdir($_ad);
file_put_contents($_fai, '');
ok(moop_fai_stats($_fai) === null, 'an empty .fai gives no stats, not zeros');
@unlink($_fai);
// Which types count as homology: by name unless annotation_config.json flags a type either way.
$_md = sys_get_temp_dir() . '/moop_hom_' . getmypid(); @mkdir($_md);
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['metadata_path'] = $_md; $_rp->setValue($_cfg, $_c);
$_types = ['Homologs', 'Orthologs', 'RBBH Homolog', 'Paralogs', 'Gene Ontology', 'Protein Features', 'Ortholog groups'];
file_put_contents("$_md/annotation_config.json", '{}');
ok(moop_homology_types($_types) === ['Homologs', 'Orthologs', 'RBBH Homolog', 'Ortholog groups'],
   'by name: homolog/ortholog types count, paralogs, GO and DeepLoc do not');
file_put_contents("$_md/annotation_config.json", json_encode(['annotation_types' => [
    'RBBH Homolog' => ['homology' => false], 'Paralogs' => ['homology' => true]]]));
ok(moop_homology_types($_types) === ['Homologs', 'Orthologs', 'Paralogs', 'Ortholog groups'],
   'a homology flag in annotation_config.json overrides the name, either way');
ok(moop_homology_flags() === ['Paralogs' => true, 'RBBH Homolog' => false], 'flags are recorded, so a changed flag forces a rebuild');
$_rp->setValue($_cfg, $_saved);
@unlink("$_md/annotation_config.json"); @rmdir($_md);
ok(moop_format_bp(2689411905) === '2.69 Gb' && moop_format_bp(16735929) === '16.7 Mb'
   && moop_format_bp(10739) === '10.7 kb' && moop_format_bp(512) === '512 bp', 'sizes read as Gb / Mb / kb / bp');

// ----------------------------------------------------------------------------
group('BUSCO: busco.json read defensively; no file or nothing usable means no card');
require_once "$BASE/lib/busco.php";
require_once "$BASE/lib/help_ui.php";
$_bd = sys_get_temp_dir() . '/moop_busco_' . getmypid();
@mkdir($_bd);
@unlink("$_bd/busco.json");
ok(moop_load_busco($_bd) === null, 'no busco.json -> null (the page shows no card)');
$_run = fn(array $o = []) => $o + ['lineage' => 'metazoa_odb10', 'role' => 'auto-selected', 'version' => '5.4.4',
    'mode' => 'proteins', 'n' => 954, 'complete' => 84.1, 'single' => 77.3, 'duplicated' => 6.8,
    'fragmented' => 5.3, 'missing' => 10.6, 'complete_n' => 802, 'single_n' => 737, 'duplicated_n' => 65,
    'fragmented_n' => 51, 'missing_n' => 101, 'dataset_date' => '2024-01-08', 'date' => '2026-08-04'];
$_bad = $_run(['lineage' => 'eukaryota_odb10', 'role' => 'generic']);
unset($_bad['fragmented_n']);
file_put_contents("$_bd/busco.json", json_encode(['protein_fasta_md5' => 'x',
    'runs' => [$_run(), $_bad, $_run(['lineage' => 'mollusca_odb10', 'role' => 'fixed', 'n' => 5295])],
    'warnings' => ['protein.aa.fa is newer than the BUSCO results', 42, '']]));
$_b = moop_load_busco($_bd);
ok(is_array($_b) && array_column($_b['runs'], 'lineage') === ['metazoa_odb10', 'mollusca_odb10'],
   'a run missing a number is dropped; the others are kept in file order');
ok(($_b['runs'][0]['single_n'] ?? null) === 737 && ($_b['runs'][1]['n'] ?? null) === 5295, 'counts come through as integers');
ok(($_b['warnings'] ?? null) === ['protein.aa.fa is newer than the BUSCO results'], 'only non-empty string warnings are kept');
ok(moop_busco_notation($_b['runs'][0]) === 'C:84.1%[S:77.3%,D:6.8%],F:5.3%,M:10.6%,n:954',
   "BUSCO's own notation, character for character");
file_put_contents("$_bd/busco.json", json_encode(['runs' => [$_bad]]));
ok(moop_load_busco($_bd) === null, 'a file with no usable run is treated as no file');
file_put_contents("$_bd/busco.json", '{not json');
ok(moop_load_busco($_bd) === null, 'malformed JSON -> null, not an error');
// The card: every segment's value is printed (nothing depends on colour or hover), and the
// lineage string -- produced on another machine -- is escaped.
$busco = ['runs' => [$_run(['lineage' => '<b>x</b>'])], 'warnings' => ['<i>w</i>']];
$busco_subject = 'gene set'; $busco_color = '#e11d48';
ob_start(); include "$BASE/includes/busco_card.php"; $_html = ob_get_clean();
ok(strpos($_html, '<b>x</b>') === false && strpos($_html, '&lt;b&gt;x&lt;/b&gt;') !== false
   && strpos($_html, '<i>w</i>') === false, 'lineage and warnings are escaped');
preg_match_all('/class="busco-seg [^"]+" style="flex-grow:([0-9.]+);/', $_html, $_m);
ok(count($_m[1]) === 4 && abs(array_sum(array_map('floatval', $_m[1])) - 100.0) < 0.3, 'four segments summing to 100%');
ok(substr_count($_html, '(737)') === 1 && substr_count($_html, '(101)') === 1, 'counts printed in the legend');
@unlink("$_bd/busco.json"); @rmdir($_bd);
unset($busco, $busco_subject, $busco_color);

// ----------------------------------------------------------------------------
group('gene page: an ID in two gene sets is asked about, never guessed');
$_fdb = sys_get_temp_dir() . '/moop_fgs_' . getmypid() . '.sqlite';
$_p = new PDO("sqlite:$_fdb");
$_p->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, gene_set_id INTEGER)");
$_p->exec("INSERT INTO feature VALUES (1,'G1',1),(2,'G1',2),(3,'G2',1),(4,'G1',3)");
$_p = null;
ok(moop_feature_gene_set_ids('G1', $_fdb, [1, 2]) === [1, 2], 'shared ID -> both gene sets (the page shows a chooser)');
ok(moop_feature_gene_set_ids('G1', $_fdb, [2]) === [2], 'scoped by the link to one gene set -> just that one');
ok(moop_feature_gene_set_ids('G1', $_fdb, [1, 2]) === [1, 2],
   'gene set 3 holds G1 too, but the viewer cannot open it -> not counted');
ok(moop_feature_gene_set_ids('G2', $_fdb, [2]) === [], 'not in the named gene set -> none (404, same as unknown)');
ok(moop_feature_gene_set_ids('G1', $_fdb, []) === [], 'no accessible gene sets -> none');
@unlink($_fdb);

// ----------------------------------------------------------------------------
group('track sheets: a track is defined once; combo members are references; problems reported');
require_once "$BASE/lib/jbrowse/GoogleSheetsParser.php";
$_rows = [
    "TRACK_ID\tNAME\tTRACK_PATH\tACCESS",
    "t1\tTrack one\t/a/t1.bw\tPUBLIC",                        // 2: defines t1
    "t2\tTrack two\t/a/t2.bw\tCOLLABORATOR",                  // 3
    "t3\tTrack three\t/a/t3.bw\t",                            // 4: no access set
    "# Pair one/two",                                         // 5: '/' in a name
    "## blues: 0",                                            // 6: a group named "0"
    "t1",                                                     // 7: reference only
    "## greens: other",
    "t2\tTrack two\t/a/t2.bw\tCOLLABORATOR",                  // 9: identical full copy -- fine
    "### end",
    "# Pair one/two",                                         // 11: same name again
    "## reds: x",
    "t1",
    "### end",
    "# Has a ghost",                                          // 15
    "## blues: g",
    "nope",                                                   // 17: undefined reference
    "### end",
    "# Unset member",
    "## blues: u",
    "t1",
    "t3",
    "### end",
    "t1\tTrack ONE renamed\t/a/t1.bw\tPUBLIC",                // 24: disagreeing copy
];
$_r = (new GoogleSheetsParser())->parseTracks(implode("\n", $_rows), 'Org', 'Asm');
ok(array_column($_r['regular'], 'track_id') === ['t1', 't2', 't3'], 'each track once, in sheet order');
ok($_r['regular'][0]['name'] === 'Track one', 'the FIRST full row defines a track; a later copy does not replace it');
$_c = array_column($_r['combo'], null, 'track_id');
ok(isset($_c['pair_one_two']) && !isset($_c['pair_one/two']), "'/' in a combo name becomes '_' (the id is a file name)");
ok(($_c['pair_one_two']['groups'][0]['tracks'][0]['TRACK_PATH'] ?? '') === '/a/t1.bw',
   'a TRACK_ID-only member row is filled in from the definition, and a group named "0" keeps it');
ok(($_c['pair_one_two']['groups']['other']['tracks'][0]['name'] ?? '') === 'Track two', 'a full copy as a member resolves to the definition');
ok(($_c['pair_one_two']['access_level'] ?? '') === 'COLLABORATOR', 'combo takes its strictest member level (PUBLIC + COLLABORATOR)');
ok(($_c['unset_member']['access_level'] ?? 'x') === '', 'a member with no level makes the combo not set');
ok(count(array_filter($_r['combo'], fn($c) => $c['track_id'] === 'pair_one_two')) === 1, 'a duplicate combo name is not built twice');
$_w = implode("\n", $_r['warnings']);
ok(strpos($_w, 'line 11: combo "Pair one/two" has the same name as line 5') !== false, 'duplicate combo name reported with both lines');
ok(strpos($_w, 'line 17: combo "Has a ghost" refers to TRACK_ID nope') !== false, 'reference to an undefined track reported');
ok(strpos($_w, 'group "g" has no tracks') !== false, 'a group left empty is reported');
ok(strpos($_w, 'line 24: t1 repeats line 2 with a different name') !== false, 'a disagreeing copy is reported, naming the column');
ok(strpos($_w, 'line 9') === false, 'an identical copy is not reported');

// ----------------------------------------------------------------------------
group('Data Exporter: each row carries its own annotations; gene-level ones are seen');
require_once "$BASE/lib/moopmart_functions.php";
// G1 has two isoforms with different hits plus one hit on the gene itself; G2 has no transcript
// and its hit sits on the gene (Bradyrhizobium's shape). Shared function, so preview == download.
$_mdb = sys_get_temp_dir() . '/moop_mm_' . getmypid() . '.sqlite';
@unlink($_mdb);
$_p = new PDO("sqlite:$_mdb");
$_p->exec("CREATE TABLE organism (organism_id INTEGER PRIMARY KEY, genus TEXT, species TEXT);
           CREATE TABLE genome (genome_id INTEGER PRIMARY KEY, organism_id INTEGER, genome_name TEXT, genome_accession TEXT);
           CREATE TABLE gene_set (gene_set_id INTEGER PRIMARY KEY, genome_id INTEGER, gene_set_name TEXT);
           CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_name TEXT, feature_description TEXT,
                                 feature_type TEXT, feature_uniquename TEXT, parent_feature_id INTEGER, gene_set_id INTEGER);
           CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY, annotation_source_name TEXT);
           CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER,
                                    annotation_accession TEXT, annotation_description TEXT);
           CREATE TABLE feature_annotation (feature_id INTEGER, annotation_id INTEGER);
           INSERT INTO organism VALUES (1,'Testus','fixture');
           INSERT INTO genome VALUES (1,1,'asm','ASM1');
           INSERT INTO gene_set VALUES (1,1,'gs1');
           INSERT INTO feature VALUES (1,'','','gene','G1',NULL,1),(2,'','','mRNA','M1',1,1),(3,'','','mRNA','M2',1,1),
                                      (4,'','','gene','G2',NULL,1),(5,'','','cds','C2',4,1);
           INSERT INTO annotation_source VALUES (1,'S');
           INSERT INTO annotation VALUES (1,1,'X1','d1'),(2,1,'X2','d2'),(3,1,'Z','dz'),(4,1,'Y','dy');
           INSERT INTO feature_annotation VALUES (2,1),(3,2),(1,3),(4,4);");
$_p = null;
$_genes = moopmartQueryFeatures([1], $_mdb);
foreach ($_genes as &$_g) { $_g['db_path'] = $_mdb; $_g['organism_dir'] = 'Testus_fixture'; }
unset($_g);
$_rows = moopmartExpandToMrnaRows($_genes, $_mdb);
$_by = [];
foreach (moopmartBuildPreviewRows($_rows, ['S'], true, false, true, 'wide')['rows'] as $_r) {
    $_by[$_r['mrna_id'] ?: $_r['uniquename']] = $_r['ID:S'];
}
ok(($_by['M1'] ?? null) === 'X1; Z', "an isoform row shows its own hit plus the gene's, not its sibling's (got " . var_export($_by['M1'] ?? null, true) . ')');
ok(($_by['M2'] ?? null) === 'X2; Z', 'the sibling isoform likewise');
ok(($_by['G2'] ?? null) === 'Y', 'a gene with no transcript shows the hit stored on the gene itself');
$_long = moopmartBuildPreviewRows($_rows, ['S'], true, false, true, 'long')['rows'];
ok(array_column(array_values(array_filter($_long, fn($r) => $r['mrna_id'] === 'M1')), 'annotation_id') === ['X1', 'Z'],
   'long format: one line per annotation the isoform actually has');
$_hit = fn($acc) => array_column(moopmartQueryFeatures([1], $_mdb,
    ['annotation_criteria' => [['src' => 'S', 'acc' => $acc, 'kw' => '']]]), 'uniquename');
ok($_hit('Y') === ['G2'], 'the annotation filter finds a hit stored on the gene itself');
ok($_hit('X2') === ['G1'], 'the filter still finds a hit stored on an isoform (whole gene kept, every isoform)');
@unlink($_mdb);

// ----------------------------------------------------------------------------
group('BLAST: a short DNA query that came back empty is told why, per program');
// Text review N8 (2026-11-02, measured on Schmidtea mediterranea CDS): the reasons DIFFER --
// Megablast cannot seed a 20 nt query at any E-value, BLASTn finds it and the 1e-3 default
// discards it. A bare "no matches" read as "not in this genome".
require_once "$BASE/lib/blast_functions.php";
$_r = fn($prog, $len, $opts = []) => blast_short_query_reason($prog, $len, $opts + ['evalue' => '1e-3', 'word_size' => 0]);
ok(strpos($_r('blastn', 20), 'E-value 1e-3') !== false, 'BLASTn at 1e-3: the E-value is the reason');
ok(strpos($_r('blastn', 20), '28 identical') === false, 'BLASTn: the word-size reason is NOT given (it seeds from 11)');
ok(strpos($_r('megablast', 20), 'at any E-value') !== false, 'Megablast: cannot seed, whatever the E-value');
ok(strpos($_r('megablast', 20, ['evalue' => '1000']), 'at any E-value') !== false, 'Megablast at 1000: still the word-size reason');
ok(strpos($_r('blastn', 20, ['evalue' => '1000']), 'E-value') === false, 'BLASTn already at 1000: the E-value is not blamed');
ok(strpos($_r('blastx', 20), '6 amino acids') !== false, 'BLASTx: the translated length is the reason');
ok($_r('blastn', BLAST_SHORT_QUERY_NT) === '', 'a query at the threshold is not short');
ok($_r('blastn-short', 20) === '' && $_r('blastp', 20) === '', 'BLASTn-short itself, and protein queries, get no short-query note');
ok(strpos($_r('blastn', 20, ['word_size' => 4]), 'short for this program') !== false, 'a custom word size: no default-based reason is claimed');

// ----------------------------------------------------------------------------
group('Data Exporter: text filters match the way Search does');
// They were LIKE '%word%': "inase" found kinase and "kinases" did not, the opposite of Search
// and of the (i) beside the boxes. Now the same FTS index and expression as Search.
$_mdb = sys_get_temp_dir() . '/moop_mmfts_' . getmypid() . '.sqlite';
@unlink($_mdb);
$_p = new PDO("sqlite:$_mdb");
$_p->exec("CREATE TABLE organism (organism_id INTEGER PRIMARY KEY, genus TEXT, species TEXT);
           CREATE TABLE genome (genome_id INTEGER PRIMARY KEY, organism_id INTEGER, genome_name TEXT, genome_accession TEXT);
           CREATE TABLE gene_set (gene_set_id INTEGER PRIMARY KEY, genome_id INTEGER, gene_set_name TEXT);
           CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_name TEXT, feature_description TEXT,
                                 feature_type TEXT, feature_uniquename TEXT, parent_feature_id INTEGER, gene_set_id INTEGER);
           CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY, annotation_source_name TEXT);
           CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER,
                                    annotation_accession TEXT, annotation_description TEXT);
           CREATE TABLE feature_annotation (feature_annotation_id INTEGER PRIMARY KEY, feature_id INTEGER, annotation_id INTEGER);
           CREATE VIRTUAL TABLE feature_search USING fts5(feature_name, feature_description, content='', tokenize='porter unicode61');
           CREATE VIRTUAL TABLE feature_annotation_search USING fts5(feature_name, feature_description, annotation_description,
               annotation_accession, annotation_type_code, content='', tokenize='porter unicode61');
           INSERT INTO organism VALUES (1,'Testus','fixture');
           INSERT INTO genome VALUES (1,1,'asm','ASM1');
           INSERT INTO gene_set VALUES (1,1,'gs1');
           INSERT INTO feature VALUES (1,'wnt8b','protein kinase','gene','G1',NULL,1),(2,'','','mRNA','M1',1,1),
                                      (3,'','retrotransposase','gene','G2',NULL,1),(4,'','','mRNA','M2',3,1);
           INSERT INTO annotation_source VALUES (1,'S');
           INSERT INTO annotation VALUES (1,1,'A1','ABC transporter family'),(2,1,'A2','transporter of ABC');
           INSERT INTO feature_annotation VALUES (1,2,1),(2,4,2);
           INSERT INTO feature_search(rowid, feature_name, feature_description)
               SELECT feature_id, feature_name, feature_description FROM feature;
           INSERT INTO feature_annotation_search(rowid, feature_name, feature_description, annotation_description,
               annotation_accession, annotation_type_code)
               SELECT fa.feature_annotation_id, '', '', a.annotation_description, a.annotation_accession, 'atypesz'
               FROM feature_annotation fa JOIN annotation a USING (annotation_id);");
$_p = null;
$_q = fn(array $f) => array_column(moopmartQueryFeatures([1], $_mdb, $f), 'uniquename');
$_kw = fn(string $kw) => $_q(['annotation_criteria' => [['src' => '', 'acc' => '', 'kw' => $kw]]]);
ok($_q(['gene_description' => 'kinases']) === ['G1'], 'description: "kinases" finds kinase (word endings, as on Search)');
ok($_q(['gene_description' => 'inase']) === [], 'description: "inase" does not find kinase (never from the middle)');
ok($_q(['gene_description' => 'transposase']) === [], 'description: "transposase" does not find retrotransposase');
ok($_q(['gene_name' => 'wnt']) === ['G1'], 'name: "wnt" finds wnt8b (from the start of a word)');
ok($_kw('transporter ABC') === ['G1', 'G2'], 'keyword: several words, any order');
ok($_kw('"ABC transporter"') === ['G1'], 'keyword: quoted words must sit side by side, in order');
ok($_kw('transporters') === ['G1', 'G2'], "keyword: matched on the transcript's annotation, gene returned");
ok(count($_q(['gene_description' => '!!'])) === 2, 'nothing searchable in the box: the filter is skipped, as before');
@unlink($_mdb);

// ----------------------------------------------------------------------------
group('JBrowse: a new genes.gff stales the track, the coordinates AND the search index');
// Only the track index used to be checked, so coordinates and the search index went stale in
// silence -- and no gene set had a search index at all without anything saying so.
require_once "$BASE/lib/jbrowse/gene_track_index.php";
if (!defined('MOOP_JBROWSE_TEXT_INDEX_ATTRIBUTES')) define('MOOP_JBROWSE_TEXT_INDEX_ATTRIBUTES', 'Name,ID,Alias');
$_bgz = moop_find_executable('bgzip'); $_tbx = moop_find_executable('tabix');
if ($_bgz === '' || $_tbx === '') {
    ok(true, 'SKIPPED: bgzip/tabix not installed');
} else {
    $_jb = sys_get_temp_dir() . '/moop_jbfresh_' . getmypid();
    @mkdir("$_jb/org/gs", 0777, true); @mkdir("$_jb/dg/trix", 0777, true);
    file_put_contents("$_jb/org/gs/genes.gff", "##gff-version 3\nc1\ts\tgene\t1\t9\t.\t+\t.\tID=G1\n");
    symlink("$_jb/org/gs/genes.gff", "$_jb/dg/annotations.gff3");
    exec(escapeshellarg($_bgz) . ' -c ' . escapeshellarg("$_jb/org/gs/genes.gff") . ' > ' . escapeshellarg("$_jb/dg/annotations.gff3.gz")
         . ' && ' . escapeshellarg($_tbx) . ' -p gff ' . escapeshellarg("$_jb/dg/annotations.gff3.gz"));
    foreach (['org/gs/feature_coords.tsv', 'org/gs/exon_coords.tsv', 'dg/trix/annotations.gff3.gz.ix'] as $_f) file_put_contents("$_jb/$_f", "x\n");
    $_tj = "$_jb/track.json";
    $_track = fn(array $meta, bool $linked = true) => file_put_contents($_tj, json_encode(
        ['metadata' => $meta] + ($linked ? ['textSearching' => ['textSearchAdapter' => ['type' => 'TrixTextSearchAdapter']]] : [])));
    $_t = time() - 1000;   // GFF oldest, then .gz/.tbi, then what is derived from them
    touch("$_jb/org/gs/genes.gff", $_t); touch("$_jb/dg/annotations.gff3.gz", $_t + 10); touch("$_jb/dg/annotations.gff3.gz.tbi", $_t + 20);
    foreach (['org/gs/feature_coords.tsv', 'org/gs/exon_coords.tsv', 'dg/trix/annotations.gff3.gz.ix'] as $_f) touch("$_jb/$_f", $_t + 30);
    $_parts = fn() => array_map(fn($p) => $p['part'] . ':' . $p['kind'], gene_set_jbrowse_problems("$_jb/dg/annotations.gff3", $_tj));

    $_track(['text_index_attributes' => 'Name,ID,Alias']);
    ok($_parts() === [], 'everything newer than genes.gff, index linked, current attributes: nothing to do');

    touch("$_jb/org/gs/genes.gff", $_t + 25);   // a new genes.gff, newer than .gz and .tbi, older than coords
    ok($_parts() === ['track:stale'], 'genes.gff newer than the .gz: the track is stale');
    touch("$_jb/org/gs/genes.gff", $_t + 40);   // ...and newer than the coordinate files
    ok(gene_track_index_problem("$_jb/dg/annotations.gff3") !== null
       && $_parts() === ['track:stale', 'coords:stale', 'coords:stale'], 'and the coordinate files are stale too -- not just the track');

    touch("$_jb/org/gs/genes.gff", $_t);
    touch("$_jb/org/gs/feature_coords.tsv", $_t - 5);   // track current, coords left behind (a failed build)
    ok(gene_track_index_problem("$_jb/dg/annotations.gff3") === null && $_parts() === ['coords:stale'],
       'coordinates older than genes.gff while the track is current -- the case the old check could not see');
    touch("$_jb/org/gs/feature_coords.tsv", $_t + 30);

    touch("$_jb/dg/trix/annotations.gff3.gz.ix", $_t + 5);
    ok($_parts() === ['search:stale'], 'a search index older than the gene track is stale');
    touch("$_jb/dg/trix/annotations.gff3.gz.ix", $_t + 30);
    $_track(['text_index_attributes' => 'Name,ID']);
    ok($_parts() === ['search:stale'], 'a search index built without Alias is stale');
    $_track(['text_index_attributes' => 'Name,ID,Alias'], false);
    ok($_parts() === ['search:missing'], 'an index the track does not link to is no index');
    unlink("$_jb/dg/trix/annotations.gff3.gz.ix");
    ok($_parts() === ['search:missing'], 'no index file: missing');

    exec('rm -rf ' . escapeshellarg($_jb));
}

// ----------------------------------------------------------------------------
group('Inline handlers: PHP values go in as JSON, never inside a quoted JS string');
// The browser decodes an attribute's HTML entities BEFORE it runs the JavaScript, so
// htmlspecialchars() cannot protect a value echoed inside f('...') in an onclick: an
// apostrophe closes the string (the button dies; an onsubmit confirm() dies and the form
// submits unconfirmed), a backslash vanishes, and a crafted name runs its own code. The safe
// form echoes htmlspecialchars(json_encode($x)) as the WHOLE argument, unquoted. (No PHP
// close tag in these comments: one ends PHP mode even inside a // comment.) This walks every handler attribute and
// fails on PHP output that lands inside a '...' or "..." JS literal. count() is allowed: a
// number cannot break out of a string.
$_php_in_js_string = function (string $attr): array {
    $bad = [];
    $attr = preg_replace('/^on[a-z]+="(.*)"$/s', '$1', $attr);   // the value only, not its own quotes
    preg_match_all('/<\?(?:=|php echo)\s*(.*?)\s*;?\s*\?>/s', $attr, $blocks);
    $marked = preg_replace('/<\?(?:=|php echo).*?\?>/s', "\x01", $attr);
    $js = html_entity_decode($marked, ENT_QUOTES | ENT_HTML5);
    $quote = null; $i_block = 0;
    for ($i = 0, $n = strlen($js); $i < $n; $i++) {
        $c = $js[$i];
        if ($c === "\x01") {
            $expr = $blocks[1][$i_block++] ?? '';
            if ($quote !== null && !preg_match('/^count\(/', $expr)) $bad[] = $expr;
        } elseif ($quote !== null && $c === '\\') {
            $i++;
        } elseif ($c === "'" || $c === '"') {
            $quote = $quote === null ? $c : ($quote === $c ? null : $quote);
        }
    }
    return $bad;
};
ok($_php_in_js_string("onclick=\"f('<?= htmlspecialchars(\$name) ?>')\"") === ['htmlspecialchars($name)'],
   'the broken form is caught: htmlspecialchars output inside a quoted JS string');
ok($_php_in_js_string("onsubmit=\"return confirm('Delete &quot;<?= htmlspecialchars(\$t, ENT_QUOTES) ?>&quot;?')\"") === ['htmlspecialchars($t, ENT_QUOTES)'],
   'caught inside a message too, with entity-encoded quotes around it');
ok($_php_in_js_string("onclick=\"f(<?= htmlspecialchars(json_encode(\$name)) ?>, <?= \$idx ?>)\"") === [],
   'the safe form passes: the JSON string literal is the whole argument');
ok($_php_in_js_string("onclick=\"if(confirm('Fetch all <?= count(\$organisms) ?> organisms?')) go()\"") === [],
   'a count() inside a message is allowed');
$_handler_hits = [];
exec('git -C ' . escapeshellarg($BASE) . ' ls-files -- "*.php"', $_tracked);
foreach ($_tracked as $_rel) {
    if (strpos($_rel, 'vendor/') === 0) continue;
    $_src = (string)@file_get_contents("$BASE/$_rel");
    if (!preg_match_all('/\bon[a-z]+="[^"]*"/', $_src, $_attrs, PREG_OFFSET_CAPTURE)) continue;
    foreach ($_attrs[0] as [$_attr, $_off]) {
        foreach ($_php_in_js_string($_attr) as $_expr) {
            $_handler_hits[] = $_rel . ':' . (substr_count($_src, "\n", 0, $_off) + 1) . " $_expr";
        }
    }
}
ok(count($_tracked) > 100 && $_handler_hits === [],
   'no PHP value is written inside a quoted string in an inline handler'
   . ($_handler_hits ? ":\n      " . implode("\n      ", $_handler_hits) : ''));
// The same mistake in the two other ways handlers get built: concatenated in a PHP string
// (onclick="f(\'' . $x . '\')") and in a JS template literal (onclick="f('${x}')").
// Either way the safe form is the JSON-encoded value, escaped for the attribute.
$_built_hits = [];
exec('git -C ' . escapeshellarg($BASE) . ' ls-files -- "*.php" "js/*.js"', $_built_files);
foreach ($_built_files as $_rel) {
    if (strpos($_rel, 'vendor/') !== false || strpos($_rel, 'tests/') === 0) continue;   // tests quote the pattern
    $_is_js = substr($_rel, -3) === '.js';
    foreach (file("$BASE/$_rel") ?: [] as $_n => $_line) {
        $_bad = $_is_js ? preg_match('/\bon[a-z]+="[^"]*\'\$\{/', $_line)
                        : preg_match("/\\bon[a-z]+=\"[^\"]*\\\\''\\s*\\./", $_line);
        if ($_bad) $_built_hits[] = "$_rel:" . ($_n + 1);
    }
}
ok($_built_hits === [],
   'no handler built in a PHP string or JS template puts a value inside quotes'
   . ($_built_hits ? ":\n      " . implode("\n      ", $_built_hits) : ''));

// ----------------------------------------------------------------------------
group('Organism cache staleness: one test, used by the dashboard, Manage Organisms and Quick Links');
require_once "$BASE/lib/organism_cache.php";
require_once "$BASE/lib/functions_data.php";
$_sd = sys_get_temp_dir() . '/moop_stale_' . getmypid();
@mkdir("$_sd/orgs/Alpha", 0777, true); @mkdir("$_sd/orgs/Beta", 0777, true);
file_put_contents("$_sd/orgs/Alpha/organism.sqlite", 'a'); file_put_contents("$_sd/orgs/Beta/organism.sqlite", 'b');
file_put_contents("$_sd/tree.json", '{}'); file_put_contents("$_sd/groups.json", '[]');
$_cache = ['config_fingerprint' => buildConfigFingerprint("$_sd/tree.json", "$_sd/groups.json"),
           'org_fingerprints'   => buildPerOrganismFingerprints("$_sd/orgs"),
           'schema_version'     => ORGANISM_CACHE_SCHEMA_VERSION,
           'checks_version'     => moop_organism_checks_version()];
$_st = fn($c) => moop_organism_cache_staleness($c, "$_sd/orgs", "$_sd/tree.json", "$_sd/groups.json");
$_r = $_st($_cache);
ok(!$_r['stale'] && $_r['changed'] === [] && $_r['deleted'] === [] && $_r['reasons'] === [], 'nothing changed: not stale');
@mkdir("$_sd/orgs/Gamma", 0777, true); file_put_contents("$_sd/orgs/Gamma/organism.sqlite", 'g');
$_r = $_st($_cache);
ok($_r['stale'] && $_r['added'] === ['Gamma'] && $_r['changed'] === [],
   'an organism not in the cache yet is ADDED, not changed (it has no row to mark Stale)');
ok(moop_organism_cache_change_labels($_r + ['deleted' => ['Old']]) === ['Gamma (new)']
   && moop_organism_cache_change_labels(['changed' => ['Alpha'], 'added' => ['Gamma'], 'deleted' => ['Beta']])
      === ['Alpha', 'Beta (removed)', 'Gamma (new)'],
   'change labels: changed bare, new and removed suffixed, sorted');
exec('rm -rf ' . escapeshellarg("$_sd/orgs/Gamma"));
file_put_contents("$_sd/orgs/Alpha/organism.sqlite", 'a rebuilt database');
exec('rm -rf ' . escapeshellarg("$_sd/orgs/Beta"));
$_r = $_st($_cache);
ok($_r['stale'] && $_r['changed'] === ['Alpha'] && $_r['deleted'] === ['Beta'] && $_r['reasons'] === [],
   'a rebuilt database is changed; a removed organism is deleted');
file_put_contents("$_sd/groups.json", '[{"organism":"Alpha"}]');
$_r = $_st($_cache);
ok($_r['config_changed'] && $_r['changed'] === ['Alpha'] && count($_r['reasons']) === 1,
   'a config change and a changed organism are BOTH reported (the old rule hid the organism)');
$_r = $_st(['schema_version' => ORGANISM_CACHE_SCHEMA_VERSION - 1] + $_cache);
ok($_r['stale'] && $_r['format_outdated'], 'a cache of an older format is stale whatever its fingerprints say');
$_r = $_st(array_diff_key($_cache, ['config_fingerprint' => 1]));
ok($_r['stale'] && $_r['format_outdated'] && $_r['changed'] === [], 'a cache with no fingerprints is stale, without listing every organism');
ok($_st([])['stale'] === false, 'no cache at all is "not built", not stale -- callers say so in their own words');
$_r = $_st(['checks_version' => 'built-by-older-checks'] + $_cache);
ok($_r['stale'] && $_r['checks_changed'] && !$_st($_cache)['checks_changed'] && $_r['changed'] === $_st($_cache)['changed']
   && in_array('the organism checks were updated since it was built', $_r['reasons'], true),
   'checks updated since the cache was built: stale (with its own reason), without listing every organism as changed');
exec('rm -rf ' . escapeshellarg($_sd));

// ----------------------------------------------------------------------------
group('Gene neighbours: the genes beside a gene, in genome order');
require_once "$BASE/lib/feature_coords.php";
$_nd = sys_get_temp_dir() . '/moop_nbr_' . getmypid();
@mkdir($_nd, 0777, true);
// g2 is nested inside g1, g3 overlaps g2's end, g9 is on another sequence; transcript rows
// repeat their gene's span, as the real file does.
file_put_contents("$_nd/feature_coords.tsv", implode("\n", [
    "t3\tg3\tchr1\t450\t900\t+", "g1\tg1\tchr1\t100\t1000\t+", "t1\tg1\tchr1\t100\t1000\t+",
    "g9\tg9\tchr2\t1\t50\t-", "g2\tg2\tchr1\t200\t500\t-", "g4\tg4\tchr1\t2000\t2500\t+", "g3\tg3\tchr1\t450\t900\t+",
]) . "\n");
$_b = moop_feature_coords_genes_beside($_nd, 'g2');
ok(array_column($_b['left'], 'gene_id') === ['g1'] && array_column($_b['right'], 'gene_id') === ['g3', 'g4'],
   'ordered by start: a nested gene sits between its host and the next; other sequences are left out');
ok($_b['self']['strand'] === '-' && $_b['self']['start'] === 200, "the gene's own span and strand come back too");
$_walk = ['g1']; while (($_n = moop_feature_coords_genes_beside($_nd, end($_walk))['right'][0]['gene_id'] ?? null)) $_walk[] = $_n;
ok($_walk === ['g1', 'g2', 'g3', 'g4'], 'stepping right from the first gene visits every gene on the sequence once');
ok(moop_feature_coords_genes_beside($_nd, 'g9')['left'] === [] && moop_feature_coords_genes_beside($_nd, 'nope') === null,
   'a gene alone on its sequence has no neighbours; an unknown gene is null');
array_map('unlink', glob("$_nd/*")); @rmdir($_nd);

// ----------------------------------------------------------------------------
group('Group chips: one sorted list per organism, on every page');
$_gm = moop_organism_groups_map([
    ['organism' => 'Scolanthus', 'groups' => ['Sea anemone', 'Cnidaria']],
    ['organism' => 'Nematostella', 'groups' => ['Cnidaria']],
    ['organism' => 'Nematostella', 'groups' => ['Sea anemone', 'Cnidaria', 'public', 'PUBLIC']],
    ['organism' => 'Lonely', 'groups' => []],
    ['organism' => 'Mixed', 'groups' => ['bats', 'Bats 10', 'Bats 9', 'Ants']],
]);
ok($_gm['Scolanthus'] === $_gm['Nematostella'] && $_gm['Nematostella'] === ['Cnidaria', 'Sea anemone'],
   'two organisms in the same groups list them in the same order, whatever order the entries gave');
ok($_gm['Lonely'] === [] && !in_array('public', $_gm['Nematostella'], true),
   'an organism with no groups gets an empty list; the legacy PUBLIC keyword is skipped in any case');
ok($_gm['Mixed'] === ['Ants', 'bats', 'Bats 9', 'Bats 10'], 'alphabetical ignoring case, numbers in natural order');

// ----------------------------------------------------------------------------
group('Expression tool: heatmap shading, drawing and gene lookup');
require_once "$BASE/lib/expression_functions.php";
$_sh = fn($t) => round(moop_expression_shade($t, 'level', 0), 3);
ok([$_sh(0), $_sh(0.5), $_sh(1), $_sh(10), $_sh(100), $_sh(1000), $_sh(5000)] === [0.0, 0.125, 0.25, 0.5, 0.75, 1.0, 1.0],
   'level: 1 / 10 / 100 / 1000 TPM at exactly 1/4, 1/2, 3/4, 1 (the gene page\'s bands); 0..1 TPM rises evenly');
ok(moop_expression_shade(5, 'pattern', 5) === 0.5 && moop_expression_shade(200, 'pattern', 400) === 0.5,
   'pattern: scaled to the gene\'s own highest -- but never to less than the 10 TPM floor (a silent gene stays pale)');
ok(moop_expression_shade_colour(0.0) === '#f8fafc' && moop_expression_shade_colour(1.0) === '#0c3648', 'shades run white to deep teal');
$_exps = [0 => ['label' => 'Dev', 'samples' => [['group_name' => 'egg'], ['group_name' => 'egg'], ['group_name' => 'larva']]],
          1 => ['label' => 'Metals', 'samples' => [['group_name' => 'control']]]];
$_mx = ['g1' => [0 => moop_expression_group_means($_exps[0]['samples'], [1.0, 3.0, 50.0]), 1 => null],
        'g2' => [0 => moop_expression_group_means($_exps[0]['samples'], [0.0, 0.0, 0.0]), 1 => moop_expression_group_means($_exps[1]['samples'], [7.0])]];
$_svg = moop_expression_heatmap_svg(['g1', 'g2'], $_exps, $_mx);
ok(substr_count($_svg, '<rect x=') === 6, 'one cell per gene per condition (2 genes x 3 conditions)');
ok(substr_count($_svg, 'fill="url(#exprNoData)"') === 1 && strpos($_svg, 'g1 · Metals · control: no data') !== false,
   'an experiment without the gene is hatched "no data", never drawn as zero');
$_svg_cpm = moop_expression_heatmap_svg(['g2'], [1 => ['unit' => 'CPM'] + $_exps[1]], ['g2' => [1 => $_mx['g2'][1]]]);
ok(strpos($_svg_cpm, 'g2 · Metals · control: 7.0 CPM (average of 1)') !== false, 'a cell names its experiment\'s unit (CPM for single-cell)');
ok(strpos($_svg, 'g1 · Dev · egg: 2.0 TPM (average of 2)') !== false && strpos($_svg, 'g2 · Dev · egg: 0.0 TPM') !== false,
   'each cell says its average and how many samples, and a measured zero is a value, not "no data"');
ok(strpos($_svg, 'expr-hm-sym') === false, 'no symbol column when no gene in the list has a symbol');
$_svg = moop_expression_heatmap_svg(['g1', 'g2'], $_exps, $_mx, 'level', ['g2' => 'SOD1']);
ok(substr_count($_svg, 'class="expr-hm-sym"') === 1 && strpos($_svg, 'g2 (SOD1) · Metals') !== false,
   'a symbol is drawn only for the gene that has one, and named in its cells\' hover');
$_svg = moop_expression_heatmap_svg(['g1', 'g2'], $_exps, $_mx, 'level', [], fn($g) => "/moop/tools/parent.php?uniquename=$g&x=1");
ok(substr_count($_svg, '<a class="expr-hm-link" href="/moop/tools/parent.php?uniquename=g1&amp;x=1">') === 1
   && substr_count($_svg, 'class="expr-hm-link"') === 2,
   'each gene label links to its gene page (href escaped), one link per gene');
$_long_cond = str_repeat('a long condition name ', 3);   // 66 characters
$_svg = moop_expression_heatmap_svg(['g1'], [0 => ['label' => 'A very long experiment name indeed', 'samples' => [['group_name' => 'x']]],
                                             1 => ['label' => 'Second experiment', 'samples' => [['group_name' => $_long_cond]]]],
                                    ['g1' => [0 => null, 1 => null]]);
ok(strpos($_svg, '>A very long experiment name indeed</text>') !== false && strpos($_svg, '>Second experiment</text>') !== false,
   'experiment names are shown whole, however narrow their columns');
preg_match_all('/class="expr-hm-exp" x="[^"]*" y="(\d+)"/', $_svg, $_ys);
ok(count(array_unique($_ys[1])) === 2, 'each experiment name has its own line, so a long one never overprints the next');
ok(strpos($_svg, '<title>' . htmlspecialchars($_long_cond, ENT_QUOTES) . '</title>') !== false && strpos($_svg, '…</text>') !== false,
   'a condition name past 40 characters is cut, whole in its hover; shorter ones are drawn whole');

// Gene lookup in a throwaway database: transcript -> gene, and a self-loop must not hang.
$_edb = sys_get_temp_dir() . '/moop_expr_' . getmypid() . '.sqlite';
@unlink($_edb);
$_pdo = new PDO("sqlite:$_edb");
$_pdo->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_name TEXT, feature_type TEXT,
             parent_feature_id INTEGER, gene_set_id INTEGER)");
$_pdo->exec("INSERT INTO feature VALUES (1,'G1','SOD1','gene',NULL,7), (2,'G1.t1','G1.t1','mRNA',1,7), (3,'G1.t1:pep','','protein',2,7),
             (4,'LOOP','LOOP','gene',4,7), (5,'G2','G2.t1','gene',NULL,7), (6,'G2.t1','','mRNA',5,7), (7,'G9','X','gene',NULL,8)");
$_pdo = null;
ok(moop_expression_root_genes(['G1.t1', 'G1.t1:pep', 'G1', 'LOOP', 'G9'], $_edb, 7)
   === ['G1.t1' => 'G1', 'G1.t1:pep' => 'G1', 'G1' => 'G1', 'LOOP' => 'LOOP'],
   'transcripts and proteins resolve to their gene; a self-parented feature stops; another gene set is not searched');
ok(moop_expression_gene_symbols(['G1', 'G2'], $_edb, 7) === ['G1' => 'SOD1'],
   'a symbol only where the gene has a real one -- a transcript id in feature_name is not a symbol');
@unlink($_edb);

// ----------------------------------------------------------------------------
group('Wikipedia extracts: brackets the API emptied are removed');
require_once "$BASE/lib/wikipedia_functions.php";
ok(moop_wikipedia_clean_extract('An echinoderm () is any animal of the phylum Echinodermata (), which')
   === 'An echinoderm is any animal of the phylum Echinodermata, which',
   'an emptied pronunciation bracket goes, with the space before it');
ok(moop_wikipedia_clean_extract('molluscs or mollusks (). 86,600') === 'molluscs or mollusks. 86,600', 'before a full stop too');
ok(moop_wikipedia_clean_extract('Cnidaria (; from Greek knide) is') === 'Cnidaria (from Greek knide) is',
   'a bracket that still has words keeps them, minus the separator left at its start');
ok(moop_wikipedia_clean_extract('the sea (or ocean) is') === 'the sea (or ocean) is', 'a real bracket is untouched');

// ----------------------------------------------------------------------------
group('Wikipedia organism lookup: which article is believed');
ok(moop_wikipedia_normalise_name(" Girardia_sp  ") === 'Girardia sp', 'directory-style names normalise to the scientific name');
$_pl  = ['title' => 'Planarian', 'extract' => 'A planarian is a free-living flatworm of the order Tricladida.'];
$_lbb = ['title' => 'Little brown bat', 'extract' => 'The little brown bat (Myotis lucifugus) is an endangered species.'];
$_gen = ['title' => 'Girardia', 'extract' => 'Girardia is a genus of freshwater planarians.'];
$_cura = ['title' => 'Cura (flatworm)', 'extract' => 'Cura is a genus of dugesiid triclads.'];
ok(!moop_wikipedia_names_species($_pl, 'Procerodes sp'),
   'a generic common-name article ("Marine planarian" -> Planarian) is not taken as the species');
ok(moop_wikipedia_names_species($_lbb, 'Myotis lucifugus'), 'a common-name article that names the binomial is the species');
ok(moop_wikipedia_is_genus_page($_gen, 'Girardia') && moop_wikipedia_is_genus_page($_cura, 'Cura'),
   'the genus article is recognised, with or without a "(flatworm)" qualifier');
ok(!moop_wikipedia_is_genus_page($_lbb, 'Myotis') && !moop_wikipedia_is_genus_page($_gen, 'Gira'),
   'a species article, or a title that merely starts with the letters, is not the genus page');
ok(moop_wikipedia_empty_result()['scope'] === '', 'an empty result has no scope, so it is cached on the short TTL');

// ----------------------------------------------------------------------------
group('Human check (Turnstile): who is challenged, and where they may be sent back to');
require_once "$BASE/lib/human_check.php";
$_hd = fn($en, $in, $ver, $script, $m, $uri, $h = []) => moop_human_check_decision($en, $in, $ver, $script, $m, $uri, $h);
$_html = ['Accept' => 'text/html,application/xhtml+xml'];
// The pass cookie (2026-12-03): a pass outlives PHP's 24-minute idle session clean-up.
$_pk = hash_hmac('sha256', 'moop-human-pass', 'test-secret'); $_now = 1800000000;
$_pc = moop_human_pass_cookie_value($_now + 7200, $_pk);
ok(moop_human_pass_cookie_until($_pc, $_pk, $_now) === $_now + 7200 && moop_human_pass_cookie_until($_pc, $_pk, $_now + 7000) === $_now + 7200,
   'a signed pass is accepted until it ends, however long the browser sat idle');
ok(moop_human_pass_cookie_until($_pc, $_pk, $_now + 7200) === null, 'an ended pass is refused');
ok(moop_human_pass_cookie_until(($_now + 9000) . substr($_pc, strlen((string) ($_now + 7200))), $_pk, $_now) === null,
   'a pass whose time was changed is refused (the signature covers the time)');
ok(moop_human_pass_cookie_until($_pc, hash_hmac('sha256', 'moop-human-pass', 'other-site-secret'), $_now) === null,
   "another site's key (or a changed Turnstile secret) does not accept the pass");
ok(moop_human_pass_cookie_until(moop_human_pass_cookie_value($_now + HUMAN_CHECK_PASS_TTL + 60, $_pk), $_pk, $_now) === null
   && moop_human_pass_cookie_until('', $_pk, $_now) === null && moop_human_pass_cookie_until('abc.def', $_pk, $_now) === null,
   'longer than one pass, empty or malformed: refused');
ok($_hd(false, false, false, 'parent.php', 'GET', '/moop/tools/parent.php', $_html) === null, 'off: nobody is challenged');
ok($_hd(true, true, false, 'parent.php', 'GET', '/moop/tools/parent.php', $_html) === null, 'logged in (incl. internal IP auto-login): never challenged');
ok($_hd(true, false, true, 'parent.php', 'GET', '/moop/tools/parent.php', $_html) === null, 'already passed this session: not challenged again');
ok($_hd(true, false, false, 'parent.php', 'GET', '/moop/tools/parent.php', $_html) === 'redirect', 'anonymous page load: sent to the challenge page');
ok($_hd(true, false, false, 'verify-human.php', 'GET', '/moop/verify-human.php', $_html) === null
   && $_hd(true, false, false, 'login.php', 'POST', '/moop/login.php') === null,
   'the challenge page and login are never themselves challenged (no redirect loop; account holders get in)');
ok($_hd(true, false, false, 'not_found.php', 'GET', '/starletseaanemone/old/link', $_html) === null,
   'the Not found page (nginx error_page for any unknown address) is never challenged -- it would be a blank 404');
ok($_hd(true, false, false, 'llms.php', 'GET', '/llms.txt', ['Accept' => '*/*']) === null
   && $_hd(true, false, false, 'llms.php', 'GET', '/llms.txt', $_html) === null,
   'the assistants\' guide (llms.txt) is never challenged -- assistants cannot pass the check, and api/v1 needs it first');
ok($_hd(true, false, false, 'moopmart_export.php', 'GET', '/moop/api/moopmart_export.php', $_html) === 'deny',
   'api/ gets a JSON 403, not a 302 to an HTML page a script cannot follow');
ok($_hd(true, false, false, 'catalog.php', 'GET', '/moop/api/v1/catalog.php', ['Accept' => '*/*']) === null
   && $_hd(true, false, false, 'search.php', 'GET', '/api/v1/search.php?q=x', []) === null
   && $_hd(true, false, false, 'kegg_map.php', 'GET', '/api/kegg_map.php', ['Accept' => '*/*']) === 'deny',
   'the agent API (api/v1/) is open to assistants, under any link prefix; the rest of api/ stays gated');
// A caller posing as a plain browser is checked on api/v1 too (2026-12-15: ~28,000-address scraper).
$_br = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.0 Safari/605.1.15';
ok($_hd(true, false, false, 'gene.php', 'GET', '/api/v1/gene.php?organism=X', ['Accept' => '*/*', 'User-Agent' => $_br]) === 'deny_api'
   && $_hd(true, false, false, 'gene.php', 'GET', '/api/v1/gene.php', ['Accept' => 'text/html,*/*', 'User-Agent' => $_br]) === 'redirect',
   'api/v1: a plain-browser user-agent without the pass is refused (script) or sent to the check (a person opening the link)');
ok($_hd(true, false, true, 'gene.php', 'GET', '/api/v1/gene.php', ['User-Agent' => $_br]) === null
   && $_hd(true, true, false, 'gene.php', 'GET', '/api/v1/gene.php', ['User-Agent' => $_br]) === null
   && $_hd(false, false, false, 'gene.php', 'GET', '/api/v1/gene.php', ['User-Agent' => $_br]) === null,
   'api/v1: a browser that passed the check, a logged-in user, or a site with the check off is let through');
$_named = ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-User/1.0; +Claude-User@anthropic.com)',
           'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
           'python-requests/2.31', 'curl/8.4.0', 'my-lab-script/1.0', ''];
ok(count(array_filter($_named, fn($ua) => $_hd(true, false, false, 'gene.php', 'GET', '/api/v1/gene.php', ['User-Agent' => $ua]) !== null)) === 0,
   'api/v1: assistants and scripts that name themselves (or send nothing) are never checked');
ok($_hd(true, false, false, 'search.php', 'GET', '/moop/tools/search.php', ['X-Requested-With' => 'XMLHttpRequest']) === 'deny'
   && $_hd(true, false, false, 'blast.php', 'POST', '/moop/tools/blast.php', $_html) === 'deny',
   'AJAX and POSTs from an unverified session are denied, not redirected');
ok($_hd(true, false, false, 'parent.php', 'GET', '/moop/tools/parent.php', ['Accept' => '*/*']) === 'deny',
   'a client that does not ask for HTML (curl, a script) is denied');
ok($_hd(true, false, false, 'parent.php', 'GET', '/moop/tools/parent.php', []) === 'redirect',
   'no Accept header at all is treated as a page load');
$_sr = fn($r) => moop_human_check_safe_return($r, 'moop');
ok($_sr('/moop/tools/parent.php?name=G1&x=1') === '/moop/tools/parent.php?name=G1&x=1', 'a same-site path comes back unchanged');
ok($_sr('//evil.com/x') === '/moop/' && $_sr('/\\evil.com') === '/moop/' && $_sr('https://evil.com/') === '/moop/'
   && $_sr('evil.com') === '/moop/' && $_sr("/moop/\r\nSet-Cookie: x") === '/moop/' && $_sr('') === '/moop/',
   'protocol-relative, backslash, absolute, relative, header-injection and empty returns all go home');

// ----------------------------------------------------------------------------
group('Search-engine crawlers: claimed by User-Agent, proven by DNS or published list');
require_once "$BASE/lib/crawler_verify.php";
ok(moop_crawler_claimed('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)') === 'google'
   && moop_crawler_claimed('Mozilla/5.0 (compatible; bingbot/2.0)') === 'bing'
   && moop_crawler_claimed('DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)') === 'duckduckgo'
   && moop_crawler_claimed('Mozilla/5.0 (Windows NT 10.0) Chrome/131') === null,
   'only a User-Agent naming Googlebot, bingbot or DuckDuckBot is ever checked');
ok(moop_crawler_host_ok('google', 'crawl-66-249-66-1.googlebot.com.') && moop_crawler_host_ok('google', 'rate-limited-proxy-66-249-90-77.google.com')
   && moop_crawler_host_ok('bing', 'msnbot-157-55-39-1.search.msn.com'),
   "the engines' documented reverse-DNS domains pass");
ok(!moop_crawler_host_ok('google', 'googlebot.com.evil.net') && !moop_crawler_host_ok('google', 'evilgooglebot.com')
   && !moop_crawler_host_ok('bing', 'crawl-1.googlebot.com') && !moop_crawler_host_ok('duckduckgo', 'x.duckduckgo.com'),
   'look-alike names, a name ending in the domain without the dot, and the wrong engine all fail');
ok(moop_crawler_in_cidr('20.191.45.212', '20.191.45.212/32') && moop_crawler_in_cidr('40.88.21.9', '40.88.21.0/24')
   && !moop_crawler_in_cidr('40.88.22.9', '40.88.21.0/24') && moop_crawler_in_cidr('10.1.2.3', '10.0.0.0/9')
   && !moop_crawler_in_cidr('10.200.0.1', '10.0.0.0/9') && moop_crawler_in_cidr('2a01:4f8::1', '2a01:4f8::/32')
   && !moop_crawler_in_cidr('1.2.3.4', '2a01:4f8::/32'),
   'address-in-range works for whole and partial bytes, IPv4 and IPv6, and never across families');
$_d = moop_human_check_decision(true, false, false, 'kegg_map.php', 'GET', '/moop/api/kegg_map.php', ['Accept' => '*/*']);
ok($_d === 'deny', "a crawler is only ever let past a 'redirect' (a page), so API/AJAX/downloads stay closed to it");

// ----------------------------------------------------------------------------
group('Visitor locations: address keys, and people (not programs) from the request log');
require_once "$BASE/lib/geoip.php";
ok(moop_geoip_key('1.0.0.1') === ['v4', 16777217] && moop_geoip_key('::ffff:1.0.0.1') === ['v4', 16777217]
   && moop_geoip_key('2001:db8::1') === ['v6', '20010db8000000000000000000000001'] && moop_geoip_key('nope') === null,
   'IPv4 as an integer, IPv4-mapped IPv6 as IPv4, IPv6 as 32 hex digits');
ok(moop_geoip_next('v6', '0000000000000000000000000000ffff') === '00000000000000000000000000010000'
   && moop_geoip_next('v4', 255) === 256, 'the next address carries across bytes (ranges merge only when adjacent)');
ok(moop_geoip_is_private('172.16.40.7') && moop_geoip_is_private('127.0.0.1') && !moop_geoip_is_private('132.66.42.126'),
   'private and loopback addresses have no place on the map');
ok(moop_geoip_country_name('US') === 'United States' && moop_geoip_country_name('IL') === 'Israel' && moop_geoip_country_name('QQ') === 'QQ',
   'country codes become names; an unknown code is shown as itself');
$_vr = function ($ts, $script, $method, $status, $ip, $level = 'PUBLIC', $user = '', $visitor = '', $org = '') {
    return ['ts' => $ts, 'script' => $script, 'method' => $method, 'status' => $status, 'ip' => $ip, 'level' => $level,
            'user' => $user, 'visitor' => $visitor, 'org' => $org];
};
$_v = moop_metrics_visitors([
    $_vr(1, 'tools/organism.php', 'GET', 302, '9.9.9.9'),                                    // scraper: never passes
    $_vr(2, 'verify-human.php', 'GET', 200, '9.9.9.9'),
    $_vr(3, 'tools/organism.php', 'GET', 302, '5.5.5.5'),                                    // old-format person
    $_vr(4, 'verify-human.php', 'POST', 302, '5.5.5.5'),
    $_vr(5, 'tools/organism.php', 'GET', 200, '5.5.5.5', 'PUBLIC', '', '', 'Schmidtea_mediterranea'),
    $_vr(6, 'tools/parent.php', 'GET', 200, '6.6.6.6', 'PUBLIC', '', 'human', 'Schmidtea_mediterranea'),
    $_vr(7, 'tools/parent.php', 'GET', 200, '7.7.7.7', 'PUBLIC', '', 'human', 'Danio_rerio'),
    $_vr(8, 'index.php', 'GET', 200, '66.249.66.1', 'PUBLIC', '', 'google'),
    $_vr(9, 'tools/organism.php', 'GET', 200, '172.16.40.7', 'IP_IN_RANGE', 'IP_USER_172.16.40.7', '', 'Danio_rerio'),
    $_vr(10, 'index.php', 'GET', 200, '8.8.4.4', 'COLLABORATOR', 'alice'),
    $_vr(11, 'index.php', 'GET', 200, '127.0.0.1'),
]);
ok(count($_v['people']) === 5 && !isset($_v['people']['9.9.9.9']) && !isset($_v['people']['127.0.0.1']),
   'people = passed the check (old and new log lines), signed in, institute network; scrapers and this server are not');
ok(($_v['people']['user:alice']['kind'] ?? '') === 'user' && ($_v['people']['172.16.40.7']['kind'] ?? '') === 'internal'
   && ($_v['crawlers']['google']['requests'] ?? 0) === 1, 'users keyed by name, the institute network by address, crawlers apart');
ok(($_v['people']['5.5.5.5']['orgs'] ?? []) === ['Schmidtea_mediterranea' => 1] && ($_v['people']['5.5.5.5']['requests'] ?? 0) === 1,
   "the challenge page itself is not counted as a request; organism views are");
$_own = (gethostbynamel((string) gethostname()) ?: ['127.0.0.1'])[0];
$_vm = moop_metrics_visitors([
    $_vr(1, 'index.php', 'GET', 200, '172.16.26.8', 'IP_IN_RANGE', 'IP_USER_172.16.26.8') + ['agent' => 'Blackbox Exporter/0.27.0'],
    $_vr(2, 'index.php', 'HEAD', 403, '18.192.166.72') + ['agent' => 'Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)'],
    $_vr(3, 'api/download_file.php', 'GET', 200, $_own, 'IP_IN_RANGE', "IP_USER_$_own") + ['agent' => 'curl/7.76.1'],
    $_vr(4, 'index.php', 'GET', 200, '172.16.40.7', 'IP_IN_RANGE', 'IP_USER_172.16.40.7') + ['agent' => 'Mozilla/5.0 (Macintosh)'],
]);
ok(array_keys($_vm['people']) === ['172.16.40.7'],
   'uptime monitors and this machine\'s own network address are not visitors (reboot_check said "busy" for them, 2026-12-16)');
$_m = moop_metrics_visitors_merge([$_v, ['people' => ['6.6.6.6' => $_v['people']['6.6.6.6']]]]);
ok(count($_m['people']) === 5 && $_m['people']['6.6.6.6']['requests'] === 2, 'across days, a person counts once; requests add up');
$_vo = moop_metrics_visitor_organisms($_v['people']);
ok($_vo[0]['organism'] === 'Danio_rerio' || $_vo[0]['organism'] === 'Schmidtea_mediterranea', 'organisms by location lists each organism');
ok(array_sum(array_column($_vo, 'people')) === 4, 'each person counts once per organism they used');
$_nav = function ($ts, $script, $ip, $sid, $org = '') use ($_vr) { return $_vr($ts, $script, 'GET', 200, $ip, 'PUBLIC', '', 'human', $org) + ['sid' => $sid, 'nav' => '1']; };
$_vv = moop_metrics_visitors([
    $_nav(1000, 'index.php', '6.6.6.6', 'aaa'),
    $_nav(1030, 'tools/organism.php', '6.6.6.6', 'aaa', 'Danio_rerio'),
    $_vr(1031, 'tools/annotation_search_ajax.php', 'GET', 200, '6.6.6.6', 'PUBLIC', '', 'human', 'Danio_rerio') + ['sid' => 'aaa', 'nav' => ''],
    $_nav(1150, 'tools/parent.php', '6.6.6.6', 'aaa', 'Danio_rerio'),
    $_nav(9000, 'index.php', '6.6.6.6', 'aaa'),                       // > 30 min later: a second visit
    $_nav(1010, 'index.php', '7.7.7.7', 'bbb'),
    $_vr(1020, 'tools/parent.php', 'GET', 500, '7.7.7.7', 'PUBLIC', '', 'human') + ['sid' => 'bbb', 'nav' => '1', 'params' => 'name=X'],
    $_vr(1040, 'tools/parent.php', 'GET', 500, '9.9.9.9') + ['sid' => '', 'nav' => '1', 'params' => ''],  // scraper error: not shown
]);
ok(count($_vv['visits']) === 3, 'a gap of more than 30 minutes starts a new visit; each browser has its own');
$_first = array_values(array_filter($_vv['visits'], fn($v) => $v['who'] === '6.6.6.6' && $v['start'] == 1000))[0] ?? null;
ok($_first && array_column($_first['pages'], 1) === ['Home', 'Organism', 'Gene'],
   'a visit is the pages in order, named for people; AJAX calls are not pages');
$_st = moop_metrics_visit_stats($_vv['visits']);
ok($_st['pages']['Home']['median_s'] == 30 && $_st['pages']['Organism']['median_s'] == 120 && $_st['pages']['Gene']['median_s'] === null,
   'time on a page runs to the next page; the last page of a visit has no time');
ok(($_st['steps']['Home → Organism'] ?? 0) === 1 && ($_st['paths']['Home → Organism → Gene'] ?? 0) === 1 && $_st['one_page'] === 2,
   'next-page steps, opening paths and one-page visits are counted');
ok(count($_vv['errors']) === 1 && $_vv['errors'][0]['who'] === '7.7.7.7',
   "a server error a real person met is listed; a scraper's is not");
ok(moop_metrics_agent_name('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ChatGPT-User/1.0; +https://openai.com/bot)') === 'ChatGPT'
   && moop_metrics_agent_name('Claude-User/1.0') === 'Claude' && moop_metrics_agent_name('python-requests/2.31') === 'Python script'
   && moop_metrics_agent_name('') === 'No name given', 'assistants and scripts are named from the User-Agent');
$_g = moop_metrics_visitors([
    $_vr(1, 'tools/organism.php', 'GET', 302, '9.9.9.9', 'PUBLIC', '', 'turned_away'),
    $_vr(2, 'verify-human.php', 'GET', 200, '9.9.9.9'),
    $_vr(3, 'tools/search.php', 'GET', 403, '8.8.8.1'),                         // old line: turned away
    $_vr(4, 'tools/parent.php', 'GET', 200, '6.6.6.6', 'PUBLIC', '', 'human'),
    $_vr(5, 'index.php', 'GET', 200, '66.249.66.1', 'PUBLIC', '', 'google'),
    $_vr(6, 'api/v1/gene.php', 'GET', 200, '20.1.1.1') + ['agent' => 'Claude-User/1.0', 'ms' => 5, 'peak_mb' => 2],
    $_vr(7, 'login.php', 'GET', 200, '20.1.1.2'),
    $_vr(8, 'tools/not_found.php', 'GET', 404, '20.1.1.3'),                     // old address from a paper
])['gate'];
ok($_g === ['people' => 1, 'search' => 1, 'agents' => 1, 'turned_away' => 2, 'challenge' => 1, 'not_found' => 1, 'other' => 1, 'form_bots' => 0, 'one_page' => 0],
   'every request is counted once: let in (people, search engines, agent API), turned away (check, unsolved challenge), or the Not found page on its own');
// What people did not find (2026-12-03): the asked-for path, per site, from the request log.
ok(moop_metrics_not_found_param('/sealamprey/gene/123?q=secret') === 'path=%2Fsealamprey%2Fgene%2F123'
   && moop_metrics_not_found_param('/tools/not_found.php') === '' && moop_metrics_not_found_param('') === '',
   'the Not found page records the path asked for, never its query string, and nothing for a direct visit');
$_nfr = fn($ts, $ip, $path, $level = 'PUBLIC', $ref = '') => $_vr($ts, 'tools/not_found.php', 'GET', 404, $ip, $level) + ['params' => $path === '' ? '' : 'path=' . rawurlencode($path), 'ref' => $ref];
$_nf = moop_metrics_visitors([
    $_nfr(1, '20.1.1.1', '/bats', 'PUBLIC', 'nature.com/articles/x'),
    $_nfr(2, '20.1.1.2', '/bats'),
    $_nfr(3, '30.1.1.1', '/wp-login.php'), $_nfr(4, '30.1.1.1', '/wp-login.php'), $_nfr(5, '30.1.1.1', '/wp-login.php'),
    $_nfr(6, '172.16.5.5', '/internal-typo', 'IP_IN_RANGE'),     // staff
    $_nfr(7, '20.1.1.3', ''),                                     // a line from before the path was recorded
])['not_found_paths'];
ok(array_keys($_nf) === ['/bats', '/wp-login.php'] && $_nf['/bats']['n'] === 2 && count($_nf['/bats']['ips']) === 2
   && $_nf['/bats']['refs'] === ['nature.com/articles/x' => 1] && $_nf['/wp-login.php']['n'] === 3 && count($_nf['/wp-login.php']['ips']) === 1,
   'missing paths: outside visitors only, most addresses first (people before one bot repeating itself), with linking pages');
$_nfm = moop_metrics_visitors_merge([['not_found_paths' => $_nf], ['not_found_paths' => ['/bats' => ['n' => 1, 'ips' => ['20.1.1.1' => true, '20.9.9.9' => true], 'refs' => [], 'last' => 9]]]])['not_found_paths'];
ok($_nfm['/bats']['n'] === 3 && count($_nfm['/bats']['ips']) === 3 && $_nfm['/bats']['last'] === 9,
   'across days, times add up and an address counts once');
// Form bots (2026-11-30): passed the check, opened only the message form, sent nothing -> not people.
$_fb = moop_metrics_visitors([
    $_vr(1, 'tools/feedback.php', 'GET', 302, '3.3.3.3', 'PUBLIC', '', 'turned_away'),
    $_vr(2, 'verify-human.php', 'POST', 302, '3.3.3.3', 'PUBLIC', '', ''),
    $_nav(3, 'tools/feedback.php', '3.3.3.3', 'f1'),                               // the bot: form only
    $_nav(4, 'tools/feedback.php', '3.3.3.4', 'f2'),                               // a person who sent it
    $_vr(5, 'tools/feedback.php', 'POST', 200, '3.3.3.4', 'PUBLIC', '', 'human') + ['sid' => 'f2', 'nav' => '1'],
    $_nav(6, 'tools/feedback.php', '3.3.3.5', 'f3'),                               // a person who looked around
    $_nav(7, 'tools/organism.php', '3.3.3.5', 'f3', 'Danio_rerio'),
]);
ok(!isset($_fb['people']['3.3.3.3']) && isset($_fb['people']['3.3.3.4']) && isset($_fb['people']['3.3.3.5'])
   && $_fb['form_bot_ips'] === ['3.3.3.3'], 'an address that only opened the message form is a form bot; one that sent it or browsed is a person');
ok($_fb['gate']['form_bots'] === 2 && $_fb['gate']['people'] === 4
   && !in_array('3.3.3.3', array_column($_fb['visits'], 'who'), true),
   "a form bot's requests move from people to form_bots (each counted once) and it has no visits");
ok(moop_metrics_visitors_merge([$_fb, $_fb])['form_bot_ips'] === ['3.3.3.3'], 'across days, a form-bot address counts once');
// One page, nothing after (2026-12-02): passed the check, then one page load and no other request, no referrer.
$_op = moop_metrics_visitors([
    $_vr(1, 'index.php', 'GET', 302, '4.4.4.1', 'PUBLIC', '', 'turned_away'),     // the bot's 4 requests
    $_vr(2, 'verify-human.php', 'GET', 200, '4.4.4.1'),
    $_vr(3, 'verify-human.php', 'POST', 302, '4.4.4.1', 'PUBLIC', '', 'human') + ['sid' => 'b1', 'nav' => ''],
    $_nav(4, 'tools/ontology_term.php', '4.4.4.1', 'b1'),
    $_vr(5, 'index.php', 'GET', 302, '4.4.4.1', 'PUBLIC', '', 'turned_away') + ['sid' => 'b2', 'nav' => '1'],  // refused again first
    $_nav(5, 'index.php', '4.4.4.1', 'b2'),                                         // same address, new session, again one page
    $_nav(6, 'jbrowse2.php', '4.4.4.2', 'p1'),                                      // a person: JBrowse then loads its config
    $_vr(7, 'api/jbrowse2/config.php', 'GET', 200, '4.4.4.2', 'PUBLIC', '', 'human') + ['sid' => 'p1', 'nav' => ''],
    $_nav(8, 'tools/ontology_term.php', '4.4.4.3', 'p2') + ['ref' => 'google.com'],    // a person: came from a search
    $_nav(9, 'index.php', '4.4.4.4', 'p3'),                                         // a person: two sessions, one browsed
    $_nav(10, 'index.php', '4.4.4.4', 'p4'),
    $_nav(11, 'tools/organism.php', '4.4.4.4', 'p4', 'Danio_rerio'),
    $_nav(12, 'tools/parent.php', '4.4.4.5', 'p5'),                                 // a person: the page then an error
    $_vr(13, 'tools/parent.php', 'GET', 500, '4.4.4.5', 'PUBLIC', '', 'human') + ['sid' => 'p5', 'nav' => '1'],
]);
ok($_op['one_page_ips'] === ['4.4.4.1'] && !isset($_op['people']['4.4.4.1'])
   && count(array_intersect(['4.4.4.2', '4.4.4.3', '4.4.4.4', '4.4.4.5'], array_keys($_op['people']))) === 4,
   'one page and nothing after, in every session, is not a person; any second request, a referrer, or one browsing session is');
ok($_op['gate']['one_page'] === 3 && $_op['gate']['turned_away'] === 2 && !in_array('4.4.4.1', array_column($_op['visits'], 'who'), true),
   "a one-page visitor's requests move from people to one_page (the check's POST included), a refused request stays turned away, and it has no visits");
$_op2 = moop_metrics_visitors([$_nav(20, 'index.php', '4.4.4.1', 'b3'), $_nav(21, 'tools/organism.php', '4.4.4.1', 'b3')]);
ok(moop_metrics_visitors_merge([$_op, $_op2])['one_page_ips'] === [], 'an address that browsed on another day is a person, not a one-page visitor');
$_ra = moop_metrics_visitors([$_vr(30, 'api/v1/gene.php', 'GET', 403, '5.5.5.1', 'PUBLIC', '', 'turned_away') + ['agent' => 'Mozilla/5.0 (Windows NT 10.0)'],
                               $_vr(31, 'api/v1/gene.php', 'GET', 200, '5.5.5.2') + ['agent' => 'curl/8.4.0']]);
ok(array_keys($_ra['agents']['by_agent']) === ['curl'] && $_ra['gate']['turned_away'] === 1 && $_ra['gate']['agents'] === 1,
   'an agent-API call the human check refused is turned away, not agent use');
ok(moop_metrics_visitors([$_nav(31, 'index.php', '172.16.51.42', 'i1')])['one_page_ips'] === [],
   'a private (institute) address is never a one-page visitor, even on a site without auto-login ranges');
$_pl = moop_metrics_ip_places(['172.16.1.1', '10.0.0.1', '192.168.1.1', '172.16.2.2'], 1);
ok(count($_pl['rows']) === 1 && $_pl['rows'][0][1] === 4 && $_pl['more'] === 0, 'where-from counts addresses by country');
ok(moop_metrics_visitors([$_nav(30, 'tools/feedback.php', '4.4.4.9', 'f9')])['one_page_ips'] === [],
   'the message-form rule is checked first: a form bot is not also a one-page visitor');
$_ag = moop_metrics_visitors(array_map(fn($i) => $_vr(60 * 1000 + $i, 'api/v1/gene.php', 'GET', 200, '20.1.1.1') + ['agent' => 'ChatGPT-User/1.0', 'ms' => 10, 'peak_mb' => 2],
                                       range(1, 5)))['agents'];
ok(($_ag['by_agent']['ChatGPT']['requests'] ?? 0) === 5 && ($_ag['by_endpoint']['gene']['burst'] ?? 0) === 5 && ($_ag['by_endpoint']['gene']['outside'] ?? 0) === 5,
   'agent calls are counted per assistant and endpoint, with the busiest minute per address');

// ----------------------------------------------------------------------------
group('System Monitor request log: lines, summary, retention');
require_once "$BASE/lib/request_metrics.php";
$_row = ['ts' => '1793219250.734', 'script' => 'tools/parent.php', 'method' => 'GET', 'status' => '200', 'ms' => '120',
         'peak_mb' => '24.0', 'user' => '', 'level' => 'PUBLIC', 'ip' => '1.2.3.4', 'agent' => "Bad\tAgent\nX"];
$_line = moop_metrics_line($_row);
ok(substr_count($_line, "\t") === count(MOOP_METRICS_COLUMNS) - 1 && substr_count($_line, "\n") === 1,
   'a tab or newline inside a value cannot split the line');
$_p = moop_metrics_parse($_line);
ok($_p && $_p['script'] === 'tools/parent.php' && $_p['ms'] === 120 && $_p['peak_mb'] === 24.0 && $_p['agent'] === 'Bad Agent X',
   'a line parses back to the same values, typed');
ok(moop_metrics_parse("half\ta line\n") === null, 'a truncated line is skipped, not misread');
$_rows = [];
foreach ([[100, 10], [300, 50], [200, 20]] as [$ms, $mb]) $_rows[] = ['script' => 'tools/parent.php', 'ms' => $ms, 'peak_mb' => $mb, 'status' => 200, 'user' => '', 'ip' => '1.2.3.4', 'level' => 'PUBLIC'];
$_rows[] = ['ts' => 1793219250.0, 'script' => 'api/moopmart_export.php', 'ms' => 5000, 'peak_mb' => 300, 'status' => 500, 'user' => 'alice', 'ip' => '9.9.9.9', 'level' => 'COLLABORATOR'];
$_sum = moop_metrics_summarise($_rows);
$_pp = $_sum['by_script']['tools/parent.php'];
ok($_sum['requests'] === 4 && $_pp['count'] === 3 && $_pp['mean_ms'] === 200 && $_pp['max_mb'] == 50 && $_pp['mean_mb'] == 26.7,
   'per-script count, mean time, peak and mean memory');
ok(array_key_first($_sum['by_script']) === 'api/moopmart_export.php' && $_sum['by_script']['api/moopmart_export.php']['errors'] === 1,
   'heaviest script (by total time) first; 5xx counted as errors');
ok(isset($_sum['by_who']['alice'], $_sum['by_who']['1.2.3.4']) && $_sum['by_who']['1.2.3.4']['count'] === 3,
   'visitors are the username when logged in, else the address');
$_md = sys_get_temp_dir() . '/moop_metrics_' . getmypid();
@mkdir($_md);
$_now = strtotime('2026-10-28 12:00:00');
foreach (['2026-09-27', '2026-09-28', '2026-10-27'] as $_d) touch("$_md/requests-$_d.tsv");
touch("$_md/other.txt");
$_gone = moop_metrics_prune(30, $_now, $_md);
ok($_gone === 1 && !is_file("$_md/requests-2026-09-27.tsv") && is_file("$_md/requests-2026-09-28.tsv") && is_file("$_md/other.txt"),
   'retention deletes only request logs older than 30 days');
array_map('unlink', glob("$_md/*")); @rmdir($_md);

// ----------------------------------------------------------------------------
group('System Monitor page: status levels, internal addresses, traffic totals');
require_once "$BASE/lib/system_monitor.php";
ok(moop_monitor_level(50, 60, 85) === 'good' && moop_monitor_level(60, 60, 85) === 'warning'
   && moop_monitor_level(90, 60, 85) === 'critical' && moop_monitor_level(null, 60, 85) === 'unknown',
   'levels: below warn is good, at warn is warning, at crit is critical, no reading is unknown');
$_rg = [['start' => '172.16.0.0', 'end' => '172.16.255.255']];
ok(moop_monitor_ip_internal('172.16.40.7', $_rg) && !moop_monitor_ip_internal('172.17.0.1', $_rg)
   && !moop_monitor_ip_internal('not-an-ip', $_rg), 'internal = inside an auto-login range; garbage is never internal');
$_tr = moop_monitor_traffic([
    ['req' => 10, 'bytes' => 100, 's429' => 1, 'cls' => ['page' => 6, 'static' => 4], 'ua' => ['browser' => 10], 'top_ips' => [['1.1.1.1', 7], ['2.2.2.2', 3]]],
    ['req' => 5, 'bytes' => 50, 's429' => 0, 'cls' => ['page' => 5], 'ua' => ['ai' => 5], 'top_ips' => [['2.2.2.2', 5]]],
]);
ok($_tr['req'] === 15 && $_tr['s429'] === 1 && $_tr['cls']['page'] === 11 && $_tr['ua']['ai'] === 5,
   'traffic sums requests, refusals, classes and user-agent kinds across samples');
ok(array_keys($_tr['ips']) === ['2.2.2.2', '1.1.1.1'] && $_tr['ips']['2.2.2.2'] === 8,
   'busiest addresses are merged across samples and sorted');
// Origin: only a public address outside the auto-login ranges is "internet". On 2026-10-28 the
// server's own tests on 127.0.0.1 were counted as outside and reported as crawlers.
ok(moop_monitor_ip_origin('127.0.0.1', $_rg) === 'self' && moop_monitor_ip_origin('172.16.9.9', $_rg, ['172.16.9.9']) === 'self'
   && moop_monitor_ip_origin('10.0.50.35', $_rg) === 'private' && moop_monitor_ip_origin('192.168.1.4', $_rg) === 'private'
   && moop_monitor_ip_origin('172.16.40.7', $_rg) === 'internal' && moop_monitor_ip_origin('8.8.8.8', $_rg) === 'internet'
   && moop_monitor_ip_origin('not-an-ip', $_rg) === 'private',
   'origin: loopback = this server, 10.x/192.168.x = private network, auto-login = internal, public = internet; garbage never internet');
$_trn = moop_monitor_traffic([
    ['req' => 10, 'ua' => ['script' => 10], 'top_ips' => [['8.8.8.8', 10]], 'internet' => ['req' => 4, 'ua' => ['ai' => 3, 'none' => 1], 'top_ips' => [['8.8.8.8', 4]]]],
    ['req' => 2, 'ua' => ['browser' => 2], 'top_ips' => [], 'internet' => ['req' => 0, 'ua' => [], 'top_ips' => []]],
]);
ok($_trn['internet']['measured'] && $_trn['internet']['req'] === 4 && $_trn['internet']['ua']['ai'] === 3 && $_trn['internet']['ips']['8.8.8.8'] === 4,
   'internet-only counts are summed separately from all traffic');
ok(moop_monitor_fmt_ms(850) === '850 ms' && moop_monitor_fmt_ms(4200) === '4.2 s' && moop_monitor_fmt_bytes(3565158) === '3.4 MB',
   'durations and sizes read as a person would say them');

// ----------------------------------------------------------------------------
group('System Monitor: heavy group, capacity, recommendations');
ok(moop_monitor_valid_heavy('api/moopmart_export.php', $BASE) && !moop_monitor_valid_heavy('api/../config/x.php', $BASE)
   && !moop_monitor_valid_heavy('api/no_such_script.php', $BASE) && !moop_monitor_valid_heavy('admin/admin.php', $BASE)
   && moop_monitor_valid_heavy('api/v1/download.php', $BASE) && !moop_monitor_valid_heavy('api/v1/x/download.php', $BASE)
   && !moop_monitor_valid_heavy('api/../v1/download.php', $BASE),
   'a heavy entry must be api/ or tools/, plain name, and an existing file');
$_shipped = array_map('strval', (array) ConfigManager::getInstance()->getShipped('rate_limit_heavy', []));
ok($_shipped && !array_diff($_shipped, moop_monitor_heavy_list())
   && in_array('api/go_term_genes.php', $_shipped, true),
   'every shipped heavy script is in the heavy group (a site stores changes, not a frozen copy)');
$_hv = ['tools/blast.php'];
ok(moop_monitor_class('tools/blast.php', $_hv) === 'heavy' && moop_monitor_class('api/jbrowse2/config.php', $_hv) === 'jbrowse'
   && moop_monitor_class('api/feature_search.php', $_hv) === 'api' && moop_monitor_class('tools/annotation_search_ajax.php', $_hv) === 'api'
   && moop_monitor_class('tools/parent.php', $_hv) === 'page', 'class order mirrors the nginx map: heavy, jbrowse, api, page');
$_cap = moop_monitor_capacity(
    [['cpu_pct' => 20, 'cpu_pct_max' => 95, 'mem_used_pct' => 50, 'mem_used_pct_max' => 70, 'fpm_max_children_reached' => 2]],
    ['peak_p95_mb' => 85], ['mem_total_mb' => 16000], 50);
ok($_cap['cpu_avg'] == 20 && $_cap['cpu_peak'] == 95 && $_cap['mem_peak'] == 70,
   'hourly records: averages from averages, peaks from peaks');
ok($_cap['per_worker_mb'] == 100 && $_cap['php_worst_mb'] === 5000 && $_cap['suggested_max_children'] === 96 && $_cap['workers_reached'] === 2,
   'worker memory = p95 request peak + base; 50 x 100 MB = 5 GB; 60% of 16 GB fits 96');
$_p7 = ['by_script' => [
    'tools/parent.php'        => ['count' => 40, 'p95_ms' => 2500, 'max_mb' => 20, 'errors' => 0],
    'tools/blast.php'         => ['count' => 40, 'p95_ms' => 9000, 'max_mb' => 300, 'errors' => 0],
    'api/jbrowse2/config.php' => ['count' => 40, 'p95_ms' => 3200, 'max_mb' => 28, 'errors' => 0],
    'tools/organism.php'      => ['count' => 2,  'p95_ms' => 9000, 'max_mb' => 10, 'errors' => 1],
]];
$_tr0 = ['ips' => [], 'ua' => []];
$_recs = moop_monitor_recommendations($_cap, $_p7, $_hv, ['mem_total_mb' => 16000, 'disks' => []], $_tr0, null, 50, false, []);
$_titles = implode(' | ', array_column($_recs, 'title'));
$_adds = array_filter(array_column($_recs, 'action'));
ok(count($_adds) === 1 && array_values($_adds)[0]['script'] === 'tools/parent.php',
   'heavy candidate: slow + enough requests + not already heavy; never the genome browser, never on 2 requests');
// Only costly requests from the internet make a heavy candidate: rate limits never meet the
// auto-login ranges or this server (2026-11-20: four suggestions were all internal use).
$_rgh = [['start' => '172.16.0.0', 'end' => '172.16.255.255']];
$_slow = ['count' => 40, 'p95_ms' => 2500, 'max_mb' => 20, 'errors' => 0];
$_ph = ['by_script' => [
    'tools/parent.php'   => $_slow + ['costly' => ['172.16.5.5' => [9, time()], '127.0.0.1' => [16, time()]]],
    'tools/organism.php' => $_slow + ['costly' => ['172.16.5.5' => [2, time()], '8.8.8.8' => [25, time() - 60]]],
]];
$_rh = moop_monitor_recommendations($_cap, $_ph, $_hv, ['mem_total_mb' => 16000, 'disks' => []], $_tr0, null, 50, false, $_rgh);
$_ah = array_values(array_filter(array_column($_rh, 'action')));
$_dh = implode(' ', array_column(array_filter($_rh, fn($r) => $r['action']), 'detail'));
ok(count($_ah) === 1 && $_ah[0]['script'] === 'tools/organism.php'
   && strpos($_dh, '25 came from 1 address on the internet') !== false && strpos($_dh, 'The other 2 came from your own network') !== false,
   'heavy candidate: only costly INTERNET requests count; internal or this-server use alone suggests nothing');
// 2026-12-15: real visitors' 2 s searches (at most 6 slow calls per address in a week) produced "add to the
// heavy group" -- for the search box's per-organism endpoint, which the heavy limits would have stalled.
$_pv = ['by_script' => [
    'api/feature_search.php'           => $_slow + ['costly' => ['8.8.8.8' => [6, time()], '9.9.9.9' => [2, time()]]],
    'tools/annotation_search_ajax.php' => $_slow + ['costly' => ['8.8.8.8' => [40, time()]]],
]];
$_rv = moop_monitor_recommendations($_cap, $_pv, $_hv, ['mem_total_mb' => 16000, 'disks' => []], $_tr0, null, 50, false, $_rgh);
$_tv = implode(' | ', array_column($_rv, 'title'));
ok(!array_filter(array_column($_rv, 'action')) && strpos($_tv, 'api/feature_search.php is slow for visitors') !== false
   && strpos($_tv, 'tools/annotation_search_ajax.php is slow for visitors') !== false && strpos($_tv, 'annotation_search_ajax.php to the heavy') === false,
   'ordinary use of a slow page is a speed note, not heavy-group advice; the per-organism search endpoint is never suggested');
ok(!moop_monitor_valid_heavy('tools/annotation_search_ajax.php') && !moop_monitor_valid_heavy('tools/get_annotation_sources_grouped.php')
   && moop_monitor_valid_heavy('api/feature_search.php'), 'the search fan-out endpoints cannot be added to the heavy group, even by hand');
ok($_recs[0]['level'] === 'critical' && strpos($_recs[0]['title'], 'All PHP workers were busy') === 0 && strpos($_recs[0]['detail'], 'raise pm.max_children toward 96') !== false,
   'saturation is first, and says workers can be raised when RAM allows');
ok(strpos($_titles, 'tools/organism.php failed 1 time') !== false, '5xx errors are reported per page');
// Exposure: the 2026-10-28 false alarm — thousands of script requests, all from this server and the
// private network — must say nothing. Internet traffic must be named, with the addresses.
$_rg2 = [['start' => '172.16.0.0', 'end' => '172.16.255.255']];
$_exp = fn($tr, $ts = false) => implode(' | ', array_column(moop_monitor_recommendations($_cap, ['by_script' => []], [], ['disks' => []], $tr, null, 50, $ts, $_rg2, 'in the last 24 hours'), 'title'));
$_local = moop_monitor_traffic([['req' => 5500, 'ua' => ['script' => 5500], 'top_ips' => [['172.16.40.7', 3600], ['127.0.0.1', 1850], ['10.0.50.35', 50]]]], $_rg2);
$_mix = moop_monitor_traffic([['req' => 9, 'top_ips' => [['8.8.8.8', 9]]],
                              ['req' => 1, 'top_ips' => [], 'internet' => ['req' => 1, 'ua' => ['browser' => 1], 'top_ips' => [['9.9.9.9', 1]]]]], $_rg2);
ok(!$_mix['internet']['measured'] && $_mix['internet']['req'] === 10 && $_mix['internet']['ips']['8.8.8.8'] === 9,
   'the day after a collector upgrade: older records are estimated from their addresses, never counted as zero');
ok(strpos($_exp($_local), 'internet') === false && strpos($_exp($_local), 'Crawlers') === false,
   'old-format data: loopback, private and internal addresses never count as reaching the site');
$_local['internet'] = ['measured' => true, 'req' => 0, 'ua' => [], 'ips' => []];
ok(strpos($_exp($_local), 'internet') === false, 'measured: no internet requests, no exposure warning');
$_crawl = ['ips' => [], 'ua' => ['ai' => 1500], 'internet' => ['measured' => true, 'req' => 1600, 'ua' => ['ai' => 1500, 'browser' => 100], 'ips' => ['8.8.8.8' => 1600]]];
ok(strpos($_exp($_crawl), 'Crawlers on the internet are reaching the site') !== false, 'internet crawlers over 1,000 → turn on the browser check');
ok(strpos($_exp($_crawl, true), 'Crawlers on the internet') === false && strpos($_exp($_crawl, true), 'reachable from the internet') === false,
   'with Turnstile on the site is public on purpose: no exposure item at all (2026-11-23)');
// Memory is judged by % in use, never by swap alone: Linux parks idle pages in swap with RAM to spare.
$_mem = fn($pct, $swap) => implode(' | ', array_column(moop_monitor_recommendations(array_merge($_cap, ['mem_peak' => $pct, 'swap_peak_mb' => $swap]),
                                ['by_script' => []], [], ['disks' => []], ['ips' => [], 'ua' => []], null, 50, true, $_rg2), 'title'));
ok(strpos($_mem(40.3, 491), 'Memory') === false, '491 MB in swap at 40% used is not a memory shortage (the 2026-11-23 false "add RAM")');
ok(strpos($_mem(85, 491), 'Memory is getting tight') !== false && strpos($_mem(93, 0), 'Memory ran short') !== false,
   'memory pressure is still reported: 80% → tight, 90% → add RAM');
$_few = ['ips' => [], 'ua' => [], 'internet' => ['measured' => true, 'req' => 3, 'ua' => ['browser' => 3], 'ips' => ['8.8.8.8' => 3]]];
$_few_r = moop_monitor_recommendations($_cap, ['by_script' => []], [], ['disks' => []], $_few, null, 50, false, $_rg2, 'in the last 24 hours');
$_few_d = implode(' ', array_column($_few_r, 'detail'));
ok(strpos($_few_d, '3 requests from public internet addresses in the last 24 hours') !== false && strpos($_few_d, '8.8.8.8 (3)') !== false
   && strpos($_few_d, 'ask IT') !== false, 'any internet traffic is reported with its window, the addresses, and what to do');

// ----------------------------------------------------------------------------
group('System Monitor: what people use (organisms / assemblies / gene sets), 30-day merge');
$_cx = moop_metrics_context(['organism' => 'Nematostella_vectensis', 'assembly' => 'GCA_033964005.1', 'gene_set' => 'NV2',
                             'search_keywords' => 'my secret gene']);
ok($_cx === ['org' => 'Nematostella_vectensis', 'asm' => 'GCA_033964005.1', 'gs' => 'NV2'],
   'organism / assembly / gene set are recorded; search words are not (there is no column for them)');
ok(moop_metrics_context(['organisms' => ['A_b', 'C_d']])['org'] === 'A_b,C_d' && moop_metrics_context(['organism' => '<script>'])['org'] === '',
   'multi-organism pages record the list; anything not identifier-shaped is dropped');
$_old = moop_metrics_parse("1793219250.7\ttools/parent.php\tGET\t200\t12\t2.0\t\tPUBLIC\t1.2.3.4\tcurl\n");
ok($_old && $_old['org'] === '' && $_old['script'] === 'tools/parent.php', 'lines written before the new columns still parse');
$_mk = fn($script, $org, $who, $level = 'PUBLIC', $asm = '', $gs = '', $status = 200, $method = 'GET') =>
    ['script' => $script, 'method' => $method, 'status' => $status, 'user' => '', 'ip' => $who, 'level' => $level, 'org' => $org, 'asm' => $asm, 'gs' => $gs];
$_us = moop_metrics_usage([
    $_mk('tools/parent.php', 'Nv', '1.1.1.1', 'PUBLIC', 'A1', 'G1'),
    $_mk('tools/parent.php', 'Nv', '1.1.1.1', 'PUBLIC', 'A1', 'G1'),
    $_mk('tools/organism.php', 'Nv', '172.16.40.7', 'IP_IN_RANGE'),
    $_mk('tools/annotation_search_ajax.php', 'Sm', '2.2.2.2'),
    $_mk('tools/multi_organism.php', 'Nv,Sm', '3.3.3.3'),
    $_mk('tools/organism.php', 'Nv', '4.4.4.4', 'PUBLIC', '', '', 404),
    $_mk('tools/blast.php', 'Nv', '5.5.5.5'),
    $_mk('tools/blast.php', 'Nv', '5.5.5.5', 'PUBLIC', '', '', 200, 'POST'),
]);
$_nv = $_us['view']['organism']['Nv'];
ok($_nv['out'] === 3 && $_nv['out_v'] === 2 && $_nv['in'] === 1 && $_nv['in_v'] === 1,
   'views split internal / public, with distinct visitors (one visitor twice = 2 requests, 1 visitor)');
ok(isset($_us['view']['gene_set']['Nv/A1/G1'], $_us['view']['organism']['Sm']) && $_us['search']['organism']['Sm']['out'] === 1,
   'gene-set level is counted; a multi-organism page counts each organism; searches count by organism');
ok(($_us['blast']['organism']['Nv']['out'] ?? 0) === 1, 'a BLAST counts when it runs (POST), not when the form is opened; 404s are not counted');
// A scraper redirected to the human check (302, visitor turned_away) never saw the page (2026-12-11).
$_ta = $_mk('tools/organism.php', 'Ta', '6.6.6.6', 'PUBLIC', '', '', 302) + ['visitor' => 'turned_away'];
$_us_ta = moop_metrics_usage([$_ta, $_ta, $_mk('tools/organism.php', 'Ta', '7.7.7.7') + ['visitor' => 'human']]);
ok(($_us_ta['view']['organism']['Ta']['out'] ?? 0) === 1 && $_us_ta['view']['organism']['Ta']['out_v'] === 1,
   'requests the human check turned away are not counted as views');
$_mu = moop_metrics_usage_merge([$_us, $_us]);
ok($_mu['view']['organism']['Nv']['out'] === 6 && $_mu['view']['organism']['Nv']['out_v'] === 4, 'merged days add requests and visitor-days');
$_d1 = moop_metrics_summarise([['script' => 'a.php', 'ms' => 100, 'peak_mb' => 10, 'status' => 200, 'user' => '', 'ip' => 'x', 'level' => 'PUBLIC']], 5);
$_d2 = moop_metrics_summarise([['script' => 'a.php', 'ms' => 300, 'peak_mb' => 30, 'status' => 500, 'user' => '', 'ip' => 'x', 'level' => 'PUBLIC']], 5);
$_mg = moop_metrics_merge([$_d1, $_d2]);
ok($_mg['requests'] === 2 && $_mg['by_script']['a.php']['count'] === 2 && $_mg['by_script']['a.php']['mean_ms'] === 200
   && $_mg['by_script']['a.php']['max_mb'] == 30 && $_mg['by_script']['a.php']['mean_mb'] == 20 && $_mg['by_script']['a.php']['errors'] === 1
   && $_mg['by_who']['x']['count'] === 2, 'daily summaries merge: counts, means, peaks and errors exact');
// Per-address tables are bounded (2026-12-15): a scraper on 28,000 addresses made the System Monitor
// run out of memory. Named users and institute addresses always stay; public ones beyond the cap fold into one row.
$_many = [['script' => 'a.php', 'ms' => 50, 'peak_mb' => 5, 'status' => 200, 'user' => 'bob', 'ip' => '10.0.0.9', 'level' => 'COLLABORATOR'],
          ['script' => 'a.php', 'ms' => 1, 'peak_mb' => 1, 'status' => 200, 'user' => '', 'ip' => '172.16.0.1', 'level' => 'IP_IN_RANGE']];
for ($_i = 0; $_i < MOOP_METRICS_WHO_KEEP + 50; $_i++) $_many[] = ['script' => 'a.php', 'ms' => 1000 - $_i, 'peak_mb' => 2, 'status' => 200, 'user' => '', 'ip' => "203.0.113.$_i", 'level' => 'PUBLIC'];
$_bs = moop_metrics_summarise($_many);
ok(count($_bs['by_who']) === MOOP_METRICS_WHO_KEEP + 2 && isset($_bs['by_who']['bob'], $_bs['by_who']['172.16.0.1'], $_bs['by_who']['203.0.113.0'])
   && !isset($_bs['by_who']['203.0.113.' . (MOOP_METRICS_WHO_KEEP + 49)]),
   'heaviest-users table keeps named users, institute addresses and the heaviest public ones only');
ok($_bs['by_who_rest']['addresses'] === 50 && $_bs['by_who_rest']['count'] === 50
   && array_sum(array_column($_bs['by_who'], 'count')) + $_bs['by_who_rest']['count'] === $_bs['requests'],
   'the folded addresses still add up: no request lost from the totals');
$_bm = moop_metrics_merge([$_bs, $_bs]);
ok(count($_bm['by_who']) === MOOP_METRICS_WHO_KEEP + 2 && $_bm['by_who_rest']['count'] === 100 && $_bm['by_who']['bob']['count'] === 2,
   'merged days stay bounded and add the folded rows');
$_ag = ['by_agent' => ['X' => ['requests' => 80, 'outside' => 80, 'addresses' => array_fill_keys(array_map(fn($i) => "198.51.100.$i", range(1, 80)), 1), 'endpoints' => ['gene' => 80]]], 'by_endpoint' => []];
$_ag['by_agent']['X']['addresses']['198.51.100.7'] = 9;
$_at = moop_metrics_trim_agents($_ag);
ok($_at['by_agent']['X']['address_n'] === 80 && count($_at['by_agent']['X']['addresses']) === MOOP_METRICS_AGENT_IPS_KEEP
   && array_key_first($_at['by_agent']['X']['addresses']) === '198.51.100.7', 'agent tallies keep the address count and only the busiest addresses');
$_am = moop_metrics_agents_merge([$_at, $_at]);
ok($_am['by_agent']['X']['address_n'] === 160 && !empty($_am['by_agent']['X']['address_n_upper']), 'merged agent address counts are marked as an upper bound');
$_old = ['by_who' => $_bs['by_who'] + array_fill_keys(array_map(fn($i) => "192.0.2.$i", range(1, 300)), ['count' => 1, 'total_ms' => 0, 'max_mb' => 1, 'level' => 'PUBLIC', 'ip' => 'x'])];
ok(count(moop_metrics_daily_compact($_old)['by_who']) === MOOP_METRICS_WHO_KEEP + 2, 'old unbounded daily files are bounded when read');
// What led to a request (2026-12-15): the genome browser's gene link, and the JBrowse app embedded vs in its own window.
ok(moop_metrics_via('tools/parent.php', 'browser', '') === 'gene_link' && moop_metrics_via('tools/parent.php', '', 'document') === ''
   && moop_metrics_via('auth_gateway.php', '', 'iframe') === 'embedded' && moop_metrics_via('auth_gateway.php', '', 'document') === 'window'
   && moop_metrics_via('auth_gateway.php', '', '') === '' && moop_metrics_via('index.php', 'browser', 'iframe') === '',
   'via: gene link from the genome browser; JBrowse app embedded or in its own window; unknown otherwise');
$_l20 = implode("\t", array_fill(0, MOOP_METRICS_COLUMNS_V6, '1')) . "\n";
ok(($p20 = moop_metrics_parse($_l20)) !== null && $p20['via'] === '', 'request-log lines from before the via column still parse');
$_jb = fn($ts, $script, $via = '') => ['ts' => 1797200000 + $ts, 'script' => $script, 'method' => 'GET', 'status' => 200, 'ms' => 5, 'peak_mb' => 2,
       'user' => '', 'level' => 'PUBLIC', 'ip' => '8.8.4.4', 'agent' => 'Mozilla/5.0', 'org' => 'Nv', 'asm' => '', 'gs' => '', 'visitor' => 'human',
       'sid' => 'jb1', 'nav' => '1', 'ref' => '', 'via' => $via];
$_jv = moop_metrics_visitors([$_jb(0, 'tools/parent.php'), $_jb(5, 'jbrowse2.php'), $_jb(5, 'auth_gateway.php', 'embedded'),
                              $_jb(40, 'tools/parent.php', 'gene_link'), $_jb(60, 'auth_gateway.php', 'window')]);
$_steps = array_column($_jv['visits'][0]['pages'] ?? [], 1);
ok($_steps === ['Gene', 'Genome browser page', 'Gene (link from genome browser)', 'Genome browser (new window)'],
   'visit paths: the embedded app is part of the browser page; the gene link and a new window are steps of their own');
// Old SIMRbase CGI tools point to their replacements on the Not found page (2026-12-15).
ok((moop_moved_old_tool('/cgi-bin/web_retrieve.pl')['path'] ?? '') === 'tools/retrieve_sequences.php'
   && (moop_moved_old_tool('/cgi-bin/web_blast.pl?x=1')['path'] ?? '') === 'tools/blast.php'
   && (moop_moved_old_tool('/moop/cgi-bin/primer3.pl')['path'] ?? '') === 'tools/primer_maker.php',
   'old SIMRbase tool addresses map to the tools that replaced them');
ok(moop_moved_old_tool('/cgi-bin/luci') === null && moop_moved_old_tool('/cgi-bin/authLogin.cgi') === null
   && moop_moved_old_tool('/tools/web_blast.pl') === null && moop_moved_old_tool('/x/cgi-bin/web_blast.plx') === null,
   'probes and look-alikes get the ordinary Not found page');
$_md = sys_get_temp_dir() . '/moop_daily_' . getmypid(); @mkdir($_md);
file_put_contents("$_md/requests-2026-10-27.tsv", moop_metrics_line(['ts' => '1793100000', 'script' => 'tools/organism.php', 'method' => 'GET', 'status' => '200',
    'ms' => '5', 'peak_mb' => '2', 'user' => '', 'level' => 'PUBLIC', 'ip' => '9.9.9.9', 'agent' => 'x', 'org' => 'Nv', 'asm' => '', 'gs' => '']));
file_put_contents("$_md/requests-2026-10-28.tsv", '');
$_built = moop_metrics_build_daily(strtotime('2026-10-28 12:00'), $_md);
$_dj = json_decode((string) @file_get_contents("$_md/daily-2026-10-27.json"), true);
ok($_built === 1 && !is_file("$_md/daily-2026-10-28.json") && ($_dj['usage']['view']['organism']['Nv']['out'] ?? 0) === 1,
   'housekeeping summarises finished days only (not today), including usage');
ok(moop_metrics_build_daily(strtotime('2026-10-28 12:00'), $_md) === 0, 'and does not redo a day whose summary is current');
array_map('unlink', glob("$_md/*")); @rmdir($_md);

// ----------------------------------------------------------------------------
group('System Monitor: SQLite time, warm/cold, slow-request parameters, safety cap');
$_pq = moop_metrics_params(['organism' => 'Nv', 'uniquename' => 'NV2g1', 'search_keywords' => 'kinase domain', 'q' => 'NV2g2',
    'query' => '>seq ACGT', 'uniquenames' => 'G1,G2', 'token' => 'eyJhbGciOi', 'password' => 'p']);
parse_str($_pq, $_pp);
ok($_pp === ['organism' => 'Nv', 'uniquename' => 'NV2g1', 'search_keywords' => 'kinase domain', 'q' => 'NV2g2'],
   'slow-request parameters: allowlist — search words kept (to reproduce a slow search); no BLAST sequence, gene-ID list, token or password');
$_l13 = "1.0\ttools/parent.php\tGET\t200\t12\t2.0\t\tPUBLIC\t1.2.3.4\tcurl\tNv\tA\tG\n";
$_p13 = moop_metrics_parse($_l13);
ok($_p13 && $_p13['org'] === 'Nv' && $_p13['disk_kb'] === null && $_p13['db_n'] === 0, 'lines from before the database columns still parse (disk = not measured)');
$_io = moop_metrics_summarise([
    ['script' => 'tools/parent.php', 'ms' => 120, 'peak_mb' => 2, 'status' => 200, 'user' => '', 'ip' => 'a', 'level' => 'PUBLIC', 'org' => 'Mm', 'db_ms' => 70, 'db_n' => 14, 'disk_kb' => 16000],
    ['script' => 'tools/parent.php', 'ms' => 90,  'peak_mb' => 2, 'status' => 200, 'user' => '', 'ip' => 'a', 'level' => 'PUBLIC', 'org' => 'Mm', 'db_ms' => 50, 'db_n' => 14, 'disk_kb' => 0],
    ['script' => 'tools/parent.php', 'ms' => 80,  'peak_mb' => 2, 'status' => 200, 'user' => '', 'ip' => 'a', 'level' => 'PUBLIC', 'org' => 'Nv', 'db_ms' => 40, 'db_n' => 14, 'disk_kb' => 10],
]);
$_ps = $_io['by_script']['tools/parent.php'];
ok($_io['io'] === ['measured' => 3, 'cold' => 1, 'disk_kb' => 16010] && $_ps['cold'] === 1 && $_ps['db_ms'] === 160 && $_ps['db_n'] === 42,
   'cold = read more than 64 KB from disk; database time and statements add up per page');
ok(array_key_first($_io['by_org_disk']) === 'Mm' && $_io['by_org_disk']['Mm']['disk_kb'] === 16000 && $_io['by_org_disk']['Nv']['cold'] === 0,
   'disk reads are attributed to the organism, heaviest first (the working set)');
$_mg2 = moop_metrics_merge([$_io + ['skipped' => 5], $_io]);
ok($_mg2['io']['cold'] === 2 && $_mg2['by_org_disk']['Mm']['disk_kb'] === 32000 && $_mg2['skipped'] === 5 && $_mg2['by_script']['tools/parent.php']['db_n'] === 84,
   'daily merge keeps warm/cold, per-organism disk, database time and skipped counts');
$_sd = sys_get_temp_dir() . '/moop_skip_' . getmypid(); @mkdir($_sd);
file_put_contents("$_sd/skipped-2026-10-28.cnt", str_repeat('.', 7));
ok(moop_metrics_skipped('2026-10-28', $_sd) === 7 && moop_metrics_skipped('2026-10-27', $_sd) === 0, 'the safety cap counts skipped requests one byte each');
array_map('unlink', glob("$_sd/*")); @rmdir($_sd);
require_once "$BASE/lib/db_timer.php";
$_pl = new PDO('sqlite::memory:'); $_tm = new MoopTimedPDO('sqlite::memory:');
foreach ([$_pl, $_tm] as $_db) { $_db->exec('CREATE TABLE t (a INTEGER, b TEXT)'); $_db->exec("INSERT INTO t VALUES (1,'x'),(2,'y')"); }
$_q = fn($db) => [$db->query('SELECT * FROM t')->fetchAll(PDO::FETCH_ASSOC), $db->query('SELECT b FROM t')->fetchAll(PDO::FETCH_COLUMN),
                  $db->query('SELECT a, b FROM t')->fetchAll(PDO::FETCH_KEY_PAIR), $db->query('SELECT b FROM t WHERE a = 2')->fetchColumn()];
$_n0 = MoopDbTimer::$n;
ok($_q($_pl) === $_q($_tm) && MoopDbTimer::$n - $_n0 === 4 && MoopDbTimer::$ms > 0, 'timed PDO returns exactly what PDO returns, and counts statements');
$_rec = moop_monitor_recommendations(['iowait_avg' => 8] + $_cap, ['io' => ['measured' => 400, 'cold' => 200, 'disk_kb' => 1], 'by_script' => []],
    [], ['db_total_mb' => 33000, 'cache_mb' => 12000, 'disks' => []], ['ips' => [], 'ua' => []], null, 50, false, []);
ok((bool) array_filter($_rec, fn($r) => strpos($r['title'], 'databases often are not in RAM') !== false),
   'many cold requests + disk wait -> "more RAM would make the site faster"');
$_dk = moop_monitor_disks(['root' => ['size_gb' => 12, 'used_pct' => 33, 'free_gb' => 8, 'path' => '/'],
    'var' => ['size_gb' => 4, 'used_pct' => 32, 'free_gb' => 2.7, 'path' => '/var'], 'cache' => ['size_gb' => 4, 'used_pct' => 32, 'free_gb' => 2.7, 'path' => '/var/www/moop-cache'],
    'organisms' => ['size_gb' => 900, 'used_pct' => 29, 'free_gb' => 638, 'path' => '/var/www/html/moop/organisms']]);
ok(array_keys($_dk) === ['organisms', 'var', 'root'] && $_dk['organisms']['label'] === 'Data',
   'disks: the data disk first, each named for what it holds; a path on the same filesystem (cache on /var) not listed twice');
ok(moop_monitor_why_slow(['ms' => 3000, 'db_ms' => 2500, 'disk_kb' => 16000]) === 'Cold database'
   && moop_monitor_why_slow(['ms' => 3000, 'db_ms' => 2500, 'disk_kb' => 0]) === 'Database (warm)'
   && moop_monitor_why_slow(['ms' => 3000, 'db_ms' => 100, 'disk_kb' => 0]) === 'PHP / other'
   && moop_monitor_why_slow(['ms' => 3000, 'db_ms' => 0, 'disk_kb' => null]) === null,
   'why slow: cold database / warm database / PHP, and "not measured" for old lines');

// ----------------------------------------------------------------------------
group('Metadata free text: provenance / note');
ok(moop_text_with_links('From ftp://ftp.ncbi.nlm.nih.gov/genomes/x/.') ===
   'From <a href="ftp://ftp.ncbi.nlm.nih.gov/genomes/x/" target="_blank" rel="noopener">ftp://ftp.ncbi.nlm.nih.gov/genomes/x/</a>.',
   'a URL becomes a link; the full stop after it stays text');
ok(moop_text_with_links('(see https://doi.org/10.1/x)') ===
   '(see <a href="https://doi.org/10.1/x" target="_blank" rel="noopener">https://doi.org/10.1/x</a>)',
   'a closing bracket after a URL is not part of it');
ok(strpos(moop_text_with_links('<b>x</b> https://a.b/"onmouseover="y'), '<b>') === false
   && strpos(moop_text_with_links('https://a.b/"onmouseover="y'), 'href="https://a.b/"') !== false,
   'text is escaped, and a quote ends the URL -- it cannot add an attribute to the link');
ok(moop_text_with_links("two\nlines, no url") === "two\nlines, no url", 'plain text passes through; line breaks are kept for CSS');

// ----------------------------------------------------------------------------
group('ConfigManager: dotted keys and numbers reach every getter');
// Only getBoolean() understood 'a.b' until 2026-10-23; getArray('jbrowse2.trusted_tracks_servers')
// silently returned [] and housekeeping checked a JWT key path it never actually read. And
// getString() returned the DEFAULT for a bare int from site_config.php.
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved;
$_c['jbrowse2'] = ['trusted_tracks_servers' => ['https://t.example'], 'jwt_private_key' => '/k/priv.pem', 'n' => 3];
$_c['smoke_int'] = 7;
$_c['smoke.literal'] = 'literal wins';
$_rp->setValue($_cfg, $_c);
ok($_cfg->getArray('jbrowse2.trusted_tracks_servers') === ['https://t.example'], 'getArray reads a dotted key');
ok($_cfg->getPath('jbrowse2.jwt_private_key') === '/k/priv.pem', 'getPath reads a dotted key');
ok($_cfg->getInt('jbrowse2.n') === 3, 'getInt reads a dotted key');
ok($_cfg->getString('jbrowse2.missing', 'd') === 'd' && $_cfg->getString('smoke_int.x', 'd') === 'd',
   'a missing or non-array path gives the default');
ok($_cfg->getString('smoke.literal') === 'literal wins', 'a literal key containing a dot still wins');
ok($_cfg->getString('smoke_int', 'default') === '7', 'getString returns a bare int as text, not the default');
$_rp->setValue($_cfg, $_saved);

// ----------------------------------------------------------------------------
group('JBrowse: track metadata is flat, so the faceted selector can filter on it');
// JBrowse's faceted selector and its search skip object-valued metadata keys, and every
// descriptive field sat inside google_sheets_metadata -- so nothing useful could be filtered.
require_once "$BASE/lib/jbrowse/config_functions.php";
$_m = moop_jbrowse_browser_metadata([
    'management_track_id' => 'MOLNG-1.neg.bw', 'access_level' => 'PUBLIC', 'file_path' => '/x/y.bw',
    'is_remote' => true, 'added_date' => '2026-10-21', 'description' => '',
    'total_reads' => '1200', 'mapped_reads' => 'not_calculated',
    'google_sheets_metadata' => ['technique' => 'RNASeq', 'source' => "Yanai  Lab\n", 'tissue' => '  ',
                                 'stages' => ['polyp', '', 'adult'], 'nested' => ['a' => ['b' => 1]]],
]);
ok($_m['technique'] === 'RNASeq' && $_m['source'] === 'Yanai Lab', 'sheet fields are lifted to the top level, whitespace tidied');
ok(!isset($_m['tissue']) && !isset($_m['description']), 'blank values are dropped');
ok(($_m['stages'] ?? '') === 'polyp, adult', 'a list becomes text');
$_obj = array_filter($_m, fn($v) => is_array($v) || is_object($v));
ok($_obj === [], 'no value is an object -- JBrowse would skip it');
ok(!array_intersect(array_keys($_m), ['management_track_id', 'access_level', 'file_path', 'is_remote', 'added_date', 'google_sheets_metadata']),
   'internal bookkeeping is not sent to the browser');
ok(($_m['total_reads'] ?? null) === 1200 && !isset($_m['mapped_reads']), 'read counts kept when they are numbers');

// ----------------------------------------------------------------------------
group('JWT keys: every check looks at the files the signing code uses');
// Until 2026-10-23 six config settings (certs_directory / jwt_private_key / jwt_public_key,
// top-level and under jbrowse2) looked like they moved the keys, the health checks read them,
// and the signing code ignored them all. Now one function names the files.
require_once "$BASE/lib/jbrowse/track_token.php";
require_once "$BASE/lib/permission_check.php";
$_k = moop_jwt_key_paths();
ok($_k['dir'] === "$BASE/certs" && $_k['private'] === "$BASE/certs/jwt_private_key.pem"
   && $_k['public'] === "$BASE/certs/jwt_public_key.pem", 'the key pair is <moop>/certs/');

$_items = moop_build_permission_items(ConfigManager::getInstance(), [
    'web_group' => 'apache', 'moop_owner' => 'smr', 'metadata_path' => "$BASE/metadata",
    'organism_data' => "$BASE/organisms", 'cache_path' => '', 'site_path' => $BASE,
    'absolute_images_path' => "$BASE/images", 'docs_path' => "$BASE/docs"]);
$_by = array_column($_items, 'paths', 'name');
ok(($_by['JWT Certificates Directory'] ?? null) === [$_k['dir']], 'the permissions check inspects that directory');
ok(($_by['JWT Key Files'] ?? null) === [$_k['private'], $_k['public']], 'and those two key files');

ok(ConfigManager::getInstance()->getPath('certs_directory') === ''
   && ConfigManager::getInstance()->getPath('jbrowse2.jwt_private_key') === ''
   && ConfigManager::getInstance()->getPath('jwt_public_key') === '',
   'no config setting pretends to move the keys');

// No reader may go back to a config value or a path of its own.
$_strays = [];
foreach (array_merge(glob("$BASE/{lib,admin,api,tools,includes}/*.php", GLOB_BRACE), glob("$BASE/{lib,admin,api}/*/*.php", GLOB_BRACE),
                     ["$BASE/setup.php", "$BASE/setup-check.php"]) as $_f) {
    if ($_f === "$BASE/lib/jbrowse/track_token.php") continue;   // the one place that names them
    $_src = file_get_contents($_f);
    if (preg_match('/(certs_directory|[\'"]jwt_(private|public)_key[\'"]\s*\]|getPath\(\s*[\'"][^\'"]*jwt_|certs\/jwt_(private|public)_key\.pem[\'"])/', $_src, $_m)) {
        $_strays[] = str_replace("$BASE/", '', $_f) . ': ' . $_m[1];
    }
}
ok($_strays === [], 'nothing reads the key paths from config or spells them out itself'
   . ($_strays ? ' -- ' . implode('; ', $_strays) : ''));

// track_token.php is also deployed alone on the tracks server and is read by setup-check.php
// before `composer install`: including it must not need Composer.
exec(PHP_BINARY . ' -r ' . escapeshellarg('require "' . $BASE . '/lib/jbrowse/track_token.php"; '
     . 'echo count(array_filter(get_included_files(), fn($f) => strpos($f, "/vendor/") !== false));'), $_o, $_rc);
ok($_rc === 0 && trim(implode('', $_o)) === '0', 'track_token.php loads without Composer; the JWT library loads on first use');

if (is_readable($_k['private']) && is_readable($_k['public'])) {
    $_tok = generateTrackToken('Org', 'Asm', 'Org/Asm/x.bw');
    $_dec = verifyTrackToken($_tok);
    ok($_dec && $_dec->file === 'Org/Asm/x.bw', 'a token signed with that private key verifies with that public key');
}

// ----------------------------------------------------------------------------
group('Web temp files: off the small /tmp, one name in PHP and the setup script');
// lib/temp_dir.php names {web root}/.{site}-tmp; scripts/fix_moop_selinux.sh creates and labels
// it. Two derivations of one path drift silently (CLAUDE.md §11), so they are checked together.
require_once "$BASE/lib/temp_dir.php";
ok(moop_temp_dir_path() === dirname($BASE) . '/.' . basename($BASE) . '-tmp',
   'the temp directory is a hidden one beside the app (nginx refuses dot paths)');
ok(strpos(file_get_contents("$BASE/scripts/fix_moop_selinux.sh"), 'TEMP="${TEMP:-$(dirname "$MOOP")/.${SITE}-tmp}"') !== false,
   'the setup script creates the same directory');
$_t = moop_temp_dir();
ok($_t === moop_temp_dir_path() ? is_writable($_t) : $_t === sys_get_temp_dir(),
   'moop_temp_dir(): that directory when usable, otherwise the system temp dir (fails open)');
$_items = moop_build_permission_items(ConfigManager::getInstance(), [
    'web_group' => 'apache', 'moop_owner' => 'smr', 'metadata_path' => "$BASE/metadata",
    'organism_data' => "$BASE/organisms", 'cache_path' => '', 'site_path' => $BASE,
    'absolute_images_path' => "$BASE/images", 'docs_path' => "$BASE/docs", 'temp_path' => $BASE]);
$_tr = array_values(array_filter($_items, fn($i) => $i['name'] === 'Temp Directory'))[0] ?? [];
ok(($_tr['paths'] ?? null) === [$BASE] && !empty($_tr['sensitive']) && ($_tr['required_perms'] ?? '') === '2770'
   && moop_permission_check_mode('Temp Directory') === 'writable',
   'the permissions check covers it: writable (so SELinux is checked), sensitive, 2770');
$_src = '';
foreach (['lib/blast_functions.php', 'lib/primer/PrimerBlast.php', 'lib/primer/Primer3Design.php', 'lib/galaxy/mafft.php'] as $_f) $_src .= file_get_contents("$BASE/$_f");
ok(!preg_match('/tempnam\(\s*sys_get_temp_dir\(\)/', $_src) && substr_count($_src, 'moop_temp_dir()') >= 5,
   'BLAST, Primer BLAST, Primer3 and MAFFT write their temp files through moop_temp_dir()');

// ----------------------------------------------------------------------------
group('Stale group entries: one rule, and it sees a directory with no database row');
// Danio's groups entry named GRCz11 after its reload into GCA_000002035.4: the directory was still
// on disk, so the dashboard and Manage Groups (each with their own copy of a disk-only rule) said
// nothing while every Danio page failed. One rule now, with two reasons.
require_once "$BASE/lib/functions_data.php";
$_od = sys_get_temp_dir() . '/moop_stalegrp_' . getmypid();
@mkdir("$_od/Org/OLD/gs1", 0777, true); @mkdir("$_od/Org/NEW/gs1", 0777, true);
$_orph = ['Org/OLD' => true];
ok(moop_group_entry_stale_reason(['organism' => 'Org', 'assembly' => 'OLD', 'gene_set' => 'gs1'], $_od, $_orph) === 'not_in_db'
   && moop_group_entry_stale_reason(['organism' => 'Org', 'assembly' => 'GONE', 'gene_set' => 'gs1'], $_od, $_orph) === 'gone'
   && moop_group_entry_stale_reason(['organism' => 'Org', 'assembly' => 'NEW', 'gene_set' => 'gs1'], $_od, $_orph) === null,
   'a groups entry is stale if its directory is gone OR its assembly has no database row; a good one is not');
$_mg = file_get_contents("$BASE/admin/manage_groups.php") . file_get_contents("$BASE/admin/pages/manage_groups.php");
ok(strpos($_mg, '_fs_exists') === false && substr_count($_mg, 'moop_group_entry_stale_reason(') >= 2
   && strpos(file_get_contents("$BASE/lib/functions_data.php"), "moop_group_entry_stale_reason(\$ge, \$organism_data_path, \$_orphans)") !== false,
   'Manage Groups (badge, list, Delete All Stale) and the dashboard count all use that one rule');
ok(moop_organism_issue_defs()['dir-mismatch']['health'] === true, 'a directory with no database row shows as a Health badge, not only a filter');
// Bulk add offers only gene sets the database has: six planarian leftovers were published by it
touch("$_od/Org/organism.sqlite");
$_sp = moop_split_unrepresented_by_db([
    ['organism' => 'Org', 'assembly' => 'NEW', 'gene_set' => 'gs1'],      // loaded
    ['organism' => 'Org', 'assembly' => 'OLD', 'gene_set' => 'gs1'],      // assembly not in the DB
    ['organism' => 'Org', 'assembly' => 'NEW', 'gene_set' => 'gsX'],      // gene set not in the DB
    ['organism' => 'NoDb', 'assembly' => 'A', 'gene_set' => 'g'],         // organism never loaded
], $_od, ['Org/OLD' => true], ['Org/NEW/gsX' => true]);
ok(array_column($_sp['loaded'], 'assembly') === ['NEW'] && count($_sp['not_loaded']) === 3,
   'only a gene set its database has is offered for groups; an orphaned assembly, an orphaned gene set and an unloaded organism are not');
$_mgc = file_get_contents("$BASE/admin/manage_groups.php");
ok(substr_count($_mgc, 'moop_split_unrepresented_by_db(') >= 3, 'Manage Groups lists AND both add handlers (single, bulk) refuse a directory the database does not have');
unlink("$_od/Org/organism.sqlite");
array_map('rmdir', ["$_od/Org/OLD/gs1", "$_od/Org/NEW/gs1", "$_od/Org/OLD", "$_od/Org/NEW", "$_od/Org", $_od]);

// ----------------------------------------------------------------------------
group('A genome.fa of assembled transcripts is not a genome');
// 13 planarian gene sets ship one assembled transcript per gene as genome.fa. Flanks, "genomic region"
// and exon cuts are meaningless there (nothing lies around a transcript), and the tools offered them.
require_once "$BASE/lib/moopmart_functions.php";
$_gk = sys_get_temp_dir() . '/moop_gkind_' . getmypid();
foreach (['tx/gs', 'gn/gs', 'said/gs'] as $_d) @mkdir("$_gk/$_d", 0777, true);
$_txc = $_gnc = '';
for ($_i = 1; $_i <= 40; $_i++) {
    $_txc .= "T{$_i}.1\tT{$_i}\tT{$_i}.1.ref\t1\t" . (900 + $_i) . "\t+\n";               // gene = its own sequence, from base 1
    $_gnc .= "R{$_i}\tG{$_i}\tchr" . ($_i % 3 + 1) . "\t" . (5000 * $_i) . "\t" . (5000 * $_i + 900) . "\t-\n";  // genes along chromosomes
}
file_put_contents("$_gk/tx/gs/feature_coords.tsv", $_txc);
file_put_contents("$_gk/gn/gs/feature_coords.tsv", $_gnc);
file_put_contents("$_gk/said/gs/feature_coords.tsv", $_txc);
foreach (['tx', 'gn', 'said'] as $_d) { touch("$_gk/$_d/genome.fa"); touch("$_gk/$_d/genome.fa.fai"); }
file_put_contents("$_gk/said/genome.json", '{"accession": "x", "genome_kind": "genome"}');
ok(moop_genome_kind("$_gk/tx") === 'transcripts' && moop_genome_kind("$_gk/gn") === 'genome',
   'detected from the data: genes that ARE their sequence -> transcripts; genes along chromosomes -> genome');
ok(moop_genome_kind("$_gk/said") === 'genome' && moop_genome_kind("$_gk/none") === 'none',
   'genome.json genome_kind wins over detection; no genome.fa -> none');
ok(strpos((string)moopmartFastaSkipReason("$_gk/tx", "$_gk/tx/gs", 'upstream', []), 'assembled transcripts') !== false
   && moopmartFastaSkipReason("$_gk/gn", "$_gk/gn/gs", 'upstream', []) === null,
   'the Data Exporter skips genomic/flank/exon modes on a transcript assembly, and says why');
$_rsrc = file_get_contents("$BASE/tools/retrieve_sequences.php");
ok(strpos($_rsrc, "moop_genome_kind(dirname(\$source['path'])) === 'genome'") !== false
   && strpos(file_get_contents("$BASE/tools/parent.php"), "moop_genome_kind(\$assembly_dir_base) === 'transcripts'") !== false,
   'Sequence Retrieval (flanks, genomic region) and the gene page (flanks, genomic FASTA, neighbours) ask the same question');
foreach (['tx', 'gn', 'said'] as $_d) { array_map('unlink', glob("$_gk/$_d/gs/*")); rmdir("$_gk/$_d/gs"); array_map('unlink', glob("$_gk/$_d/*")); rmdir("$_gk/$_d"); }
rmdir($_gk);

// ----------------------------------------------------------------------------
group('annotation level: an ID search without an organism name still uses the saved answer');
// 2026-12-15: annotation_search_ajax.php and api/v1/search.php pass organism '' (that argument is also a
// "Genus species" filter), so every ID search re-ran a GROUP BY over all annotations -- 2.4 s on Schmidtea.
require_once "$BASE/lib/database_queries.php";
require_once "$BASE/lib/cache_paths.php";
$_ld = sys_get_temp_dir() . '/moop_lvl_' . getmypid();
@mkdir("$_ld/LvOrg", 0777, true);
$_lp = new PDO("sqlite:$_ld/LvOrg/organism.sqlite");
$_lp->exec("CREATE TABLE feature (feature_id INTEGER, feature_type TEXT); CREATE TABLE feature_annotation (feature_id INTEGER);
            INSERT INTO feature VALUES (1, 'gene'); INSERT INTO feature_annotation VALUES (1);");
$_lp = null;
touch("$_ld/LvOrg/organism.sqlite", time() - 100);
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['cache_path'] = $_ld; $_rp->setValue($_cfg, $_c);
file_put_contents(moop_annotation_levels_cache_file('LvOrg'), json_encode(['levels' => ['mRNA'], 'built' => time()]));
ok(moop_annotation_levels("$_ld/LvOrg/organism.sqlite", '') === ['mRNA'],
   'no organism given: the organism comes from the database path, and its saved levels are used (not recomputed)');
$_rp->setValue($_cfg, $_saved);
array_map('unlink', glob("$_ld/LvOrg/*")); @rmdir("$_ld/LvOrg"); @rmdir($_ld);

group('cache root -- with cache_path unset, a hidden organisms/.cache, never the organism tree itself');
// cuttingclass, 2026-11-05: the fallback WAS the organism tree, so blast_queue/ and metrics/ sat
// next to the organisms and Manage Groups listed blast_queue as an organism.
require_once "$BASE/lib/cache_paths.php";
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['cache_path'] = ''; $_c['organism_data'] = '/srv/x/organisms/';
$_rp->setValue($_cfg, $_c);
ok(moop_cache_root() === '/srv/x/organisms/.cache', 'unset: organisms/.cache');
$_c['cache_path'] = '/var/www/site-cache/'; $_rp->setValue($_cfg, $_c);
ok(moop_cache_root() === '/var/www/site-cache', 'set: the configured folder, as before');
$_rp->setValue($_cfg, $_saved);

// ----------------------------------------------------------------------------
group('BLAST queue: it cannot get stuck');
// lib/blast_queue.php. State is flock()s, which the kernel drops when a process dies, so the
// things to prove are: a free unit is always takeable, nothing is held half-way, a dead
// waiter is swept rather than blocking the line, and a broken queue runs the search anyway.
require_once "$BASE/lib/blast_queue.php";
$_qd = sys_get_temp_dir() . '/moop_bq_' . getmypid();
@mkdir($_qd, 0777, true);
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['cache_path'] = $_qd;
$_c['blast_memory_budget_mb'] = 4 * BLAST_QUEUE_UNIT_MB;   // 4 units
$_c['blast_queue_max_wait'] = 5;
$_rp->setValue($_cfg, $_c);

$_dir = blast_queue_dir();
ok($_dir !== '' && is_dir("$_dir/units") && is_dir("$_dir/wait") && is_dir("$_dir/run"), 'queue directories are created');
ok(blast_queue_settings()['units'] === 4, 'the memory budget is divided into units');

$_a = blast_queue_take_units($_dir, 4, 3);
ok(is_array($_a) && count($_a) === 3, 'three of four free units can be taken');
ok(blast_queue_take_units($_dir, 4, 2) === null, 'two more cannot -- only one is free');
$_b = blast_queue_take_units($_dir, 4, 1);
ok(is_array($_b) && count($_b) === 1, 'all or nothing: the failed attempt kept none of what it touched');
foreach (array_merge($_a, $_b) as $_fh) { flock($_fh, LOCK_UN); fclose($_fh); }
chmod("$_dir/units/u000", 0444);
$_c4 = blast_queue_take_units($_dir, 4, 4);
ok(is_array($_c4) && count($_c4) === 4, 'a unit file the web user cannot write is still takeable (locks need read only)');
foreach ($_c4 as $_fh) { flock($_fh, LOCK_UN); fclose($_fh); }

// A waiter whose process died: its file is there, nobody holds it, and it is old.
touch("$_dir/wait/0000000001.000000-deaddeaddeaddead", time() - 10);
$_live = fopen("$_dir/wait/0000000002.000000-1111111111111111", 'x'); flock($_live, LOCK_EX);
touch("$_dir/wait/0000000002.000000-1111111111111111", time() - 10);
ok(blast_queue_waiters($_dir) === ['0000000002.000000-1111111111111111'],
   'a dead waiter is swept from the line; a live one stays');
ok(!file_exists("$_dir/wait/0000000001.000000-deaddeaddeaddead"), "the dead waiter's file is deleted");
ok((blast_queue_status('1111111111111111')['position'] ?? null) === 1, 'status reports a place in line');
flock($_live, LOCK_UN); fclose($_live); unlink("$_dir/wait/0000000002.000000-1111111111111111");

$_r = blast_queue_run(fn() => 'ran', 2, blast_queue_ticket(null));
ok(($_r['ran'] ?? false) && $_r['result'] === 'ran', 'a job runs when there is room');
ok(count(glob("$_dir/wait/*")) === 0 && count(glob("$_dir/run/*")) === 0, 'and leaves nothing behind');
$_r = blast_queue_run(fn() => 'big', 99, blast_queue_ticket(null));
ok(($_r['result'] ?? '') === 'big', 'a job bigger than the whole budget runs alone, it does not wait forever');

$_all = blast_queue_take_units($_dir, 4, 4);
$_t0 = microtime(true);
$_r = blast_queue_run(fn() => 'never', 1, blast_queue_ticket(null));
ok($_r['ran'] === false && strpos($_r['error'], 'busy') !== false && microtime(true) - $_t0 < 8,
   'with every unit held, a request gives up after blast_queue_max_wait with a "busy" message');
ok(count(glob("$_dir/wait/*")) === 0, 'a request that gave up leaves the line');
foreach ($_all as $_fh) { flock($_fh, LOCK_UN); fclose($_fh); }

chmod("$_dir/units/u001", 0000);
$_r = blast_queue_run(fn() => 'unqueued', 2, blast_queue_ticket(null));
ok(($_r['result'] ?? '') === 'unqueued' || posix_geteuid() === 0,
   'an unopenable unit file means a broken queue: the search runs unqueued, it does not wait');
chmod("$_dir/units/u001", 0644);

ok(blast_queue_ticket('../../etc') !== '../../etc' && strlen(blast_queue_ticket(null)) === 16,
   'a ticket from the browser is used only if it is plain hex');
ok(blast_queue_timed_out(124) && blast_queue_timed_out(137) && !blast_queue_timed_out(1),
   'timeout exit codes are recognised');

$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_qd));

// ----------------------------------------------------------------------------
group('Search scope: the server decides, the browser can only narrow');
$_perm = [['assembly' => 'GCF_1', 'gene_set' => 'A'], ['assembly' => 'GCF_1', 'gene_set' => 'B']];
$_n = moop_search_narrow_scope(null, [], '', '');
ok($_n['pairs'] === [] && !$_n['blocked'], 'everything open + nothing asked = unfiltered (the fast path)');
$_n = moop_search_narrow_scope(null, [['assembly' => 'X', 'gene_set' => 'Y']]);
ok($_n['pairs'] === [['assembly' => 'X', 'gene_set' => 'Y']], 'everything open: the browser\'s scope is used as sent');
$_n = moop_search_narrow_scope($_perm, [], '', '');
ok($_n['pairs'] === $_perm && !$_n['blocked'], 'something closed + nothing asked = exactly the permitted pairs, never the whole database');
$_n = moop_search_narrow_scope($_perm, [['assembly' => 'GCF_1', 'gene_set' => 'B'], ['assembly' => 'GCA_9', 'gene_set' => 'Z']]);
ok($_n['pairs'] === [['assembly' => 'GCF_1', 'gene_set' => 'B']], 'a pair the viewer may not see is dropped from the browser\'s scope');
$_n = moop_search_narrow_scope($_perm, [['assembly' => 'GCA_9', 'gene_set' => 'Z']]);
ok($_n['blocked'], 'asking only for a closed gene set returns nothing');
$_n = moop_search_narrow_scope($_perm, [], 'GCF_1', 'A');
ok($_n['pairs'] === [['assembly' => 'GCF_1', 'gene_set' => 'A']], 'the single assembly / gene-set filter still narrows when the server must scope');
ok(moop_search_narrow_scope([], [])['blocked'], 'nothing permitted = nothing searched');

// ----------------------------------------------------------------------------
group('Retire / Restore: organism, assembly, gene set (a throwaway site tree)');
// lib/retire.php end to end against a temp tree: organisms/, metadata/, data/genomes/ and the
// cache all point inside it, so nothing real is touched. Byte-compares the groups file, which
// is what a retire edits and a restore must give back exactly.
require_once "$BASE/lib/retire.php";
$_T  = sys_get_temp_dir() . '/moop_retire_' . getmypid();
$_O  = "$_T/organisms";   $_M = "$_T/metadata";   $_J = "$_M/jbrowse2-configs";
foreach (["$_O/Zz_org/ASM_A/GS1", "$_O/Zz_org/ASM_A/GS2", "$_O/Zz_org/ASM_B/GS3", "$_J/assemblies", "$_J/tracks/Zz_org/ASM_A/gff",
          "$_J/tracks/Zz_org/ASM_B/bigwig", "$_M/change_log", "$_T/data/genomes/Zz_org/ASM_A/GS2/trix", "$_T/cache"] as $_d) mkdir($_d, 0777, true);
foreach (['ASM_A/GS1', 'ASM_A/GS2', 'ASM_B/GS3'] as $_g) file_put_contents("$_O/Zz_org/$_g/protein.aa.fa", ">p\nMKV\n");
$_db = new PDO("sqlite:$_O/Zz_org/organism.sqlite");
$_db->exec("CREATE TABLE genome(genome_id INTEGER PRIMARY KEY, organism_id INT, genome_description TEXT, genome_name TEXT, genome_accession TEXT);
            INSERT INTO genome VALUES(1,1,'','ASM_A','ASM_A'),(2,1,'','ASM_B','ASM_B');
            CREATE TABLE gene_set(gene_set_id INTEGER PRIMARY KEY, genome_id INT, gene_set_name TEXT, gene_set_description TEXT);
            INSERT INTO gene_set VALUES(1,1,'GS1',''),(2,1,'GS2',''),(3,2,'GS3','');");
$_db = null;
$_track = fn($g) => "Zz_org_ASM_A_{$g}_genes";
file_put_contents("$_J/assemblies/Zz_org_ASM_A.json", json_encode(['name' => 'Zz_org_ASM_A', 'primaryGeneTracks' => [$_track('GS1'), $_track('GS2')]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents("$_J/assemblies/Zz_org_ASM_B.json", '{"name":"Zz_org_ASM_B"}');
foreach (['GS1', 'GS2'] as $_g) file_put_contents("$_J/tracks/Zz_org/ASM_A/gff/{$_g}_genes.json", '{}');
file_put_contents("$_J/tracks/Zz_org/ASM_B/bigwig/bw.json", '{}');
file_put_contents("$_T/data/genomes/Zz_org/ASM_A/GS2/trix/x.ix", 'ix');
$_groups = "$_M/organism_assembly_groups.json";
file_put_contents($_groups, json_encode([
    ['organism' => 'Other_org', 'assembly' => 'X', 'gene_set' => 'Y', 'groups' => ['PUBLIC']],
    ['organism' => 'Zz_org', 'assembly' => 'ASM_A', 'gene_set' => 'GS1', 'groups' => ['T']],
    ['organism' => 'Zz_org', 'assembly' => 'ASM_B', 'gene_set' => 'GS3', 'groups' => ['T']],
    ['organism' => 'Zz_org', 'assembly' => 'ASM_A', 'gene_set' => 'GS2', 'groups' => ['T']],   // last: restore appends
], JSON_PRETTY_PRINT));
$_groups_before = file_get_contents($_groups);

$_cfg = ConfigManager::getInstance();
$_rp  = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved;
$_c['organism_data'] = $_O; $_c['metadata_path'] = $_M; $_c['site_path'] = $_T; $_c['cache_path'] = "$_T/cache";
$_rp->setValue($_cfg, $_c);

// Refusals
ok(!moop_retire_preview('gene_set', 'Zz_org', 'ASM_B', 'GS3', $_cfg)['ok'], 'the last gene set of an assembly is refused (retire the assembly)');
$_one = "$_O/One_org/ONLY"; mkdir($_one, 0777, true);
ok(!moop_retire_preview('assembly', 'One_org', 'ONLY', '', $_cfg)['ok'], 'the last assembly of an organism is refused (retire the organism)');
rmdir($_one); rmdir(dirname($_one));
ok(!moop_retire_preview('assembly', 'Zz_org', '../metadata', '', $_cfg)['ok'] && !moop_retire_preview('gene_set', 'Zz_org', 'ASM_A', 'NOPE', $_cfg)['ok'],
   'names must be directories that are there: no paths, no made-up gene sets');

// Gene set
$_r = moop_retire('gene_set', 'Zz_org', 'ASM_A', 'GS2', 'tester', $_cfg);
$_b = moop_retired_root($_O) . '/' . ($_r['bundle'] ?? '');
ok($_r['ok'] && !is_dir("$_O/Zz_org/ASM_A/GS2") && is_file("$_b/data/protein.aa.fa"), 'gene set: its directory moves into the bundle');
ok(!file_exists("$_J/tracks/Zz_org/ASM_A/gff/GS2_genes.json") && is_file("$_b/jbrowse/genomes/ASM_A/trix/x.ix"),
   'gene set: its track JSON and built track (trix included) move with it');
$_asm = json_decode(file_get_contents("$_J/assemblies/Zz_org_ASM_A.json"), true);
ok($_asm['primaryGeneTracks'] === [$_track('GS1')], 'gene set: it comes off the assembly\'s default tracks');
ok(strpos(file_get_contents($_groups), '"GS2"') === false && strpos(file_get_contents($_groups), '"GS1"') !== false, 'gene set: only its own group entry is removed');
$_v = validateAssemblyDirectories("$_O/Zz_org/organism.sqlite", "$_O/Zz_org");
ok($_v['valid'] && !$_v['mismatches'] && ($_v['retired'][0]['gene_set_name'] ?? '') === 'GS2',
   'health: a retired gene set the database still holds is "retired", not a missing directory');
$_l = moop_retired_list($_cfg);
ok(count($_l) === 1 && $_l[0]['level'] === 'gene_set' && $_l[0]['in_database'] && !$_l[0]['parent_gone'], 'Retired list: gene set, waiting for a database rebuild');
$_r = moop_restore($_r['bundle'], 'tester', $_cfg);
ok($_r['ok'] && is_file("$_O/Zz_org/ASM_A/GS2/protein.aa.fa") && is_file("$_J/tracks/Zz_org/ASM_A/gff/GS2_genes.json")
   && is_file("$_T/data/genomes/Zz_org/ASM_A/GS2/trix/x.ix") && !glob(moop_retired_root($_O) . '/*'),
   'gene set restore: data, track JSON and built track back; the bundle is gone');
ok(json_decode(file_get_contents("$_J/assemblies/Zz_org_ASM_A.json"), true)['primaryGeneTracks'] === [$_track('GS1'), $_track('GS2')],
   'gene set restore: back on the default tracks');
ok(file_get_contents($_groups) === $_groups_before, 'gene set restore: the groups file is byte-identical to before');
$_v = validateAssemblyDirectories("$_O/Zz_org/organism.sqlite", "$_O/Zz_org");
ok(!$_v['retired'] && !$_v['mismatches'], 'health after restore: nothing retired, nothing missing');

// Assembly
$_r = moop_retire('assembly', 'Zz_org', 'ASM_B', '', 'tester', $_cfg);
ok($_r['ok'] && !is_dir("$_O/Zz_org/ASM_B") && !is_file("$_J/assemblies/Zz_org_ASM_B.json") && !is_dir("$_J/tracks/Zz_org/ASM_B"),
   'assembly: data moves, registration removed, its track settings kept in the bundle');
$_v = validateAssemblyDirectories("$_O/Zz_org/organism.sqlite", "$_O/Zz_org");
ok($_v['valid'] && !$_v['mismatches'] && ($_v['retired'][0]['level'] ?? '') === 'assembly', 'health: a retired assembly is "retired", not a missing directory');
mkdir("$_O/Zz_org/ASM_B");   // copied back the normal way
$_bn = $_r['bundle'];
ok(!moop_restore($_bn, 'tester', $_cfg)['ok'], 'a full restore refuses when the directory is back (never merges into a copy)');
rmdir("$_O/Zz_org/ASM_B");
$_r = moop_restore($_bn, 'tester', $_cfg);
ok($_r['ok'] && is_file("$_O/Zz_org/ASM_B/GS3/protein.aa.fa") && is_file("$_J/tracks/Zz_org/ASM_B/bigwig/bw.json")
   && in_array('Register its assemblies again in Manage JBrowse to bring back the genome browser', $_r['done'], true),
   'assembly restore: data and track settings back, and it says to register again');

// Parent first: a gene set whose organism is retired too
$_g = moop_retire('gene_set', 'Zz_org', 'ASM_A', 'GS2', 'tester', $_cfg)['bundle'];
sleep(1);   // bundle names are per second
$_o = moop_retire('organism', 'Zz_org', '', '', 'tester', $_cfg)['bundle'];
$_pg = array_values(array_filter(moop_retired_list($_cfg), fn($x) => $x['bundle'] === $_g))[0] ?? [];
$_pr = moop_restore($_g, 'tester', $_cfg);
ok(!empty($_pg['parent_gone']) && !$_pr['ok'] && strpos((string)$_pr['error'], 'restore it first') !== false,
   'a gene set cannot be restored while its organism is retired, and the admin is told to restore that first');
ok(moop_restore($_o, 'tester', $_cfg)['ok'] && moop_restore($_g, 'tester', $_cfg)['ok'] && file_get_contents($_groups) === $_groups_before,
   'organism then gene set: both back, groups file byte-identical');

$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_T));

// ----------------------------------------------------------------------------
group('Housekeeping lock: a run that dies never blocks the next');
// 2026-10-30: a background run die()d part-way, left its PID in the lock file, and php-fpm never
// reaped it -- the zombie kept /proc/<pid> alive, so every later run (and the dashboard's
// Rebuild button) was refused as "already running". The lock is now a flock, which the kernel
// drops however the process ends. Here the holder is a separate process that exits WITHOUT
// releasing anything, as die() would.
require_once "$BASE/lib/housekeeping.php";
$_H = sys_get_temp_dir() . '/moop_hklock_' . getmypid();
mkdir("$_H/logs", 0777, true);
$_cfg = ConfigManager::getInstance();
$_rp  = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['site_path'] = $_H; $_rp->setValue($_cfg, $_c);
ok(!housekeeping_is_running(), 'no lock file: not running');
$_lf = escapeshellarg("$_H/logs/.housekeeping_lock");
$_holder = proc_open(['php', '-r', '$f = fopen(' . var_export("$_H/logs/.housekeeping_lock", true) . ', "c+"); flock($f, LOCK_EX); fwrite(STDOUT, "held\n"); fflush(STDOUT); fgets(STDIN); die(1);'],
                     [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $_pp);
fgets($_pp[1]);   // wait until the other process holds it
ok(housekeeping_is_running(), 'while another process holds the lock: running');
ok(housekeeping_lock_acquire() === null, 'a second run is refused while it is held');
fwrite($_pp[0], "go\n"); fclose($_pp[0]); fclose($_pp[1]); proc_close($_holder);   // it die()s holding the lock
ok(!housekeeping_is_running(), 'the holder died without releasing anything: no longer running');
$_lk = housekeeping_lock_acquire();
ok(is_resource($_lk) && trim(file_get_contents("$_H/logs/.housekeeping_lock")) === (string)getmypid(), 'the next run takes the lock');
flock($_lk, LOCK_UN); fclose($_lk);
file_put_contents("$_H/logs/.housekeeping_lock", '1');   // an old-style PID file naming a live process (init)
ok(!housekeeping_is_running(), 'a PID in the file means nothing without the flock (the zombie case)');
$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_H));

// ----------------------------------------------------------------------------
group('Housekeeping run record: a run that dies is named, never silent');
// 2026-10-30: a background run die()d in a task, left no trace (its output goes to /dev/null),
// and the card still said "Last run 12 min ago". Now every run keeps a record, a shutdown
// function writes where and why it died, and housekeeping_health() turns the card red. The runs
// here are real child processes: die() and SIGKILL end the process, which a test cannot do
// to itself.
$_H = sys_get_temp_dir() . '/moop_hkrun_' . getmypid();
mkdir("$_H/logs", 0777, true);
$_child = "$_H/child.php";
file_put_contents($_child, '<?php
require ' . var_export("$BASE/includes/config_init.php", true) . ';
require_once ' . var_export("$BASE/lib/housekeeping.php", true) . ';
$cfg = ConfigManager::getInstance(); $rp = new ReflectionProperty($cfg, "config"); $rp->setAccessible(true);
$c = $rp->getValue($cfg); $c["site_path"] = $argv[1]; $rp->setValue($cfg, $c);
$second = ["ok" => function () {}, "throw" => function () { throw new RuntimeException("no network"); },
           "die" => function () { die("Query failed: no such table: feature"); },
           "kill" => function () { exec("kill -9 " . getmypid()); }][$argv[2]];
housekeeping_run_tasks([], [["name" => "first_task", "fn" => function () { echo "stray output"; }], ["name" => "second_task", "fn" => $second]]);
');
$_cfg = ConfigManager::getInstance();
$_rp  = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['site_path'] = $_H; $_rp->setValue($_cfg, $_c);
$_runs = function () { return loadJsonFile(housekeeping_status_file(), [])['housekeeping_runs'] ?? []; };
$_go   = fn($mode) => exec('php ' . escapeshellarg($_child) . ' ' . escapeshellarg($_H) . ' ' . $mode . ' 2>&1');

$_go('die');
$_r = $_runs()[0] ?? [];
ok(($_r['outcome'] ?? '') === 'died' && ($_r['died_in'] ?? '') === 'second_task', 'a run that die()s is recorded as died, in the task it died in');
ok(strpos((string)($_r['message'] ?? ''), 'Query failed: no such table: feature') !== false, 'and with the message die() printed (the child\'s stdout is /dev/null)');
$_h = housekeeping_health($_runs(), housekeeping_is_running(), time());
ok($_h['tone'] === 'danger' && strpos(implode(' ', $_h['problems']), 'died during second_task: Query failed') !== false, 'health: red, naming the task and the error');
ok(!housekeeping_is_running(), 'and it is not "still running"');

$_go('ok');
$_r = $_runs()[0] ?? [];
ok(($_r['outcome'] ?? '') === 'ok' && $_r['finished_at'] >= $_r['started_at'] && count($_runs()) === 2, 'the next run goes ahead, finishes, and is recorded as well');
$_h = housekeeping_health($_runs(), false, time());
ok($_h['tone'] === '' && $_h['badge'][1] === 'success' && strpos($_h['headline'], '2 of 2 tasks OK') !== false, 'health: a full run finished since the death -> quiet again');

$_go('throw');
$_h = housekeeping_health($_runs(), false, time());
ok($_runs()[0]['outcome'] === 'tasks_failed' && $_h['tone'] === 'warn' && strpos(implode(' ', $_h['problems']), 'second_task failed: no network') !== false,
   'a task that throws: the run finishes, the card is amber and names it');

$_go('kill');
$_r = $_runs()[0] ?? [];
ok(($_r['outcome'] ?? '') === 'running' && ($_r['current'] ?? '') === 'second_task', 'SIGKILL: nothing can be written, the record still says running');
$_h = housekeeping_health($_runs(), housekeeping_is_running(), time());
ok($_h['tone'] === 'danger' && strpos(implode(' ', $_h['problems']), 'stopped without finishing during second_task') !== false,
   'health: "running" with no lock held is read as dead (killed, or out of memory)');

// Pure cases
$_now = 1800000000;
$_ok  = fn($start, $scope = 'all') => ['id' => "x$start", 'scope' => $scope, 'started_at' => $start, 'finished_at' => $start + 30, 'outcome' => 'ok', 'tasks' => [['name' => 'a', 'ok' => true, 'ms' => 1, 'error' => null]]];
ok(housekeeping_health([$_ok($_now - 3 * 3600)], false, $_now)['tone'] === 'danger', 'no full run finished for 3 h (hourly) -> red');
ok(housekeeping_health([$_ok($_now - 600, 'jbrowse_indexes'), $_ok($_now - 3 * 3600)], false, $_now)['tone'] === 'danger', 'a targeted run does not count as a full one');
ok(housekeeping_health([$_ok($_now - 1800)], false, $_now)['tone'] === '', 'a full run 30 min ago -> quiet');
ok(housekeeping_health([['id' => 'r', 'scope' => 'all', 'started_at' => $_now - 1200, 'outcome' => 'running', 'current' => 'permission_check'], $_ok($_now - 3000)], true, $_now)['tone'] === 'warn',
   'running for 20 minutes -> amber');
ok(housekeeping_health([['id' => 'r', 'scope' => 'all', 'started_at' => $_now - 60, 'outcome' => 'running'], $_ok($_now - 3000)], true, $_now)['tone'] === '', 'running for a minute -> quiet');
ok(housekeeping_health([], false, $_now)['tone'] === '', 'no record at all (a fresh install, before its first run) -> no false alarm');
// 2026-11-03: the banner went red every morning -- housekeeping only runs while admins visit,
// so an idle night read as "not finishing". Staleness now counts from the last REQUEST.
ok(housekeeping_health([$_ok($_now - 18 * 3600)], false, $_now, $_now - 18 * 3600)['tone'] === '', 'idle 18 h, nothing requested since the last run -> quiet');
ok(housekeeping_health([$_ok($_now - 18 * 3600)], false, $_now, $_now - 5)['tone'] === '', 'a run requested 5 s ago (this page load) -> quiet, not "18 hr" red');
$_h = housekeeping_health([$_ok($_now - 18 * 3600)], false, $_now, $_now - 1800);
ok($_h['tone'] === 'danger' && strpos(implode(' ', $_h['problems']), 'started 30 min ago and none has finished') !== false, 'requested 30 min ago, nothing finished -> red');
ok(housekeeping_health([], false, $_now, $_now - 1800)['tone'] === '', 'requested but no record at all -> fresh-install rule still applies');
ok(housekeeping_health([$_ok($_now - 1800)], false, $_now, $_now - 1800 - 1)['tone'] === '', 'requested, then finished -> quiet');

$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_H));

// ----------------------------------------------------------------------------
group('Content pages: Markdown pages stored as site data (cuttingclass step 2)');
require_once "$BASE/lib/content_pages.php";
$_cp = sys_get_temp_dir() . '/moop_pages_' . getmypid();
mkdir($_cp, 0777, true);
$_cpcfg = ConfigManager::getInstance();
$_cprp  = new ReflectionProperty($_cpcfg, 'config'); $_cprp->setAccessible(true);
$_cpsaved = $_cprp->getValue($_cpcfg);
$_cpc = $_cpsaved; $_cpc['metadata_path'] = $_cp; $_cprp->setValue($_cpcfg, $_cpc);

ok(moop_page_list() === [] && moop_page_get('about') === null, 'no pages directory: no pages, no error (a site that never made one)');
ok(moop_page_slug_ok('about-simrbase') && !moop_page_slug_ok('../users') && !moop_page_slug_ok('About') && !moop_page_slug_ok('')
   && !moop_page_slug_ok('-x') && !moop_page_slug_ok(str_repeat('a', 61)) && moop_page_get('../../etc/passwd') === null,
   'an address is lower-case letters, digits and hyphens only; a path is never one');
ok(moop_page_slugify('About SIMRbase!  Protocols') === 'about-simrbase-protocols', 'an address is suggested from the title');
ok(!moop_page_save(['slug' => 'x', 'title' => ['en' => ' ']])['ok'], 'a page needs an English title');
$_cpr = moop_page_save(['slug' => 'protocols', 'title' => ['en' => 'Protocols', 'es' => 'Protocolos'],
                         'body' => ['en' => "# Cutting\n**Step 1**", 'es' => 'Paso 1 — corte']]);
$_cpp = moop_page_get('protocols');
ok($_cpr['ok'] && $_cpp['title']['es'] === 'Protocolos' && $_cpp['body']['es'] === 'Paso 1 — corte' && $_cpp['updated_at'] !== '',
   'a saved page loads back, both languages, with when it was saved');
ok(substr(sprintf('%o', fileperms("$_cp/pages/protocols.json")), -3) === '664' && !glob("$_cp/pages/.*.tmp"),
   'written as 664 (the web group can rewrite it), no temp file left behind');
ok(array_keys(moop_page_list()) === ['protocols'], 'the list shows it');
$_cph = moop_markdown("<script>alert(1)</script>\n[x](javascript:alert(2))\n\n<img src=x onerror=alert(3)>\n\n| a | b |\n|---|---|\n| 1 | 2 |");
ok(strpos($_cph, '<script') === false && strpos($_cph, 'javascript:') === false && strpos($_cph, '<img src=x') === false,
   'Markdown safe mode: typed HTML is shown as text and javascript: links are neutralised -- no page can carry a script');
ok(strpos(moop_markdown("# T\n**b**"), '<h1>T</h1>') !== false && strpos($_cph, '<table class="table table-sm table-bordered">') !== false,
   'ordinary Markdown renders; tables get the site table style');
// HTML pages (Sofia, 2026-11-03: "a box to paste or write some html in"): cleaned by HTML Purifier.
ok(moop_page_get('protocols')['format'] === 'markdown', 'a page is Markdown unless it says otherwise');
$_card = '<div class="row g-3"><div class="col-md-4"><div class="card h-100" style="color:red"><div class="card-body">'
       . '<h5 class="card-title">Maintenance</h5><a class="btn btn-primary" href="/moop/page.php?p=x">Read</a></div></div></div></div>';
$_kept = moop_page_render($_card, 'html');
ok(strpos($_kept, 'class="card h-100"') !== false && strpos($_kept, 'class="col-md-4"') !== false
   && strpos($_kept, 'href="/moop/page.php?p=x"') !== false && strpos($_kept, 'style="color:') !== false,
   'HTML: cards, grid classes, links and style survive the cleaning');
$_rm = null;
$_bad = moop_page_render('<div onclick="x()"><script>alert(1)</script><iframe src="https://e.x"></iframe><form><input></form>'
       . '<a href="javascript:alert(2)">a</a><img src="/i.png" onerror="y()"><style>body{display:none}</style></div>', 'html', $_rm);
ok(!preg_match('/<script|onclick|onerror|javascript:|<iframe|<form|<input|<style/i', $_bad),
   'HTML: script, on*= handlers, javascript: links, iframe, form and style are removed');
$_yt = '<div class="ratio ratio-16x9"><iframe src="https://www.youtube-nocookie.com/embed/Bw1U7_Tk0H0" title="HHMI" allowfullscreen></iframe></div>';
// {admin_email} in a page = the site's contact address (Site Configuration), never a typed copy.
$_aecfg = ConfigManager::getInstance(); $_aerp = new ReflectionProperty($_aecfg, 'config'); $_aerp->setAccessible(true);
$_aesaved = $_aerp->getValue($_aecfg);
$_aeset = function ($v) use ($_aecfg, $_aerp, $_aesaved) { $c = $_aesaved; $c['admin_email'] = $v; $_aerp->setValue($_aecfg, $c); };
$_aeset('help@example.org');
ok(strpos(moop_page_render('[Email us](mailto:{admin_email})', 'markdown'), 'href="mailto:help@example.org"') !== false,
   'a page: {admin_email} becomes the site\'s contact address');
$_aeset('x" onmouseover="alert(1)');
ok(strpos(moop_page_render('[Email us](mailto:{admin_email})', 'markdown'), 'onmouseover') === false,
   'a page: an address that is not a valid email is never put in');
$_aerp->setValue($_aecfg, $_aesaved);
ok(strpos(moop_page_render($_yt, 'html'), '<iframe src="https://www.youtube-nocookie.com/embed/Bw1U7_Tk0H0" title="HHMI" allowfullscreen') !== false,
   'HTML: a YouTube video from youtube-nocookie.com/embed/ is kept, with its title and full-screen button');
foreach (['https://www.youtube.com/embed/Bw1U7_Tk0H0', 'https://www.youtube-nocookie.com.evil.example/embed/Bw1U7_Tk0H0',
          'https://evil.example/?u=https://www.youtube-nocookie.com/embed/Bw1U7_Tk0H0', 'javascript:alert(1)',
          'https://www.youtube-nocookie.com/embed/../../evil'] as $_src) {
    ok(stripos(moop_page_render('<iframe src="' . $_src . '"></iframe>', 'html'), '<iframe') === false,
       "HTML: an iframe from anywhere else is removed entirely ($_src)");
}
ok(strpos(moop_page_render('<iframe src="https://www.youtube-nocookie.com/embed/Bw1U7_Tk0H0" onload="x()" srcdoc="<b>"></iframe>', 'html'), 'onload') === false,
   'HTML: the allowed video keeps no handler or srcdoc');
ok(count($_rm) >= 5 && (bool) array_filter($_rm, fn($m) => strpos($m, '<script>') !== false),
   'HTML: the preview is told what was removed, naming the tag');
ok(strpos(moop_page_render('<b>x</b>', 'markdown'), '&lt;b&gt;') !== false, 'Markdown pages still show typed HTML as text');
// Collapsible sections (cuttingclass FAQ and protocols, 2026-11-05): kept, and still cleaned inside.
$_det = moop_page_render('<details class="card" open><summary class="h5">Q <em>x</em></summary><p>A</p></details>', 'html', $_rm);
ok(strpos($_det, '<details class="card" open="open"><summary class="h5">Q <em>x</em></summary>') !== false && $_rm === [],
   'HTML pages keep <details>/<summary>, their class and the open flag');
$_det = moop_page_render('<details><summary onclick="x()">Q</summary><script>alert(1)</script><p>A</p></details>', 'html');
ok(strpos($_det, 'onclick') === false && strpos($_det, '<script') === false && strpos($_det, '<summary>Q</summary>') !== false,
   'inside <details>, scripts and on*= handlers are still removed');
moop_page_save(['slug' => 'protocols', 'format' => 'html', 'title' => ['en' => 'Protocols'], 'body' => ['en' => $_card]]);
ok(moop_page_get('protocols')['format'] === 'html', 'the format is saved with the page');
ok(moop_page_delete('protocols')['ok'] && moop_page_get('protocols') === null && !moop_page_delete('protocols')['ok'],
   'a page can be deleted, and deleting it again says there is no such page');

// The main menu (cuttingclass step 3): one definition, edited from Manage Menu and from a
// page's "Show in menu". Runs inside the temp metadata_path above, so page links resolve.
require_once "$BASE/lib/main_menu.php";
moop_page_save(['slug' => 'rnai', 'title' => ['en' => 'RNAi', 'es' => 'ARNi'], 'body' => ['en' => 'x']]);
$_mm = function (array $menu) use ($_cpcfg, $_cprp) {
    $c = $_cprp->getValue($_cpcfg); $c['main_menu'] = $menu; $_cprp->setValue($_cpcfg, $c);
    return array_map(fn($i) => $i['type'] === 'tools' ? 'TOOLS' : ($i['type'] === 'link' ? $i['label'] . '>' . $i['href']
        : $i['label'] . '[' . implode(',', array_map(fn($c) => $c['type'] === 'divider' ? '|' : $c['label'], $i['items'])) . ']'),
        $_cpcfg->getMainMenu());
};
$_site = moop_url_base($_cpcfg);   // the site's own link prefix, not '/' + folder (they differ at a domain's root)
ok($_mm([]) === ['TOOLS', "About>$_site/about.php", "Help>$_site/help.php"], 'no saved menu: Tools, About, Help -- the bar it replaced');
$_dd = ['type' => 'dropdown', 'key' => 'protocols', 'label' => ['en' => 'Protocols', 'es' => 'Protocolos'], 'items' => [
         ['type' => 'divider'], ['type' => 'link', 'label' => ['en' => 'RNAi'], 'to' => ['page' => 'rnai']], ['type' => 'divider'], ['type' => 'divider'],
         ['type' => 'link', 'label' => ['en' => 'Gone'], 'to' => ['page' => 'no-such-page']], ['type' => 'divider']]];
ok($_mm([$_dd, ['type' => 'dropdown', 'key' => 'empty', 'label' => ['en' => 'Empty'], 'items' => []]]) === ['Protocols[RNAi]'],
   'a drop-down: a deleted page and stray dividers drop out; an empty drop-down is not shown');
ok($_mm([['type' => 'link', 'label' => ['en' => 'Search & browse'], 'to' => ['builtin' => 'browse']]]) === ["Search & browse>$_site/browse.php"]
   && ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'x'], 'to' => ['builtin' => 'browse']]]) === null,
   "MOOP's own home has a permanent menu target, browse.php (reachable when a page is the home)");
ok(ConfigManager::mainMenuProblem([['type' => 'link', 'label' => ['en' => 'x'], 'to' => ['url' => '/moop/tools/blast.php']],
                                   ['type' => 'link', 'label' => ['en' => 'y'], 'to' => ['url' => 'https://planosphere.stowers.org/']]]) === null,
   'a site address (/moop/...) and an https:// address are accepted (the pattern for the first did not compile until 2026-11-03)');
ok(ConfigManager::mainMenuProblem([$_dd]) === null && ConfigManager::mainMenuProblem(ConfigManager::defaultMainMenu()) === null,
   'a valid menu and the default pass the check');
foreach ([[['type' => 'link', 'label' => ['en' => 'x'], 'to' => ['url' => 'javascript:alert(1)']]],
          [['type' => 'link', 'label' => ['en' => 'x'], 'to' => ['url' => '//evil.example']]],
          [['type' => 'link', 'label' => ['en' => ''], 'to' => ['builtin' => 'about']]],
          [['type' => 'tools'], ['type' => 'tools']],
          [$_dd, $_dd],
          [['type' => 'link', 'label' => ['en' => 'x'], 'to' => ['page' => '../users']]],
          'not a list'] as $_bad) {
    ok(ConfigManager::mainMenuProblem($_bad) !== null, 'menu refused: ' . json_encode($_bad));
}
$_m0 = [['type' => 'tools'], $_dd];
$_m1 = moop_menu_set_page($_m0, 'faq', 'top', ['en' => 'FAQ', 'es' => '']);
ok(moop_menu_page_place($_m1, 'faq') === 'top' && end($_m1)['label'] === ['en' => 'FAQ'], 'a page placed on the bar goes to its end, with its title as label');
$_m2 = moop_menu_set_page($_m1, 'faq', 'dd:protocols', ['en' => 'FAQ']);
ok(moop_menu_page_place($_m2, 'faq') === 'dd:protocols' && count($_m2) === 2, 'moved under a drop-down: it leaves the bar (one place, never two)');
$_m3 = moop_menu_set_page($_m2, 'rnai', 'dd:protocols', ['en' => 'RNA interference']);
$_items = array_values(array_filter($_m3[1]['items'], fn($c) => ($c['type'] ?? '') === 'link'));
ok($_items[0]['to']['page'] === 'rnai' && $_items[0]['label'] === ['en' => 'RNA interference'],
   'saved again in the same place: it keeps its position, its label follows the title');
ok(moop_menu_page_place(moop_menu_set_page($_m3, 'faq', 'none', []), 'faq') === 'none'
   && moop_menu_page_place(moop_menu_without_page($_m3, 'rnai'), 'rnai') === 'none', '"Not in a menu", and deleting a page, take it out');
$_c = $_cprp->getValue($_cpcfg); unset($_c['main_menu']); $_cprp->setValue($_cpcfg, $_c);

// Languages (cuttingclass): English first and always; a language is RETIRED, never deleted, and
// what was written in it survives saves made while it is retired (the retired-organism rule).
$_lang = function (array $active, array $retired = []) use ($_cpcfg, $_cprp) {
    $c = $_cprp->getValue($_cpcfg); $c['languages'] = $active; $c['languages_retired'] = $retired; $_cprp->setValue($_cpcfg, $c);
};
$_lang([]);
ok($_cpcfg->languageCodes() === ['en'], 'no languages saved: English only (simrbase, unchanged)');
$_lang([['code' => 'es', 'name' => 'Español'], ['code' => 'en', 'name' => 'English']]);
ok($_cpcfg->languageCodes() === ['en', 'es'], 'English is always first, whatever the saved order');
ok(ConfigManager::languagesProblem([['code' => 'en', 'name' => 'English'], ['code' => 'pt-br', 'name' => 'Português']], []) === null,
   'a language with a region code is fine');
foreach ([[[['code' => 'es', 'name' => 'Español']], []],
          [[['code' => 'en', 'name' => 'English']], [['code' => 'en', 'name' => 'English']]],
          [[['code' => 'en', 'name' => 'English'], ['code' => 'es', 'name' => 'Español']], [['code' => 'es', 'name' => 'Español']]],
          [[['code' => 'en', 'name' => 'English'], ['code' => 'Spanish', 'name' => 'x']], []],
          [[['code' => 'en', 'name' => 'English'], ['code' => 'fr', 'name' => '']], []]] as $_bad) {
    ok(ConfigManager::languagesProblem($_bad[0], $_bad[1]) !== null, 'languages refused: ' . json_encode($_bad));
}
moop_page_save(['slug' => 'about', 'title' => ['en' => 'About', 'es' => 'Acerca de'], 'body' => ['en' => 'Hi', 'es' => 'Hola']]);
$_lang([['code' => 'en', 'name' => 'English']], [['code' => 'es', 'name' => 'Español', 'retired_at' => 'x']]);
ok(moop_page_langs() === ['en'] && moop_page_get('about')['body']['es'] === 'Hola',
   'Spanish retired: the editor offers English only, and the Spanish text is still stored');
moop_page_save(['slug' => 'about', 'title' => ['en' => 'About us'], 'body' => ['en' => 'Hello']]);   // an English-only save
$_about = moop_page_get('about');
ok($_about['body']['en'] === 'Hello' && $_about['body']['es'] === 'Hola' && $_about['title']['es'] === 'Acerca de',
   'a page saved while Spanish is retired keeps its Spanish text (not thrown away)');
$_lang([['code' => 'en', 'name' => 'English'], ['code' => 'es', 'name' => 'Español']]);
ok(moop_page_langs() === ['en', 'es'] && moop_page_get('about')['body']['es'] === 'Hola', 'restored: the Spanish is back, as it was');
$_lang([['code' => 'en', 'name' => 'English'], ['code' => 'es', 'name' => 'Español']]);
moop_page_save(['slug' => 'about', 'title' => ['en' => 'About us', 'es' => 'Acerca de'], 'body' => ['en' => 'Hello', 'es' => '']]);
ok(moop_page_get('about')['body']['es'] === '', 'an ACTIVE language emptied in the editor is emptied (only retired text is carried over)');
// The page's MENU label must survive the same way: Manage Pages builds it from the stored page.
$_lang([['code' => 'en', 'name' => 'English']], [['code' => 'es', 'name' => 'Español']]);
moop_page_save(['slug' => 'about', 'title' => ['en' => 'About'], 'body' => ['en' => 'x']]);   // English-only save while retired
$_mlab = moop_menu_set_page([['type' => 'link', 'label' => ['en' => 'About us', 'es' => 'Acerca de'], 'to' => ['page' => 'about']]],
                            'about', 'top', moop_page_get('about')['title']);
ok(($_mlab[0]['label'] ?? []) === ['en' => 'About', 'es' => 'Acerca de'], 'and its menu label keeps the retired Spanish title too');
// A label changed on Manage Menu survives a page save; one still equal to the old title follows the new title.
$_mhand = [['type' => 'link', 'label' => ['en' => '  - Crash Course', 'es' => 'Curso'], 'to' => ['page' => 'cc']]];
ok((moop_menu_set_page($_mhand, 'cc', 'top', ['en' => 'Crash Course 2', 'es' => 'Curso 2'], ['en' => 'Crash Course', 'es' => 'Curso'])[0]['label'] ?? [])
       === ['en' => '  - Crash Course', 'es' => 'Curso 2'],
   'page save: a hand-written menu label is kept; one equal to the old title follows the new title');
$_c = $_cprp->getValue($_cpcfg); unset($_c['languages'], $_c['languages_retired']); $_cprp->setValue($_cpcfg, $_c);

// The visitor's language from their browser (cuttingclass step 5). Pure: header + the site's codes.
ok(moop_lang_negotiate('es-MX,es;q=0.9,en;q=0.8', ['en', 'es']) === 'es', 'browser language: es-MX picks Spanish');
ok(moop_lang_negotiate('fr-FR,fr;q=0.9,en;q=0.5', ['en', 'es']) === 'en', 'a language the site lacks is skipped for the next one it has');
ok(moop_lang_negotiate('de,fr', ['en', 'es']) === '', 'nothing the site has: no match (English is the caller\'s fallback)');
ok(moop_lang_negotiate('en;q=0.4,es;q=0.9', ['en', 'es']) === 'es' && moop_lang_negotiate('es,en', ['en', 'es']) === 'es',
   'highest weight wins; on a tie, the browser\'s first choice');
ok(moop_lang_negotiate('pt-BR,pt;q=0.8', ['en', 'pt-br']) === 'pt-br', 'a region code matches exactly');
ok(moop_lang_negotiate('', ['en', 'es']) === '' && moop_lang_negotiate('es', ['en']) === '', 'no header, or a one-language site: no match');
ok(moop_current_lang() === 'en', 'from the command line (and on a one-language site) the language is English');

// Home page choice (cuttingclass step 3): MOOP's home unless a site chooses otherwise.
$_home = function ($h) use ($_cpcfg, $_cprp) { $c = $_cprp->getValue($_cpcfg); $c['home'] = $h; $_cprp->setValue($_cpcfg, $c); return $_cpcfg->homeSetting(); };
ok($_home([]) === ['mode' => 'builtin', 'page' => ''] && $_home(['mode' => 'nonsense', 'page' => 'x'])['mode'] === 'builtin',
   "home: no setting (or a broken one) = MOOP's own home");
ok($_home(['mode' => 'intro', 'page' => 'about']) === ['mode' => 'intro', 'page' => 'about'], 'home: a page above MOOP\'s home');
$_c = $_cprp->getValue($_cpcfg); unset($_c['home']); $_cprp->setValue($_cpcfg, $_c);

// Who may see a page (docs/security/DATA_ACCESS_RULES.md, "Content pages", lib/access_rules.php). Private reads exactly
// like missing (null -> page.php's 404), and every visitor-facing reader goes through the same check.
$_apsess = $_SESSION ?? [];
$_as = function (string $level, array $access = [], string $user = '') { $_SESSION = ['access_level' => $level, 'access' => $access, 'username' => $user ?: strtolower($level)]; };
$_as('PUBLIC');
ok(moop_page_for_visitor('rnai') !== null && moop_page_rule('rnai') === ['visible_to' => 'everyone'] && !is_file(moop_access_rules_file()),
   'pages: no rule stored = everyone (a site that never restricts anything has no access_rules.json)');
ok(moop_page_rule_set('rnai', ['visible_to' => 'admins'])['ok'], 'pages: a rule is saved');
ok(moop_page_for_visitor('rnai') === null && moop_page_for_visitor('rnai') === moop_page_for_visitor('no-such-page'),
   'pages: admins-only, seen by the public -> the same null as a page that does not exist (one 404)');
$_as('ADMIN'); ok(moop_page_for_visitor('rnai') !== null, 'pages: an admin sees an admins-only page');
moop_page_rule_set('rnai', ['visible_to' => 'logged_in']);
$_as('PUBLIC');        $_v1 = moop_page_for_visitor('rnai') === null;
$_as('COLLABORATOR');  $_v2 = moop_page_for_visitor('rnai') !== null;
$_as('IP_IN_RANGE');   $_v3 = moop_page_for_visitor('rnai') !== null;
ok($_v1 && $_v2 && $_v3, 'pages: "logged in" -- hidden from the public, shown to collaborators and the internal network');
moop_page_rule_set('rnai', ['visible_to' => 'internal']);
$_as('COLLABORATOR');  $_v1 = moop_page_for_visitor('rnai') === null;
$_as('IP_IN_RANGE');   $_v2 = moop_page_for_visitor('rnai') !== null;
ok($_v1 && $_v2, 'pages: "internal" -- not outside collaborators, yes the internal network');
// "Same as a data set": follows that gene set (groups file + the collaborator's own list).
@mkdir("$_cp/orgs/Org/asm/gs", 0777, true);
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['Lab']]]));
$_c = $_cprp->getValue($_cpcfg); $_c['organism_data'] = "$_cp/orgs"; $_cprp->setValue($_cpcfg, $_c);
moop_page_rule_set('rnai', ['visible_to' => 'dataset', 'organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs']);
$_as('PUBLIC');                                          $_v1 = moop_page_for_visitor('rnai') === null;
$_as('COLLABORATOR', ['Org' => ['asm' => ['gs']]], 'u1'); $_v2 = moop_page_for_visitor('rnai') !== null;
$_as('COLLABORATOR', ['Other' => ['x' => ['y']]], 'u2');  $_v3 = moop_page_for_visitor('rnai') === null;
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['PUBLIC']]]));
$_as('PUBLIC', [], 'anon2');                             $_v4 = moop_page_for_visitor('rnai') !== null;
ok($_v1 && $_v2 && $_v3 && $_v4, 'pages: "same as data set" -- private while the gene set is, for whoever has it; public once it is');
// Every visitor-facing reader: {include:}, the menu, the ontology term page's written page.
moop_page_rule_set('rnai', ['visible_to' => 'admins']);
$_as('PUBLIC', [], 'anon3');
ok(moop_page_includes_expand('<p>{include:rnai}</p>') === '', 'pages: {include:} of a page the viewer may not see shows nothing');
ok($_mm([['type' => 'link', 'label' => ['en' => 'RNAi'], 'to' => ['page' => 'rnai']], ['type' => 'tools']]) === ['TOOLS'],
   'pages: the menu leaves out a page the viewer may not see');
require_once "$BASE/lib/ontology_browser.php";
ok(moop_ob_written_page(['label' => 'RNAi', 'synonyms' => []]) === null, 'pages: an ontology term page does not show a private written page');
$_as('ADMIN');
ok(str_contains(moop_page_includes_expand('<p>{include:rnai}</p>'), 'x') && count($_mm([['type' => 'link', 'label' => ['en' => 'RNAi'], 'to' => ['page' => 'rnai']]])) === 1
   && moop_ob_written_page(['label' => 'RNAi', 'synonyms' => []]) !== null, 'pages: ...and all three show it to an admin');
// Fail closed, and no silent loss.
$_as('PUBLIC', [], 'anon4');
ok(!moop_page_rule_set('rnai', ['visible_to' => 'nobody'])['ok'] && !moop_page_rule_set('rnai', ['visible_to' => 'dataset', 'organism' => '../x', 'assembly' => 'a'])['ok'],
   'pages: an unknown setting or a bad data set is refused, not saved');
ok(moop_access_rule_normalise(['visible_to' => 'nobody']) === ['visible_to' => 'admins'], 'pages: an unknown stored setting reads as admins only');
file_put_contents(moop_access_rules_file(), '{not json');
ok(moop_page_for_visitor('about') === null && !moop_page_rule_set('about', ['visible_to' => 'admins'])['ok'] && file_get_contents(moop_access_rules_file()) === '{not json',
   'pages: an unreadable access_rules.json hides every page from the public (fail closed) and is never overwritten');
unlink(moop_access_rules_file());
moop_page_rule_set('about', ['visible_to' => 'admins']);
moop_page_delete('about');
ok(!isset(moop_access_rules()['pages']['about']), 'pages: deleting a page removes its rule, so a new page at that address starts public');
// Manage Pages' dialog (step 3): posted fields -> a rule; plain words; the data-set list.
ok(moop_access_rule_from_post(['visible_to' => 'dataset', 'dataset' => 'Org|asm|gs']) === ['visible_to' => 'dataset', 'organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs']
   && moop_access_rule_from_post(['visible_to' => 'dataset', 'dataset' => 'Org|asm|'])['gene_set'] === ''
   && moop_access_rule_from_post(['visible_to' => 'admins', 'dataset' => 'Org|asm|gs']) === ['visible_to' => 'admins'],
   'dialog: the data set is read only for "same as data set"; a whole assembly has no gene set');
ok(!moop_page_rule_set('rnai', moop_access_rule_from_post(['visible_to' => 'dataset', 'dataset' => '']))['ok'],
   'dialog: "same as data set" with none chosen is refused, not saved as something else');
ok(moop_access_rule_label(['visible_to' => 'dataset', 'organism' => 'Org', 'assembly' => 'asm', 'gene_set' => '']) === 'Same as data set: Org / asm'
   && moop_access_rule_label(['visible_to' => 'internal']) === 'Internal network + admins', 'dialog: rules in plain words');
ok(array_column(moop_access_dataset_choices(), 'value') === ['Org|asm|', 'Org|asm|gs'], 'dialog: data sets from the groups file, each assembly also on its own');
moop_page_rule_set('rnai', ['visible_to' => 'dataset', 'organism' => 'Org', 'assembly' => 'asm', 'gene_set' => '']);
$_as('PUBLIC', [], 'anon5'); $_v1 = moop_page_for_visitor('rnai') !== null;   // the groups file made asm/gs PUBLIC above
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['Lab']]]));
$_as('PUBLIC', [], 'anon6'); $_v2 = moop_page_for_visitor('rnai') === null;
ok($_v1 && $_v2, 'pages: "same as a whole assembly" follows that assembly');

// Analyses (step 4): a rule in access_rules.json "analyses", keyed kind:name, can only NARROW the data set.
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['PUBLIC']]]));
$_ak = 'images:Org/davies';
$_as('PUBLIC', [], 'an1');
ok(moop_dataset_visible('Org', 'asm', 'gs', $_ak) && moop_analysis_rule($_ak) === ['visible_to' => 'dataset', 'set_here' => false],
   'analyses: no rule = same as its data set (a public gene set shows its images to everyone)');
ok(moop_analysis_rule_set($_ak, ['visible_to' => 'internal'])['ok'], 'analyses: a rule is saved');
$_as('PUBLIC', [], 'an2');                                $_v1 = !moop_dataset_visible('Org', 'asm', 'gs', $_ak) && moop_dataset_visible('Org', 'asm', 'gs');
$_as('COLLABORATOR', ['Org' => ['asm' => ['gs']]], 'an3'); $_v2 = !moop_dataset_visible('Org', 'asm', 'gs', $_ak);
$_as('IP_IN_RANGE', [], 'an4');                           $_v3 = moop_dataset_visible('Org', 'asm', 'gs', $_ak);
$_as('ADMIN', [], 'an5');                                 $_v4 = moop_dataset_visible('Org', 'asm', 'gs', $_ak);
ok($_v1 && $_v2 && $_v3 && $_v4, 'analyses: "internal" hides the analysis (not its gene set) from the public and collaborators; internal network and admins see it');
// Narrowest wins: a private gene set stays private whatever the analysis says.
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['Lab']]]));
moop_analysis_rule_set($_ak, ['visible_to' => 'logged_in']);
$_as('COLLABORATOR', ['Other' => ['x' => ['y']]], 'an6'); $_v1 = !moop_dataset_visible('Org', 'asm', 'gs', $_ak);
$_as('COLLABORATOR', ['Org' => ['asm' => ['gs']]], 'an7'); $_v2 = moop_dataset_visible('Org', 'asm', 'gs', $_ak);
ok($_v1 && $_v2, 'analyses: narrowest wins -- "logged in" on a private gene set is still only those with the gene set');
ok(!moop_analysis_rule_set($_ak, ['visible_to' => 'everyone'])['ok'] && moop_analysis_rule($_ak)['visible_to'] === 'logged_in',
   'analyses: "everyone" is refused (an analysis can never be opened wider than its data set)');
file_put_contents(moop_access_rules_file(), json_encode(['analyses' => [$_ak => ['visible_to' => 'everyone']]]));
ok(moop_analysis_rule($_ak)['visible_to'] === 'admins', 'analyses: a stored "everyone" (or anything unknown) reads as admins only');
unlink(moop_access_rules_file());
$_as('IP_IN_RANGE', [], 'an9');
ok(!moop_dataset_visible('Org', 'asm', 'gs', 'images:../x') && !moop_dataset_visible('Org', 'asm', 'gs', 'nosuchkind:x')
   && !moop_dataset_visible('Org', 'asm', 'gs', 'expression:Org/asm') && !moop_analysis_rule_set('images:a/../b', ['visible_to' => 'admins'])['ok'],
   'analyses: a malformed key (traversal, unknown kind, wrong number of parts) fails closed and is never saved');
// Expression: the bundle's access_level is the default; a rule replaces it; a rule equal to the default is not stored.
@mkdir("$_cp/orgs/Org/asm/gs/expression/exp1", 0777, true);
file_put_contents("$_cp/orgs/Org/asm/gs/expression/exp1/experiment.json", '{"label":"E","access_level":"COLLABORATOR"}');
$_ek = 'expression:Org/asm/gs/exp1';
ok(moop_analysis_default($_ek) === 'logged_in' && moop_analysis_default('expression:Org/asm/gs/none') === 'admins' && moop_analysis_default('clade:x') === 'dataset',
   'analyses: expression\'s default is its bundle access_level (missing = admins); other kinds default to their data set');
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['PUBLIC']]]));
$_as('PUBLIC', [], 'an10'); $_v1 = !moop_dataset_visible('Org', 'asm', 'gs', $_ek);
moop_analysis_rule_set($_ek, ['visible_to' => 'dataset']);
$_as('PUBLIC', [], 'an11'); $_v2 = moop_dataset_visible('Org', 'asm', 'gs', $_ek);
moop_analysis_rule_set($_ek, ['visible_to' => 'logged_in']);
ok($_v1 && $_v2 && !isset(moop_access_rules()['analyses'][$_ek]), 'analyses: an admin can open a bundle\'s COLLABORATOR experiment to its gene set\'s readers; setting it back to the bundle\'s own level stores nothing');
file_put_contents(moop_access_rules_file(), '{broken');
$_as('IP_IN_RANGE', [], 'an12');
ok(!moop_dataset_visible('Org', 'asm', 'gs', 'clade:x') && moop_dataset_visible('Org', 'asm', 'gs'),
   'analyses: an unreadable access_rules.json makes every analysis admins-only (fail closed); data sets are unaffected');
unlink(moop_access_rules_file());

// Spatial atlas (lib/spatial_atlas.php, docs/plans/SPATIAL_ATLAS_PLAN.md): values rounded per gene and decoded back;
// the build checks a bundle and lists what it cannot use; access is kind 'atlas' and fails closed.
echo "\nSpatial atlas (lib/spatial_atlas.php)\n";
require_once "$BASE/lib/spatial_atlas.php";
$_sv = [0.0, 1e-6, 2.5e-5, 6.3e-5, 3.1e-5, 1.91e-9];
$_span = max($_sv) - min($_sv);
$_err = function (array $a, array $b) { $m = 0; foreach ($a as $i => $v) $m = max($m, abs($v - $b[$i])); return $m; };
[$_lo, $_hi, $_blob] = moop_atlas_encode($_sv, 'uint8');
ok($_lo == min($_sv) && $_hi == max($_sv) && strlen($_blob) === count($_sv)
   && $_err($_sv, moop_atlas_decode($_blob, $_lo, $_hi, 'uint8')) <= $_span / 510 + 1e-18,
   'atlas: uint8 keeps each gene\'s own min/max and decodes within half a step (1/510 of its range)');
[$_lo, $_hi, $_blob] = moop_atlas_encode($_sv, 'uint16');
ok(strlen($_blob) === 2 * count($_sv) && $_err($_sv, moop_atlas_decode($_blob, $_lo, $_hi, 'uint16')) <= $_span / 131070 + 1e-18,
   'atlas: uint16 is 2 bytes a value and 256x finer');
[$_lo, $_hi, $_blob] = moop_atlas_encode($_sv, 'float32');
ok($_err($_sv, moop_atlas_decode($_blob, $_lo, $_hi, 'float32')) <= 1e-12, 'atlas: float32 stores the numbers themselves');
[$_lo, $_hi, $_blob] = moop_atlas_encode([4.0, 4.0, 4.0], 'uint8');
ok($_lo == 4.0 && $_hi == 4.0 && $_blob === "\0\0\0" && moop_atlas_decode($_blob, $_lo, $_hi, 'uint8') === [4.0, 4.0, 4.0],
   'atlas: a gene whose values are all equal stores min = max and zero codes, and decodes back flat');

// A tiny bundle: 4 vertices, a quad (fanned to 2 triangles) + a triangle in "a//c" form.
$_bd = "$_cp/orgs/Org/asm/gs/spatial_atlas/source/tiny";
@mkdir("$_bd/assets", 0777, true);
$_mf = function (array $extra = []) use ($_bd) {
    file_put_contents("$_bd/atlas.json", json_encode($extra + ['name' => 'tiny', 'title' => 'Tiny', 'organism' => 'Org', 'assembly' => 'asm',
        'gene_set' => 'gs', 'citation' => 'Someone 2023', 'axis_map' => ['z', 'x', 'y'], 'image_analysis' => 'tiny_insitu']));
};
$_mf();
file_put_contents("$_bd/mesh.obj", "# x\nv 0 0 0\nv 1 0 0\nv 1 1 0\nv 0 1 1\nvn 0 0 1\nf 1/1/1 2/2/1 3/3/1 4/4/1\nf 1//1 3//1 4//1\n");
file_put_contents("$_bd/overlay.obj", "v 0.5 0.5 0.5\n");
file_put_contents("$_bd/values.tsv", "gene_id\tvalues\ng1\t0,1,2,3\ng2\t0,1,2\ng3\t0,1,x,3\ngX\t1,1,1,1\n");
file_put_contents("$_bd/genes.tsv", "gene_id\tname\ng1\tAlpha\ng5\t\n");
file_put_contents("$_bd/correlated.tsv", "gene_id\tother_id\tr\ng1\tg5\t0.9\ng1\tg2\t0.5\n");
file_put_contents("$_bd/regions.tsv", "vertex\tregion\n1\t1_5\n4\t2_1\n9\tbad\n");
$_im = imagecreatetruecolor(2, 2); imagepng($_im, "$_bd/assets/figure.png"); imagedestroy($_im);
file_put_contents("$_bd/assets/notes.txt", 'x');
$_known = ['g1' => true, 'g2' => true, 'g3' => true, 'g5' => true];
$_ab = moop_atlas_build($_bd, 'uint8', null, $_known);
$_af = moop_atlas_file('Org', 'asm', 'gs', 'tiny');
ok($_ab['ok'] && $_ab['file'] === $_af && is_file($_af), 'atlas: a bundle builds into <gene set>/spatial_atlas/<name>.sqlite');
$_c = $_ab['counts'];
ok($_c['vertex_count'] === 4 && $_c['face_count'] === 3 && $_c['overlay_count'] === 1 && $_c['genes_with_values'] === 1
   && $_c['genes_without_values'] === 1 && $_c['correlated_pairs'] === 2 && $_c['regions_labelled'] === 2 && $_c['assets'] === 1,
   'atlas: quads are fanned into triangles; only usable rows are counted (a similar gene only needs to be in the gene set)');
$_rk = array_keys($_ab['review']);
ok(in_array('values row does not have 4 numbers (skipped)', $_rk, true) && in_array('values row has a non-number (skipped)', $_rk, true)
   && in_array('ID not in the gene set (skipped)', $_rk, true)
   && in_array('regions: vertex not in 1..4 (skipped)', $_rk, true) && in_array('assets: not logo/figure .png/.jpg (skipped)', $_rk, true),
   'atlas: what the build cannot use is on the review list, never dropped silently');
$_adb = moop_atlas_open($_af);
$_g1 = moop_atlas_gene($_adb, ['nope', 'g1']);
$_g5 = moop_atlas_gene($_adb, ['g5']);
$_am = moop_atlas_meta($_adb);
ok($_g1['name'] === 'Alpha' && moop_atlas_decode($_g1['vals'], $_g1['vmin'], $_g1['vmax'], $_am['value_encoding']) == [0.0, 1.0, 2.0, 3.0]
   && $_g5 !== null && $_g5['vals'] === null && moop_atlas_gene($_adb, ['g2', 'gX']) === null,
   'atlas: a gene is found under any of its IDs; "in the study, not expressed" has no values; skipped rows are absent');
ok($_am['value_encoding'] === 'uint8' && $_am['axis_map'] === ['z', 'x', 'y'] && moop_atlas_image_analysis($_am) === 'tiny_insitu'
   && $_am['build_review'] !== [] && moop_atlas_asset($_adb, 'figure')['mime'] === 'image/png' && moop_atlas_asset($_adb, 'logo') === null,
   'atlas: meta records the encoding, the manifest and the review counts; assets are served by name');
ok(array_column(moop_atlas_correlated($_adb, 'g1'), 'other_id') === ['g5', 'g2'] && array_column(moop_atlas_search($_adb, 'alp'), 'gene_id') === ['g1']
   && moop_atlas_search($_adb, '%') === [] && moop_atlas_resolve($_adb, ['x', 'g5']) === 'g5',
   'atlas: similar genes, the picker search (a % is literal, not a wildcard) and ID resolution');
$_mesh = moop_atlas_mesh($_adb);
ok(strlen($_mesh['vertices']) === 4 * 12 && array_values(unpack('V*', $_mesh['faces'])) === [0, 1, 2, 0, 2, 3, 0, 2, 3],
   'atlas: the mesh is stored as delivered (axes not swapped), faces 0-based');
$_adb = null;
// A failed build leaves the previous file; bad input stops the build.
$_before = md5_file($_af);
file_put_contents("$_bd/values.tsv", "gene_id\tvalues\ng1\t0,1,2,3\ng1\t3,2,1,0\n");
$_ab2 = moop_atlas_build($_bd, 'uint8', null, $_known);
ok(!$_ab2['ok'] && strpos($_ab2['error'], 'listed twice') !== false && md5_file($_af) === $_before && !glob("$_af.tmp-*"),
   'atlas: a duplicate gene stops the build, the previous file stays, no temp file is left');
file_put_contents("$_bd/values.tsv", "gene_id\tvalues\ng1\t0,1,2,3\n");
file_put_contents("$_bd/mesh.obj", "v 0 0 0\nv 1 0 0\nv 1 1 0\nv 0 1 1\nf 1 2 9\n");
ok(!moop_atlas_build($_bd, 'uint8', null, $_known)['ok'], 'atlas: a face pointing at no vertex stops the build');
$_mf(['name' => '../evil']);
ok(!moop_atlas_build($_bd, 'uint8', null, $_known)['ok'] && !moop_atlas_build($_bd, 'int3', null, $_known)['ok'],
   'atlas: an unsafe atlas name or an unknown encoding is refused');
$_mf();
// Access: kind 'atlas', key organism/assembly/gene set/name; narrows, never widens; fails closed.
$_atk = moop_atlas_analysis_key('Org', 'asm', 'gs', 'tiny');
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['PUBLIC']]]));
$_as('PUBLIC', [], 'at1'); $_v1 = moop_atlas_visible('Org', 'asm', 'gs', 'tiny') && count(moop_atlases_for_organism('Org')) === 1
                                 && (moop_atlas_by_name('tiny')['gene_set'] ?? '') === 'gs';
moop_analysis_rule_set($_atk, ['visible_to' => 'internal']);
$_as('PUBLIC', [], 'at2'); $_v2 = !moop_atlas_visible('Org', 'asm', 'gs', 'tiny') && moop_atlases_for_organism('Org') === [];
$_as('IP_IN_RANGE', [], 'at3'); $_v3 = moop_atlas_visible('Org', 'asm', 'gs', 'tiny');
unlink(moop_access_rules_file());
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['Lab']]]));
$_as('PUBLIC', [], 'at4'); $_v4 = !moop_atlas_visible('Org', 'asm', 'gs', 'tiny');
ok(moop_analysis_key_valid($_atk) && !moop_analysis_key_valid('atlas:Org/asm/gs') && !moop_analysis_key_valid('atlas:Org/asm/../tiny'),
   'atlas: the access key has four plain parts');
ok($_v1 && $_v2 && $_v3 && $_v4, 'atlas: public with its gene set; an "internal" rule hides it from the public; a private gene set hides it');
$_as('ADMIN', [], 'at5');
ok(!moop_atlas_visible('Org', 'asm', 'gs', '../tiny') && !moop_atlas_visible('../Org', 'asm', 'gs', 'tiny') && moop_atlas_by_name('no-such') === null,
   'atlas: a malformed name fails closed even for an admin');
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs', 'groups' => ['PUBLIC']]]));
exec('rm -rf ' . escapeshellarg("$_cp/orgs/Org/asm/gs/spatial_atlas"));

// Crosswalk: a transcript the crosswalk lists also reaches its GENE (moop_crosswalk_parent_genes), so data
// filed under a gene ID (EndoAtlas in situs on NV2g ids) shows on the other gene sets' pages.
require_once "$BASE/lib/crosswalk.php";
@mkdir("$_cp/orgs/Cw", 0777, true);
$_cw = new PDO("sqlite:$_cp/orgs/Cw/organism.sqlite");
$_cw->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_type TEXT, parent_feature_id INTEGER)");
$_cw->exec("INSERT INTO feature VALUES (1,'G1','gene',NULL),(2,'T1','mRNA',1),(3,'P1','protein',2),(4,'G2','gene',NULL)");
$_cw = null;
ok(moop_crosswalk_parent_genes('Cw', ['T1', 'G2', 'nope']) === ['G1'] && moop_crosswalk_parent_genes('Cw', ['P1']) === []
   && moop_crosswalk_parent_genes('NoSuchOrg', ['T1']) === [],
   'crosswalk: a transcript reaches its gene; a gene, an unknown ID, a non-gene parent or a missing organism add nothing');
exec('rm -rf ' . escapeshellarg("$_cp/orgs/Cw"));

// Access overview (step 5, lib/access_overview.php): read-only; every answer from the site's own checks.
require_once "$BASE/lib/access_overview.php";
ok(moop_user_access_allows(['Org' => ['asm' => ['gs2']]], 'Org', 'asm', 'gs2') && !moop_user_access_allows(['Org' => ['asm' => ['gs2']]], 'Org', 'asm', 'gs')
   && moop_user_access_allows(['Org' => ['asm' => true]], 'Org', 'asm', 'gs') && moop_user_access_allows(['Org' => ['asm' => ['*']]], 'Org', 'asm', 'gs')
   && !moop_user_access_allows(['Org' => ['asm']], 'Org', 'asm', 'gs') && !moop_user_access_allows(['Org' => true], 'Org', 'asm', 'gs')
   && !moop_user_access_allows(null, 'Org', 'asm', 'gs'),
   'overview: users.json access lists read like the login check (list, whole assembly, *, old shape denied, junk denied)');
@mkdir("$_cp/orgs/Org/asm/gs2", 0777, true); @mkdir("$_cp/orgs/Org/asm/gs3", 0777, true);
touch("$_cp/orgs/Org/organism.sqlite"); touch("$_cp/orgs/Org/asm/gs3/cds.nt.fa");
file_put_contents("$_cp/organism_assembly_groups.json", json_encode([
    ['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs',  'groups' => ['PUBLIC']],
    ['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gs2', 'groups' => ['Lab']],
    ['organism' => 'Org', 'assembly' => 'asm', 'gene_set' => 'gone', 'groups' => ['PUBLIC']]]));   // retired: no directory
file_put_contents("$_cp/users.json", json_encode([
    'alice' => ['role' => 'user', 'access' => ['Org' => ['asm' => ['gs2']]]],
    'bob'   => ['role' => 'user', 'access' => ['Org' => ['asm' => true]]],
    'carol' => ['role' => 'user', 'access' => ['Org' => ['asm']]],
    'root'  => ['role' => 'admin', 'access' => []]]));
$_c = $_cprp->getValue($_cpcfg); $_c['users_file'] = "$_cp/users.json"; $_cprp->setValue($_cpcfg, $_c);
$_as('ADMIN', [], 'ov1');
$_ov = moop_access_overview();
$_by = []; foreach ($_ov['rows'] as $_r) $_by[$_r['kind'] . ':' . $_r['item']] = $_r;
ok($_ov['users_ok'] && $_ov['rules_ok'] && !$_ov['errors'], 'overview: reads cleanly');
ok(($_by['gene_set:gs']['who'] ?? '') === 'Everyone' && !$_by['gene_set:gs']['restricted'] && !isset($_by['gene_set:gone']),
   'overview: a PUBLIC gene set reads "Everyone"; one in the groups file with no directory is not listed');
ok(($_by['gene_set:gs2']['who'] ?? '') === 'Internal network + admins + 2 collaborators (alice, bob)' && $_by['gene_set:gs2']['restricted']
   && $_by['gene_set:gs2']['why'] === 'Groups: Lab',
   'overview: a private gene set names the collaborators users.json grants it (not the old-shape one, not admins)');
ok(($_by['gene_set:gs3']['why'] ?? '') === 'In no group' && $_by['gene_set:gs3']['who'] === 'Internal network + admins + 1 collaborator (bob)',
   'overview: a gene set on disk but in no group is listed -- restricted, and why');
$_e = $_by['expression:E'] ?? [];
ok(($_e['who'] ?? '') === 'Logged in' && $_e['restricted'] && ($_e['edit']['default'] ?? '') === 'logged_in' && $_e['edit']['kind'] === 'analysis'
   && str_starts_with($_e['why'], 'Default'),
   'overview: an expression experiment shows its bundle default, editable, with that default carried to the save');
moop_analysis_rule_set('expression:Org/asm/gs/exp1', ['visible_to' => 'admins'], 'logged_in');
$_ov2 = array_values(array_filter(moop_access_overview()['rows'], fn($r) => $r['kind'] === 'expression'));
ok(($_ov2[0]['who'] ?? '') === 'Admins only' && $_ov2[0]['why'] === 'Set here', 'overview: a stored analysis rule reads "Set here"');
moop_analysis_rule_set('expression:Org/asm/gs/exp1', ['visible_to' => 'logged_in'], 'logged_in');
ok(moop_access_rules()['analyses'] === [], 'overview: choosing the default again leaves nothing stored');
$_ovctx = moop_access_overview_context(); $_priv = moop_access_overview_gene_set_audience($_ovctx, 'Org', 'asm', 'gs2');
ok(moop_access_overview_narrowed('logged_in', $_priv)['who'] === moop_access_overview_audience_words($_priv)
   && moop_access_overview_narrowed('dataset', $_priv)['restricted'] && moop_access_overview_narrowed('internal', null)['who'] === 'Internal network + admins',
   'overview: an analysis never reads wider than its data set ("logged in" on a private gene set = that gene set\'s readers)');
moop_page_rule_set('rnai', ['visible_to' => 'internal']);
$_pg = array_values(array_filter(moop_access_overview()['rows'], fn($r) => $r['kind'] === 'page' && $r['edit']['key'] === 'rnai'));
moop_page_rule_set('rnai', null);
ok(count($_pg) === 1 && $_pg[0]['restricted'] && $_pg[0]['edit']['kind'] === 'page', 'overview: a restricted page is listed, editable through the same dialog');
ok(moop_access_overview_crosswalk_who(['public' => ['a', 'b'], 'restricted' => [], 'outside' => 0]) === 'Everyone (IDs of a, b)'
   && moop_access_overview_crosswalk_who(['public' => ['a'], 'restricted' => ['c'], 'outside' => 0]) === 'Everyone: IDs of a · Restricted: IDs of c — only to those who may see that gene set'
   && str_starts_with(moop_access_overview_crosswalk_who(['public' => [], 'restricted' => ['c'], 'outside' => 0], 'genes'), 'Restricted: genes of c'),
   'overview: ID Translator rows say which gene sets\' IDs reach everyone and which are restricted, by name');
unlink("$_cp/users.json"); mkdir("$_cp/users.json");
ok(!moop_access_overview()['users_ok'], 'overview: an unreadable users file is reported (the page warns), never read as "no collaborators" silently');
rmdir("$_cp/users.json");
$_SESSION = $_apsess;
$_cprp->setValue($_cpcfg, $_cpsaved);
exec('rm -rf ' . escapeshellarg($_cp));

// ----------------------------------------------------------------------------
group('Interface translations: t(), the catalog, the spreadsheet checks (cuttingclass step 5b)');
// t() on a one-language site / the command line is the English, byte for byte -- simrbase's case.
ok(t('Log In') === 'Log In' && t("MOOP's home") === "MOOP's home" && t_plain('a & b') === 'a & b',
   't(): English passes through unchanged (an apostrophe stays an apostrophe)');
ok(t('Search & browse "x"') === 'Search &amp; browse &quot;x&quot;' && t('<b>') === '&lt;b&gt;',
   't(): HTML-escaped, so a translation can never break the page it is in');
ok(t('Showing %d of %s', 3, '<i>') === 'Showing 3 of &lt;i&gt;' && t_plain('100%') === '100%',
   't(): arguments are escaped too; a % with no arguments is left alone');
ok(t_markup('across %s organisms', '<strong>85</strong>') === 'across <strong>85</strong> organisms',
   't_markup(): the sentence escaped, the markup argument inserted as given');
ok(moop_i18n_format('Hay %d de %d', [3], 'Showing %d', fn($s) => $s) === 'Showing 3',
   'a translation whose placeholders do not fit falls back to the English instead of a 500');
require_once "$BASE/lib/i18n.php";
$_tr = sys_get_temp_dir() . '/moop_i18n_' . getmypid();
mkdir($_tr, 0777, true);
$_trcfg = ConfigManager::getInstance();
$_trrp  = new ReflectionProperty($_trcfg, 'config'); $_trrp->setAccessible(true);
$_trsaved = $_trrp->getValue($_trcfg);
$_trc = $_trsaved; $_trc['metadata_path'] = $_tr; $_trc['cache_path'] = $_tr; $_trrp->setValue($_trcfg, $_trc);
ok(moop_i18n_catalog('es') === [] && moop_i18n_lookup('es', 'Log In') === 'Log In', 'no catalog: the English');
$_trs = moop_i18n_save('es', ['Log In' => ['text' => 'Iniciar sesión', 'status' => 'reviewed', 'notes' => '']], 'tester');
ok($_trs['success'] && substr(sprintf('%o', fileperms("$_tr/translations/es.json")), -3) === '664' && !glob("$_tr/translations/.*.tmp"),
   'the catalog saves as site data, 664, no temp file left behind');
ok(!moop_i18n_save('en', [], 'x')['success'] && !moop_i18n_save('../x', [], 'x')['success'], 'only real, non-English codes are written');
$_trdoc = json_decode(file_get_contents("$_tr/translations/es.json"), true);
ok($_trdoc['strings']['Log In']['text'] === 'Iniciar sesión' && $_trdoc['strings']['Log In']['updated_by'] === 'tester',
   'each line records who changed it and when');
ok(moop_i18n_lookup('es', 'Log In') === 'Iniciar sesión', 'a save refreshes the catalog this request already read (it was read empty above)');
moop_i18n_save('es', ['Tools' => ['text' => 'Herramientas', 'status' => 'reviewed', 'notes' => '']], 'tester');
ok(count(moop_i18n_catalog('es', true)) === 2, 'a second save in the same request keeps the first one\'s lines');
$_known = ['Log In' => 1, 'Showing %d of %d hits' => 1, 'Tools' => 1, 'Help' => 1];
$_chk = moop_i18n_check_upload('es', [
    ['English', 'Translation', 'Status', 'Keep these exactly', 'Where it appears', 'Notes'],
    ['Showing %d of %d hits', 'Mostrando %d de %d resultados', 'reviewed', '%d %d', '', ''],
    ['Tools', 'Herramientas', '', '', '', ''],
    ['Help', 'Ayuda %s', 'machine draft', '', '', ''],
    ['Log In', '', 'needs translation', '', '', ''],
    ['Logn In', 'Entrar', '', '', '', ''],
    ['Tools', 'Herramientas', 'perfect', '', '', ''],
], $_known);
ok(($_chk['changes']['Showing %d of %d hits']['status'] ?? '') === 'reviewed', 'import: a reviewed line with matching codes is accepted');
ok(($_chk['changes']['Tools']['status'] ?? '') === 'machine draft', 'import: a translation with no status counts as a machine draft');
ok(count(array_filter($_chk['refused'], fn($r) => $r[0] === 'Help')) === 1 && !isset($_chk['changes']['Help']),
   'import: a translation that adds or drops a %s code is refused, not saved');
ok($_chk['kept'] === 1 && !isset($_chk['changes']['Log In']), 'import: a blank cell never erases a translation already there');
ok($_chk['unknown'] === ['Logn In'], 'import: English the site does not have (edited by mistake) is reported, not saved');
ok(count(array_filter($_chk['refused'], fn($r) => strpos($r[1], 'perfect') !== false)) === 1, 'import: an unknown status is refused');
ok(isset(moop_i18n_check_upload('es', [['Spanish', 'x']], $_known)['error']), 'import: a sheet without the English column is refused whole');
ok(moop_i18n_placeholders('%1$s and %2$d, 50%% off') === ['%1$s', '%2$d'], 'placeholders: positional ones count, %% does not');
ok(moop_i18n_placeholders_match('Showing %d of %d', 'Mostrando %2$d: %1$d') && moop_i18n_placeholders_match('%s has %d', '%2$d en %1$s'),
   'placeholders: a translation may reorder them with %1$ / %2$');
ok(!moop_i18n_placeholders_match('Showing %d of %d', 'Mostrando %d') && !moop_i18n_placeholders_match('%s has %d', '%d en %s')
   && !moop_i18n_placeholders_match('%d of %d', '%1$d de %1$d'),
   'placeholders: one dropped, types swapped without positions, or one used twice -- refused');
// The source scan: t() and the help helpers' literal text, by PHP tokens.
$_scan = array_column(moop_i18n_scan_source('<?php echo t(\'Log In\'); /* t(\'not me\') */ $x->t(\'nor me\');'
    . ' echo field_help(\'One field\', \'Its title\'); echo help_modal_trigger(\'id\', \'\', \'Help: x\');'
    . ' echo help_modal(\'m\', \'Modal title\', [[\'heading\' => \'Sec\', \'cards\' => [[\'label\' => \'L\', \'text\' => \'T\', \'color\' => \'info\']]]], [\'intro\' => \'In\']);'
    . ' echo t($var); echo t("It\'s");'), 0);
sort($_scan);
ok($_scan === ['Help: x', 'In', "It's", 'L', 'Log In', 'Modal title', 'One field', 'Its title', 'Sec', 'T'] || $_scan == ['Help: x', 'In', "It's", 'Its title', 'L', 'Log In', 'Modal title', 'One field', 'Sec', 'T'],
   'scan: t() and the help helpers\' text are found; comments, methods, variables and colours are not (' . implode('|', $_scan) . ')');
// The spreadsheet itself, through the real libraries, with no zip extension.
$_xl = "$_tr/t.xlsx";
file_put_contents($_xl, moop_i18n_xlsx([MOOP_I18N_COLUMNS, ['=1+1', 'a & <b>x</b> "q" %d', 'reviewed', '%d', 'index.php', '']], 'Español'));
$_back = moop_i18n_read_upload($_xl, 't.xlsx');
ok(is_array($_back) && $_back[0] === MOOP_I18N_COLUMNS && $_back[1][0] === '=1+1' && $_back[1][1] === 'a & <b>x</b> "q" %d',
   'xlsx round trip: text that looks like a formula or a tag comes back exactly as written');
ok(is_string(moop_i18n_read_upload(__FILE__, 'smoke_tests.php')), 'an upload that is neither .xlsx nor .csv is refused with a message');
// What the lookups above recorded is written at shutdown -- by then into the REAL cache_path, which
// put a stray i18n_seen.json on the live site (2026-11-04). Forget it here: tests leave no trace.
$GLOBALS['moop_i18n_seen_now'] = [];
// The automatic organism sentence is now whole sentences through t_plain(); its English must be
// exactly what the pieces used to make.
require_once "$BASE/lib/functions_data.php";
$_lin2 = fn(...$r) => array_map(fn($x) => ['rank' => $x[0], 'name' => $x[1]], $r);
ok(buildAutoDescription('Schmidtea mediterranea', $_lin2(['phylum', 'Platyhelminthes'], ['family', 'Dugesiidae']))
   === 'Schmidtea mediterranea is a species of flatworm in the family Dugesiidae.'
   && buildAutoDescription('X y', $_lin2(['phylum', 'Nope'], ['order', 'Tricladida'])) === 'X y is a species in the order Tricladida.'
   && buildAutoDescription('X y', $_lin2(['class', 'Aves'])) === 'X y is a species of bird.'
   && buildAutoDescription('X y', $_lin2(['phylum', 'Nope'])) === 'X y is a species.',
   'automatic organism sentence: the same English as before it was made translatable');
$_trrp->setValue($_trcfg, $_trsaved);
exec('rm -rf ' . escapeshellarg($_tr));

// ----------------------------------------------------------------------------
group('Cookies are per site: two MOOP sites on one host never share a session');
require_once "$BASE/includes/session_init.php";
ok(moop_cookie_name('MOOPSESS', 'moop') === 'MOOPSESS' && moop_cookie_name('MOOPSESS_S', 'moop') === 'MOOPSESS_S'
   && moop_cookie_name('moop_lang', 'moop') === 'moop_lang',
   'the site in folder "moop" (simrbase) keeps its cookie names exactly -- nobody is logged out');
ok(moop_cookie_name('MOOPSESS', 'cuttingclass') === 'MOOPSESS_cuttingclass' && moop_cookie_name('moop_lang', 'cuttingclass') === 'moop_lang_cuttingclass',
   'another site gets its own session and language cookies');
ok(moop_cookie_name('MOOPSESS', 'cuttingclass') !== moop_cookie_name('MOOPSESS', 'moop')
   && moop_cookie_name('MOOPSESS', 'planosphere') !== moop_cookie_name('MOOPSESS', 'cuttingclass'),
   'no two sites share a session cookie');
ok(moop_cookie_name('MOOPSESS', 'my-site.v2') === 'MOOPSESS_mysitev2' && moop_cookie_name('MOOPSESS', '---') === 'MOOPSESS',
   'the folder name is reduced to letters and digits (a cookie name allows no dots or dashes there)');
ok(moop_cookie_name('MOOPSESS') === moop_cookie_name('MOOPSESS', basename($BASE)),
   'without an argument the name comes from this checkout\'s own folder, never from settings');

// ----------------------------------------------------------------------------
group('Site colors: one main color, a worked-out palette, nothing for a site that sets none');
require_once "$BASE/lib/theme_colors.php";
ok(moop_theme_palette([]) === [] && moop_theme_palette(['main' => '']) === [] && moop_theme_palette(['main' => 'red']) === []
   && moop_theme_style_tag() === '',
   'no main color (simrbase): no palette and no <style> at all -- the teal in css/moop.css stands');
$_pal = moop_theme_palette(['main' => '#339933']);
ok(count($_pal) === 12 && $_pal['--moop-tool-header'] === '#339933' && $_pal['--moop-main-rgb'] === '51, 153, 51',
   'a main color sets the whole family, including r,g,b for the washes');
$_main_keys = array_filter(MOOP_DEFAULT_PALETTE, fn($k) => strpos($k, '--moop-attention') !== 0, ARRAY_FILTER_USE_KEY);
ok(!array_diff_key($_main_keys, $_pal) && !array_diff_key($_pal, $_main_keys),
   'the palette sets exactly the main-color variables simrbase defines -- none left teal, none extra, attention untouched');
ok($_pal['--moop-search-wash'] === '#f1f8f1',
   'the home page search box is the admin header wash (7% of the main color on white), as a solid color');
ok(moop_contrast_with_white($_pal['--moop-tool-hover']) > moop_contrast_with_white('#339933')
   && moop_contrast_with_white($_pal['--moop-organism-header']) > moop_contrast_with_white($_pal['--moop-tool-hover']),
   'hover is darker than the main color, organism headers darker still');
ok(moop_contrast_with_white($_pal['--moop-assembly-header']) >= 4.5 && moop_contrast_with_white($_pal['--moop-action']) >= 4.5,
   'suggested assembly and action colors carry white text at 4.5:1');
ok(moop_theme_palette(['main' => '#339933', 'assembly' => '#AA0000'])['--moop-assembly-header'] === '#aa0000',
   'a color the site chose is used as given');
ok(moop_contrast_with_white('#ffffff') === 1.0 && moop_contrast_with_white('#000000') === 21.0,
   'contrast: white on white 1:1, white on black 21:1');
ok(moop_contrast_with_white(moop_accessible_shade('#339933')) >= 4.5 && moop_theme_contrast_warnings($_pal) === ['--moop-tool-header' => 3.66],
   'a main color too light for white text is flagged, and the suggested shade passes');
$_teal = moop_theme_palette(['main' => '#0891b2']);
ok(moop_hex_rgb($_teal['--moop-tool-hover'])[2] < 178 && $_teal['--moop-main-tint'][0] === '#',
   'worked out from MOOP\'s own teal, the family lands near the hand-picked shades');
// Attention (amber) family, 2026-11-25: its own setting, not tied to the main color.
$_att = moop_theme_palette(['attention' => '#7c3aed']);
$_att_keys = array_filter(MOOP_DEFAULT_PALETTE, fn($k) => strpos($k, '--moop-attention') === 0, ARRAY_FILTER_USE_KEY);
ok(count($_att_keys) === 9 && !array_diff_key($_att_keys, $_att) && !array_diff_key($_att, $_att_keys) && $_att['--moop-attention'] === '#7c3aed',
   'attention alone: only the 9 attention variables, MOOP\'s teal left alone');
ok(!array_diff_key(moop_theme_palette(['main' => '#339933', 'attention' => '#7c3aed']), MOOP_DEFAULT_PALETTE)
   && !isset(moop_theme_palette(['main' => '#339933'])['--moop-attention']),
   'main + attention set both families; main alone leaves the amber in css/moop.css');
$_contrast = function (string $a, string $b): float {   // WCAG contrast of two colors
    $L = function ($hex) { $c = array_map(fn($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, moop_hex_rgb($hex));
                           return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2]; };
    [$x, $y] = [$L($a), $L($b)]; return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
};
$_ok = true;
foreach (['#e9973f', '#7c3aed', '#16a34a', '#dc2626', '#ffd400'] as $_hex) {
    $_p = moop_attention_palette($_hex);
    foreach (['--moop-attention-soft', '--moop-attention-hover', '--moop-attention-wash'] as $_bg)
        if ($_contrast($_p['--moop-attention-text'], $_p[$_bg]) < 4.5) $_ok = false;
}
ok($_ok, 'attention text reads at 4.5:1 on its fill, hover and wash, for any hue (amber, violet, green, red, yellow)');
$_def = moop_attention_palette('#e9973f');
ok($_contrast($_def['--moop-attention-soft'], '#fbe0b8') < 1.1 && $_contrast($_def['--moop-attention-text'], '#5b3a0c') < 1.15,
   'worked out from MOOP\'s own amber, the family lands on the hand-picked shades');
$_css = file_get_contents("$BASE/css/moop.css");
$_css_ok = true;
foreach ($_att_keys as $_k => $_v) if (!preg_match('/' . preg_quote($_k, '/') . ':\s*' . preg_quote($_v, '/') . ';/', $_css)) $_css_ok = false;
ok($_css_ok, 'css/moop.css :root holds the same attention defaults as MOOP_DEFAULT_PALETTE');

// ----------------------------------------------------------------------------
group('Taxonomy tree: an unnamed species on a genus id keeps its own leaf');
require_once "$BASE/lib/taxonomy_functions.php";
$_lin = fn(...$l) => ['lineage' => array_map(fn($x) => ['rank' => $x[0], 'name' => $x[1]], $l)];
$_cache = ['10' => $_lin(['family', 'Dugesiidae'], ['genus', 'Girardia'], ['species', 'Girardia dorotocephala']),
           '52316' => $_lin(['family', 'Dugesiidae'], ['species', 'Girardia'])];   // genus id, as the dump labels it
$_leaves = function ($n, $path = []) use (&$_leaves) {
    $out = [];
    foreach ($n['children'] ?? [] as $c) {
        if (isset($c['organism'])) $out[$c['organism']] = implode('/', array_merge($path, [$c['name']]));
        else $out += $_leaves($c, array_merge($path, [$c['name']]));
    }
    return $out;
};
foreach ([['Girardia_dorotocephala', 'Girardia_sp'], ['Girardia_sp', 'Girardia_dorotocephala']] as $_order) {
    $_orgs = [];
    foreach ($_order as $_o) $_orgs[$_o] = $_o === 'Girardia_sp' ? ['taxon_id' => '52316', 'genus' => 'Girardia', 'species' => 'sp']
                                                                 : ['taxon_id' => '10', 'genus' => 'Girardia', 'species' => 'dorotocephala'];
    $_l = $_leaves(build_tree_from_lineage_cache($_orgs, $_cache)['tree']);
    ok(($_l['Girardia_sp'] ?? '') === 'Dugesiidae/Girardia/Girardia sp.' && ($_l['Girardia_dorotocephala'] ?? '') === 'Dugesiidae/Girardia/Girardia dorotocephala',
       'Girardia sp. (genus id) and G. dorotocephala share one genus node, each with its own leaf (' . $_order[0] . ' first)');
}
$_l = $_leaves(build_tree_from_lineage_cache(['Spathula_sp' => ['taxon_id' => '7', 'genus' => 'Spathula', 'species' => 'sp']],
                                              ['7' => $_lin(['family', 'Dugesiidae'], ['species', 'Spathula'])])['tree']);
ok(($_l['Spathula_sp'] ?? '') === 'Dugesiidae/Spathula/Spathula sp.', 'a lone genus-id organism reads "Spathula sp.", under its genus');

// ----------------------------------------------------------------------------
group('Ontologies: one read-only SQLite per ontology, built from checked TSVs');
// lib/ontologies.php -- the PAGE search's terms. Built from small fixture files here; the real
// ones come from planosphere/PAGE (ontology/). Ranking, expansion and the safety rules.
require_once "$BASE/lib/ontologies.php";
$_od = sys_get_temp_dir() . '/moop_onto_' . getmypid(); @mkdir($_od, 0777, true);
file_put_contents("$_od/terms.tsv", "term\tfield\tvalue\n"
    . "PLANA:0000044\tlabel\tcephalic ganglia\nPLANA:0000044\texact_synonym\tbrain\n"
    . "PLANA:0000494\tlabel\tbrain commissure\nPLANA:0000099\tlabel\tneuron\n"
    . "PLANA:0000036\tlabel\teye\nPLANA:0000017\tlabel\tphotoreceptor neuron\n"
    . "PLANA:0002092\tlabel\trhabdomere\nPLANA:0000037\tlabel\told eye\nPLANA:0000037\tobsolete\ttrue\n"
    . "PLANA:0000037\treplaced_by\thttp://purl.obolibrary.org/obo/PLANA_0000036\n"
    . "BFO:0000050\ttype\trelation\nBFO:0000050\tlabel\tpart of\nPLANA:0000044\ttype\tclass\n"
    . "PLANA:0000500\ttype\trelation\nPLANA:0000500\tlabel\tbrainish relation\n"
    . "<script>\tlabel\tx\nPLANA:0000999\tcomment\tnot a field we take\nPLANA:0000998\tlabel\t\n");
file_put_contents("$_od/closure.tsv", "subject\trelation\tobject\n"
    . "PLANA:0000017\tBFO:0000050\tPLANA:0000036\nPLANA:0002092\tBFO:0000050\tPLANA:0000017\n"
    . "PLANA:0002092\tBFO:0000050\tPLANA:0000036\nPLANA:0000017\trdfs:subClassOf\tPLANA:0000099\n"
    . "bad row\n");
$_of = "$_od/plana.sqlite";
$_r = moop_ontology_build_from_files('PLANA', ['terms' => "$_od/terms.tsv", 'closure' => "$_od/closure.tsv", 'release' => '2023-03-13'], $_of);
ok($_r['ok'] && $_r['counts']['labelled'] === 9 && $_r['counts']['relations'] === 2 && $_r['counts']['closure'] === 4,
   'build: terms and closure loaded (' . json_encode($_r['counts']) . ')');
ok($_r['skipped'] === 4, 'build: a malformed id, an unknown field, an empty value and a broken closure row are skipped, not stored');
$_odb = new PDO('sqlite:' . $_of, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
ok($_odb->query("SELECT replaced_by FROM term WHERE id = 'PLANA:0000037'")->fetchColumn() === 'PLANA:0000036',
   'build: a "replaced by" written as a full address is stored as PLANA:0000036');
ok($_odb->query("SELECT value FROM meta WHERE key = 'release'")->fetchColumn() === '2023-03-13', 'build: the release is recorded');
$_odb = null;
$_before = md5_file($_of);
$_r = moop_ontology_build_from_files('PLANA', ['terms' => "$_od/missing.tsv"], $_of);
ok(!$_r['ok'] && md5_file($_of) === $_before && !glob("$_of.tmp-*"), 'build: a failed build leaves the previous file unchanged and no temp file');
file_put_contents("$_od/empty.tsv", "term\tfield\tvalue\n");
$_r = moop_ontology_build_from_files('PLANA', ['terms' => "$_od/empty.tsv"], $_of);
ok(!$_r['ok'] && md5_file($_of) === $_before, 'build: a file with no named terms never replaces the live one');
ok(strpos(moop_ontology_download('https://evil.example/plana-terms.tsv', "$_od/x"), 'refused') === 0
   && strpos(moop_ontology_download('http://raw.githubusercontent.com/x', "$_od/x"), 'refused') === 0,
   'download: only https from raw.githubusercontent.com');

// Search and expand read the built file through the normal path (cache_path pointed at the temp dir).
$_ocfg = ConfigManager::getInstance(); $_orp = new ReflectionProperty($_ocfg, 'config'); $_orp->setAccessible(true);
$_osaved = $_orp->getValue($_ocfg); $_oc = $_osaved; $_oc['cache_path'] = $_od; $_orp->setValue($_ocfg, $_oc);
@mkdir("$_od/ontologies"); rename($_of, "$_od/ontologies/plana.sqlite");
$_s = moop_ontology_search('brain', ['PLANA']);
ok(($_s[0]['id'] ?? '') === 'PLANA:0000044' && $_s[0]['matched'] === 'brain' && $_s[0]['kind'] === 'exact',
   'search: "brain" finds cephalic ganglia FIRST, by its exact synonym, and says so');
ok(($_s[1]['id'] ?? '') === 'PLANA:0000494', 'search: a name starting with the word comes after the exact synonym');
ok((moop_ontology_search('neurons', ['PLANA'])[0]['id'] ?? '') === 'PLANA:0000099', 'search: a plural finds the singular');
ok(!array_filter(moop_ontology_search('old eye', ['PLANA']), fn($x) => $x['id'] === 'PLANA:0000037'), 'search: obsolete terms are not offered');
ok(!array_filter(moop_ontology_search('part', ['PLANA']), fn($x) => $x['id'] === 'BFO:0000050'), "search: only the ontology's own terms (not the BFO relations it imports)");
ok(moop_ontology_search('b', ['PLANA']) === [] && moop_ontology_search("50%_\\", ['PLANA']) === [], 'search: one letter, and LIKE wildcards in the text, return nothing');
ok(!array_filter(moop_ontology_search('brainish', ['PLANA']), fn($x) => $x['id'] === 'PLANA:0000500'),
   'search: relationships are never offered as terms, even under the ontology prefix');
ok(moop_ontology_label('BFO:0000050', ['PLANA']) === 'part of' && moop_ontology_label('rdfs:subClassOf', []) === 'is a'
   && moop_ontology_label('RO:9999999', ['PLANA']) === '', 'label: relationship names come from the ontology; "is a" is the one built in');
$_e = moop_ontology_expand('PLANA', 'PLANA:0000036', ['BFO:0000050']); sort($_e);
ok($_e === ['PLANA:0000017', 'PLANA:0000036', 'PLANA:0002092'], 'expand: "part of the eye" = the eye + everything part of it, at any depth');
$_e = moop_ontology_expand('PLANA', 'PLANA:0000099', []); sort($_e);
ok($_e === ['PLANA:0000017', 'PLANA:0000099'], 'expand: with no relation, the term and its subclasses');
// Purposes: code asks for "the anatomy ontologies", never PLANA by name; only offered relations count.
$_oc['ontologies'] = ['PLANA' => ['purpose' => 'anatomy', 'search' => true, 'terms' => 'x', 'closure' => 'x',
                                  'relations' => ['rdfs:subClassOf', 'BFO:0000050']],
                      'ECO'   => ['purpose' => 'evidence', 'search' => false, 'terms' => 'x']];
$_orp->setValue($_ocfg, $_oc);
ok(moop_ontology_by_purpose('anatomy') === ['PLANA'] && moop_ontology_by_purpose('evidence') === ['ECO'],
   'purpose: ontologies are found by what they are for');
ok(moop_ontology_relations('anatomy') === ['rdfs:subClassOf' => 'is a', 'BFO:0000050' => 'part of'],
   'purpose: the offered relationships, named from the ontology');
$_e = moop_ontology_expand_in('anatomy', 'PLANA:0000036', ['BFO:0000050', 'RO:0002131']); sort($_e);
ok($_e === ['PLANA:0000017', 'PLANA:0000036', 'PLANA:0002092'], 'expand_in: part of the eye, through the anatomy ontologies');
ok(moop_ontology_expand_in('anatomy', 'PLANA:0000036', ['RO:0002131']) === ['PLANA:0000036'],
   'expand_in: a relationship the search does not offer is ignored');
ok(moop_ontology_labels(['PLANA:0000036', 'PLANA:0000017', 'nope'], ['PLANA']) == ['PLANA:0000036' => 'eye', 'PLANA:0000017' => 'photoreceptor neuron'],
   'labels: many names at once; unknown ids are left out');

// The ontology browser reads DIRECT links (the build's `edge` table) -- the closure holds every
// inferred one. Fixture shaped like relation-graph output: organ <- eye <- camera eye (is a);
// retina part of eye; rods part of retina; eye part of head. Inferred, NOT direct: camera eye
// part of head (inherited from eye), rods part of eye (retina is more specific), retina part of
// organ (follows only through is a), camera eye is a organ (transitive).
require_once "$BASE/lib/ontology_browser.php";
file_put_contents("$_od/t_terms.tsv", "term\tfield\tvalue\n"
    . "TST:0000001\tlabel\torgan\nTST:0000002\tlabel\teye\nTST:0000002\texact_synonym\tocellus\n"
    . "TST:0000003\tlabel\tcamera eye\nTST:0000004\tlabel\tretina\nTST:0000005\tlabel\thead\n"
    . "TST:0000006\tlabel\trods\nTST:0000002\tdefinition\tAn organ of sight. [GO:x]\n"
    . "BFO:0000050\ttype\trelation\nBFO:0000050\tlabel\tpart of\n");
file_put_contents("$_od/t_closure.tsv", "subject\trelation\tobject\n"
    . "TST:0000002\trdfs:subClassOf\tTST:0000001\nTST:0000003\trdfs:subClassOf\tTST:0000002\n"
    . "TST:0000003\trdfs:subClassOf\tTST:0000001\nTST:0000004\tBFO:0000050\tTST:0000002\n"
    . "TST:0000004\tBFO:0000050\tTST:0000001\nTST:0000002\tBFO:0000050\tTST:0000005\n"
    . "TST:0000003\tBFO:0000050\tTST:0000005\nTST:0000006\tBFO:0000050\tTST:0000004\n"
    . "TST:0000006\tBFO:0000050\tTST:0000002\n");
$_r = moop_ontology_build_from_files('TST', ['terms' => "$_od/t_terms.tsv", 'closure' => "$_od/t_closure.tsv"], "$_od/ontologies/tst.sqlite");
$_tdb = new PDO("sqlite:$_od/ontologies/tst.sqlite");
$_edges = $_tdb->query("SELECT subject || ' ' || relation || ' ' || object FROM edge ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$_tdb = null;
ok($_r['ok'] && $_edges === ['TST:0000002 BFO:0000050 TST:0000005', 'TST:0000002 rdfs:subClassOf TST:0000001',
                             'TST:0000003 rdfs:subClassOf TST:0000002', 'TST:0000004 BFO:0000050 TST:0000002',
                             'TST:0000006 BFO:0000050 TST:0000004'],
   'edges: only DIRECT links -- not transitive, not inherited from a superclass, not through is-a (' . implode(', ', $_edges) . ')');
$_oc['ontologies']['TST'] = ['purpose' => 'anatomy', 'search' => true, 'terms' => 'x', 'closure' => 'x',
                             'relations' => ['rdfs:subClassOf', 'BFO:0000050']];
$_orp->setValue($_ocfg, $_oc);
ok(isset(moop_ob_ontologies()['TST']) && !isset(moop_ob_ontologies()['ECO']),
   'browser: an ontology is offered only when configured AND built');
$_t = moop_ob_term('TST', 'TST:0000002');
ok($_t['label'] === 'eye' && $_t['definition'] === 'An organ of sight.' && $_t['synonyms'] === ['exact' => ['ocellus']],
   'browser: a term with its definition (reference list stripped) and synonyms by kind');
ok(array_column(moop_ob_links('TST', 'TST:0000002', ['rdfs:subClassOf']), 'label') === ['camera eye']
   && array_column(moop_ob_links('TST', 'TST:0000002', ['BFO:0000050']), 'label') === ['retina'],
   'browser: kinds and parts directly below a term (rods sit under retina, not eye)');
ok(array_column(moop_ob_links('TST', 'TST:0000003', ['rdfs:subClassOf', 'BFO:0000050'], 'up'), 'label') === ['eye'],
   'browser: camera eye is an eye; it does NOT show "part of head" (inherited from eye)');
ok((moop_ob_links('TST', 'TST:0000001', ['rdfs:subClassOf'])[0]['children'] ?? null) === 1,
   'browser: each row counts the terms directly below it (eye: camera eye)');
ok(array_map(fn($p) => implode(' > ', array_column($p, 'label')), moop_ob_paths('TST', 'TST:0000003')) === ['organ > eye > camera eye'],
   'browser: the is-a path from the top down to the term');
ok(moop_ob_term('TST', 'TST:9999999') === null && moop_ob_term('NOPE', 'TST:0000002') === null,
   'browser: an unknown term or ontology is null, never an error');
$_orp->setValue($_ocfg, $_osaved);
exec('rm -rf ' . escapeshellarg($_od));

// The Site Configuration list, checked on save (ConfigManager::checkOntologyList()).
$_gh = 'https://raw.githubusercontent.com/planosphere/PAGE/master/ontology/';
$_good = ['plana' => ['name' => 'PLANA <b>x</b>', 'purpose' => 'anatomy', 'terms' => $_gh . 'plana-terms.tsv',
                      'closure' => $_gh . 'plana-closure.tsv', 'releases' => $_gh . 'releases.txt', 'search' => '1',
                      'relations' => ['rdfs:subClassOf', 'BFO:0000050', '']]];
$_c = ConfigManager::checkOntologyList($_good);
ok(is_array($_c) && isset($_c['PLANA']) && $_c['PLANA']['name'] === 'PLANA x' && $_c['PLANA']['search'] === true
   && $_c['PLANA']['relations'] === ['rdfs:subClassOf', 'BFO:0000050'],
   'settings: a good row is kept (prefix upper-cased, tags stripped from the name, blank relations dropped)');
$_bad = [
    'another host'         => ['terms' => 'https://evil.example/plana-terms.tsv'],
    'plain http'           => ['terms' => 'http://raw.githubusercontent.com/x/plana-terms.tsv'],
    'not a .tsv'           => ['terms' => $_gh . 'plana.owl'],
    'a ".." path'          => ['terms' => 'https://raw.githubusercontent.com/a/../b/x.tsv'],
    'closure elsewhere'    => ['closure' => 'https://evil.example/c.tsv'],
    'releases not .txt'    => ['releases' => $_gh . 'releases.php'],
    'no purpose'           => ['purpose' => ''],
    'unknown purpose'      => ['purpose' => 'admin'],
    'bad relation id'      => ['relations' => ['part of; DROP']],
];
foreach ($_bad as $_why => $_change) {
    $_row = array_merge($_good['plana'], $_change);
    ok(is_string(ConfigManager::checkOntologyList(['PLANA' => $_row])), "settings: refused -- $_why");
}
ok(is_string(ConfigManager::checkOntologyList(['bad prefix!' => $_good['plana']])) && is_string(ConfigManager::checkOntologyList('x')),
   'settings: refused -- a bad prefix, or not a list at all');

// ----------------------------------------------------------------------------
group('PAGE curations: one read-only file per organism, nothing silently dropped');
require_once "$BASE/lib/anatomy_expression.php";
ok(moop_page_date('2021-06-16') === '2021-06-16' && moop_page_date('Wed Jun 16 18:34:23 2021') === '2021-06-16'
   && moop_page_date('Thu Nov  4 11:33:20 2021') === '2021-11-04' && moop_page_date('soon') === '',
   'dates: ISO and "Wed Jun 16 18:34:23 2021" both read as 2021-06-16; nonsense is not guessed');
ok(moop_page_term_id('PLANA:0000016: pharynx (Synonym = foo') === 'PLANA:0000016' && moop_page_term_id('PLANA:0000044') === 'PLANA:0000044'
   && moop_page_term_id('BSPO:0000063: dorsal side') === 'BSPO:0000063' && moop_page_term_id('pharynx') === '',
   'term column: the id is taken, the free-text label ignored');
$_pd = sys_get_temp_dir() . '/moop_page_' . getmypid(); @mkdir($_pd, 0777, true);
$_h = implode("\t", MOOP_PAGE_COLUMNS) . "\n";
$_row = fn($acc, $term, $eco = 'ECO:0001839', $pmid = '24737865', $date = '2021-06-16') =>
        implode("\t", [$acc, $term, $eco, 'PLANA:0000024', 'PLANA:0004504', 'PLANA:0000136', '0000-0003-2569-1939', $pmid, $date]) . "\n";
file_put_contents("$_pd/t.tsv", $_h
    . $_row('DN293829', 'PLANA:0000016: pharynx')
    . $_row('DN293829', 'PLANA:0000016: pharynx', 'ECO:0001839', '24737865', 'Wed Jun 16 18:34:23 2021')   // same curation, other date form
    . $_row('SmedASXL_1', 'PLANA:0000418: head') . $_row('SmedASXL_1', 'PLANA:0000418: head region')        // relabelled term: same curation
    . $_row('BK010975,', 'PLANA:0000105: secretory cell')
    . $_row('26711341', 'PLANA:0000429: neoblast', 'ECO:0001839', '26711341')
    . $_row('X1', 'PLANA:0000037: old eye') . $_row('X2', 'PLANA:0009999: made up') . $_row('X3', 'PLANA:0000016', 'Experimental Evidence')
    . $_h . "too\tfew\tcolumns\n");
$_known = ['PLANA:0000016' => ['obsolete' => 0, 'replaced_by' => null], 'PLANA:0000418' => ['obsolete' => 0, 'replaced_by' => null],
           'PLANA:0000105' => ['obsolete' => 0, 'replaced_by' => null], 'PLANA:0000429' => ['obsolete' => 0, 'replaced_by' => null],
           'PLANA:0000037' => ['obsolete' => 1, 'replaced_by' => 'PLANA:0000036']];
$_pf = "$_pd/anatomy_expression.sqlite";
$_r = moop_page_build_from_file('Test', "$_pd/t.tsv", $_known, ['24737865' => ['title' => 'T', 'authors' => 'A', 'journal' => 'J', 'year' => '2014']], 'test', $_pf);
ok($_r['ok'] && $_r['counts']['rows_read'] === 9 && $_r['counts']['curations'] === 7,
   'build: 9 rows read, the 2 entered-twice curations kept once (' . json_encode($_r['counts']) . ')');
$_rv = $_r['review'];
ok(isset($_rv['duplicate curation (kept once)']) && array_sum($_rv['duplicate curation (kept once)']) === 2,
   'review: duplicates counted (a different date form or term label is still the same curation)');
ok(isset($_rv['accession has punctuation or a space']['BK010975,']) && isset($_rv["accession is the paper's PMID (no sequence)"]['26711341']),
   'review: a stray comma, and a PMID in the Accession column, are listed -- and still stored as curated');
ok(isset($_rv['obsolete term (search follows its replacement)']['PLANA:0000037 -> PLANA:0000036']) && isset($_rv['term not in the anatomy ontologies']['PLANA:0009999'])
   && isset($_rv['evidence is not an ECO code']['Experimental Evidence']) && isset($_rv['extra header line']) && isset($_rv['wrong number of columns']),
   'review: obsolete and unknown terms, a non-ECO evidence code, a stray header and a short row are all listed');
$_pdb = new PDO('sqlite:' . $_pf, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
ok((int) $_pdb->query("SELECT copies FROM curation WHERE accession = 'DN293829'")->fetchColumn() === 2
   && $_pdb->query("SELECT accession FROM curation WHERE accession LIKE 'BK010975%'")->fetchColumn() === 'BK010975,',
   'build: the twice-entered curation says copies = 2; the comma is kept as curated (never "fixed")');
$_pdb = null;
// Search by publication: PMID, or words that must all appear (any author, accents optional).
ok(moop_page_fold('Sánchez Alvarado, Cebrià, Núñez, Groß') === 'sanchez alvarado, cebria, nunez, gross',
   'fold: lower case, accents dropped -- "sanchez" finds Sánchez');
$_pcfg = ConfigManager::getInstance(); $_prp = new ReflectionProperty($_pcfg, 'config'); $_prp->setAccessible(true);
$_psaved = $_prp->getValue($_pcfg); $_pc = $_psaved; $_pc['organism_data'] = $_pd; $_prp->setValue($_pcfg, $_pc);
@mkdir("$_pd/Test"); copy($_pf, "$_pd/Test/anatomy_expression.sqlite");
$_pubs = ['24737865' => ['title' => 'Pharynx genes', 'authors' => 'Adler CE et al.', 'authors_all' => 'Adler CE, Seidel CW, Sánchez Alvarado A, Pearson BJ', 'journal' => 'eLife', 'year' => '2014']];
moop_page_build_from_file('Test', "$_pd/t.tsv", $_known, $_pubs, 'test', "$_pd/Test/anatomy_expression.sqlite");
ok(count(moop_page_find_publications('Test', '24737865')) === 1 && count(moop_page_find_publications('Test', 'PMID 24737865')) === 1,
   'publications: a PubMed ID finds its paper');
ok(count(moop_page_find_publications('Test', 'sanchez alvarado')) === 1 && count(moop_page_find_publications('Test', 'pearson 2014')) === 1,
   'publications: any author, not only the first; accents optional; year counts as a word');
ok(moop_page_find_publications('Test', 'pearson 2019') === [] && moop_page_find_publications('Test', '50%_') === [],
   'publications: every word must match; LIKE wildcards are plain text');
$_s = moop_page_search('Test', null, ['pmid' => '24737865']);
ok($_s['total'] === 6 && moop_page_search('Test', null, [])['total'] === 0,
   'search: a paper alone is a search; no term and no paper is not');
$_prp->setValue($_pcfg, $_psaved);
$_before = md5_file($_pf);
file_put_contents("$_pd/bad.tsv", "Accession\tTerm\n");
ok(!moop_page_build_from_file('Test', "$_pd/bad.tsv", [], [], '', $_pf)['ok'] && md5_file($_pf) === $_before,
   'build: a table without the 9 PAGE columns is refused; the previous file stays');
exec('rm -rf ' . escapeshellarg($_pd));

// ----------------------------------------------------------------------------
group('BLAST database list: a transcriptome\'s "genome" is not offered beside its own transcripts');
require_once "$BASE/lib/blast_functions.php";
$_bd = sys_get_temp_dir() . '/moop_bdb_' . getmypid();
foreach (['tx/gs', 'tx/gsprot', 'real/gs'] as $_d) @mkdir("$_bd/$_d", 0777, true);
foreach (['tx', 'real'] as $_a) { file_put_contents("$_bd/$_a/genome.fa", ">c1\nACGT\n"); file_put_contents("$_bd/$_a/genome.fa.fai", "c1\t4\t4\t4\t5\n"); }
file_put_contents("$_bd/tx/genome.json", '{"genome_kind": "transcripts"}');
file_put_contents("$_bd/real/genome.json", '{"genome_kind": "genome"}');
file_put_contents("$_bd/tx/gs/transcript.nt.fa", ">t1\nACGT\n"); file_put_contents("$_bd/real/gs/transcript.nt.fa", ">t1\nACGT\n");
file_put_contents("$_bd/tx/gsprot/protein.aa.fa", ">p1\nMK\n");
$_bt = fn($p) => array_column(getBlastDatabases($p), 'seq_type');
ok(!in_array('genome', $_bt("$_bd/tx/gs"), true) && in_array('transcript', $_bt("$_bd/tx/gs"), true),
   'a transcriptome (genome_kind transcripts) with its own transcript database: the duplicate "Genome" is not listed');
ok(in_array('genome', $_bt("$_bd/real/gs"), true), 'a real genome is still listed');
ok(in_array('genome', $_bt("$_bd/tx/gsprot"), true), 'a transcriptome whose gene set has no nucleotide database keeps the genome copy (nothing becomes unsearchable)');
exec('rm -rf ' . escapeshellarg($_bd));

// ----------------------------------------------------------------------------
group('Crosswalk (Rosetta Stone): any ID -> its reference gene, linked when the gene is in MOOP');
require_once "$BASE/lib/crosswalk.php";
$_xd = sys_get_temp_dir() . '/moop_xw_' . getmypid(); @mkdir($_xd, 0777, true);
$_xh = "seq_id\tref_id\tseq_id_source\n";
file_put_contents("$_xd/h1.mapping", $_xh . "DN293829\th1SMcG0000008\tncbi\nSMED30000001\th1SMcG0000008\tsmed_20140614\nX\t\"NA\"\tncbi\nbad row\n");
file_put_contents("$_xd/h2.mapping", $_xh . "DN293829\th2SMcG0000005\tncbi\nOnlyH2\th2SMcG0000099\tncbi\n");
file_put_contents("$_xd/smed.mapping", $_xh . "dd_Smed_v4_12_0_1\tSMED30005911\tdd_Smed_v4\n");
$_xf = "$_xd/crosswalk.sqlite";
$_r = moop_crosswalk_build_from_files('Test', ['H1' => "$_xd/h1.mapping", 'H2' => "$_xd/h2.mapping", 'SMED' => "$_xd/smed.mapping"], $_xf);
ok($_r['ok'] && $_r['counts']['rows'] === 5 && $_r['skipped'] === 2, 'build: mappings loaded; "NA" and malformed rows skipped (' . json_encode($_r['counts']) . ')');
$_before = md5_file($_xf);
file_put_contents("$_xd/bad.mapping", "a\tb\n");
ok(!moop_crosswalk_build_from_files('Test', ['H1' => "$_xd/bad.mapping"], $_xf)['ok'] && md5_file($_xf) === $_before,
   'build: a file without the seq_id/ref_id/seq_id_source header is refused; the previous file stays');
// Lookups through the normal path: organism_data -> the temp dir, a config naming the hubs.
$_xc = ConfigManager::getInstance(); $_xrp = new ReflectionProperty($_xc, 'config'); $_xrp->setAccessible(true);
$_xs = $_xrp->getValue($_xc); $_xn = $_xs; $_xn['organism_data'] = $_xd;
$_xn['crosswalk'] = ['Test' => ['folder' => $_xd, 'hubs' => ['H1' => ['file' => 'h1.mapping', 'assembly' => 'asmH1', 'gene_set' => 'gsH1'],
                                                             'SMED' => ['file' => 'smed.mapping', 'assembly' => 'smed', 'gene_set' => 'smed'],
                                                             'H2' => ['file' => 'h2.mapping']]]];
$_xrp->setValue($_xc, $_xn); @mkdir("$_xd/Test"); rename($_xf, "$_xd/Test/crosswalk.sqlite");
$_g = moop_crosswalk_genes('Test', ['dn293829']);
ok(count($_g['dn293829'] ?? []) === 2, 'lookup: case-insensitive, and an accession can reach several hubs');
$_l = moop_crosswalk_gene_links('Test', ['DN293829', 'OnlyH2', 'dd_Smed_v4_12_0_1', 'nothing']);
ok(($_l['dn293829']['show'][0]['id'] ?? '') === 'h1SMcG0000008' && count($_l['dn293829']['show']) === 1
   && strpos($_l['dn293829']['show'][0]['url'], 'tools/parent.php?organism=Test&uniquename=h1SMcG0000008&assembly=asmH1&gene_set=gsH1') !== false,
   'links: the preferred hub (h1) is shown, linked to its MOOP gene page');
ok(($_l['dd_smed_v4_12_0_1']['show'][0]['id'] ?? '') === 'SMED30005911' && !$_l['dd_smed_v4_12_0_1']['show'][0]['external'],
   'links: no h1 gene -> the SMED3 transcript, also a MOOP gene page');
ok(($_l['onlyh2']['show'][0]['external'] ?? false) === true && strpos($_l['onlyh2']['show'][0]['url'], 'parasite.wormbase.org') !== false,
   'links: a hub not loaded in MOOP (h2) links out to WormBase ParaSite');
ok(!isset($_l['nothing']), 'links: an accession with no mapping gets none');
ok(moop_crosswalk_check('Test') === '', 'check: a file in the documented format (docs/CROSSWALK_FORMAT.md) passes');
@mkdir("$_xd/Bad"); copy("$_xd/Test/crosswalk.sqlite", "$_xd/Bad/crosswalk.sqlite");
$_xdb = new PDO('sqlite:' . "$_xd/Bad/crosswalk.sqlite"); $_xdb->exec("DELETE FROM meta WHERE key = 'format'"); $_xdb = null;
ok(strpos(moop_crosswalk_check('Bad'), "meta 'format'") === 0 && moop_crosswalk_open('Bad') === null,
   'check: a shipped file without format crosswalk/1 is refused, with the reason');
ok(moop_crosswalk_check('NoSuchOrganism') === '' && moop_crosswalk_open('NoSuchOrganism') === null,
   'check: no file at all is not an error (nothing to use)');
// The main search's fallback: a word that found nothing may be an ID the crosswalk maps to a gene.
$_hh = moop_crosswalk_search_hint('Test', ' SMED30000001 ');
ok(count($_hh) === 1 && $_hh[0]['id'] === 'h1SMcG0000008' && !$_hh[0]['external'], 'search hint: a mapped ID names its gene (everything open)');
ok((moop_crosswalk_search_hint('Test', '"smed30000001"')[0]['id'] ?? '') === 'h1SMcG0000008', 'search hint: quotes and case do not matter');
ok(moop_crosswalk_search_hint('Test', 'SMED30000001 kinase') === [] && moop_crosswalk_search_hint('Test', 'ab') === [],
   'search hint: only for ONE ID-like word');
ok(moop_crosswalk_search_hint('NoSuchOrganism', 'SMED30000001') === [], 'search hint: no crosswalk, no hint');
// The ID Translator (tools/crosswalk.php). Gene hubs = hubs with a 'transcripts' source.
$_xn['crosswalk']['Test']['hubs']['H1']['transcripts'] = 'h1_tx';
$_xn['crosswalk']['Test']['hubs']['H2']['transcripts'] = 'h2_tx';
$_xn['crosswalk']['Test']['always_show'] = ['smed_20140614'];
$_xn['crosswalk']['Test']['sources'] = ['smed_20140614' => ['label' => 'SMED3', 'assembly' => 'smed', 'gene_set' => 'smed'],
                                        'ncbi' => ['label' => 'NCBI', 'url' => 'https://www.ncbi.nlm.nih.gov/nuccore/{id}'],
                                        'bad' => ['label' => 'Bad', 'url' => 'javascript:alert({id})']];
$_xrp->setValue($_xc, $_xn);
$_t = moop_crosswalk_translate('Test', ['DN293829', 'nothing'], ['smed_20140614']);
ok($_t['rows'][0]['ref_id'] === 'h1SMcG0000008' && $_t['rows'][0]['mapped']['id'] === 'SMED30000001'
   && $_t['not_found'] === ['nothing'], 'translator: an id -> its gene -> the same gene\'s id in the ticked source; unknown ids listed');
// Its h2 gene has no id in the ticked source: it still gets a row, "to" empty -- it used to vanish
// (82 of 38,633 dd_Smed_v4 ids missing from a whole-set file, 2026-12-08).
ok(count($_t['rows']) === 2 && $_t['rows'][1]['hub'] === 'H2' && $_t['rows'][1]['mapped'] === null && $_t['rows'][1]['mapped_source'] === '',
   'translator: a gene with no id in the ticked sources keeps its row (to side empty), never dropped');
ok(($_t['rows'][0]['always']['smed_20140614'][0]['id'] ?? '') === 'SMED30000001', 'translator: the always-shown source is filled for every gene');
$_t = moop_crosswalk_translate('Test', ['dn293829'], []);
ok(array_column($_t['rows'], 'hub') === ['H1', 'H2'] && $_t['rows'][0]['query'] === 'DN293829',
   'translator: nothing ticked -> one row per reference gene (h1 and h2), the id as stored');
// An id reaching BOTH a gene hub and the SMED3 hub: only the gene appears (the SMED3 id is in the
// always-shown column already). A second small crosswalk, since the first has no such id.
@mkdir("$_xd/Test2");
file_put_contents("$_xd/t2h1.mapping", $_xh . "EST1\th1G1\tncbi\nSMED1\th1G1\tsmed_20140614\n");
file_put_contents("$_xd/t2smed.mapping", $_xh . "EST1\tSMED1\tncbi\n");
moop_crosswalk_build_from_files('Test2', ['H1' => "$_xd/t2h1.mapping", 'SMED' => "$_xd/t2smed.mapping"], "$_xd/Test2/crosswalk.sqlite");
$_xn['crosswalk']['Test2'] = ['hubs' => ['H1' => ['transcripts' => 'h1_tx'], 'SMED' => []]];
$_xrp->setValue($_xc, $_xn);
ok(array_column(moop_crosswalk_translate('Test2', ['EST1'], [])['rows'], 'ref_id') === ['h1G1'],
   'translator: an id reaching a gene hub AND the SMED3 hub shows only the gene');
$_t = moop_crosswalk_translate('Test', ['dd_Smed_v4_12_0_1'], []);
ok(count($_t['rows']) === 1 && $_t['rows'][0]['hub'] === 'SMED', 'translator: an id reaching no gene hub falls back to the other hub (SMED3)');
ok(moop_crosswalk_translate('Test', ['DN293829'], [], 1)['capped'] === true, 'translator: the row cap is reported, never silent');
ok(strpos(moop_crosswalk_id_link('Test', 'smed_20140614', 'SMED30000001')['url'], 'tools/parent.php') !== false,
   'translator: a source loaded here links to its MOOP gene page');
ok(moop_crosswalk_id_link('Test', 'ncbi', 'A B')['url'] === 'https://www.ncbi.nlm.nih.gov/nuccore/A%20B'
   && moop_crosswalk_id_link('Test', 'bad', 'x')['url'] === '' && moop_crosswalk_id_link('Test', 'unknown', 'x')['url'] === '',
   'translator: outside links only over https, id escaped; unknown source = plain text');
$_xn['crosswalk']['Test']['source_groups'] = ['est' => 'ESTs', 'site' => 'On this site', 'empty' => 'Nothing here'];
$_xn['crosswalk']['Test']['sources']['ncbi']['group'] = 'est';
$_xn['crosswalk']['Test']['sources']['smed_20140614']['group'] = 'site';
$_xrp->setValue($_xc, $_xn);
$_sg = moop_crosswalk_source_groups('Test');
ok(array_column($_sg, 'key') === ['est', 'site', '_other'] && array_keys($_sg[2]['sources']) === ['dd_Smed_v4']
   && $_sg[1]['sources'] === ['smed_20140614' => 'SMED3'],
   'translator source list: configured groups in order, empty groups left out, unlisted sources under Other');
// "no gene" for a GENE id: the crosswalk aligns transcripts, so a gene id is never in `unlinked` itself;
// its transcripts' row is used (170 Smed anatomy genes were "not in the reference data", 2026-11-19).
$_xdb = new PDO('sqlite:' . "$_xd/Test/crosswalk.sqlite");
$_xdb->exec('CREATE TABLE unlinked (accession TEXT NOT NULL, accession_lc TEXT NOT NULL, source TEXT NOT NULL, reason TEXT NOT NULL,
             assembly TEXT, seqid TEXT, start INTEGER, "end" INTEGER, strand TEXT)');
$_xdb->exec("INSERT INTO unlinked VALUES ('GeneA_1', 'genea_1', 'ncbi', 'not_coding', NULL, NULL, NULL, NULL, NULL),
             ('GeneA_2', 'genea_2', 'ncbi', 'no_gene_at_locus', '', 'chr7', 500, 900, '+'),
             ('Direct', 'direct', 'ncbi', 'did_not_align', NULL, NULL, NULL, NULL, NULL)"); $_xdb = null;
$_odb = new PDO('sqlite:' . "$_xd/Test/organism.sqlite");
$_odb->exec('CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, feature_type TEXT, parent_feature_id INTEGER)');
$_odb->exec("INSERT INTO feature VALUES (1, 'GeneA', 'gene', NULL), (2, 'GeneA_1', 'mRNA', 1), (3, 'GeneA_2', 'mRNA', 1),
             (4, 'GeneB', 'gene', NULL), (5, 'GeneB_1', 'mRNA', 4)"); $_odb = null;
$_u = moop_crosswalk_unlinked('Test', ['GeneA', 'Direct', 'GeneB']);
ok(($_u['genea']['via'] ?? '') === 'GeneA_2' && $_u['genea']['seqid'] === 'chr7'
   && strpos(moop_crosswalk_unlinked_reason($_u['genea']), 'Its transcript GeneA_2') === 0
   && ($_u['direct']['reason'] ?? '') === 'did_not_align' && !isset($_u['direct']['via']) && !isset($_u['geneb']),
   'crosswalk no-gene: a gene id takes its transcript\'s unlinked row (located one first, named); direct ids unchanged; no row -> absent');
// Admin -> Rosetta Stone saves 'crosswalk_display': what people see, never the hubs or the build folder.
$_dc = moop_crosswalk_display_check(['Test' => ['name' => ' Rosetta ', 'source_groups' => ['est' => 'ESTs'],
        'sources' => ['ncbi' => ['group' => 'est', 'url' => 'https://www.ncbi.nlm.nih.gov/nuccore/{id}'],
                      'smed_20140614' => ['assembly' => 'smed', 'gene_set' => 'smed']], 'always_show' => ['smed_20140614']]]);
ok(is_array($_dc) && $_dc['Test']['name'] === 'Rosetta', 'Rosetta Stone settings: a valid set is accepted (and tidied)');
foreach ([
    'the hubs'          => ['Test' => ['hubs' => ['H1' => ['file' => '/etc/passwd']]]],
    'the build folder'  => ['Test' => ['folder' => '/etc']],
    'an http link'      => ['Test' => ['sources' => ['ncbi' => ['url' => 'http://x/{id}']]]],
    'a link without {id}' => ['Test' => ['sources' => ['ncbi' => ['url' => 'https://x/']]]],
    'a javascript link' => ['Test' => ['sources' => ['ncbi' => ['about' => 'javascript:alert(1)']]]],
    'a gene page AND a link' => ['Test' => ['sources' => ['ncbi' => ['url' => 'https://x/{id}', 'assembly' => 'a', 'gene_set' => 'b']]]],
    'a group that is gone' => ['Test' => ['source_groups' => ['a' => 'A'], 'sources' => ['ncbi' => ['group' => 'b']]]],
    'a bad source name' => ['Test' => ['sources' => ['../x' => []]]],
] as $_why => $_bad) {
    ok(is_string(moop_crosswalk_display_check($_bad)), 'Rosetta Stone settings refused: ' . $_why);
}
$_xn['crosswalk_display'] = ['Test' => ['name' => 'Renamed', 'sources' => ['ncbi' => ['label' => 'GenBank']]]];
$_xrp->setValue($_xc, $_xn);
$_ov = moop_crosswalk_sources();
ok(($_ov['Test']['name'] ?? '') === 'Renamed' && isset($_ov['Test']['hubs']['H1']) && moop_crosswalk_source_list('Test')['ncbi'] === 'GenBank',
   'saved settings change what people see; the hubs stay as configured');
$_xn['crosswalk_display']['Test']['folder'] = '/etc';   // a hand-edited file trying to set the build folder
$_xrp->setValue($_xc, $_xn);
ok(moop_crosswalk_sources()['Test']['folder'] === $_xd && (moop_crosswalk_sources()['Test']['name'] ?? '') !== 'Renamed',
   'a saved value can never set the build folder: an invalid saved value is ignored whole (the admin page says so)');
unset($_xn['crosswalk_display']);
unset($_xn['crosswalk']['Test']['folder']); $_xrp->setValue($_xc, $_xn);
ok(moop_crosswalk_build('Test')['ok'] === false && strpos(moop_crosswalk_build('Test')['error'], "no 'folder'") !== false
   && isset(moop_crosswalk_sources()['Test']),
   'a crosswalk without a build folder still works (built elsewhere); only a local build needs the folder');
// Access (docs/security/DATA_ACCESS_RULES.md, "Crosswalk rows"): a private gene set's ids, and every mapping through a
// private reference gene, are LEFT OUT of every crosswalk read -- not merely unlinked. Gene set gsH1
// (hub H1) is public; smed (hub SMED + source smed_20140614) belongs to a lab group only.
$_xsess = $_SESSION ?? [];
@mkdir("$_xd/meta"); @mkdir("$_xd/Test/asmH1/gsH1", 0777, true); @mkdir("$_xd/Test/smed/smed", 0777, true);
touch("$_xd/Test/organism.sqlite");
file_put_contents("$_xd/meta/organism_assembly_groups.json", json_encode([
    ['organism' => 'Test', 'assembly' => 'asmH1', 'gene_set' => 'gsH1', 'groups' => ['PUBLIC']],
    ['organism' => 'Test', 'assembly' => 'smed', 'gene_set' => 'smed', 'groups' => ['Lab']]]));
$_xn['metadata_path'] = "$_xd/meta"; $_xrp->setValue($_xc, $_xn);
$_SESSION = ['access_level' => 'PUBLIC'];
ok(moop_crosswalk_genes('Test', ['dd_Smed_v4_12_0_1']) === [] && moop_crosswalk_search_hint('Test', 'dd_Smed_v4_12_0_1') === [],
   'access: an id reaching only a private gene set maps to nothing (lookup and search hint)');
$_t = moop_crosswalk_translate('Test', ['SMED30000001', 'DN293829'], []);
ok($_t['not_found'] === ['SMED30000001'] && array_column($_t['rows'], 'hub') === ['H1', 'H2'] && ($_t['rows'][0]['always']['smed_20140614'] ?? null) === [],
   'access: translator -- a private gene set\'s id reads as not found, and its ids leave the always-shown column');
ok(moop_crosswalk_id_link('Test', 'smed_20140614', 'SMED30000001')['url'] === '',
   'access: a private gene set\'s id is never linked to its gene page (the second wall behind the reads)');
ok(moop_crosswalk_search_hint('Test', 'SMED30000001') === [],
   'access: search hint -- an id known only through a private gene set names no gene');
ok(count(moop_crosswalk_search_hint('Test', 'DN293829')) === 1 && (moop_crosswalk_search_hint('Test', 'OnlyH2')[0]['external'] ?? false) === true,
   'access: search hint -- a public gene, and a gene outside MOOP (public link-out), are still named');
ok(array_column(moop_crosswalk_members('Test', ['h1SMcG0000008']), 'accession') === ['DN293829'],
   'access: gene page "Same gene" list -- the private gene set\'s id is left out, the public EST stays');
ok(!isset(moop_crosswalk_source_list('Test')['smed_20140614']), 'access: a private gene set is not offered as a source to translate into');
// "see alignments" (2026-12-08): the genome browser at the reference gene with the From and To IDs'
// mapping tracks on -- only when the viewer would see every one of those tracks. Track ids are
// rosettastone_<hub GENE SET>_<source> (hub H1's gene set is gsH1), as the rosettastone workflow writes them.
@mkdir("$_xd/meta/jbrowse2-configs/tracks/Test/asmH1/gff", 0777, true);
file_put_contents("$_xd/Test/asmH1/gsH1/feature_coords.tsv", "h1SMcG0000008\th1SMcG0000008\tchr1\t1000\t3000\t+\n");
$_bt = fn($src, $lvl) => file_put_contents("$_xd/meta/jbrowse2-configs/tracks/Test/asmH1/gff/rosettastone_gsH1_$src.json",
    json_encode(['trackId' => "tr_$src", 'metadata' => ['management_track_id' => "rosettastone_gsH1_$src", 'access_level' => $lvl]]));
$_bt('ncbi', 'ADMIN'); $_bt('dd', 'PUBLIC');
$_br = fn($from, $to, $hub = 'H1') => ['hub' => $hub, 'ref_id' => 'h1SMcG0000008', 'query_source' => $from, 'mapped_source' => $to];
$_bl = moop_crosswalk_browser_links('Test', [$_br('dd', ''), $_br('dd', 'ncbi'), $_br('dd', 'h1_tx'), $_br('dd', 'gsH1', 'H2'), $_br('dd', 'nosuch')]);
ok(strpos($_bl[0], 'jbrowse2.php?organism=Test&assembly=asmH1&loc=chr1%3A500-3500&sessionTrackId=tr_dd') !== false
   && $_bl[1] === '' && strpos($_bl[2], 'sessionTrackId=tr_dd') !== false && strpos($_bl[2], 'h1_tx') === false
   && $_bl[3] === '' && $_bl[4] === '',
   'see alignments: gene locus + margin, the From track on; none when a track is restricted (ncbi = admins), missing, or the hub is not here; the hub\'s own transcripts need no track');
$_SESSION = ['access_level' => 'ADMIN', 'username' => 'admin'];
ok(strpos(moop_crosswalk_browser_links('Test', [$_br('dd', 'ncbi')])[0], 'sessionTrackId=tr_dd%2Ctr_ncbi') !== false,
   'see alignments: an admin, who sees the restricted track, gets both tracks');
$_SESSION = ['access_level' => 'PUBLIC'];
file_put_contents("$_xd/meta/organism_assembly_groups.json", json_encode([
    ['organism' => 'Test', 'assembly' => 'asmH1', 'gene_set' => 'gsH1', 'groups' => ['Lab']]]));
$_SESSION = ['access_level' => 'PUBLIC', 'username' => 'fresh-memo'];
ok(moop_crosswalk_genes('Test', ['OnlyH2', 'DN293829']) === [],
   'access: with the whole organism private, outside data (ESTs, a hub not loaded here) is hidden too');
$_SESSION = ['access_level' => 'ADMIN', 'username' => 'admin'];
ok(count(moop_crosswalk_genes('Test', ['dd_Smed_v4_12_0_1', 'DN293829'])) === 2 && isset(moop_crosswalk_source_list('Test')['smed_20140614'])
   && moop_crosswalk_translate('Test', ['SMED30000001'], [])['not_found'] === [],
   'access: an admin sees every gene set');
// crosswalk/2 (compute, 2026-12-08): map = primary ids only; other names in `alias` (synonym | group).
@mkdir("$_xd/Test3");
file_put_contents("$_xd/t3h1.mapping", $_xh . "dd_Smed_v4_3_0_1\tG1\tdd_Smed_v4\ndd_Smed_v4_19_0_1\tG2\tdd_Smed_v4\ndd_Smed_v4_19_0_2\tG3\tdd_Smed_v4\n"
                                     . "SMEST1.1\tG1\tdd_Smes_v2\nSMEST2.1\tG2\tdd_Smes_v2\n");
moop_crosswalk_build_from_files('Test3', ['H1' => "$_xd/t3h1.mapping"], "$_xd/Test3/crosswalk.sqlite");
$_xdb = new PDO('sqlite:' . "$_xd/Test3/crosswalk.sqlite");
$_xdb->exec("UPDATE meta SET value = 'crosswalk/2' WHERE key = 'format'");
$_xdb->exec('CREATE TABLE alias (alias TEXT NOT NULL, alias_lc TEXT NOT NULL, accession TEXT NOT NULL, source TEXT NOT NULL, kind TEXT NOT NULL, rule TEXT)');
$_xdb->exec('CREATE INDEX a_alias ON alias (alias_lc)'); $_xdb->exec('CREATE INDEX a_acc ON alias (accession, source)');
$_xdb->exec("INSERT INTO alias VALUES ('dd_3_0_1', 'dd_3_0_1', 'dd_Smed_v4_3_0_1', 'dd_Smed_v4', 'synonym', 'r'),
             ('dd_19', 'dd_19', 'dd_Smed_v4_19_0_1', 'dd_Smed_v4', 'group', 'truncate'),
             ('dd_19', 'dd_19', 'dd_Smed_v4_19_0_2', 'dd_Smed_v4', 'group', 'truncate'),
             ('dd_7_0_1', 'dd_7_0_1', 'dd_Smed_v4_7_0_1', 'dd_Smed_v4', 'synonym', 'r')");
$_xdb->exec('CREATE TABLE unlinked (accession TEXT NOT NULL, accession_lc TEXT NOT NULL, source TEXT NOT NULL, reason TEXT NOT NULL,
             assembly TEXT, seqid TEXT, start INTEGER, "end" INTEGER, strand TEXT)');
$_xdb->exec("INSERT INTO unlinked VALUES ('dd_Smed_v4_7_0_1', 'dd_smed_v4_7_0_1', 'dd_Smed_v4', 'did_not_align', NULL, NULL, NULL, NULL, NULL)");
// The ZFIN check (Danio's crosswalk, 2026-12-11): this pair's two sources name different ZFIN genes.
$_xdb->exec('CREATE TABLE zfin_mismatch (accession TEXT NOT NULL, source TEXT NOT NULL, ref_id TEXT NOT NULL, hub TEXT NOT NULL,
             ensembl_gene TEXT NOT NULL, name_this_source TEXT, zfin_this_source TEXT NOT NULL, name_hub TEXT, zfin_hub TEXT NOT NULL, kind TEXT NOT NULL)');
$_xdb->exec("INSERT INTO zfin_mismatch VALUES ('dd_Smed_v4_3_0_1', 'dd_Smed_v4', 'G1', 'H1', 'ENSDARG1', 'abc1', 'ZDB-GENE-1', 'abc2', 'ZDB-GENE-2', 'newer_zfin')");
$_xdb = null;
@mkdir("$_xd/Bad2"); copy("$_xd/Test3/crosswalk.sqlite", "$_xd/Bad2/crosswalk.sqlite");
$_xdb = new PDO('sqlite:' . "$_xd/Bad2/crosswalk.sqlite"); $_xdb->exec('DROP INDEX a_acc'); $_xdb = null;
$_xn['crosswalk']['Test3'] = ['hubs' => ['H1' => ['transcripts' => 'h1_tx']]];
$_xn['crosswalk']['Bad2']  = ['hubs' => ['H1' => []]];
$_xrp->setValue($_xc, $_xn);
ok(moop_crosswalk_check('Test3') === '' && moop_crosswalk_format('Test3') === 'crosswalk/2' && strpos(moop_crosswalk_check('Bad2'), 'a_acc') !== false,
   'crosswalk/2: accepted; an alias table without its index is refused with the reason');
ok(array_column(moop_crosswalk_genes('Test3', ['DD_3_0_1'])['dd_3_0_1'] ?? [], 'ref_id') === ['G1']
   && array_column(moop_crosswalk_genes('Test3', ['dd_19'])['dd_19'] ?? [], 'ref_id') === ['G2', 'G3'],
   'crosswalk/2: a synonym reaches its id\'s gene; a group name reaches every member\'s gene (records citing it keep working)');
$_t = moop_crosswalk_translate('Test3', ['dd_3_0_1'], ['dd_Smed_v4', 'dd_Smes_v2']);
ok(array_unique(array_column($_t['rows'], 'query')) === ['dd_Smed_v4_3_0_1'] && $_t['rows'][0]['typed'] === 'dd_3_0_1' && $_t['rows'][0]['typed_as'] === 'synonym'
   && array_map(fn($r) => $r['mapped']['id'], $_t['rows']) === ['dd_Smed_v4_3_0_1', 'SMEST1.1']
   && ($_t['aliases']['dd_3_0_1'][0]['ids'] ?? []) === ['dd_Smed_v4_3_0_1'] && $_t['not_found'] === [],
   'crosswalk/2 translator: a synonym translates as its stored id; the "to" side lists primary ids only, no alias spellings');
$_t = moop_crosswalk_translate('Test3', ['dd_19'], []);
ok(array_column($_t['rows'], 'query') === ['dd_Smed_v4_19_0_1', 'dd_Smed_v4_19_0_2'] && array_column($_t['rows'], 'ref_id') === ['G2', 'G3']
   && ($_t['aliases']['dd_19'][0]['kind'] ?? '') === 'group' && ($_t['aliases']['dd_19'][0]['genes'] ?? []) === ['H1' => 2],
   'crosswalk/2 translator: a locus name gives one row per member, and says it spans 2 genes -- never one gene');
$_m = moop_crosswalk_members('Test3', ['G1']);
ok(array_column($_m, 'accession') === ['dd_3_0_1', 'dd_Smed_v4_3_0_1', 'SMEST1.1'] && ($_m[0]['alias_of'] ?? '') === 'dd_Smed_v4_3_0_1'
   && array_column(moop_crosswalk_members('Test3', ['G1'], false), 'accession') === ['dd_Smed_v4_3_0_1', 'SMEST1.1'],
   'crosswalk/2 members: a gene\'s ids include their other names (for records), or primary ids only on request');
$_u = moop_crosswalk_unlinked('Test3', ['dd_7_0_1']);
ok(($_u['dd_7_0_1']['via'] ?? '') === 'dd_Smed_v4_7_0_1' && $_u['dd_7_0_1']['alias_kind'] === 'synonym' && $_u['dd_7_0_1']['reason'] === 'did_not_align',
   'crosswalk/2 "no gene": an alias takes the reason of the id it names');
$_t = moop_crosswalk_translate('Test3', ['dd_3_0_1', 'dd_7_0_1'], ['dd_Smes_v2']);
$_tsv = explode("\n", moop_crosswalk_translate_tsv('Test3', $_t, [], true, ['not_found' => ['dd_7_0_1' => $_u['dd_7_0_1']]]));
$_h = explode("\t", $_tsv[0]); $_r1 = array_combine($_h, explode("\t", $_tsv[1])); $_r2 = array_combine($_h, explode("\t", $_tsv[2]));
ok(array_slice($_h, 4, 3) === ['from_id', 'typed_id', 'typed_id_kind'] && $_r1['from_id'] === 'dd_Smed_v4_3_0_1' && $_r1['typed_id'] === 'dd_3_0_1'
   && $_r1['typed_id_kind'] === 'synonym' && $_r2['from_id'] === 'dd_Smed_v4_7_0_1' && $_r2['typed_id'] === 'dd_7_0_1' && $_r2['no_gene_reason'] !== '',
   'crosswalk/2 TSV: typed_id + typed_id_kind after from_id, also on the no-gene rows');
ok(strpos(moop_crosswalk_translate_tsv('Test', moop_crosswalk_translate('Test', ['DN293829'], []), [], false), 'typed_id') === false,
   'crosswalk/1 TSV: columns unchanged (no typed_id)');
$_z1 = moop_crosswalk_translate('Test3', ['dd_3_0_1'], []);
$_z2 = moop_crosswalk_translate('Test3', ['SMEST1.1', 'SMEST2.1'], ['dd_Smed_v4']);
$_z2f = array_map(fn($r) => count($r['zfin']), $_z2['rows']);
ok(($_z1['rows'][0]['zfin'][0]['zdb'] ?? '') === 'ZDB-GENE-1' && ($_z1['rows'][0]['zfin'][0]['hub_zdb'] ?? []) === ['ZDB-GENE-2']
   && array_sum($_z2f) === 1 && $_z2['rows'][array_search(1, $_z2f, true)]['mapped']['id'] === 'dd_Smed_v4_3_0_1',
   'ZFIN check: a pair whose sources name different ZFIN genes is flagged, typed side or "to" side; other rows are not');
$_zt = explode("\n", moop_crosswalk_translate_tsv('Test3', $_z1, [], false));
$_zr = array_combine(explode("\t", $_zt[0]), explode("\t", $_zt[1]));
ok(strpos($_zr['zfin_disagrees'] ?? '', 'ZDB-GENE-1') !== false && strpos($_zr['zfin_disagrees'], 'different ZFIN gene, abc2 (ZDB-GENE-2)') !== false
   && strpos(moop_crosswalk_translate_tsv('Test', moop_crosswalk_translate('Test', ['DN293829'], []), [], false), 'zfin_disagrees') === false
   && strpos(moop_crosswalk_pairs_tsv('Test3', $_z1, false), 'ZFIN does not match') !== false,
   'ZFIN check: the API file has a zfin_disagrees column (only where the crosswalk has the check); the download says it in the note');
$_zm = moop_crosswalk_zfin_for_members('Test3', moop_crosswalk_members('Test3', ['G1', 'G2']));
ok(count($_zm) === 1 && $_zm[0]['ref_id'] === 'G1' && strpos(moop_crosswalk_zfin_html($_zm[0]), 'href="https://zfin.org/ZDB-GENE-2"') !== false
   && moop_crosswalk_zfin_for_members('Test', moop_crosswalk_members('Test', ['h1G1'])) === [],
   'ZFIN check: the gene page Rosetta Stone block gets each disagreeing pair once, with ZFIN links; none without the table');
// The downloads (2026-12-08): one row per PAIR of ids, the reference genes joining them in mapped_through.
$_pt = function (array $typed, array $into) {
    $r = moop_crosswalk_translate('Test3', $typed, $into);
    $nf = []; foreach ($r['not_found'] as $id) $nf[$id] = moop_crosswalk_unlinked('Test3', [$id])[mb_strtolower($id)] ?? null;
    $l = explode("\n", trim(moop_crosswalk_pairs_tsv('Test3', $r, (bool) $into, ['not_found' => $nf])));
    $h = explode("\t", array_shift($l));
    return array_map(fn($x) => array_combine($h, explode("\t", $x)), $l);
};
$_p = $_pt(['dd_3_0_1'], ['dd_Smes_v2']);
ok(array_keys($_p[0] ?? []) === ['your_id', 'from_source', 'to_source', 'to_id', 'mapped_through', 'description', 'note']
   && count($_p) === 1 && $_p[0]['your_id'] === 'dd_3_0_1' && $_p[0]['to_id'] === 'SMEST1.1' && $_p[0]['mapped_through'] === 'G1'
   && strpos($_p[0]['note'], '= dd_Smed_v4_3_0_1 (another name') === 0,
   'download: one row per pair (your ID, the matched ID, the genes joining them); a synonym says its main spelling');
$_p = $_pt(['dd_19', 'nonesuch_9'], []);
ok(array_keys($_p[0]) === ['your_id', 'from_source', 'mapped_through', 'description', 'note'] && count($_p) === 2
   && $_p[0]['your_id'] === 'dd_19' && $_p[0]['mapped_through'] === 'G2 G3'
   && strpos($_p[0]['note'], 'dd_Smed_v4_19_0_1, dd_Smed_v4_19_0_2') !== false
   && $_p[1]['your_id'] === 'nonesuch_9' && strpos($_p[1]['note'], 'Not found:') === 0,
   'download: a locus name is ONE id to the reader (its members merged, named in the note); an unknown id says "Not found"');
// An alias in ANOTHER source only links to the stored id (SMU unigenes -> Dresden v4, 2026-12-08): it is
// reported in its own source and as "linked to", never as another name of the Dresden v4 transcript.
$_xdb = new PDO('sqlite:' . "$_xd/Test3/crosswalk.sqlite");
$_xdb->exec("INSERT INTO alias VALUES ('SMU1', 'smu1', 'dd_Smed_v4_3_0_1', 'SMU', 'synonym', 'SMU')"); $_xdb = null;
$_p = $_pt(['SMU1'], ['dd_Smes_v2']);
ok(count($_p) === 1 && $_p[0]['from_source'] === 'SMU' && $_p[0]['to_id'] === 'SMEST1.1'
   && strpos($_p[0]['note'], 'SMU1 is linked to dd_Smed_v4_3_0_1 (dd_Smed_v4)') === 0,
   'download: an alias from another data set keeps its own source and is "linked to" the id, not "another name" for it');
$_t = moop_crosswalk_translate('Test3', ['dd_3_0_1'], ['SMU']);
$_m = moop_crosswalk_members('Test3', ['G1']);
ok(array_values(array_filter(array_map(fn($r) => $r['mapped']['id'] ?? null, $_t['rows']))) === ['SMU1']
   && in_array('SMU', array_column(array_filter($_m, fn($r) => $r['accession'] === 'SMU1'), 'source'), true)
   && !in_array('SMU', array_column(array_filter($_m, fn($r) => $r['accession'] === 'dd_3_0_1'), 'source'), true),
   'a source that exists only as links (SMU proteins): its ids can be translated INTO, and a gene lists them under SMU, '
   . 'while a spelling (dd_3_0_1) stays under its own source');

// A file that describes itself (meta.sources, 2026-12-08): no site_config entry needed. The organism's
// display settings (crosswalk_display, site data) lay over it per source.
@mkdir("$_xd/Self"); copy("$_xd/Test3/crosswalk.sqlite", "$_xd/Self/crosswalk.sqlite");
$_xdb = new PDO('sqlite:' . "$_xd/Self/crosswalk.sqlite");
$_xdb->prepare("INSERT OR REPLACE INTO meta (key, value) VALUES ('sources', ?)")->execute([json_encode([
    'dd_Smed_v4' => ['ids' => 'transcripts', 'label' => 'Dresden v4'],
    'H1'         => ['hub' => true, 'ids' => 'genes', 'assembly' => 'asmH1', 'gene_set' => 'gsH1', 'transcripts' => 'h1_tx', 'label' => 'H1 genes'],
    'GPL1'       => ['ids' => 'probes', 'label' => ''],
    'h1_tx'      => ['ids' => 'transcripts', 'assembly' => 'asmH1', 'gene_set' => 'gsH1', 'label' => 'H1 transcripts'],
])]);
$_xdb->prepare("INSERT OR REPLACE INTO meta (key, value) VALUES ('ambiguous_ids', ?)")->execute([json_encode(['pattern' => '/^contig\d+$/i'])]);
$_xdb = null;
$_xn['crosswalk'] = [];   // nothing in site_config
$_xrp->setValue($_xc, $_xn);
$_e = moop_crosswalk_sources()['Self'] ?? [];
ok(($_e['hubs'] ?? null) === ['H1' => ['assembly' => 'asmH1', 'gene_set' => 'gsH1', 'transcripts' => 'h1_tx']]
   && array_keys($_e['sources']) === ['H1', 'h1_tx', 'dd_Smed_v4', 'GPL1']
   && $_e['sources']['GPL1']['label'] === 'GPL1' && $_e['sources']['GPL1']['group'] === 'array' && $_e['sources']['H1']['group'] === 'site'
   && ($_e['ambiguous_ids']['pattern'] ?? '') === '/^contig\d+$/i',
   'a self-describing file: hubs, gene sets, groups and order from the file alone (hub, its transcripts, site sets, rest); no label = its name');
ok(!isset(moop_crosswalk_sources()['Test3']) && isset(moop_crosswalk_sources()['Self']),
   'a file without meta.sources and no site_config entry is not offered (nothing says what its hubs are)');
$_xn['crosswalk_display'] = ['Self' => ['name' => 'ID Translator', 'sources' => [
    'dd_Smed_v4' => ['label' => 'Rink lab, Dresden v4', 'group' => 'site'],
    'H1'         => ['url' => 'https://example.org/{id}'],
]]];
$_xrp->setValue($_xc, $_xn);
$_e = moop_crosswalk_sources()['Self'] ?? [];
ok($_e['name'] === 'ID Translator' && array_keys($_e['sources']) === ['dd_Smed_v4', 'H1', 'h1_tx', 'GPL1']
   && $_e['sources']['dd_Smed_v4']['label'] === 'Rink lab, Dresden v4' && $_e['sources']['dd_Smed_v4']['ids'] === 'transcripts'
   && $_e['sources']['H1']['label'] === 'H1 genes' && $_e['sources']['H1']['gene_set'] === 'gsH1' && !isset($_e['sources']['H1']['group']),
   'admin settings lay over the file per source: their order first, the rest after; the file\'s label stays unless changed, and its '
   . 'gene set is NEVER dropped (it decides who may see the ids), even when an outside link is saved');
unset($_xn['crosswalk_display']);
$_SESSION = $_xsess;
$_xrp->setValue($_xc, $_xs);
exec('rm -rf ' . escapeshellarg($_xd));

// ----------------------------------------------------------------------------
group('Link prefix: every link starts with moop_url_base(), never the folder name');
// The folder name and the start of a link are different things. A site served at its domain's
// root ("/") must produce "/tools/...", never "//tools/..." (a link to a HOST named "tools").
$_lpc  = ConfigManager::getInstance();
$_lprp = new ReflectionProperty($_lpc, 'config'); $_lprp->setAccessible(true);
$_lpsaved = $_lprp->getValue($_lpc);
$_lpset = function ($v) use ($_lpc, $_lprp, $_lpsaved) { $c = $_lpsaved; $c['link_prefix'] = $v; $_lprp->setValue($_lpc, $c); };
$_lpbase_before = moop_url_base();
$_lpshipped = include "$BASE/config/site_config.php";   // the shipped defaults, not this host's settings
ok(($_lpshipped['link_prefix'] ?? null) === '/' . ($_lpshipped['site'] ?? ''), 'the default prefix is "/" + the folder name, so an existing site changes nothing');
foreach (['/moop' => '/moop', 'moop' => '/moop', '/moop/' => '/moop', '/cuttingclass' => '/cuttingclass', '/' => '', ' / ' => ''] as $_in => $_want) {
    $_lpset($_in);
    ok(moop_url_base() === $_want, "link_prefix " . json_encode($_in) . " -> base " . json_encode($_want));
}
$_lpfolder = '/' . $_lpsaved['site'];
$_lpset('//evil.example');
ok(moop_url_base() === '/evil.example', 'a leading "//" is tidied to one slash: never a link to another host');
foreach (['/x"><script>alert(1)</script>', "/x'+alert(1)+'", '/a b', '/..', '/moop/../etc', '\\evil', 'javascript:alert(1)', "/x\r\nSet-Cookie: a=b"] as $_bad) {
    $_lpset($_bad);
    ok(moop_url_base() === $_lpfolder, 'a prefix that is not plain path segments falls back to the folder: ' . json_encode($_bad));
}
$_lpset('/');
ok(moop_url('tools/blast.php') === '/tools/blast.php' && moop_url('/tools/blast.php') === '/tools/blast.php' && moop_url() === '/',
   'at the root: "/tools/blast.php", and the home page is "/" -- never "//"');
$_lpset('/moop');
ok(moop_url('tools/blast.php') === '/moop/tools/blast.php' && moop_url() === '/moop/', 'under /moop: "/moop/tools/blast.php" and "/moop/"');
$_lpset('/');
ok(moop_disabled_tool_for_script($_lpc, '/tools/no_such_page.php') === null, 'at the root, a script that is no tool page is never turned away');
$_lprp->setValue($_lpc, $_lpsaved);
ok(moop_url_base() === $_lpbase_before, 'prefix restored after the test');

// ----------------------------------------------------------------------------
group('BLAST failures: server paths never reach a visitor; input errors still do');
// BLAST's stderr was shown to every visitor, and a missing database prints the full server
// path. Input errors (BLAST labels them "query/options") must still reach the visitor.
require_once "$BASE/lib/blast_functions.php";
$_db_err = ['error' => 'BLAST execution failed with code 2',
            'stderr' => 'BLAST Database error: No alias or index file found for protein database '
                      . '[/var/www/html/moop/organisms/X/genome.fa] in search path [/tmp::].'];
$_f = blast_failure_for_display($_db_err, false);
ok(strpos($_f['message'], '/var/www') === false && strpos($_f['message'], 'Database error') === false,
   'a database error shows a visitor no path and no BLAST detail');
ok($_f['log'] === true, 'a database error is logged');
$_f = blast_failure_for_display($_db_err, true);
ok(strpos($_f['message'], '/var/www/html/moop/organisms/X/genome.fa') !== false, 'an admin sees the full BLAST detail');
$_f = blast_failure_for_display(['error' => 'BLAST execution failed with code 127',
                                 'stderr' => 'sh: /usr/local/bin/blastp: No such file or directory'], false);
ok(strpos($_f['message'], '/usr/local') === false && $_f['log'] === true, 'a missing binary is a logged server error, path hidden');
$_gap = 'BLAST query/options error: Gap existence and extension values of 3 and 3 not supported for BLOSUM62';
$_f = blast_failure_for_display(['error' => 'BLAST execution failed with code 1', 'stderr' => $_gap], false);
ok($_f['message'] === $_gap && $_f['log'] === false, 'an input error reaches the visitor verbatim and is not logged');
$_f = blast_failure_for_display(['error' => 'x', 'stderr' => 'BLAST query/options error: cannot read [/var/www/q.fa]'], false);
ok(strpos($_f['message'], '/var/www') === false && $_f['log'] === true, 'an input-labelled message carrying a path is still hidden');
$_f = blast_failure_for_display(['error' => 'The BLAST queue is full', 'stderr' => ''], false);
ok($_f['message'] === 'The BLAST queue is full' && $_f['log'] === false, "MOOP's own messages (no stderr) are shown unchanged");

// ----------------------------------------------------------------------------
group('Clade files: /1 reads as before, /2 carries sequence evidence per ortholog pair');
require_once dirname(__DIR__) . '/lib/clade_homologs.php';
$_SESSION = ['access_level' => 'ADMIN', 'access' => []];
$_cd = sys_get_temp_dir() . '/moop_clade_test_' . getmypid();
foreach (['OrgA/a1/gs1', 'OrgB/b1/gs2'] as $_d) @mkdir("$_cd/$_d", 0777, true);
// A two-species clade: g1 (OrgA) has orthologs h1 (reciprocal best), h2 (weak), h3 (no hit) in OrgB.
$_mk = function (string $file, int $v) {
    @mkdir(dirname($file), 0777, true); @unlink($file);
    $db = new PDO('sqlite:' . $file);
    $ev = $v === 2 ? ', support TEXT NOT NULL, evalue REAL, bitscore REAL, pident REAL, cov_a REAL, cov_b REAL' : '';
    $db->exec("CREATE TABLE member (organism TEXT, assembly TEXT, gene_set TEXT, protein_md5 TEXT, genes INTEGER);
               CREATE TABLE gene (id INTEGER PRIMARY KEY, organism TEXT, gene_set TEXT, gene TEXT, gene_lc TEXT, orthogroup TEXT);
               CREATE TABLE hog (gene_id INTEGER, node TEXT, hog TEXT);
               CREATE TABLE node (node TEXT PRIMARY KEY, parent TEXT, label TEXT);
               CREATE TABLE pair (gene_a INTEGER, gene_b INTEGER, kind TEXT$ev);
               CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT);
               INSERT INTO member VALUES ('OrgA','a1','gs1','x',1), ('OrgB','b1','gs2','y',3);
               INSERT INTO gene VALUES (1,'OrgA','gs1','g1','g1','OG1'), (2,'OrgB','gs2','h1','h1','OG1'),
                                       (3,'OrgB','gs2','h2','h2','OG1'), (4,'OrgB','gs2','h3','h3','OG1'), (5,'OrgB','gs2','h5','h5','OG1');
               INSERT INTO hog VALUES (1,'N0','N0.HOG1'), (2,'N0','N0.HOG1'), (3,'N0','N0.HOG1'), (4,'N0','N0.HOG1'), (5,'N0','N0.HOG1');
               INSERT INTO meta VALUES ('format','clade_homologs/$v'), ('label','Test clade'), ('method','OrthoFinder'), ('method_version','3.1.2');");
    if ($v === 2) {
        $db->exec("INSERT INTO pair VALUES (1,2,'1:many','reciprocal_best',1.8e-154,450,68,0.95,1.0), (1,3,'1:many','weak',2e-8,55,31,0.2,0.6),
                                           (1,4,'1:many','no_hit',NULL,NULL,NULL,NULL,NULL);
                   INSERT INTO meta VALUES ('evidence_rule','Supported = E <= 1e-5, 50% of both proteins.'), ('evidence_tool','DIAMOND'),
                                           ('evidence_version','2.1.13'), ('evidence_evalue','1e-5'), ('evidence_min_cov','0.5');");
    } else {
        $db->exec("INSERT INTO pair VALUES (1,2,'1:many'), (1,3,'1:many'), (1,4,'1:many');");
    }
};
$_mk("$_cd/.clades/one/homologs.sqlite", 1);
$_mk("$_cd/.clades/two/homologs.sqlite", 2);
$_mk("$_cd/.clades/three/homologs.sqlite", 2);
(new PDO("sqlite:$_cd/.clades/three/homologs.sqlite"))->exec("UPDATE meta SET value = 'clade_homologs/3' WHERE key = 'format'");
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['organism_data'] = $_cd; $_rp->setValue($_cfg, $_c);
$_open = moop_clades_open();
ok(isset($_open['one'], $_open['two']) && !isset($_open['three']), 'format /1 and /2 are read; an unknown /3 is skipped');
$_e1 = moop_clade_homologs_in($_open['one'], 'one', 'OrgA', 'g1', null)[0] ?? null;
$_e2 = moop_clade_homologs_in($_open['two'], 'two', 'OrgA', 'g1', null)[0] ?? null;
ok($_e1 && $_e1['evidence'] === null && !isset($_e1['organisms']['OrgB']['orthologs'][0]['support'])
   && count($_e1['organisms']['OrgB']['orthologs']) === 3, 'a /1 file: three orthologs, no evidence (as before)');
$_by = $_e2 ? array_column($_e2['organisms']['OrgB']['orthologs'], null, 'gene') : [];
ok(($_by['h1']['support'] ?? '') === 'reciprocal_best' && ($_by['h2']['support'] ?? '') === 'weak' && ($_by['h3']['support'] ?? '') === 'no_hit',
   'a /2 file: each ortholog carries its support label');
ok(($_by['h1']['cov_self'] ?? null) == 0.95 && ($_by['h1']['cov_other'] ?? null) == 1.0 && array_key_exists('evalue', $_by['h3'] ?? []) && $_by['h3']['evalue'] === null,
   'coverage is per side (this gene first); no_hit has no evalue');
ok(($_e2['evidence']['rule'] ?? '') !== '' && ($_e2['evidence']['evalue'] ?? '') === '1e-5', 'the rule and cutoff come from the file');
// An outgroup run (compute, 2026-11-13): one orthogroup, two N0 HOGs -- the family is named by the HOG.
$_mk("$_cd/.clades/four/homologs.sqlite", 2);
(new PDO("sqlite:$_cd/.clades/four/homologs.sqlite"))->exec("UPDATE hog SET hog = 'N0.HOG2' WHERE gene_id = 5;
    INSERT INTO meta VALUES ('outgroups', 'Lepisosteus oculatus'), ('orthofinder_clade_node', 'N1');");
$_e4 = moop_clade_homologs_in(new PDO("sqlite:$_cd/.clades/four/homologs.sqlite"), 'four', 'OrgA', 'g1', null)[0] ?? null;
ok(($_e4['family'] ?? '') === 'N0.HOG1' && ($_e4['orthogroup'] ?? '') === 'OG1' && ($_e4['outgroups'] ?? '') === 'Lepisosteus oculatus'
   && !in_array('h5', $_e4['organisms']['OrgB']['family'] ?? ['h5'], true),
   'outgroup run: the family is the N0 HOG (h5, same orthogroup but another HOG, is not in it), outgroups from meta');
ok(($_e2['family'] ?? '') === 'N0.HOG1' && ($_e2['outgroups'] ?? 'x') === '', 'no outgroup: family is still the N0 HOG, outgroups empty');
ok(moop_clade_supported($_by['h1'] ?? []) && !moop_clade_supported($_by['h2'] ?? []) && !moop_clade_supported($_by['h3'] ?? [])
   && moop_clade_supported(['gene' => 'x', 'kind' => '1:1']), 'supported: reciprocal best / co-ortholog, and every /1 ortholog; not weak or no hit');
$_tsv = $_e2 ? array_map(fn($l) => explode("\t", $l), explode("\n", trim(moop_clade_homologs_tsv(['gene' => 'g1', 'clades' => [$_e2 + ['aliases' => []]]])))) : [[]];
$_h = array_flip($_tsv[0]);
$_r1 = array_values(array_filter($_tsv, fn($r) => ($r[$_h['gene2_id'] ?? 0] ?? '') === 'h1'))[0] ?? [];
ok(isset($_h['support'], $_h['gene1_coverage'], $_h['gene2_coverage'])
   && ($_r1[$_h['support']] ?? '') === 'reciprocal_best' && ($_r1[$_h['gene1_coverage']] ?? '') === '0.95' && ($_r1[$_h['kind']] ?? '') === '1-to-many',
   'the download carries support and both coverages; kind is Excel-safe');
ok(!in_array('h5', array_column($_tsv, $_h['gene2_id'] ?? 0), true), 'the orthologs download lists orthologs only (h5 is a family member)');
$_ft = $_e2 ? array_map(fn($l) => explode("\t", $l), explode("\n", trim(moop_clade_homologs_tsv(['gene' => 'g1', 'clades' => [$_e2 + ['aliases' => []]]], 'family')))) : [[]];
$_fh = array_flip($_ft[0]);
ok(count($_ft) === 2 && !isset($_fh['kind']) && !isset($_fh['support']) && ($_ft[1][$_fh['gene2_id'] ?? 0] ?? '') === 'h5'
   && ($_ft[1][$_fh['relationship'] ?? 0] ?? '') === 'family member (not ortholog)', 'the family download: h5 only, no ortholog columns');
// The card passes its analysis key (clade:<name>): a rule on one clade hides that clade's card only.
require_once "$BASE/lib/access_rules.php";
$_c['metadata_path'] = $_cd; $_rp->setValue($_cfg, $_c);
moop_analysis_rule_set('clade:one', ['visible_to' => 'admins']);
$_keep = $_SESSION; $_SESSION = ['access_level' => 'IP_IN_RANGE', 'access' => [], 'username' => 'ipclade'];
$_v1 = moop_clade_homologs_in($_open['one'], 'one', 'OrgA', 'g1', null) === [] && moop_clade_homologs_in($_open['two'], 'two', 'OrgA', 'g1', null) !== [];
$_SESSION = $_keep;
ok($_v1 && moop_clade_homologs_in($_open['one'], 'one', 'OrgA', 'g1', null) !== [], 'clade rule: an admins-only clade shows no card to the internal network (other clades still do); an admin sees it');
@unlink(moop_access_rules_file());
$_rp->setValue($_cfg, $_saved);
foreach (['one', 'two', 'three', 'four'] as $_x) { @unlink("$_cd/.clades/$_x/homologs.sqlite"); @rmdir("$_cd/.clades/$_x"); }
foreach (['OrgA/a1/gs1', 'OrgA/a1', 'OrgA', 'OrgB/b1/gs2', 'OrgB/b1', 'OrgB', '.clades', ''] as $_x) @rmdir("$_cd/$_x");

group('Linked sites: {name} at the start of a page link becomes that site\'s address from the setting');
require_once dirname(__DIR__) . '/lib/content_pages.php';
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['linked_sites'] = ['simrbase' => 'https://simr.example.org/moop/', 'Bad Name' => 'https://x.org', 'nohttp' => 'javascript:alert(1)'];
$_rp->setValue($_cfg, $_c);
ok(moop_linked_sites() === ['simrbase' => 'https://simr.example.org/moop'], 'only usable entries are kept, without the trailing slash');
$_h = moop_page_render('<p><a href="{simrbase}/tools/blast.php">BLAST</a> <img src="{simrbase}/images/a.png" alt="a"></p>', 'html');
ok(str_contains($_h, 'href="https://simr.example.org/moop/tools/blast.php"') && str_contains($_h, 'src="https://simr.example.org/moop/images/a.png"'),
   'href and src starting with {simrbase} get the address');
$_h = moop_page_render('<p>Text with {simrbase} in braces stays.</p>', 'html');
ok(str_contains($_h, '{simrbase}'), 'braces in ordinary text are not touched');
$_rm = null; $_h = moop_page_render('<p><a href="{nosuch}/x">x</a></p>', 'html', $_rm);
ok(!str_contains($_h, 'example.org') && count(array_filter((array) $_rm, fn($r) => str_contains($r, '{nosuch}'))) === 1,
   'an unknown name is left as written and reported to the editor preview');
ok(str_contains(moop_page_render('[BLAST]({simrbase}/tools/blast.php)', 'markdown'), 'https://simr.example.org/moop/tools/blast.php'),
   'Markdown links work too');
$_c['linked_sites'] = ['simrbase' => 'javascript:alert(1)']; $_rp->setValue($_cfg, $_c);
ok(!str_contains(moop_page_render('<a href="{simrbase}/x">x</a>', 'html'), 'javascript'), 'a non-http address is never put into a link');

group('Content pages: links to a linked site open in a new tab; {include:slug}; "you are here"');
$_md = sys_get_temp_dir() . '/moop_inc_' . getmypid();
@mkdir("$_md/pages", 0700, true);
$_c = $_saved; $_c['linked_sites'] = ['simrbase' => 'https://simr.example.org/moop']; $_c['metadata_path'] = $_md;
$_rp->setValue($_cfg, $_c);
$_h = moop_page_render('<p><a href="{simrbase}/tools/blast.php">B</a> <a href="page.php?p=x">local</a> <a href="https://simr.example.org/moopx/y">lookalike</a></p>', 'html');
ok(str_contains($_h, 'href="https://simr.example.org/moop/tools/blast.php" target="_blank" rel="noopener"'), 'a linked-site link opens in a new tab');
ok(substr_count($_h, 'target=') === 1, 'own-site links, and an address that only starts like the linked site, do not');
file_put_contents("$_md/pages/cards.json", json_encode(['slug' => 'cards', 'format' => 'html', 'title' => ['en' => 'C'],
    'body' => ['en' => '<div class="ps-explore"><a href="page.php?p=one">One</a><a href="page.php?p=two">Two</a></div>{include:cards}']]));
file_put_contents("$_md/pages/mdcards.json", json_encode(['slug' => 'mdcards', 'format' => 'markdown', 'title' => ['en' => 'M'], 'body' => ['en' => '**bold**']]));
$_h = moop_page_render("<h2>Top</h2>\n<p>{include:cards}</p>\n<p>after</p>", 'html');
ok(str_contains($_h, '<div class="ps-explore">') && !str_contains($_h, '{include:') && !str_contains($_h, '<p><div'),
   'the included page replaces the placeholder (and its <p>); its own placeholder is dropped -- one level, no loop');
ok(str_contains(moop_page_render("# T\n\n{include:mdcards}", 'markdown'), '<strong>bold</strong>'), 'a Markdown host, a Markdown include');
$_rm = []; $_h = moop_page_render('<p>{include:nosuch}</p>', 'html', $_rm);
ok(trim($_h) === '' && count(array_filter($_rm, fn($r) => str_contains($r, 'nosuch'))) === 1, 'a missing include shows nothing and is reported');
$_h = moop_page_mark_current(moop_page_render('<p>{include:cards}</p>', 'html'), 'two');
ok(substr_count($_h, 'aria-current="page"') === 1 && str_contains($_h, '<a aria-current="page" href="page.php?p=two"'), 'the link to the page you are on is marked, only that one');
@unlink("$_md/pages/cards.json"); @unlink("$_md/pages/mdcards.json"); @rmdir("$_md/pages"); @rmdir($_md);
$_rp->setValue($_cfg, $_saved);

// ----------------------------------------------------------------------------
// BLAST-only genomes (docs/security/DATA_ACCESS_RULES.md, "BLAST-only genomes"): a groups entry with gene_set 'blast_only' is the assembly
// itself -- valid only with a genome FASTA or BLAST index under an organism already on the site,
// and returned by getAccessibleGeneSets() only to a caller that asks (BLAST, the genome browser).
$_bt = sys_get_temp_dir() . '/moop_blastonly_' . getmypid();
$_bod = "$_bt/organisms"; $_bmd = "$_bt/metadata";
foreach (["OrgB/asmFa", "OrgB/asmIdx", "OrgB/asmEmpty", "OrgB/asmGenes/gs1", "OrgB/asmLab", "NoDb/asmFa"] as $_d) @mkdir("$_bod/$_d", 0700, true);
@mkdir($_bmd, 0700, true);
$_pdo = new PDO("sqlite:$_bod/OrgB/organism.sqlite");
$_pdo->exec("CREATE TABLE genome (genome_id INTEGER, genome_name TEXT, genome_accession TEXT);
             CREATE TABLE gene_set (gene_set_id INTEGER, genome_id INTEGER, gene_set_name TEXT);
             INSERT INTO genome VALUES (1, 'Genes', 'asmGenes'); INSERT INTO gene_set VALUES (1, 1, 'gs1');");
$_pdo = null;
file_put_contents("$_bod/OrgB/asmFa/genome.fa", ">c1\nACGT\n");
file_put_contents("$_bod/OrgB/asmLab/genome.fa", ">c1\nACGT\n");
file_put_contents("$_bod/OrgB/asmIdx/genome.fa.nin", "x");          // FASTA removed after indexing
file_put_contents("$_bod/OrgB/asmEmpty/other.fa", ">c1\nACGT\n");   // a FASTA, but not the genome
file_put_contents("$_bod/OrgB/asmGenes/gs1/transcript.nt.fa", ">t1\nACGT\n");
file_put_contents("$_bod/NoDb/asmFa/genome.fa", ">c1\nACGT\n");     // organism not on the site
// genome.json declares each one BLAST-only (item 8) -- asmEmpty too, so it fails on its FASTA alone
foreach (["OrgB/asmFa", "OrgB/asmIdx", "OrgB/asmEmpty", "OrgB/asmLab", "NoDb/asmFa"] as $_d) {
    file_put_contents("$_bod/$_d/genome.json", '{"accession": "x", "blast_only": true}');
}
$_ge = fn($o, $a, $g, $grp) => ['organism' => $o, 'assembly' => $a, 'gene_set' => $g, 'groups' => [$grp]];
file_put_contents("$_bmd/organism_assembly_groups.json", json_encode([
    $_ge('OrgB', 'asmFa', 'blast_only', 'PUBLIC'), $_ge('OrgB', 'asmIdx', 'blast_only', 'PUBLIC'), $_ge('OrgB', 'asmEmpty', 'blast_only', 'PUBLIC'),
    $_ge('OrgB', 'asmGenes', 'gs1', 'PUBLIC'), $_ge('OrgB', 'asmLab', 'blast_only', 'Lab'), $_ge('NoDb', 'asmFa', 'blast_only', 'PUBLIC'),
    $_ge('OrgB', 'asmFa', '', 'PUBLIC'),   // '' is NOT the marker (it was, briefly): never offered
]));
$_c = $_saved; $_c['organism_data'] = $_bod; $_c['metadata_path'] = $_bmd; $_rp->setValue($_cfg, $_c);
$_bo_list = function (bool $with) {
    $out = [];
    foreach (flattenSourcesList(getAccessibleGeneSets(null, null, null, $with)) as $s) {
        $out[$s['organism'] . '/' . $s['assembly'] . '|' . $s['gene_set']] = $s;
    }
    ksort($out);
    return $out;
};
$_SESSION = ['access_level' => 'PUBLIC', 'access' => [], 'logged_in' => false];
$_bl = $_bo_list(true);
ok(array_keys($_bl) === ['OrgB/asmFa|blast_only', 'OrgB/asmGenes|gs1', 'OrgB/asmIdx|blast_only'],
   'BLAST-only: a genome FASTA or its index qualifies; another FASTA, no organism.sqlite, or a private group does not');
ok(array_keys($_bo_list(false)) === ['OrgB/asmGenes|gs1'], 'BLAST-only genomes are left out unless the caller asks (search, MOOPmart, downloads...)');
ok(($_bl['OrgB/asmFa|blast_only']['path'] ?? '') === "$_bod/OrgB/asmFa" && ($_bl['OrgB/asmFa|blast_only']['blast_only'] ?? null) === true
   && ($_bl['OrgB/asmGenes|gs1']['blast_only'] ?? null) === false,
   'its path is the ASSEMBLY directory (no trailing slash) and it is marked blast_only');
ok(($_bl['OrgB/asmFa|blast_only']['genome_accession'] ?? '') === 'asmFa', 'with no genome row, its directory name is its accession');
ok(array_column(getBlastDatabases($_bl['OrgB/asmFa|blast_only']['path']), 'seq_type') === ['genome'], 'BLAST finds its genome database');
ok(moop_dataset_visible('OrgB', 'asmFa', 'blast_only') && !moop_dataset_visible('OrgB', 'asmEmpty', 'blast_only') && !moop_dataset_visible('OrgB', 'asmLab', 'blast_only'),
   "moop_dataset_visible(..., 'blast_only') = a valid BLAST-only genome the visitor may see");
foreach ([['u1', ['asmLab' => true], true], ['u2', ['asmLab' => ['*']], true], ['u3', ['asmLab' => ['blast_only']], true],
          ['u4', ['asmLab' => ['gs1']], false]] as [$_u, $_acc, $_want]) {
    $_SESSION = ['access_level' => 'COLLABORATOR', 'logged_in' => true, 'username' => $_u, 'access' => ['OrgB' => $_acc]];
    ok(moop_dataset_visible('OrgB', 'asmLab', 'blast_only') === $_want && isset($_bo_list(true)['OrgB/asmLab|blast_only']) === $_want,
       "BLAST-only access for a collaborator with " . json_encode($_acc) . ': ' . ($_want ? 'granted' : 'denied'));
}
$_SESSION = ['access_level' => 'ADMIN', 'access' => []];
ok(isset($_bo_list(true)['OrgB/asmLab|blast_only']) && !isset($_bo_list(true)['NoDb/asmFa|blast_only']), 'an admin sees the private one, but never one under an organism not on the site');
// Item 6: an assembly with no gene-set directory is never offered as an invented 'v1'
@mkdir("$_bod/OrgB/asmBare", 0700, true);                        // no genome, no gene set
ok(moop_assembly_dataset_units($_bod, 'OrgB', 'asmGenes') === ['gs1'] && moop_assembly_dataset_units($_bod, 'OrgB', 'asmFa') === ['blast_only']
   && moop_assembly_dataset_units($_bod, 'OrgB', 'asmBare') === [] && moop_assembly_dataset_units($_bod, 'NoDb', 'asmFa') === [],
   "an assembly's data sets: its gene-set dirs, else 'blast_only' for a valid genome, else nothing (never 'v1')");
$_un = getUnrepresentedGeneSetTuples(['OrgB' => ['asmFa', 'asmGenes', 'asmBare', 'asmEmpty']], $_bod,
                                     [$_ge('OrgB', 'asmGenes', 'gs1', 'PUBLIC')]);
ok(array_map(fn($t) => "{$t['assembly']}/{$t['gene_set']}", $_un) === ['asmFa/blast_only'],
   'Manage Groups offers an ungrouped genome-only assembly as blast_only, and no phantom v1 for the others');
ok(moop_group_entry_stale_reason($_ge('OrgB', 'asmFa', 'blast_only', 'X'), $_bod, ['OrgB/asmFa' => true]) === null
   && moop_group_entry_stale_reason($_ge('OrgB', 'asmEmpty', 'blast_only', 'X'), $_bod, []) === 'gone'
   && moop_group_entry_stale_reason($_ge('OrgB', 'asmFa', '', 'X'), $_bod, []) === 'gone',
   'a valid blast_only entry is not stale (no gene-set dir, no genome row: by design); an invalid one, or gene_set "", is');
$_sp = moop_split_unrepresented_by_db([['organism' => 'OrgB', 'assembly' => 'asmFa', 'gene_set' => 'blast_only'],
                                       ['organism' => 'NoDb', 'assembly' => 'asmFa', 'gene_set' => 'blast_only']], $_bod, ['OrgB/asmFa' => true], []);
ok(array_column($_sp['loaded'], 'organism') === ['OrgB'] && array_column($_sp['not_loaded'], 'organism') === ['NoDb'],
   'the add handlers accept a valid blast_only genome (not in the DB by design) and refuse one under an organism not on the site');
foreach (['admin/api/quick_add_group.php', 'admin/manage_users.php'] as $_f) {
    $_src = file_get_contents("$BASE/$_f");
    ok(strpos($_src, 'moop_assembly_dataset_units(') !== false && !preg_match("/\\[\\]\\s*=\\s*'v1'|=\\s*\\['v1'\\]/", $_src),
       "$_f takes an assembly's data sets from moop_assembly_dataset_units(), never an invented 'v1'");
}
// Item 9: no code reads a missing gene set as 'v1' -- not a `?? 'v1'`, `|| 'v1'`, `|| ['v1']` or a 'v1' parameter default
$_v1 = [];
foreach (['admin', 'api', 'lib', 'includes', 'tools', 'js/modules'] as $_d) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$BASE/$_d", FilesystemIterator::SKIP_DOTS)) as $_fi) {
        if (!preg_match('/\.(php|js)$/', $_fi->getFilename())) continue;
        foreach (file($_fi->getPathname()) as $_n => $_line) {
            if (preg_match('#^\s*(//|\*|/\*|\#)#', $_line)) continue;   // a comment may tell the history
            if (preg_match("/(\?\?|\|\|)\s*\[?\s*['\"]v1['\"]|\\$\w+\s*=\s*['\"]v1['\"]\s*[,)]/", $_line)) $_v1[] = substr($_fi->getPathname(), strlen($BASE) + 1) . ':' . ($_n + 1);
        }
    }
}
ok($_v1 === [], "no read-side 'v1' default for a missing gene set" . ($_v1 ? ': ' . implode(', ', $_v1) : ''));
$_ctx = ['data' => $_bod, 'groups' => ['OrgB/asmLab/blast_only' => $_ge('OrgB', 'asmLab', 'blast_only', 'Lab'),
                                        'OrgB/asmEmpty/blast_only' => $_ge('OrgB', 'asmEmpty', 'blast_only', 'Lab')],
          'users' => ['ann' => ['role' => 'collaborator', 'access' => ['OrgB' => ['asmLab' => ['blast_only']]]]], 'users_ok' => true, 'audience' => []];
$_ovr = [];
foreach (moop_access_overview_gene_sets($_ctx) as $_r) $_ovr[$_r['detail'] . '|' . $_r['item']] = $_r['who'];
ok(array_keys($_ovr) === ['OrgB / asmFa|Genome only (BLAST)', 'OrgB / asmGenes|gs1', 'OrgB / asmIdx|Genome only (BLAST)', 'OrgB / asmLab|Genome only (BLAST)']
   && str_contains($_ovr['OrgB / asmLab|Genome only (BLAST)'], 'ann'),
   'Access overview lists BLAST-only genomes (grouped, and ungrouped on disk) with who can see them; not an invalid one');
// A gene set added later: the genome is now that gene set's, so the blast_only entry goes stale (no double listing)
@mkdir("$_bod/OrgB/asmFa/gsNew", 0700, true);
ok(moop_blast_only_genome('OrgB', 'asmFa') === null
   && moop_group_entry_stale_reason($_ge('OrgB', 'asmFa', 'blast_only', 'X'), $_bod, []) === 'gone'
   && moop_assembly_dataset_units($_bod, 'OrgB', 'asmFa') === ['gsNew'],
   'adding a gene set ends the BLAST-only genome: its entry is stale and the gene set is offered instead');
rmdir("$_bod/OrgB/asmFa/gsNew");
// Item 8: the declaration is required -- a genome with no gene set that genome.json does not call
// BLAST-only is an assembly mid-setup, not offered; "blast_only": "yes" is not true.
@mkdir("$_bod/OrgB/asmSetup", 0700, true);
file_put_contents("$_bod/OrgB/asmSetup/genome.fa", ">c1\nACGT\n");
$_und = moop_blast_only_genome('OrgB', 'asmSetup') === null && moop_assembly_dataset_units($_bod, 'OrgB', 'asmSetup') === [];
file_put_contents("$_bod/OrgB/asmSetup/genome.json", '{"blast_only": "yes"}');
$_und = $_und && moop_blast_only_genome('OrgB', 'asmSetup') === null;
file_put_contents("$_bod/OrgB/asmSetup/genome.json", '{"blast_only": true}');
ok($_und && moop_blast_only_genome('OrgB', 'asmSetup') === "$_bod/OrgB/asmSetup",
   'a genome-only assembly is BLAST-only only when genome.json declares "blast_only": true');
ok(moop_plain_name('smed_chr_ref_v1') && moop_plain_name('SmedSxl_v3.1') && !moop_plain_name('..') && !moop_plain_name('.')
   && !moop_plain_name('a/b') && !moop_plain_name('') && !moop_plain_name(null) && !moop_dataset_visible('OrgB', '..', 'OrgB'),
   "moop_plain_name(): a name, never '.' or '..' (the regex alone let '..' climb out of organism_data)");
// Item 8: the organism checks read the declaration -- not an orphaned directory, not an empty
// assembly, and its own genome BLAST index is the one checked (and built).
$_st8 = ['genome' => ['pattern' => 'genome.fa'], 'transcript' => ['pattern' => 'transcript.nt.fa']];
$_mm8 = array_column(validateAssemblyDirectories("$_bod/OrgB/organism.sqlite", "$_bod/OrgB")['mismatches'], 'assembly_dir');
@mkdir("$_bod/OrgB/asmStray", 0700, true);
$_mm8s = array_column(validateAssemblyDirectories("$_bod/OrgB/organism.sqlite", "$_bod/OrgB")['mismatches'], 'assembly_dir');
rmdir("$_bod/OrgB/asmStray");
ok($_mm8 === ['asmBare'] && $_mm8s === ['asmBare', 'asmStray'], 'a declared BLAST-only assembly is not an orphaned directory; undeclared ones (asmBare, a stray) still are');
$_g8 = assembly_fasta_gaps("$_bod/OrgB/asmFa", $_st8);
ok($_g8['blast_only'] === true && assembly_fasta_gaps("$_bod/OrgB/asmGenes", $_st8)['blast_only'] === false,
   "assembly_fasta_gaps() marks a declared BLAST-only genome");
$_org8 = fn(array $gaps) => ['path' => "$_bod/OrgB", 'assemblies' => array_keys($gaps), 'has_db' => true,
    'fasta_validation' => ['assemblies' => array_map(fn($g) => ['gaps' => $g, 'fasta_files' => []], $gaps)]];
ok(getOrganismOverallStatus('OrgB', $_org8(['asmFa' => $_g8]), [], '', $_st8)['checks']['gene_sets_complete'] === true
   && getGeneSetFastaGaps(['OrgB' => $_org8(['asmFa' => $_g8])], $_st8)['empty_assemblies'] === [],
   'a BLAST-only genome is a complete shape: not Incomplete, not listed as an empty assembly');
$_bv8 = moop_assembly_blast_validation("$_bod/OrgB/asmFa", $_st8);
ok(count($_bv8['databases']) === 1 && $_bv8['databases'][0]['fasta_path'] === "$_bod/OrgB/asmFa/genome.fa"
   && !$_bv8['databases'][0]['has_indexes'] && moop_assembly_blast_validation("$_bod/OrgB/asmGenes", $_st8)['databases'][0]['type'] === 'transcript',
   "its genome's own BLAST index is checked (gene-set assemblies: still their gene sets only)");
$_ci8 = organism_checklist_blast_issues(['OrgB' => ['blast_validation' => ['asmFa' => $_bv8]]]);
ok(($_ci8[0]['gene_set'] ?? '') === 'blast_only', "the checklist's Build button names gene set blast_only, not the assembly dir");
ok(generateBlastIndexes('OrgB', 'asmFa', 'genome.fa', $_bod, '..')['message'] === 'Invalid characters in parameters'
   && str_contains(generateBlastIndexes('OrgB', 'asmGenes', 'genome.fa', $_bod, 'blast_only')['message'], 'not declared BLAST-only')
   && generateBlastIndexes('OrgB', 'asmFa', 'genome.fa', $_bod, 'blast_only')['message'] !== 'Gene set directory does not exist',
   "generateBlastIndexes(): blast_only = the declared assembly's dir; '..' refused");
$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_bt));

// ----------------------------------------------------------------------------
echo "\nKEGG pathways (lib/kegg.php)\n";
require_once "$BASE/lib/kegg.php";
ok(moop_kegg_split_pathway_name('TNF signaling pathway (Environmental Information Processing; Signal transduction)')
     === ['TNF signaling pathway', 'Environmental Information Processing', 'Signal transduction']
   && moop_kegg_split_pathway_name('Citrate cycle (TCA cycle) (Metabolism; Carbohydrate metabolism)')
     === ['Citrate cycle (TCA cycle)', 'Metabolism', 'Carbohydrate metabolism']
   && moop_kegg_split_pathway_name('V-type ATPase, eukaryotes') === ['V-type ATPase, eukaryotes', '', ''],
   'KEGG pathway name: the class is the LAST "(A; B)"; a name without one comes back whole');
ok(array_keys(moop_kegg_sort_classes(['Human Diseases' => 1, 'Zzz' => 1, 'Metabolism' => 1, 'Organismal Systems' => 1]))
     === ['Metabolism', 'Organismal Systems', 'Human Diseases', 'Zzz'], "KEGG classes in KEGG's own order, unknown ones last");
ok(moop_kegg_valid_pathway('map04668') && !moop_kegg_valid_pathway('ko04668') && !moop_kegg_valid_pathway('map0466')
   && !moop_kegg_valid_pathway("map04668\n"), 'KEGG pathway id: mapNNNNN only');
ok(moop_plain_name('NV2') && !moop_plain_name("NV2\n") && !moop_plain_name('..') && !moop_plain_name(''),
   'moop_plain_name(): a trailing newline is not a plain name (PCRE $ matched before it)');
$_kc = moop_kegg_ko_colours(['K00001' => ['genes' => 3], 'K00002' => ['genes' => 1], 'K00004' => ['genes' => 1]],
                            ['K00004', 'K00009'], ['K00001', 'K00004', 'K00005']);
ok($_kc === ['K00001' => 'this_set', 'K00002' => 'this_set', 'K00004' => 'this_gene', 'K00005' => 'other_set', 'K00009' => 'this_gene'],
   'KEGG colours: this gene, else this gene set, else only another gene set (this gene set wins when both have it)');
// The exact form KEGG documents -- without ",fg" and CR+LF it colours nothing, silently (seen in a browser 2026-11-14)
ok(moop_kegg_map_url('map04668', ['K04404' => 'this_gene', 'K04427' => 'this_set', 'bad' => 'this_set', 'K00001' => 'nope'])
     === 'https://www.kegg.jp/kegg-bin/show_pathway?map=map04668&multi_query=K04427+%235cb85c,black%0d%0aK04404+%23ff8c42,black',
   'KEGG map link: "<KO>+<bg>,black" joined by %0d%0a on the reference map; malformed KOs and colours dropped');
ok(array_keys(moop_kegg_ordered(['K00001' => 'this_gene', 'K00002' => 'this_set', 'K00003' => 'other_set']))
     === ['K00003', 'K00002', 'K00001'],
   'KEGG colours are SENT least important first: on a box shared by several KOs the last one wins, so "this gene" goes last');
$_kd = sys_get_temp_dir() . '/moop_kegg_' . getmypid() . '.sqlite';
@unlink($_kd);
$_kp = new PDO("sqlite:$_kd");
$_kp->exec("CREATE TABLE feature (feature_id INTEGER PRIMARY KEY, feature_uniquename TEXT, gene_set_id INTEGER);
  CREATE TABLE annotation_source (annotation_source_id INTEGER PRIMARY KEY, annotation_source_name TEXT);
  CREATE TABLE annotation (annotation_id INTEGER PRIMARY KEY, annotation_source_id INTEGER, annotation_accession TEXT, annotation_description TEXT);
  CREATE TABLE feature_annotation (feature_id INTEGER, annotation_id INTEGER, score REAL);
  INSERT INTO annotation_source VALUES (1, 'KEGG Pathway (eggNOG)'), (2, 'KEGG Orthology (eggNOG)');
  INSERT INTO annotation VALUES (1, 1, 'map04668', ''), (2, 2, 'K04404', ''), (3, 2, 'K12793', ''), (4, 2, 'K04427', '');
  INSERT INTO feature VALUES (1, 'g1', 1), (2, 'g2', 1), (3, 'g3', 1), (4, 'other', 2);
  -- g1: ambiguous (K04404 + K12793); g2 + g3: K04427 cleanly; 'other' is in gene set 2 and must not count
  INSERT INTO feature_annotation VALUES (1, 1, 2), (1, 2, 2), (1, 3, 2), (2, 1, 1), (2, 4, 1), (3, 1, 1), (3, 4, 1), (4, 1, 1), (4, 2, 1);");
$_kp = null;
$_kk = moop_kegg_gene_set_pathway_kos($_kd, 1, 'map04668');
ok($_kk === ['K04404' => ['genes' => 1], 'K04427' => ['genes' => 2], 'K12793' => ['genes' => 1]],
   "a gene set's KOs in a pathway: genes per KO, other gene sets excluded");
ok(moop_kegg_feature_kos($_kd, 1, 'g2') === ['K04427'] && moop_kegg_feature_kos($_kd, 1, 'other') === [],
   "one feature's KOs, within its own gene set only");
@unlink($_kd);
// The gene-set table: genes per pathway, KOs found only when IN the pathway by the reference, coverage needs it
$_kref = ['names' => ['map00010' => 'Glycolysis'], 'classes' => ['map00010' => ['Metabolism', 'Carbohydrate metabolism']],
          'kos' => ['map00010' => ['K00001' => true, 'K00002' => true, 'K00003' => true, 'K00004' => true]], 'date' => '', 'mtime' => 0];
$_kpaths = [1 => ['map00010' => 1.0, 'map04668' => 1.0], 2 => ['map00010' => 2.0], 3 => ['map04668' => 1.0]];
$_kkos   = [1 => ['K00001' => 1.0, 'K09999' => 1.0], 2 => ['K00002' => 2.0, 'K00003' => 2.0], 3 => ['K04404' => 1.0]];
$_kdesc  = ['map04668' => 'TNF signaling pathway (Environmental Information Processing; Signal transduction)'];
$_kt = moop_kegg_pathway_table($_kpaths, $_kkos, $_kdesc, $_kref);
$_kby = array_column($_kt, null, 'pathway');
ok($_kby['map00010']['genes'] === 2 && $_kby['map00010']['ambiguous_genes'] === 1
   && $_kby['map00010']['kos_found'] === ['K00001', 'K00002', 'K00003'] && $_kby['map00010']['kos_total'] === 4
   && $_kby['map00010']['name'] === 'Glycolysis' && $_kby['map00010']['class'] === 'Metabolism',
   'KEGG gene-set table: genes and ambiguous genes per pathway; a KO not in the pathway (K09999) is not "found"');
ok($_kby['map04668']['kos_total'] === null && $_kby['map04668']['kos_found'] === ['K00001', 'K04404', 'K09999']
   && $_kby['map04668']['class'] === 'Environmental Information Processing' && $_kby['map04668']['sub'] === 'Signal transduction',
   'KEGG gene-set table: a pathway the reference lacks keeps every KO, no coverage, class from the loaded name');
ok(moop_kegg_pathway_table($_kpaths, $_kkos, $_kdesc, null)[0]['kos_total'] === null,
   'KEGG gene-set table without the reference: no coverage anywhere');
// Organism level: genes per gene set, never summed; KOs a union; "in all" only across gene sets WITH data
$_km = moop_kegg_merge_gene_sets([
    'A/gs1' => [['pathway' => 'map00010', 'name' => 'Glycolysis', 'class' => 'Metabolism', 'sub' => 'Carb', 'genes' => 5,
                 'ambiguous_genes' => 0, 'kos_found' => ['K00001', 'K00002'], 'kos_total' => 4]],
    'B/gs2' => [['pathway' => 'map00010', 'name' => 'Glycolysis', 'class' => 'Metabolism', 'sub' => 'Carb', 'genes' => 4,
                 'ambiguous_genes' => 0, 'kos_found' => ['K00002', 'K00003'], 'kos_total' => 4],
                ['pathway' => 'map04668', 'name' => 'TNF', 'class' => 'EIP', 'sub' => 'ST', 'genes' => 1,
                 'ambiguous_genes' => 0, 'kos_found' => ['K04404'], 'kos_total' => 97]],
    'C/empty' => [],
]);
$_kmb = array_column($_km, null, 'pathway');
ok($_kmb['map00010']['genes'] === ['A/gs1' => 5, 'B/gs2' => 4] && $_kmb['map00010']['kos_found'] === ['K00001', 'K00002', 'K00003']
   && $_kmb['map00010']['kos_in_all'] === ['K00002'] && $_kmb['map04668']['kos_in_all'] === []
   && $_km[0]['pathway'] === 'map00010',
   'KEGG organism table: genes per gene set (not summed), KOs a union, "in every gene set" ignores a gene set with no KEGG data');

// One row for a gene and its own transcript when both match an ID search (2026-11-19):
// the typed ID wins; otherwise the transcript. A gene whose transcripts did not match stays.
$_lv = ['mrna' => 0, 'transcript' => 1];
$_g  = ['feature_uniquename' => 'dd_Smed_v6_2529_0',   'feature_type' => 'gene', 'feature_id' => 10, 'parent_feature_id' => null];
$_m  = ['feature_uniquename' => 'dd_Smed_v6_2529_0_1', 'feature_type' => 'mRNA', 'feature_id' => 11, 'parent_feature_id' => 10];
$_o  = ['feature_uniquename' => 'other_gene',          'feature_type' => 'gene', 'feature_id' => 20, 'parent_feature_id' => null];
$_names = fn($rows) => array_column($rows, 'feature_uniquename');
ok($_names(moop_drop_hits_whose_child_is_shown([$_m, $_g], $_lv, 'dd_Smed_v6_2529_0')) === ['dd_Smed_v6_2529_0']
   && $_names(moop_drop_hits_whose_child_is_shown([$_m, $_g], $_lv, 'DD_SMED_V6_2529_0_1')) === ['dd_Smed_v6_2529_0_1']
   && $_names(moop_drop_hits_whose_child_is_shown([$_m, $_g], $_lv, 'Smed_v6_2529')) === ['dd_Smed_v6_2529_0_1']
   && $_names(moop_drop_hits_whose_child_is_shown([$_g, $_o], $_lv, 'x')) === ['dd_Smed_v6_2529_0', 'other_gene'],
   'ID search: gene + its own transcript -> one row (typed ID wins, else the transcript); unmatched-children genes kept');

// "no gene" reasons (crosswalk `unlinked`, 2026-11-19): absent -> not in the reference data;
// a located row names its position and gets a genome-browser link; an unlocated one does not.
$_loc = ['reason' => 'no_gene_at_locus', 'assembly' => 'asm1', 'seqid' => 'chr2', 'start' => 1000, 'end' => 2000, 'strand' => '-'];
$_dna = ['reason' => 'did_not_align', 'assembly' => null, 'seqid' => null, 'start' => null, 'end' => null, 'strand' => null];
ok(strpos(moop_crosswalk_unlinked_reason(null), 'not in the reference data') !== false
   && strpos(moop_crosswalk_unlinked_reason($_loc), 'chr2:1,000-2,000 (-)') !== false
   && strpos(moop_crosswalk_no_gene_html('Org', $_loc), 'jbrowse2.php') !== false
   && strpos(moop_crosswalk_no_gene_html('Org', $_dna), 'jbrowse2.php') === false
   && strpos(moop_crosswalk_unlinked_reason($_dna), 'did not align') !== false,
   'crosswalk no-gene: reason text per case; genome link only when the id aligned');
// An unlinked id from a gene set on this site links to its own gene page (2026-12-11: LPT_00000050 has
// a page, and "no gene" read as "does not exist"); an id from an outside source does not.
$_own = $_loc + ['accession' => 'LPT_00000050-RA', 'source' => 'MAKER_2020'];
$_ext = $_loc + ['accession' => 'dd_Smed_v4_1_0_1', 'source' => 'dd_Smed_v4'];
$_srcs = ['MAKER_2020' => ['assembly' => 'GCA_050491395.1', 'gene_set' => 'MAKER_2020'], 'dd_Smed_v4' => []];
ok(strpos(moop_crosswalk_no_gene_html('Org', $_own, $_srcs), 'tools/parent.php?organism=Org&amp;uniquename=LPT_00000050-RA') !== false
   && strpos(moop_crosswalk_no_gene_html('Org', $_ext, $_srcs), 'parent.php') === false
   && strpos(moop_crosswalk_no_gene_html('Org', $_own, $_srcs), 'not linked') !== false,
   'crosswalk not-linked: a gene-page link only when the id belongs to a gene set on this site');

// Messages from visitors (lib/feedback.php, 2026-11-23): validation, save, status, cap, and never
// overwriting a file it could not read.
require_once __DIR__ . '/../lib/feedback.php';
$_fbd = sys_get_temp_dir() . '/moop_fb_' . getmypid(); @mkdir($_fbd); $_fbf = "$_fbd/feedback.json";
[$_fm, $_fe] = moop_feedback_validate(['kind' => 'evil', 'message' => "  hi\x07 there ", 'email' => 'nope', 'from' => '//evil.example/x']);
ok($_fm['kind'] === 'other' && $_fm['message'] === 'hi there' && $_fm['page'] === '' && $_fe === ['email'],
   'feedback: unknown kind -> other, control characters removed, off-site page dropped, bad email refused');
[$_fm, $_fe] = moop_feedback_validate(['kind' => 'data', 'message' => 'Please add Dugesia', 'email' => 'a@b.org', 'from' => '/tools/organism.php?organism=X']);
ok($_fe === [] && $_fm['page'] === '/tools/organism.php?organism=X', 'feedback: a good message passes with its page');
ok(moop_feedback_add($_fm, ['user' => '', 'level' => 'PUBLIC'], $_fbf) === 'ok' && moop_feedback_new_count($_fbf) === 1
   && (fileperms($_fbf) & 0007) === 0, 'feedback: saved, counted as new, never world-readable');
$_fid = moop_feedback_all($_fbf)[0]['id'];
ok(moop_feedback_set_status($_fid, 'done', $_fbf) && moop_feedback_new_count($_fbf) === 0 && !moop_feedback_set_status($_fid, 'bogus', $_fbf),
   'feedback: status change saved; an unknown status is refused');
file_put_contents($_fbf, '{broken');
ok(moop_feedback_add($_fm, [], $_fbf) === 'error' && file_get_contents($_fbf) === '{broken',
   'feedback: an unreadable file is an error and is left exactly as it was');

// ---- Home: What's new (lib/home_panel.php, 2026-11-23)
require_once __DIR__ . '/../lib/home_panel.php';
$_nf = sys_get_temp_dir() . '/moop_news_test_' . getmypid() . '.json';
@unlink($_nf);
ok(moop_news_all($_nf) === [], 'news: no file = no news');
ok(moop_news_put(null, ['date' => '2026-11-20', 'text' => 'Public item', 'groups' => []], $_nf)
   && moop_news_put(null, ['date' => '2026-11-22', 'text' => 'Bats only', 'groups' => ['Bats']], $_nf)
   && moop_news_put(null, ['date' => '2025-01-01', 'text' => 'Old item', 'groups' => []], $_nf), 'news: three items saved');
$_na = moop_news_all($_nf);
ok(array_column($_na, 'text') === ['Bats only', 'Public item', 'Old item'], 'news: newest first');
$_now = strtotime('2026-11-23');
ok(array_column(moop_news_for_visitor($_na, ['Cnidaria'], null, null, $_now), 'text') === ['Public item', 'Old item'],
   'news: an item for a group the visitor cannot see is hidden (private genome news never reaches the public)');
ok(array_column(moop_news_for_visitor($_na, ['Bats'], null, null, $_now), 'text') === ['Bats only', 'Public item', 'Old item'], 'news: visible group shows its item');
ok(array_column(moop_news_for_visitor($_na, ['Bats'], 3, 180, $_now), 'text') === ['Bats only', 'Public item'], 'news: the home leaves out stale items');
ok(count(moop_news_for_visitor($_na, ['Bats'], 1, null, $_now)) === 1, 'news: the home limit');
ok(moop_news_put($_na[0]['id'], null, $_nf) && count(moop_news_all($_nf)) === 2, 'news: delete by id');
[$_ni, $_ne] = moop_news_validate(['date' => '2026-02-30', 'text' => '', 'groups' => ['Bats', 'Nope']], ['Bats']);
ok(count($_ne) === 2 && $_ni['groups'] === ['Bats'], 'news: bad date and empty text refused; unknown groups dropped');
file_put_contents($_nf, '{broken');
ok(moop_news_all($_nf) === null && !moop_news_put(null, ['date' => '2026-11-23', 'text' => 'x', 'groups' => []], $_nf) && file_get_contents($_nf) === '{broken',
   'news: an unreadable file is an error and is never overwritten');
@unlink($_nf); @unlink($_nf . '.lock');
file_put_contents($_fbf, json_encode(array_fill(0, MOOP_FEEDBACK_DAY_CAP, ['id' => 'x', 'ts' => time(), 'status' => 'done'])));
ok(moop_feedback_add($_fm, [], $_fbf) === 'cap', 'feedback: the site-wide daily cap holds');
array_map('unlink', glob("$_fbd/*")); @rmdir($_fbd);

// Account activity (lib/user_activity.php, 2026-11-25): logins counted, creation dated, a backfill
// never overrides a recorded date, a delete forgets, a broken file is left alone, never world-readable.
require_once __DIR__ . '/../lib/user_activity.php';
$_uad = sys_get_temp_dir() . '/moop_ua_' . getmypid(); @mkdir($_uad); $_uaf = "$_uad/user_activity.json";
$_now = 1_800_000_000;
ok(moop_user_activity_login('ann', $_uaf, $_now - 40 * 86400) && moop_user_activity_login('ann', $_uaf, $_now - 86400)
   && moop_user_activity_login('ann', $_uaf, $_now), 'user activity: three logins saved');
$_ua = moop_user_activity_all($_uaf)['ann'];
ok($_ua['login_count'] === 3 && $_ua['last_login'] === $_now && moop_user_activity_recent($_ua, 30, $_now) === 2
   && $_ua['created'] === null && (fileperms($_uaf) & 0007) === 0,
   'user activity: count, last login, logins in the last 30 days; never world-readable');
moop_user_activity_created('bob', $_now - 5 * 86400, 'manage_users', $_uaf);
moop_user_activity_created('bob', $_now - 90 * 86400, 'backup_history', $_uaf);
moop_user_activity_created('ann', $_now - 90 * 86400, 'backup_history', $_uaf);
$_ua = moop_user_activity_all($_uaf);
ok($_ua['bob']['created'] === $_now - 5 * 86400 && $_ua['ann']['created'] === $_now - 90 * 86400 && $_ua['ann']['login_count'] === 3,
   'user activity: a backfill never replaces a date Manage Users recorded, and fills one that is missing');
ok(moop_user_activity_forget('bob', $_uaf) && !isset(moop_user_activity_all($_uaf)['bob']), 'user activity: a deleted account is forgotten');
file_put_contents($_uaf, '{broken');
ok(!@moop_user_activity_login('ann', $_uaf, $_now) && file_get_contents($_uaf) === '{broken',
   'user activity: an unreadable file is refused and left exactly as it was');
array_map('unlink', glob("$_uad/*")); @rmdir($_uad);

// ----------------------------------------------------------------------------
group('Command-line PHP never runs from a URL (CLAUDE.md §8b)');
// scripts/ and tests/ are inside the document root: nginx runs any .php there for anyone who
// asks (probed 2026-11-24). Every file with PHP code must refuse a non-CLI SAPI near its top.
$_cli_root = dirname(__DIR__);
$_cli_missing = [];
foreach (['scripts', 'tests'] as $_cli_dir) {
    $_it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$_cli_root/$_cli_dir", FilesystemIterator::SKIP_DOTS));
    foreach ($_it as $_f) {
        if ($_f->getExtension() !== 'php') continue;
        $_src = file_get_contents($_f->getPathname());
        if (strpos($_src, '<?php') === false) continue;   // static HTML page, nothing to run
        if (!preg_match('/PHP_SAPI|php_sapi_name\(\)/', substr($_src, 0, 4000))) {
            $_cli_missing[] = substr($_f->getPathname(), strlen($_cli_root) + 1);
        }
    }
}
ok($_cli_missing === [], 'every PHP file in scripts/ and tests/ refuses to run from a URL'
   . ($_cli_missing ? ' -- missing: ' . implode(', ', $_cli_missing) : ''));

// ----------------------------------------------------------------------------
group('BLAST jobs: saved files are BLAST\'s bytes; a dead worker reads "failed", never "running"');
require_once "$BASE/lib/blast_jobs.php";
$_bj = sys_get_temp_dir() . '/moop_bj_' . getmypid();
@mkdir($_bj, 0777, true);
$_cfg = ConfigManager::getInstance();
$_rp = new ReflectionProperty($_cfg, 'config'); $_rp->setAccessible(true);
$_saved = $_rp->getValue($_cfg);
$_c = $_saved; $_c['cache_path'] = $_bj; $_rp->setValue($_cfg, $_c);

// The page's download files: exactly the text BLAST produced -- no indentation, no CRLF (the
// old hidden-<div> + form-post round trip added both).
$_txt = "BLASTP 2.16.0+\n\nQuery= q1\n";
$_id = blast_job_store_page_result(['pairwise' => $_txt, 'tabular' => "# qseqid\nq1\th1\n", 'output' => '<?xml?>'], ['organism' => 'O']);
ok(blast_job_valid_id($_id), 'a page result gets a 32-hex id');
$_f = blast_job_file($_id, 'txt');
ok($_f !== null && file_get_contents($_f['path']) === $_txt, 'the TXT download is byte for byte what BLAST wrote');
ok(preg_match('/^blast_results_\d{4}-\d\d-\d\d\.txt$/', $_f['filename'] ?? '') === 1, 'download keeps the page\'s file name');
ok(blast_job_available_formats($_id) === ['txt', 'tsv', 'xml'], 'all three formats offered');
ok(blast_job_file($_id, 'exe') === null && blast_job_file('../../etc', 'txt') === null, 'unknown format / malformed id -> nothing');
$_id2 = blast_job_store_page_result(['pairwise' => 'x', 'tabular' => '', 'output' => 'y'], []);
ok(blast_job_available_formats($_id2) === ['txt', 'xml'], 'a TSV BLAST did not produce is absent, not an empty file');

// The job states, with no worker process at all.
[$_jid, $_jdir] = blast_job_create(['client' => 'c1']);
file_put_contents("$_jdir/request.json", '{}');
ok(blast_job_state($_jid)['state'] === 'starting', 'just submitted, no worker yet -> starting');
ok(blast_jobs_active_for('c1') === [$_jid] && blast_jobs_active_for('c2') === [], 'an unfinished job counts against its own client only');
$_lk = fopen("$_jdir/worker.lock", 'c'); flock($_lk, LOCK_EX);
ok(blast_job_state($_jid)['state'] !== 'failed', 'worker holding its lock -> alive (waiting/running)');
flock($_lk, LOCK_UN); fclose($_lk);   // the worker "dies": the kernel drops its lock
$_m = json_decode(file_get_contents("$_jdir/meta.json"), true); $_m['created'] -= BLAST_JOB_START_GRACE + 5;
file_put_contents("$_jdir/meta.json", json_encode($_m));
ok(blast_job_state($_jid)['state'] === 'failed', 'worker gone, no result, past the grace -> failed (never stuck "running")');
ok(blast_jobs_active_for('c1') === [], 'a dead job no longer blocks its client');
blast_job_save_failure($_jdir, 'bad');
ok(blast_job_state($_jid) ['state'] === 'failed' && blast_job_file($_jid, 'txt') === null, 'a failed job serves no files');

// The 24-hour sweep: old folders go, fresh ones and live workers stay.
touch("$_jdir", time() - BLAST_JOB_KEEP_SECONDS - 10);
touch(blast_job_dir($_id2), time() - BLAST_JOB_KEEP_SECONDS - 10);
$_lk = fopen(blast_job_dir($_id2) . '/worker.lock', 'c'); flock($_lk, LOCK_EX);
ok(blast_jobs_sweep() === 1 && !is_dir($_jdir) && is_dir(blast_job_dir($_id2)) && is_dir(blast_job_dir($_id)),
   'sweep deletes only old folders, never one whose worker is alive');
flock($_lk, LOCK_UN); fclose($_lk);
ok(blast_query_limit_error(str_repeat(">s\nMKT\n", 10)) === '', 'query limits: 10 sequences pass');
ok(str_contains(blast_query_limit_error(str_repeat(">s\nMKT\n", 11)), 'at most 10'), 'query limits: 11 sequences refused, saying the limit');
ok(blast_query_limit_error(str_repeat('A', 100000)) === '' && blast_query_limit_error(str_repeat('A', 100001)) !== '',
   'query limits: 100,000 letters pass, one more is refused (bare sequence, no header)');
ok(blast_query_limit_error(">a long header that is not sequence " . str_repeat('x', 200000) . "\nMKT") === '',
   'query limits: header text is not counted as sequence');
ok(blast_program_presets('blastn-short')['evalue'] === '1000' && blast_program_presets('blastp') === [],
   'blastn-short presets (E 1000, filter off) shared by page and API; others none');
$_rp->setValue($_cfg, $_saved);
exec('rm -rf ' . escapeshellarg($_bj));

group('saveJsonFile: a failed save is never reported as written (2026-11-25)');
require_once __DIR__ . '/../lib/functions_json.php';
$_sj = sys_get_temp_dir() . '/moop_savejson_' . getmypid() . '.json';
file_put_contents($_sj, '{"keep": true}');
$_old_log = ini_set('error_log', '/dev/null');
ok(saveJsonFile($_sj, ['bad' => "\xB1\x31"]) === false, 'an encode failure (bad UTF-8) returns false');
ok(file_get_contents($_sj) === '{"keep": true}', '...and leaves the file as it was (it used to write it EMPTY)');
ok(saveJsonFile(sys_get_temp_dir() . '/no_such_dir_' . getmypid() . '/x.json', ['a' => 1]) === false, 'an unwritable path returns false');
ini_set('error_log', (string) $_old_log);
ok(saveJsonFile($_sj, ['a' => 1]) > 0 && json_decode(file_get_contents($_sj), true) === ['a' => 1], 'a good save writes and returns the byte count');
@unlink($_sj);

// ----------------------------------------------------------------------------
group('login: an unknown username costs the same bcrypt check as a known one (moop_login_password_ok)');
require_once "$BASE/lib/functions_login_protection.php";
$_users = ['alice' => ['password' => password_hash('right horse', PASSWORD_DEFAULT)], 'blank' => ['password' => '']];
ok(moop_login_password_ok($_users, 'alice', 'right horse') === true, 'the right password logs in');
ok(moop_login_password_ok($_users, 'alice', 'wrong') === false, 'a wrong password does not');
ok(moop_login_password_ok($_users, 'nobody', 'right horse') === false, 'an unknown username does not');
ok(moop_login_password_ok($_users, 'blank', '') === false, 'an account with no stored hash never logs in');
// Timing: the old code skipped password_verify() for an unknown name (~0 ms vs ~50 ms).
$_t = function ($u) use ($_users) { $a = []; for ($i = 0; $i < 3; $i++) { $s = hrtime(true); moop_login_password_ok($_users, $u, 'x'); $a[] = hrtime(true) - $s; } sort($a); return $a[1]; };
$_known = $_t('alice'); $_unknown = $_t('nobody');
ok($_unknown > $_known * 0.5, sprintf('unknown name takes about as long as a known one (%.1f ms vs %.1f ms)', $_unknown / 1e6, $_known / 1e6));

// ----------------------------------------------------------------------------
group('BLAST: a bad typed option is the visitor\'s to fix, checked before BLAST runs');
require_once "$BASE/lib/blast_functions.php";
ok(blast_option_problem(['evalue' => '1e-5', 'matrix' => 'BLOSUM62', 'task' => '']) === null, 'normal options pass');
ok(blast_option_problem(['evalue' => '0.001', 'task' => 'blastn-short']) === null, 'a decimal E-value and blastn-short pass');
foreach (['1e-10`id`', '1e-10;id', '1e-3$(id)', '', '0', '-1', 'abc'] as $_ev) {
    ok(is_string(blast_option_problem(['evalue' => $_ev])), "E-value " . json_encode($_ev) . " is refused with a message");
}
ok(is_string(blast_option_problem(['evalue' => '1', 'matrix' => 'BLOSUM62;id'])), 'an unknown matrix is refused');
ok(is_string(blast_option_problem(['evalue' => '1', 'task' => 'megablast$(id)'])), 'an unknown task is refused');
ok(is_string(blast_option_problem(['evalue' => '1', 'word_size' => 2], 'blastn')) && blast_option_problem(['evalue' => '1', 'word_size' => 11], 'blastn') === null,
   'blastn word size below 4 is refused; 11 passes');
ok(is_string(blast_option_problem(['evalue' => '1', 'word_size' => 9], 'blastp')) && blast_option_problem(['evalue' => '1', 'word_size' => 3], 'blastp') === null,
   'protein word size outside 2-7 is refused; 3 passes');
ok(is_string(blast_option_problem(['evalue' => '1', 'perc_identity' => '150'])) && is_string(blast_option_problem(['evalue' => '1', 'threshold' => '-1']))
   && blast_option_problem(['evalue' => '1', 'perc_identity' => '90', 'threshold' => '11']) === null,
   'percent identity outside 0-100 and a negative threshold are refused');
$_r = runBlastSearch('>q\nACGT', '/nonexistent/db', 'blastn', ['evalue' => '1e-3$(id)']);
ok($_r['success'] === false && $_r['stderr'] === '' && strpos($_r['error'], 'E-value') !== false,
   'runBlastSearch() answers a bad E-value itself (no stderr, so it is shown, not logged as a server fault)');
$_f = blast_failure_for_display($_r, false);
ok($_f['log'] === false, 'and the page does not log it');
$_usage = "USAGE\n  blastp [-h] [-help]\n  lots of options\n\nError: Cannot convert string 'x' to double\nError: Argument \"evalue\". Argument cannot be converted\n";
ok(blast_stderr_summary($_usage) === "Error: Cannot convert string 'x' to double\nError: Argument \"evalue\". Argument cannot be converted",
   'the logged stderr keeps the Error: lines, not the usage dump');
ok(blast_stderr_summary("BLAST Database error: No alias or index file found") === "BLAST Database error: No alias or index file found",
   'stderr without a usage dump is kept as is');

// ----------------------------------------------------------------------------
group('All sites page: what each site needs, and who may see it (lib/site_fleet.php)');
require_once "$BASE/lib/site_fleet.php";
$_now = 1800000000;
$_run = fn($ago, $ok = true) => ['id' => 'x', 'scope' => 'all', 'started_at' => $_now - $ago - 5, 'finished_at' => $_now - $ago,
                                  'outcome' => 'ok', 'tasks' => [['name' => 't', 'ok' => $ok, 'error' => $ok ? null : 'boom']]];
$_clean = ['housekeeping_runs' => [$_run(600)], 'perm_summary' => ['finding_count' => 0, 'high' => 0],
           'env_warnings' => [], 'jbrowse_index_summary' => ['need' => 0, 'broken' => 0],
           'site_data_backup' => ['status' => 'ok', 'git' => ['uncommitted' => 0]],
           'ontologies' => ['ontologies' => ['GO' => ['state' => 'not_built'], 'PLANA' => ['state' => 'current']]]];
ok(moop_fleet_alerts($_clean, ['requested_at' => $_now - 600], $_now) === [], 'a healthy site has no alerts (an ontology never built is normal, not a problem)');
$_types = fn($st, $ex = []) => array_column(moop_fleet_alerts($st, $ex + ['requested_at' => $_now - 600], $_now), 'type');
ok($_types($_clean, ['messages' => 2, 'errors' => 1]) === ['messages', 'errors'], 'new messages and logged problems are listed');
ok($_types(['housekeeping_runs' => [$_run(3 * 86400)]] + $_clean, ['requested_at' => $_now - 3 * 86400]) === ['stale'],
   'a site whose checks last ran 3 days ago says so (nobody opened it), and is not called broken');
ok($_types(['perm_summary' => ['finding_count' => 3, 'high' => 1]] + $_clean) === ['permissions'], 'permission findings are listed');
ok($_types(['jbrowse_index_summary' => ['need' => 2, 'broken' => 0]] + $_clean) === ['jbrowse'], 'gene sets whose browser tracks need rebuilding are listed');
ok($_types(['site_data_backup' => ['status' => 'ok', 'git' => ['uncommitted' => 4]]] + $_clean) === ['backup'], 'uncommitted site-data changes are listed');
ok($_types(['ontologies' => ['ontologies' => ['GO' => ['state' => 'failed']]]] + $_clean) === ['ontologies'], 'a failed ontology build is listed');
ok($_types(['library_advisories' => ['packages' => [['vulns' => ['X']], ['vulns' => []]]]] + $_clean) === ['libraries'], 'a library with a known vulnerability is listed');
$_a = moop_fleet_alerts($_clean, ['messages' => 1], $_now);
ok($_a[0]['page'] === 'admin/manage_feedback.php' && $_a[0]['label'] === '1 new message', 'each alert links to the page that deals with it');
// Who sees a site: admin in THAT site's users file.
$_uf = tempnam(sys_get_temp_dir(), 'fleetu');
file_put_contents($_uf, json_encode(['sofia' => ['role' => 'admin'], 'pat' => ['role' => 'collaborator']]));
ok(moop_fleet_is_admin_there($_uf, 'sofia') === true, 'an admin there sees the site');
ok(moop_fleet_is_admin_there($_uf, 'pat') === false && moop_fleet_is_admin_there($_uf, 'nobody') === false,
   'a collaborator there, or someone with no account there, does not');
ok(moop_fleet_is_admin_there('/nonexistent/users.json', 'sofia') === false, 'an unreadable users file shows nothing');
@unlink($_uf);
$_d = sys_get_temp_dir() . '/fleet_site_' . getmypid() . '/demo';
@mkdir("$_d/config", 0700, true);
file_put_contents("$_d/config/config_editable.json", json_encode(['public_url' => 'https://demo.example.org/', 'link_prefix' => '/', 'siteTitle' => 'Demo']));
$_i = moop_fleet_site_info($_d);
ok($_i['base_url'] === 'https://demo.example.org' && $_i['title'] === 'Demo'
   && $_i['users_file'] === dirname(dirname($_d)) . '/demo-private/users.json',
   'another site\'s address, title and users file come from its own settings (site_config.php defaults otherwise)');
@unlink("$_d/config/config_editable.json"); @rmdir("$_d/config"); @rmdir($_d); @rmdir(dirname($_d));

// ----------------------------------------------------------------------------
// Gene page picture: row spacing added to jb2export's SVG, and region by strand (lib/gene_track_picture_draw.php)
echo "\nGene page picture\n";
require_once __DIR__ . '/../lib/gene_track_picture_draw.php';
$_row = fn($y) => '<g transform="translate(0 ' . $y . ')"><g transform="translate(0 18)"><path/></g></g>';
$_svg = '<svg width="1100" height="300" xmlns="http://www.w3.org/2000/svg" viewBox="0,0,1200,300"><rect width="1200" height="300" fill="#fff"></rect>'
      . $_row(0) . $_row(113) . $_row(176) . '</svg>';
$_sp = moop_gtp_space_rows($_svg, 3, 10);
ok(strpos($_sp, 'translate(0 0)"><g') !== false && strpos($_sp, 'translate(0 123)"><g') !== false
   && strpos($_sp, 'translate(0 196)"><g') !== false, 'row k moves down k x gap (first row stays)');
ok(strpos($_sp, 'height="320"') !== false && strpos($_sp, 'viewBox="0,0,1200,320"') !== false
   && strpos($_sp, '<rect width="1200" height="320"') !== false, 'the picture and its background grow by (rows-1) x gap');
ok(moop_gtp_space_rows($_svg, 4, 10) === $_svg, 'a row count that does not match (another JBrowse layout) leaves the picture unchanged');
ok(moop_gtp_region(['chr' => 'c', 'start' => 10000, 'end' => 20000, 'strand' => '+'], 5000, 2000, null) === ['chr' => 'c', 'start' => 5000, 'end' => 22000]
   && moop_gtp_region(['chr' => 'c', 'start' => 10000, 'end' => 20000, 'strand' => '-'], 5000, 2000, null) === ['chr' => 'c', 'start' => 8000, 'end' => 25000],
   'upstream is before the START on + and after the END on - (the region flips with the strand)');
ok(moop_gtp_region(['chr' => 'c', 'start' => 100, 'end' => 300, 'strand' => '+'], 0, 0, 4000) === ['chr' => 'c', 'start' => 1, 'end' => 4000],
   'a short gene is widened, but never past the ends of its sequence');

// --- Download names from gene-set sources (lib/download_filename.php, 2026-12-11) ---
group('Download names name the gene set');
require_once __DIR__ . '/../lib/download_filename.php';
$_one = [['organism' => 'Danio_rerio', 'assembly' => 'GCF_049306965.2', 'gene_set' => 'RS_2026_07']];
ok(moop_download_gene_set_scope($_one) === ['Danio_rerio', 'GCF_049306965.2', 'RS_2026_07'],
   'one gene set is named organism + assembly + gene set');
ok(moop_download_gene_set_scope(array_merge($_one, $_one)) === ['Danio_rerio', 'GCF_049306965.2', 'RS_2026_07'],
   'the same gene set twice is still one gene set');
ok(moop_download_gene_set_scope(array_merge($_one, [['organism' => 'Danio_rerio', 'assembly' => 'GCA_000002035.4', 'gene_set' => '20260404']])) === ['Danio_rerio'],
   'two gene sets of one organism are named by the organism');
ok(moop_download_gene_set_scope(array_merge($_one, [['organism' => 'Nothobranchius_furzeri', 'assembly' => 'GCF_043380555.1', 'gene_set' => 'RS_2024_12']])) === ['2-organisms'],
   'several organisms are counted, not named after one');
ok(moop_download_what('kegg_map04310', 'moopmart') === 'kegg_map04310' && moop_download_what('GO:0007507_genes', 'moopmart') === 'GO_0007507_genes',
   'a caller hint names the file, reduced to filename-safe characters');
ok(moop_download_what('../../x"; y', 'moopmart') === 'x_y' && moop_download_what('', 'moopmart') === 'moopmart' && moop_download_what(null, 'moopmart') === 'moopmart',
   'an unsafe or missing hint cannot escape the name; empty falls back');
$_fn = moop_download_filename('gene_table', array_merge(moop_download_gene_set_scope($_one), ['']), 'tsv');
ok(preg_match('/^gene_table_Danio_rerio_GCF_049306965\.2_RS_2026_07_\d{4}-\d{2}-\d{2}\.tsv$/', $_fn) === 1,
   'the gene set page Gene table file: ' . $_fn);

group('One gene here, two in the clade gene set: one ortholog block');
$_bent = fn(string $self, array $orths, array $fam, string $pid) => ['clade' => 'c', 'label' => 'C', 'family' => 'N0.HOG1', 'orthogroup' => 'OG1',
    'via' => ['gene' => $self, 'gene_set' => 'RS'], 'self_gene' => $self, 'self_set' => 'RS', 'organism' => 'Dr',
    'organisms' => ['Dr' => ['assembly' => 'a', 'gene_set' => 'RS', 'self' => true, 'orthologs' => [], 'family' => $fam],
                    'Nf' => ['assembly' => 'b', 'gene_set' => 'RS2', 'self' => false, 'family' => [],
                             'orthologs' => array_map(fn($g) => ['gene' => $g, 'kind' => 'many:many', 'support' => 'co_ortholog', 'evalue' => '0',
                                                                  'bitscore' => '1', 'pident' => $pid, 'cov_self' => '1', 'cov_other' => '1'], $orths)]]];
$_mg = moop_clade_merge_bridged([$_bent('793035', ['n1', 'n2'], ['100136837', 'p1'], '47.7'), $_bent('100136837', ['n1', 'n2'], ['793035', 'p1'], '46.5')]);
ok(count($_mg) === 1 && $_mg[0]['via']['genes'] === ['793035', '100136837'] && count($_mg[0]['merged']) === 2
   && $_mg[0]['organisms']['Nf']['orthologs'][0]['ev_by']['100136837']['pident'] === '46.5' && $_mg[0]['organisms']['Dr']['family'] === ['p1'],
   'same orthologs: one block naming both genes, each pair keeps its own evidence, neither gene listed as the other\'s family');
ok(count(moop_clade_merge_bridged([$_bent('A', ['n1'], [], '1'), $_bent('B', ['n2'], [], '1')])) === 2,
   'different orthologs: separate blocks (the difference is real)');
ok(substr_count(moop_clade_homologs_tsv(['clades' => $_mg]), "\n") === 1 + 4, 'the download keeps one row per pair (2 genes x 2 orthologs)');

group('Downloads sent by nginx: only files nginx can read (lib/send_file.php)');
require_once "$BASE/lib/send_file.php";
$_sf = sys_get_temp_dir() . '/moop_sf_' . bin2hex(random_bytes(4));
mkdir("$_sf/organisms/Org/.older_versions/gs", 0755, true);
$_org = realpath("$_sf/organisms");
foreach (["$_org/Org", "$_org/Org/.older_versions", "$_org/Org/.older_versions/gs"] as $_d) chmod($_d, 0755);   // umask may have trimmed mkdir's mode
$_f   = "$_org/Org/.older_versions/gs/genes.gff";
file_put_contents($_f, 'x');
$_gid = filegroup($_f);
chmod($_f, 0644);
ok(moop_sendfile_nginx_can_read($_f, $_org, -1), 'world-readable file in traversable folders: nginx sends it');
chmod($_f, 0660);
ok(moop_sendfile_nginx_can_read($_f, $_org, $_gid), 'group-only file, nginx in that group (the proven gid): nginx sends it');
ok(!moop_sendfile_nginx_can_read($_f, $_org, -1), 'group-only file, no proven group: PHP sends it');
ok(!moop_sendfile_nginx_can_read($_f, $_org, $_gid + 1), 'group-only file of ANOTHER group: PHP sends it');
chmod("$_org/Org/.older_versions", 0750);
ok(moop_sendfile_nginx_can_read($_f, $_org, $_gid), 'a group-only folder on the way, same group: still nginx');
chmod("$_org/Org/.older_versions", 0700);
ok(!moop_sendfile_nginx_can_read($_f, $_org, $_gid), 'a folder nginx cannot cross: PHP sends it');
chmod("$_org/Org/.older_versions", 0755);
chmod($_f, 0600);
ok(!moop_sendfile_nginx_can_read($_f, $_org, $_gid), 'an owner-only file: PHP sends it');
$_want = '/organisms/Org/.older_versions/gs/a%20b.gff';
ok(substr(moop_sendfile_internal_uri($_org, "$_org/Org/.older_versions/gs/a b.gff"), -strlen($_want)) === $_want,
   'the internal address keeps the dot-folder and encodes each name');
$_ss = $_SERVER['SERVER_SOFTWARE'] ?? null;
$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
ok(moop_sendfile_uri($_f) === null, 'not nginx: PHP always sends');
if ($_ss === null) unset($_SERVER['SERVER_SOFTWARE']); else $_SERVER['SERVER_SOFTWARE'] = $_ss;
exec('rm -rf ' . escapeshellarg($_sf));

// Genome-browser files by session, no token in the address (lib/jbrowse/track_allow.php, 2026-12-16).
group('JBrowse session-mode file addresses');
require_once dirname(__DIR__) . '/lib/jbrowse/track_allow.php';
$_ta = ['org' => 'Org_a', 'asm' => 'GCA_1'];
$_tcm = ConfigManager::getInstance(); $_tcp = new ReflectionProperty($_tcm, 'config'); $_tcp->setAccessible(true);
$_tc_prev = $_tcp->getValue($_tcm);
$_tc = $_tc_prev; $_site = (string) ($_tc['site'] ?? 'moop');
$_tc['tracks_server'] = ['enabled' => true, 'url' => 'https://tracks.example.org/moop', 'proxy_path' => 'api/jbrowse2/tracks-proxy'];
$_tc['jbrowse2']['trusted_tracks_servers'] = [];
$_tc['jbrowse2']['session_track_urls'] = false;
$_tcp->setValue($_tcm, $_tc);
$_adapter = ['type' => 'BamAdapter',
    'bamLocation'  => ['uri' => 'https://tracks.example.org/moop/data/tracks/Org_a/GCA_1/r.bam'],
    'index'        => ['location' => ['uri' => 'https://tracks.example.org/moop/data/tracks/Org_a/GCA_1/r.bam.bai']],
    'seq'          => ['uri' => "/$_site/data/genomes/Org_a/GCA_1/reference.fasta"],
    'local'        => ['uri' => "/$_site/data/tracks/Org_a/GCA_1/x.bw"],
    'outside'      => ['uri' => 'https://hgdownload.example.net/x.bw']];
$_claims = [];
$_out = addTokenToAdapterUrls($_adapter, 'Org_a', 'GCA_1', 'PUBLIC', true, $_claims);
ksort($_claims);
ok(array_keys($_claims) === ['genomes:Org_a/GCA_1/reference.fasta', 'remote:Org_a/GCA_1/r.bam', 'remote:Org_a/GCA_1/r.bam.bai', 'tracks:Org_a/GCA_1/x.bw'],
   'collect mode lists each served file by kind (an outside server\'s file is not ours to serve)');
ok($_out === $_adapter, 'collect mode mints no token and leaves the addresses alone');

// Switch on, in this process only. Local files lose their tokens; remote ones keep theirs until
// session_auth_path is set (its nginx location must exist first).
$_tc['jbrowse2']['session_track_urls'] = true; $_tcp->setValue($_tcm, $_tc);
$_kp = moop_jwt_key_paths()['private'] ?? '';
if (is_readable($_kp)) {
    $_on = addTokenToAdapterUrls($_adapter, 'Org_a', 'GCA_1', 'PUBLIC');
    ok(strpos($_on['seq']['uri'], 'token=') === false && strpos($_on['seq']['uri'], '/api/jbrowse2/genome_file.php?organism=Org_a&assembly=GCA_1&file=Org_a%2FGCA_1%2Freference.fasta') !== false
       && strpos($_on['local']['uri'], '/api/jbrowse2/track_file.php?organism=Org_a&assembly=GCA_1&file=') !== false && strpos($_on['local']['uri'], 'token=') === false,
       'session mode: this site\'s files get token-free addresses naming organism + assembly');
    ok(strpos($_on['bamLocation']['uri'], '/api/jbrowse2/tracks-proxy/api/jbrowse2/tracks.php?file=') !== false && strpos($_on['bamLocation']['uri'], 'token=') !== false,
       'session mode without session_auth_path: tracks-server files keep their token (nginx location not proven)');
    $_tc['tracks_server']['session_auth_path'] = 'api/jbrowse2/tracks-auth'; $_tcp->setValue($_tcm, $_tc);
    $_on = addTokenToAdapterUrls($_adapter, 'Org_a', 'GCA_1', 'PUBLIC');
    ok(strpos($_on['bamLocation']['uri'], '/api/jbrowse2/tracks-auth?organism=Org_a&assembly=GCA_1&file=Org_a%2FGCA_1%2Fr.bam') !== false && strpos($_on['bamLocation']['uri'], 'token=') === false,
       'session mode + session_auth_path: tracks-server files go through the checking nginx location, no token');
    $_srv = addTokenToAdapterUrls($_adapter, 'Org_a', 'GCA_1', 'PUBLIC', false);
    ok(strpos($_srv['bamLocation']['uri'], 'https://tracks.example.org/moop/api/jbrowse2/tracks.php?file=') === 0 && strpos($_srv['seq']['uri'], 'token=') !== false,
       'the picture service (not a browser) still gets signed addresses');
    ok(strpos($_on['outside']['uri'], 'token') === false, 'an outside server never gets a token');
} else {
    ok(true, 'session-mode address tests skipped: no JWT key in this checkout');
}
$_tcp->setValue($_tcm, $_tc_prev);

ok(moop_track_auth_parse('/api/jbrowse2/tracks-auth?organism=O&assembly=A&file=O%2FA%2Fr.bam') === ['O', 'A', 'O/A/r.bam'],
   'track_auth: organism, assembly, file');
$_bad = ['?organism=O&assembly=A&file=a&file=b' => 'a repeated key', '?organism=O&assembly=A&file=a&token=t' => 'an extra key',
         '?organism=O&assembly=A' => 'no file', '?organism=O&assembly=A&file=O/../B/x' => '..', '?organism=O&assembly=A&file=O//x' => '//',
         '?organism=O&assembly=A&file=x%0Ay' => 'a control character', '' => 'nothing', '?organism=O&assembly=A&file%5B%5D=x' => 'file[]'];
$_bad_ok = true;
foreach ($_bad as $_q => $_why) if (moop_track_auth_parse('/api/jbrowse2/tracks-auth' . $_q) !== null) { $_bad_ok = false; echo "   accepted: $_why\n"; }
ok($_bad_ok, 'track_auth refuses repeated/extra keys, a missing file, .., //, control characters');
ok(!moop_jbrowse_session_file_allowed('../x', 'A', 'tracks:x') && !moop_jbrowse_session_file_allowed('O', 'A/B', 'tracks:x')
   && !moop_jbrowse_session_file_allowed('O', 'A', 'tracks:O/../x'), 'session check: bad organism/assembly names and .. are refused before any lookup');

group('Genome browser search index (trix) exact lookup');
require_once __DIR__ . '/../lib/gene_lookup.php';
// A small sorted .ix with an .ixx of 3 blocks (prefix width 6 + 10 hex offset), as `jbrowse text-index`
// writes them. The word must be found in whichever block holds it, and only as a WHOLE word.
$_tx = sys_get_temp_dir() . '/moop_trix_' . getmypid();
@mkdir($_tx);
$_lines = [];
foreach (['aaa1', 'abc', 'brca2', 'gene-x', 'loc12', 'loc123', 'loc1234', 'si:dkey-1.2', 'zzz'] as $_w) {
    $_lines[] = $_w . ' ["c1%3A10..20"|"t"|"' . rawurlencode(strtoupper($_w)) . '"|"id-' . $_w . '"],1';
}
$_ix = implode("\n", $_lines) . "\n";
$_off = []; $_pos = 0;
foreach ($_lines as $_i => $_l) { if (in_array($_i, [0, 3, 6], true)) $_off[] = str_pad(substr(explode(' ', $_l)[0], 0, 6), 6) . sprintf('%010X', $_pos); $_pos += strlen($_l) + 1; }
file_put_contents("$_tx/a.ix", $_ix);
file_put_contents("$_tx/a.ixx", implode("\n", $_off) . "\n");
ok(count(moop_trix_find("$_tx/a.ix", 'LOC123')) === 1, 'trix: a word in a middle block, case ignored');
ok(count(moop_trix_find("$_tx/a.ix", 'zzz')) === 1 && count(moop_trix_find("$_tx/a.ix", 'aaa1')) === 1, 'trix: first and last word');
ok(moop_trix_find("$_tx/a.ix", 'loc1') === [] && moop_trix_find("$_tx/a.ix", 'loc12345') === [], 'trix: a prefix or a longer word is not a match');
ok(count(moop_trix_find("$_tx/a.ix", 'si:dkey-1.2')) === 1, 'trix: punctuation inside a word');
ok(moop_trix_find("$_tx/missing.ix", 'abc') === [] && moop_trix_find("$_tx/a.ix", 'two words') === [], 'trix: no index or a phrase -> nothing');
array_map('unlink', glob("$_tx/*")); @rmdir($_tx);

group('Track sheet FEATURE_FILTER -> JBrowse jexlFilters');
require_once __DIR__ . '/../lib/jbrowse/feature_filter.php';
require_once __DIR__ . '/../lib/jbrowse/GoogleSheetsParser.php';
ok(moop_jbrowse_feature_filter('source=protein2genome')[0] === ["get(feature,'source') == 'protein2genome'"], 'filter: one value');
ok(moop_jbrowse_feature_filter('source = est2genome, blastn')[0] === ["(get(feature,'source') == 'est2genome' || get(feature,'source') == 'blastn')"], 'filter: any of several values');
ok(moop_jbrowse_feature_filter('gene_biotype!=protein_coding,pseudogene')[0] === ["(get(feature,'gene_biotype') != 'protein_coding' && get(feature,'gene_biotype') != 'pseudogene')"], 'filter: none of several values');
ok(moop_jbrowse_feature_filter('type=gene; Cpc2=noncoding')[0] === ["get(feature,'type') == 'gene'", "get(feature,'cpc2') == 'noncoding'"], 'filter: ; = all must hold, attribute name lower-cased');
ok(moop_jbrowse_feature_filter("Note=it's")[0] === ["get(feature,'note') == 'it\\'s'"], 'filter: a quote in a value is escaped');
ok(moop_jbrowse_feature_filter('')[0] === [] && moop_jbrowse_feature_filter(' ')[1] === null, 'filter: blank = no filter, no error');
ok(moop_jbrowse_feature_filter('protein2genome')[1] !== null && moop_jbrowse_feature_filter('source=')[1] !== null
   && moop_jbrowse_feature_filter("x') || true || ('=1")[1] !== null, 'filter: no field, no value, or a field that is not a name -> error');
$_ffj = moop_jbrowse_feature_filter('source=repeatmasker')[0][0];
ok(strpos($_ffj, 'jexl:') !== 0, 'filter: no "jexl:" prefix (JBrowse 4.3 adds it; a doubled prefix breaks the track)');
$_d = moop_jbrowse_feature_display('track_x', '');
ok($_d === ['type' => 'LinearBasicDisplay', 'displayId' => 'track_x-LinearBasicDisplay'], 'display: no filter -> exactly the old display (no new key)');
$_threw = false; try { moop_jbrowse_feature_display('t', 'nonsense'); } catch (InvalidArgumentException $e) { $_threw = true; }
ok($_threw, 'display: an invalid filter is refused, never built as an unfiltered track');
$_gp = new GoogleSheetsParser();
ok($_gp->generateBrowserTrackId('/a/f.gff.gz') === 'track_' . substr(md5('/a/f.gff.gz'), 0, 10), 'browser ID: a row with no filter keeps md5(path) -- saved links survive');
ok($_gp->generateBrowserTrackId('/a/f.gff.gz', 'source=x') !== $_gp->generateBrowserTrackId('/a/f.gff.gz', 'source=y')
   && $_gp->generateBrowserTrackId('/a/f.gff.gz', 'source=x') !== $_gp->generateBrowserTrackId('/a/f.gff.gz'), 'browser ID: different filters on one file -> different IDs');
ok($_gp->generateBrowserTrackId('/a/f.gff.gz', 'source = x') === $_gp->generateBrowserTrackId('/a/f.gff.gz', 'source=x'), 'browser ID: spaces in the filter do not change it');
$_tsv = "TRACK_ID\tNAME\tTRACK_PATH\tACCESS\tFEATURE_FILTER\nr1\tProteins\t/a/f.gff.gz\tPUBLIC\tsource=protein2genome\nr2\tAll\t/a/f.gff.gz\tPUBLIC\t\n";
$_pt = $_gp->parseTracks($_tsv, 'Org', 'Asm')['regular'];
ok(count($_pt) === 2 && ($_pt[0]['feature_filter'] ?? '') === 'source=protein2genome' && !isset($_pt[1]['feature_filter'])
   && $_pt[0]['browser_track_id'] !== $_pt[1]['browser_track_id'], 'sheet: FEATURE_FILTER reaches the track data, and the two rows get different IDs');
ok(!isset($_pt[0]['sheet_metadata']['feature_filter']), 'sheet: FEATURE_FILTER is a control column, not shown as a description field');

// ----------------------------------------------------------------------------
// health.php — the outside uptime monitor's address (2026-12-18). It must never be gated: loading
// access_control.php (directly or via tool_init/admin_init) would put it behind the human check, and
// every monitor check would end in a 403 again — as every UptimeRobot check did until today.
group('health.php is never gated');
$_hp = (string) file_get_contents(__DIR__ . '/../health.php');
ok($_hp !== '' && preg_match('#(access_control|tool_init|admin_init|session_init)\.php#', preg_replace('#/\*.*?\*/#s', '', $_hp)) === 0,
   'health.php loads no login/session/human-check code');
ok(strpos($_hp, 'http_response_code(503)') !== false && strpos($_hp, '"ok\n"') !== false, 'health.php answers ok, or 503 when a check fails');

// Data health 'not in the taxonomy tree' (2026-12-18): only organisms with data count. A folder with
// just organism.json (Planosphere's Smed) is never in the homepage selector, so it is not "missing".
group('Not-in-tree warning skips organisms with no data');
$_nt = getOrganismsNotInTree([
    'Info_only' => ['has_db' => false, 'assemblies' => [],     'overall_status' => ['checks' => ['in_taxonomy_tree' => false]]],
    'Has_data'  => ['has_db' => true,  'assemblies' => ['A1'], 'overall_status' => ['checks' => ['in_taxonomy_tree' => false]]],
    'In_tree'   => ['has_db' => true,  'assemblies' => ['A1'], 'overall_status' => ['checks' => ['in_taxonomy_tree' => true]]],
]);
ok($_nt === ['Has_data'], 'only the organism WITH data and not in the tree is reported');

// ----------------------------------------------------------------------------
echo "\n" . str_repeat('-', 60) . "\n";
echo "Smoke tests: $PASS passed, $FAIL failed\n";
if ($FAIL > 0) {
    echo "FAILED:\n  - " . implode("\n  - ", $FAILURES) . "\n";
    exit(1);
}
echo "ALL SMOKE TESTS PASSED\n";
exit(0);
