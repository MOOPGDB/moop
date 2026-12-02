<?php
/**
 * FEATURED EXPRESSION EXPERIMENTS — Admin Controller (2026-12-02)
 *
 * Which expression experiments a gene page shows first, per gene set, and in what order. The gene
 * page shows the featured ones and puts the rest behind "Show all N experiments"; with none
 * featured it shows the first five (folder order). The Expression tool and the API list featured
 * experiments first too -- the order comes from moop_expression_bundle_experiments().
 *
 * Saves 'featured' (a position, 1 = first) per experiment in metadata/expression_overrides.json,
 * next to the other web-side overrides; every other field there is kept. Bundles are never touched.
 * Linked from Admin -> Manage Tools (the Expression row), like Rosetta Stone's settings.
 * CSRF is verified in admin_init.php on every POST. POST-redirect-GET. No JavaScript.
 */
include_once __DIR__ . '/admin_init.php';
include_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/expression_functions.php';
require_once __DIR__ . '/../lib/access_rules.php';
require_once __DIR__ . '/../lib/functions_access.php';
require_once __DIR__ . '/../lib/access_overview.php';

$ov_file   = moop_expression_overrides_file();
$overrides = moop_expression_load_overrides($ov_file);   // null = the file exists but cannot be read
$write_error = '';
if ($overrides === null) {
    $write_error = "$ov_file cannot be read, so nothing can be saved until it is fixed (and gene pages show no expression meanwhile).";
} elseif (file_exists($ov_file) ? !is_writable($ov_file) : !is_writable(dirname($ov_file))) {
    $write_error = (file_exists($ov_file) ? $ov_file : dirname($ov_file)) . ' is not writable by the web server.';
}

// Who can see each experiment: the Access Overview's own rows (experiment rule narrowed by its gene
// set's audience), so this page and that one can never disagree. Changed only there -- one home.
$ao_ctx = moop_access_overview_context();
$who_by_key = [];
foreach (moop_access_overview_expression($ao_ctx) as $row) {
    if (!empty($row['edit']['key'])) $who_by_key[$row['edit']['key']] = $row;
}

// Every gene set with expression bundles -- admins see all of them, readable or not.
$organism_data = rtrim($config->getPath('organism_data'), '/');
$gene_sets = [];
foreach (glob("$organism_data/*/*/*/expression", GLOB_ONLYDIR) ?: [] as $dir) {
    [$organism, $assembly, $gene_set] = array_slice(explode('/', $dir), -4, 3);
    $prefix  = "$organism/$assembly/$gene_set/";
    $skipped = [];
    $exps    = moop_expression_bundle_experiments($dir, $prefix, $overrides ?? [], $skipped);
    $slugs   = array_merge(array_column($exps, 'slug'), array_keys($skipped));
    if (!$slugs) continue;
    // One gene with data, so the admin can look at the result on a real gene page.
    $example = '';
    if ($exps && ($fh = @fopen($exps[0]['tpm_file'], 'r'))) {
        fgets($fh);
        $example = (string) strtok((string) fgets($fh), "\t");
        fclose($fh);
    }
    [, $genome_name] = getAssemblyInfo($assembly, "$organism_data/$organism/organism.sqlite");
    $gene_sets[$prefix] = [
        'organism' => $organism, 'assembly' => $assembly, 'gene_set' => $gene_set,
        'label'    => gene_set_label($organism, $genome_name, $assembly, $gene_set),
        'experiments' => array_map(fn($e) => [
            'slug'     => $e['slug'],
            'label'    => $e['label'],
            'unit'     => $e['unit'],
            'groups'   => count(array_unique(array_column($e['samples'], 'group_name'))),
            'samples'  => count($e['samples']),
            'featured' => $e['featured'],
            'access'   => $who_by_key['expression:' . $prefix . $e['slug']]['who']
                          ?? moop_access_rule_label(moop_analysis_rule('expression:' . $prefix . $e['slug'],
                              moop_access_level_to_setting($e['access_level']))),
            'restricted' => (bool) ($who_by_key['expression:' . $prefix . $e['slug']]['restricted'] ?? true),
            'why'      => (string) ($who_by_key['expression:' . $prefix . $e['slug']]['why'] ?? ''),
        ], $exps),
        'skipped'  => $skipped,
        'example'  => $example,
    ];
}
ksort($gene_sets);

$flash_and_back = function (string $type, string $msg, string $anchor = '') {
    $_SESSION['expression_flash'] = ['type' => $type, 'msg' => $msg];
    header('Location: manage_expression.php' . $anchor);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $prefix = (string) ($_POST['gene_set'] ?? '');
    if (!isset($gene_sets[$prefix])) $flash_and_back('danger', 'Not saved: unknown gene set.');
    if ($write_error !== '') $flash_and_back('danger', 'Not saved: ' . htmlspecialchars($write_error));
    $gs    = $gene_sets[$prefix];
    $known = array_column($gs['experiments'], 'slug');
    // The form lists every experiment it showed; a POST that lost them would read as "none featured".
    $listed = array_map('strval', (array) ($_POST['listed'] ?? []));
    if (array_diff($known, $listed)) {
        $flash_and_back('danger', 'Not saved: the request did not come from this form. Nothing was changed.');
    }
    $on  = array_values(array_intersect($known, array_map('strval', (array) ($_POST['featured'] ?? []))));
    $pos = (array) ($_POST['position'] ?? []);
    // Ticked experiments in the order of their position numbers; a blank number goes after the
    // numbered ones, in the order the page listed them.
    $place = array_flip($known);
    usort($on, function ($a, $b) use ($pos, $place) {
        $pa = ctype_digit((string) ($pos[$a] ?? '')) ? (int) $pos[$a] : PHP_INT_MAX;
        $pb = ctype_digit((string) ($pos[$b] ?? '')) ? (int) $pos[$b] : PHP_INT_MAX;
        return [$pa, $place[$a]] <=> [$pb, $place[$b]];
    });
    // Skipped (unreadable) experiments keep whatever they had: they are not in this form.
    $r = moop_expression_featured_save($ov_file, $prefix, $known, $on);
    if (!$r['ok']) $flash_and_back('danger', 'Not saved: ' . htmlspecialchars((string) $r['error']));
    $flash_and_back('success', $on
        ? 'Saved. Featured on ' . htmlspecialchars($gs['label']) . ': ' . htmlspecialchars(implode(', ', $on)) . '.'
        : 'Saved. Nothing featured on ' . htmlspecialchars($gs['label']) . ': gene pages show the first five experiments.',
        '#gs-' . md5($prefix));
}

$flash = $_SESSION['expression_flash'] ?? null;
unset($_SESSION['expression_flash']);

echo render_display_page(__DIR__ . '/pages/manage_expression.php', [
    'gene_sets'   => $gene_sets,
    'write_error' => $write_error,
    'ov_file'     => $ov_file,
    'flash'       => $flash,
    'tool_on'     => $config->isToolEnabled('expression'),
], 'Featured expression experiments');
