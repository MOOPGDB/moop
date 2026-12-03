<?php
/**
 * Gene expression from TPM (bulk) or CPM (single-cell) tables -- each experiment says its unit.
 *
 * Contract: notes/EXPRESSION_BUNDLE_SPEC.md. In short:
 *
 *   organisms/{Org}/{Asm}/{GeneSet}/expression/{experiment}/   an "expression bundle":
 *       counts.tsv, tpm.tsv, samples.tsv, experiment.json, [qc.tsv], [provenance.json]
 *
 * Bundles are built on the compute box and copied over whole; the web server only READS them,
 * straight from disk — there is no database. Data that arrives any other way (a directory of
 * per-sample htseq-count files, say) is turned into a bundle by a converter first
 * (scripts/expression_import_htseq.php), so a change in how data is delivered never reaches the
 * pages.
 *
 * The parse/match functions take plain arrays and paths and never touch ConfigManager or the
 * session, so tests/smoke_tests.php can drive them on a made-up gene set.
 *
 * A missing value (NA, empty) is read as null and is NOT zero: "not measured" and "measured,
 * not expressed" are different answers to "is this gene expressed?".
 */

const MOOP_EXPRESSION_DEFAULT_THRESHOLD = 1.0;   // in the experiment's unit

/**
 * The unit an experiment's values are in, from experiment.json "unit" (spec: TPM for bulk RNA-seq,
 * CPM for single-cell pseudobulk). Absent = TPM, the bundle spec's default, so bundles written
 * before the field existed read as they always did. Shown as a label only -- it never changes a
 * number -- so anything outside the expected short form is logged and read as TPM rather than
 * printed into the page.
 */
function moop_expression_unit(array $meta): string
{
    $unit = trim((string)($meta['unit'] ?? ''));
    if ($unit === '') return 'TPM';
    if (!preg_match('/^[A-Za-z][A-Za-z0-9 .\/-]{0,11}$/', $unit)) {
        error_log("expression: experiment.json unit '$unit' is not a unit name -- reading as TPM");
        return 'TPM';
    }
    return $unit;
}

/** The units of some experiments, each once, in order: "TPM", or "TPM / CPM" when they differ. */
function moop_expression_units_label(array $experiments): string
{
    $units = array_values(array_unique(array_map(fn($e) => $e['unit'] ?? 'TPM', $experiments)));
    return $units ? implode(' / ', $units) : 'TPM';
}

/** The same units as HTML, each a glossary word (hover for what TPM or CPM means) when the glossary has it. */
function moop_expression_units_html(array $experiments): string
{
    $units = explode(' / ', moop_expression_units_label($experiments));
    return implode(' / ', array_map(fn($u) => function_exists('gloss') ? gloss($u) : htmlspecialchars($u), $units));
}

/**
 * Read a gene × sample matrix (counts.tsv or tpm.tsv): header row of sample ids, one row per id.
 * $integers: counts.tsv — every value must be a whole number. ".gz" is read transparently.
 *
 * @return array{samples: string[], rows: array<string, array<int, float|null>>}
 * @throws RuntimeException on a malformed file — a half-read matrix must never be loaded.
 */
function moop_expression_read_matrix(string $path, bool $integers = false): array
{
    $fh = @fopen(str_ends_with($path, '.gz') ? "compress.zlib://$path" : $path, 'r');
    if (!$fh) throw new RuntimeException("cannot read $path");

    $header  = null;
    $samples = null;
    $rows    = [];
    $line_no = 0;
    while (($line = fgets($fh)) !== false) {
        $line_no++;
        $line = rtrim($line, "\r\n");
        if ($line === '' || $line[0] === '#') continue;
        $cells = array_map('moop_expression_unquote', explode("\t", $line));

        if ($header === null) {
            $header = $cells;
            continue;
        }
        if ($samples === null) {
            // Normally the header's first cell names the id column (its text is ignored). R's
            // write.table() leaves that cell out, so the header is one cell SHORTER than the
            // data rows and every header cell is a sample. Decided once, on the first data row.
            $samples = count($cells) === count($header) + 1 ? $header : array_slice($header, 1);
        }
        if (count($cells) !== count($samples) + 1) {
            fclose($fh);
            throw new RuntimeException("$path line $line_no: " . (count($cells) - 1)
                . " values, header has " . count($samples) . " samples");
        }

        $id = $cells[0];
        if ($id === '') {
            fclose($fh);
            throw new RuntimeException("$path line $line_no: empty id");
        }
        if (isset($rows[$id])) {
            fclose($fh);
            throw new RuntimeException("$path line $line_no: id '$id' appears twice");
        }

        $vals = [];
        foreach (array_slice($cells, 1) as $i => $cell) {
            if ($cell === '' || strcasecmp($cell, 'NA') === 0 || strcasecmp($cell, 'NaN') === 0) {
                $vals[$i] = null;
            } elseif ($integers ? ctype_digit($cell) : (is_numeric($cell) && (float)$cell >= 0)) {
                $vals[$i] = (float)$cell;
            } else {
                fclose($fh);
                throw new RuntimeException("$path line $line_no: '{$cell}' for sample '{$samples[$i]}' is not "
                    . ($integers ? 'a read count (a whole number)' : 'a non-negative value'));
            }
        }
        $rows[$id] = $vals;
    }
    fclose($fh);

    if ($header === null) throw new RuntimeException("$path: no header row");
    if (empty($rows))     throw new RuntimeException("$path: no data rows");
    if (empty($samples))  throw new RuntimeException("$path: no sample columns");
    if (count(array_unique($samples)) !== count($samples)) {
        throw new RuntimeException("$path: a sample name appears twice in the header");
    }
    return ['samples' => $samples, 'rows' => $rows];
}

/**
 * Read a directory of per-sample htseq-count files into the same shape as a matrix.
 *
 * Each file: "id<TAB>count" per line. htseq-count's trailing "__no_feature", "__ambiguous", …
 * counters are not genes; they are returned separately so the build can report them (a sample
 * where most reads are __no_feature was counted against the wrong annotation).
 *
 * Sample name = file name minus a .txt/.tsv/.counts/.htseq/.gz-free extension, in natural order
 * (".2" before ".10"). An id missing from one file is null for that sample, not 0.
 *
 * @return array{samples: string[], rows: array<string, array<int, float|null>>, special: array<string, array<string,int>>}
 */
function moop_expression_read_count_dir(string $dir): array
{
    $files = array_values(array_filter(glob("$dir/*") ?: [], 'is_file'));
    if (!$files) throw new RuntimeException("$dir: no count files");
    natsort($files);
    $files = array_values($files);

    $samples = []; $special = []; $per_sample = [];
    foreach ($files as $i => $file) {
        $name = preg_replace('/\.(txt|tsv|counts?|htseq)$/i', '', basename($file));
        if (isset($special[$name])) throw new RuntimeException("$dir: two files give sample name '$name'");
        $samples[$i] = $name;
        $special[$name] = [];
        $counts = [];
        $line_no = 0;
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $line_no++;
            if (trim($line) === '' || $line[0] === '#') continue;
            $cells = array_map('moop_expression_unquote', explode("\t", rtrim($line, "\r")));
            if (count($cells) !== 2) throw new RuntimeException(basename($file) . " line $line_no: expected 'id<TAB>count'");
            [$id, $n] = $cells;
            if (!ctype_digit($n)) throw new RuntimeException(basename($file) . " line $line_no: '$n' is not a read count");
            if (str_starts_with($id, '__')) { $special[$name][$id] = (int)$n; continue; }
            if (isset($counts[$id])) throw new RuntimeException(basename($file) . " line $line_no: id '$id' appears twice");
            $counts[$id] = (int)$n;
        }
        if (!$counts) throw new RuntimeException(basename($file) . ": no counts");
        $per_sample[$i] = $counts;
    }

    $rows = [];
    $all_ids = array_keys(array_merge(...array_map(fn($c) => array_fill_keys(array_keys($c), true), $per_sample)));
    foreach ($all_ids as $id) {
        $id = (string)$id;
        foreach ($per_sample as $i => $counts) {
            $rows[$id][$i] = isset($counts[$id]) ? (float)$counts[$id] : null;
        }
    }
    return ['samples' => $samples, 'rows' => $rows, 'special' => $special];
}

/**
 * Exonic length of every transcript and gene, from the gene set's exon_coords.tsv.
 *
 * Gene length is the UNION of its transcripts' exons — the same model htseq-count's default
 * "union" mode counts reads over — so overlapping exons are not counted twice.
 * exon_coords.tsv columns: transcript, chrom, strand, "start,end", "s,e;s,e;…" (1-based, inclusive).
 *
 * @param array $transcripts transcript uniquename => gene uniquename
 * @return array<string,int> feature uniquename => length in bases
 */
function moop_expression_feature_lengths(string $exon_coords, array $transcripts): array
{
    $fh = @fopen($exon_coords, 'r');
    if (!$fh) throw new RuntimeException("cannot read $exon_coords");
    $len = []; $gene_blocks = [];
    while (($line = fgets($fh)) !== false) {
        $c = explode("\t", rtrim($line, "\r\n"));
        if (count($c) < 5) continue;
        $tx = $c[0];
        $total = 0;
        foreach (explode(';', $c[4]) as $block) {
            [$s, $e] = array_map('intval', explode(',', $block) + [1 => 0]);
            if ($e < $s) continue;
            $total += $e - $s + 1;
            // Kept as a string, not [s, e] arrays: ~290k exons as PHP arrays exceed 128 MB.
            if (isset($transcripts[$tx])) $gene_blocks[$transcripts[$tx]] = ($gene_blocks[$transcripts[$tx]] ?? '') . "$s,$e;";
        }
        $len[$tx] = $total;
    }
    fclose($fh);

    foreach ($gene_blocks as $gene => $packed) {
        $blocks = array_map(fn($b) => array_map('intval', explode(',', $b)), explode(';', rtrim($packed, ';')));
        usort($blocks, fn($a, $b) => $a[0] <=> $b[0]);
        $total = 0; [$cs, $ce] = $blocks[0];
        foreach (array_slice($blocks, 1) as [$s, $e]) {
            if ($s <= $ce + 1) { $ce = max($ce, $e); continue; }
            $total += $ce - $cs + 1; [$cs, $ce] = [$s, $e];
        }
        $len[$gene] = $total + $ce - $cs + 1;
    }
    return $len;
}

/**
 * Raw counts → TPM, per sample:  rate = count / length;  TPM = rate / Σ rate × 10^6.
 *
 * Only features with a known length enter the sum; the rest come back in 'no_length' and get no
 * TPM. A null count stays null.
 *
 * @param array $rows    feature uniquename => counts per sample
 * @param array $lengths feature uniquename => bases
 * @return array{rows: array<string, array<int, float|null>>, no_length: string[]}
 */
function moop_expression_counts_to_tpm(array $rows, array $lengths): array
{
    $rate = []; $no_length = []; $sum = [];
    foreach ($rows as $f => $counts) {
        $f = (string)$f;
        if (empty($lengths[$f])) { $no_length[] = $f; continue; }
        foreach ($counts as $i => $n) {
            $r = $n === null ? null : $n / $lengths[$f];
            $rate[$f][$i] = $r;
            if ($r !== null) $sum[$i] = ($sum[$i] ?? 0.0) + $r;
        }
    }
    $out = [];
    foreach ($rate as $f => $rs) {
        foreach ($rs as $i => $r) {
            $out[$f][$i] = ($r === null || empty($sum[$i])) ? ($r === null ? null : 0.0) : $r / $sum[$i] * 1e6;
        }
    }
    return ['rows' => $out, 'no_length' => $no_length];
}

function moop_expression_unquote(string $cell): string
{
    $cell = trim($cell);
    if (strlen($cell) >= 2 && $cell[0] === '"' && substr($cell, -1) === '"') {
        $cell = substr($cell, 1, -1);
    }
    return $cell;
}

/**
 * Read samples.tsv and check it against the matrix.
 *
 * Row order is display order. Columns: sample_id, group, optional replicate; every other column
 * (stage, tissue, run_accession, track_key, …) is kept as an attribute — stored, not interpreted,
 * so a new column in the bundle needs no code change.
 * Without the file every sample is its own group, in matrix order.
 *
 * @return array{samples: list<array{name:string, group:string, replicate:string, attrs:array}>, warnings: string[]}
 */
function moop_expression_read_samples(?string $path, array $matrix_samples): array
{
    if ($path === null || !is_file($path)) {
        $out = [];
        foreach ($matrix_samples as $name) {
            $out[] = ['name' => $name, 'group' => $name, 'replicate' => '', 'attrs' => []];
        }
        return ['samples' => $out, 'warnings' => ['no samples.tsv — each sample is its own group']];
    }

    $lines = array_values(array_filter(
        array_map(fn($l) => rtrim($l, "\r\n"), file($path)),
        fn($l) => $l !== '' && $l[0] !== '#'
    ));
    if (empty($lines)) throw new RuntimeException("$path: empty");

    $header = array_map(fn($c) => strtolower(moop_expression_unquote($c)), explode("\t", array_shift($lines)));
    $col_sample = array_search('sample_id', $header, true);
    $col_group  = array_search('group', $header, true);
    if ($col_sample === false || $col_group === false) {
        throw new RuntimeException("$path: header must have 'sample_id' and 'group' columns");
    }
    $col_rep = array_search('replicate', $header, true);

    $known = array_flip($matrix_samples);
    $seen  = [];
    $out   = [];
    foreach ($lines as $n => $line) {
        $cells = array_map('moop_expression_unquote', explode("\t", $line));
        $name  = $cells[$col_sample] ?? '';
        if (!isset($known[$name])) {
            throw new RuntimeException("$path row " . ($n + 2) . ": sample '$name' is not in the matrix");
        }
        if (isset($seen[$name])) {
            throw new RuntimeException("$path row " . ($n + 2) . ": sample '$name' listed twice");
        }
        $seen[$name] = true;

        $attrs = [];
        foreach ($header as $i => $col) {
            if ($i === $col_sample || $i === $col_group || $i === $col_rep) continue;
            if (($cells[$i] ?? '') !== '') $attrs[$col] = $cells[$i];
        }
        $group = $cells[$col_group] ?? '';
        $out[] = [
            'name'      => $name,
            'group'     => $group !== '' ? $group : $name,
            'replicate' => $col_rep !== false ? ($cells[$col_rep] ?? '') : '',
            'attrs'     => $attrs,
        ];
    }

    $missing = array_diff($matrix_samples, array_keys($seen));
    if ($missing) {
        throw new RuntimeException("$path: samples in the matrix but not listed: " . implode(', ', array_slice($missing, 0, 5))
            . (count($missing) > 5 ? ' …(' . count($missing) . ' total)' : ''));
    }
    return ['samples' => $out, 'warnings' => []];
}

/**
 * Match a table's ids to the gene set's features.
 *
 * $genes:       gene uniquename => true
 * $transcripts: transcript uniquename => parent gene uniquename
 *
 * Exact first; then with a trailing version (".1") stripped on BOTH sides, but only where the
 * stripped form names exactly one feature — a guess that could land on the wrong gene is worse
 * than a miss. The level (gene or transcript) is whichever matches more ids.
 *
 * @return array{level: string, map: array<string,string>, exact: int, by_version: int, unmatched: string[]}
 */
function moop_expression_match_ids(array $ids, array $genes, array $transcripts): array
{
    $strip = fn(string $s) => preg_replace('/\.\d+$/', '', $s);

    $attempt = function (array $targets) use ($ids, $strip) {
        $stripped = [];
        foreach (array_keys($targets) as $u) {
            $k = $strip((string)$u);
            $stripped[$k] = isset($stripped[$k]) ? false : (string)$u;   // false = ambiguous
        }
        $map = []; $exact = 0; $by_version = 0; $unmatched = [];
        foreach ($ids as $id) {
            $id = (string)$id;
            if (isset($targets[$id])) {
                $map[$id] = $id; $exact++;
            } elseif (($hit = $stripped[$strip($id)] ?? false) !== false) {
                $map[$id] = $hit; $by_version++;
            } else {
                $unmatched[] = $id;
            }
        }
        return ['map' => $map, 'exact' => $exact, 'by_version' => $by_version, 'unmatched' => $unmatched];
    };

    $g = $attempt($genes);
    $t = $attempt($transcripts);
    return count($t['map']) > count($g['map'])
        ? ['level' => 'transcript'] + $t
        : ['level' => 'gene'] + $g;
}

/**
 * Collapse one feature's sample values to group means, in display order.
 *
 * A group's mean ignores null replicates; a group with no measured replicate is null.
 *
 * @return list<array{group: string, mean: float|null, n: int}>
 */
function moop_expression_group_means(array $samples, array $vals): array
{
    $groups = [];
    foreach ($samples as $i => $s) {
        $g = $s['group_name'];
        $groups[$g] ??= ['group' => $g, 'sum' => 0.0, 'n' => 0];
        $v = $vals[$i] ?? null;
        if ($v !== null) { $groups[$g]['sum'] += $v; $groups[$g]['n']++; }
    }
    $out = [];
    foreach ($groups as $g) {
        $out[] = ['group' => $g['group'], 'mean' => $g['n'] ? $g['sum'] / $g['n'] : null, 'n' => $g['n']];
    }
    return $out;
}

/**
 * The yes/no answer for one feature in one experiment.
 *
 * 'yes'     — some group's mean reaches the experiment's threshold
 * 'no'      — measured, and no group reaches it
 * 'unknown' — no row for this feature, or every value null
 *
 * @return array{call: string, top_group: ?string, top_mean: ?float, threshold: float}
 */
function moop_expression_call(array $experiment, ?array $vals): array
{
    $threshold = (float)$experiment['detect_threshold'];
    $res = ['call' => 'unknown', 'top_group' => null, 'top_mean' => null, 'threshold' => $threshold];
    if ($vals === null) return $res;

    foreach (moop_expression_group_means($experiment['samples'], $vals) as $g) {
        if ($g['mean'] === null) continue;
        if ($res['top_mean'] === null || $g['mean'] > $res['top_mean']) {
            $res['top_mean'] = $g['mean'];
            $res['top_group'] = $g['group'];
        }
    }
    if ($res['top_mean'] !== null) {
        $res['call'] = $res['top_mean'] >= $threshold ? 'yes' : 'no';
    }
    return $res;
}

// ============================================================================
// The gene page's answer: detected yes/no + one word per experiment
// ============================================================================

/**
 * Words for a gene's highest condition, in TPM (user, 2026-10-09: "yes/no and off/low/medium/high").
 *
 * Not "low/high relative to other genes" — fixed cut-offs, so the same word means the same thing
 * on every gene page. 'off' is exactly the experiment's own "not detected" (below its threshold),
 * so the word can never contradict the yes/no.
 */
const MOOP_EXPRESSION_LEVELS = [   // lower bound (TPM) => word, checked highest first
    100.0 => 'high',
    10.0  => 'medium',
];

function moop_expression_level(array $call): string
{
    if ($call['call'] === 'unknown') return 'no data';
    if ($call['call'] === 'no')      return 'off';
    foreach (MOOP_EXPRESSION_LEVELS as $min => $word) {
        if ($call['top_mean'] >= $min) return $word;
    }
    return 'low';
}

/**
 * The gene page's summary from experiments + this gene's values. Pure — no I/O — so the tests
 * drive it directly.
 *
 * @param array $experiments id => ['label', 'meta', 'detect_threshold', 'samples' => [['group_name', …]]]
 * @param array $values      id => vals in sample order (absent = this gene is not in that experiment)
 */
function moop_expression_summarize(array $experiments, array $values): array
{
    $out = ['experiments' => [], 'detected' => 0, 'with_data' => 0];
    foreach ($experiments as $eid => $e) {
        $call  = moop_expression_call($e, $values[$eid] ?? null);
        $level = moop_expression_level($call);
        if ($call['call'] !== 'unknown') $out['with_data']++;
        if ($call['call'] === 'yes')     $out['detected']++;
        $out['experiments'][] = [
            'groups'    => isset($values[$eid]) ? moop_expression_group_means($e['samples'], $values[$eid]) : [],
            'times'     => moop_expression_group_times($e['samples']),
            'series'    => moop_expression_series($e['samples']),
            'label'     => $e['label'],
            'citation'  => (string)($e['meta']['citation'] ?? ''),
            'call'      => $call['call'],
            'level'     => $level,
            'top_group' => $call['top_group'],
            'top_mean'  => $call['top_mean'],
            'threshold' => $call['threshold'],
            'unit'      => $e['unit'] ?? 'TPM',
            'featured'  => !empty($e['featured']),
        ];
    }
    return $out;
}

/**
 * Bars for one gene in one experiment: each condition's average, in display order.
 *
 * Bars, unless the conditions are TIME POINTS — a line says "continuous between neighbours", true of
 * a developmental series and false of control/Cd/Cu/Hg/Zn (user, 2026-10-09). A time course (every
 * group has a time, one group per time: moop_expression_group_times()) is a line with a dot per time
 * point, spaced by real time (Sofia, 2026-12-03: 72 hourly Yanai groups made 2 px bars, 286 px wide). The pattern sparkline is the
 * Planosphere idea; the level pill beside it carries the magnitude.
 *
 * Scaled to this gene's highest condition, but never to less than MOOP_EXPRESSION_SPARK_FLOOR:
 * otherwise a silent gene's 0.1 vs 0.5 TPM would draw as dramatically as a real 1 vs 265.
 * An "off" row gets no bars at all, for the same reason. A condition with no measurement gets
 * no bar and says so in its hover; a measured zero gets a hairline, so the two stay distinct.
 *
 * @param array $groups from moop_expression_group_means()
 * @return string inline SVG, or '' when there is nothing honest to draw
 */
const MOOP_EXPRESSION_SPARK_FLOOR = 10.0;   // TPM
const MOOP_EXPRESSION_DOTS_MAX = 30;       // more time points than this: no resting dots, the line alone

function moop_expression_sparkline_svg(array $groups, string $level, string $unit = 'TPM', ?array $times = null): string
{
    if (!$groups || in_array($level, ['off', 'no data'], true)) return '';
    if ($times !== null) return moop_expression_timeline_svg($groups, $times, $unit);

    $w = 120; $h = 22; $gap = 2;
    $n = count($groups);
    $bw = max(2.0, ($w - $gap * ($n - 1)) / $n);
    $w  = (int)ceil($bw * $n + $gap * ($n - 1));
    $max = MOOP_EXPRESSION_SPARK_FLOOR;
    foreach ($groups as $g) if ($g['mean'] !== null && $g['mean'] > $max) $max = $g['mean'];

    $fmt = fn(float $v) => $v < 10 ? number_format($v, 1) : number_format($v, 0);
    $label = [];
    $bars  = '';
    foreach (array_values($groups) as $i => $g) {
        $x = round($i * ($bw + $gap), 2);
        if ($g['mean'] === null) {
            $tip = $g['group'] . ': no data';
            $bars .= sprintf('<rect class="expr-bar-none" x="%s" y="0" width="%s" height="%d"><title>%s</title></rect>',
                             $x, round($bw, 2), $h, htmlspecialchars($tip, ENT_QUOTES));
        } else {
            $bh  = max(1.0, round($g['mean'] / $max * $h, 2));   // a measured zero is a hairline
            $tip = $g['group'] . ': ' . $fmt($g['mean']) . " $unit";
            // The hit area is the full column, so a short bar is as easy to hover as a tall one.
            $bars .= sprintf('<g><title>%s</title><rect class="expr-bar-hit" x="%s" y="0" width="%s" height="%d"/>'
                           . '<rect class="expr-bar" x="%s" y="%s" width="%s" height="%s"/></g>',
                             htmlspecialchars($tip, ENT_QUOTES), $x, round($bw, 2), $h, $x, round($h - $bh, 2), round($bw, 2), $bh);
        }
        $label[] = $tip;
    }
    return sprintf('<svg class="expr-spark" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="%s">%s</svg>',
                   $w, $h, $w, $h, htmlspecialchars(implode('; ', $label), ENT_QUOTES), $bars);
}

/**
 * A time written in samples.tsv's `time` column, in hours: "12 hpf", "80min", "-20min", "4 dpf", "2 h".
 * Null when it is not a number with a time unit ("adult", "", "late gastrula"). Pure.
 */
function moop_expression_hours(string $t): ?float
{
    if (!preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*(min|mins|minutes?|h|hr|hrs|hours?|hpf|d|days?|dpf)\s*$/i', $t, $m)) return null;
    $u = strtolower($m[2]);
    $per = $u[0] === 'm' ? 1 / 60 : ($u[0] === 'd' ? 24 : 1);
    return (float)$m[1] * $per;
}

/**
 * Each group's time in hours, when the experiment is a time course; else null.
 * A time course: at least 3 groups, every sample's `time` readable (moop_expression_hours()), and
 * no two groups at the same time -- two groups per time (wild type and treated at 2 h) are two
 * series, which this single line cannot show, so those keep bars. A group's time is the average of
 * its samples' times (Yanai bins samples taken minutes apart into hours). Pure.
 *
 * @param array $samples experiment samples (group_name, attrs)
 * @return array<string, float>|null group => hours
 */
function moop_expression_group_times(array $samples): ?array
{
    $sum = []; $n = [];
    foreach ($samples as $s) {
        $h = moop_expression_hours((string)($s['attrs']['time'] ?? ''));
        if ($h === null) return null;
        $g = $s['group_name'];
        $sum[$g] = ($sum[$g] ?? 0) + $h; $n[$g] = ($n[$g] ?? 0) + 1;
    }
    if (count($sum) < 3) return null;
    $times = [];
    foreach ($sum as $g => $t) $times[$g] = $t / $n[$g];
    $seen = [];
    foreach ($times as $t) { $k = sprintf('%.3f', $t); if (isset($seen[$k])) return null; $seen[$k] = true; }
    return $times;
}

/**
 * The time-course sparkline: a dot per time point (the group average), joined by a line, spaced by
 * real time so an uneven series looks uneven. Same box, scale floor and colour as the bars. A time
 * with no measurement gets no dot and breaks the line (a gap, never a zero); hovering anywhere in a
 * time point's strip shows its value.
 */
function moop_expression_timeline_svg(array $groups, array $times, string $unit, array $opt = []): string
{
    // $opt (used by moop_expression_series_html(), one strip per series): 'h' height, 't0'/'t1' the
    // shared time range and 'max' the shared scale, so every strip of an experiment lines up; 'class'
    // an extra class (the series colour); 'label' the start of the screen-reader text.
    $w = 120; $h = (int)($opt['h'] ?? 22); $pad = $h < 20 ? 2.0 : 2.5;
    $pts = [];
    foreach ($groups as $g) if (isset($times[$g['group']])) $pts[] = $g + ['t' => $times[$g['group']]];
    if (!$pts) return '';
    usort($pts, fn($a, $b) => $a['t'] <=> $b['t']);
    $t0 = $opt['t0'] ?? $pts[0]['t']; $t1 = $opt['t1'] ?? end($pts)['t'];
    $span = $t1 > $t0 ? $t1 - $t0 : 1.0;
    $max = $opt['max'] ?? MOOP_EXPRESSION_SPARK_FLOOR;
    if (!isset($opt['max'])) foreach ($pts as $p) if ($p['mean'] !== null && $p['mean'] > $max) $max = $p['mean'];

    $fmt = fn(float $v) => $v < 10 ? number_format($v, 1) : number_format($v, 0);
    $xs = array_map(fn($p) => round($pad + ($p['t'] - $t0) / $span * ($w - 2 * $pad), 2), $pts);
    $lines = []; $run = []; $dots = ''; $hits = ''; $label = [];
    foreach ($pts as $i => $p) {
        // Hover strip: halfway to each neighbour, so every point is as easy to reach as a bar.
        $l = $i === 0 ? 0 : ($xs[$i - 1] + $xs[$i]) / 2;
        $r = $i === count($pts) - 1 ? $w : ($xs[$i] + $xs[$i + 1]) / 2;
        $tip = $p['group'] . ': ' . ($p['mean'] === null ? 'no data' : $fmt($p['mean']) . " $unit");
        $label[] = $tip;
        $dot = '';
        if ($p['mean'] === null) {
            if (count($run) > 1) $lines[] = $run;
            $run = [];
        } else {
            $y = round($h - $pad - $p['mean'] / $max * ($h - 2 * $pad), 2);
            $run[] = $xs[$i] . ',' . $y;
            // Dense series (Yanai: 72 hourly points): the line alone, a dot only under the pointer.
            $dot = sprintf('<circle class="expr-dot" cx="%s" cy="%s" r="%s"/>', $xs[$i], $y, count($pts) > MOOP_EXPRESSION_DOTS_MAX ? '0' : '1.6');
        }
        $hits .= sprintf('<g><title>%s</title><rect class="expr-bar-hit" x="%s" y="0" width="%s" height="%d"/>%s</g>',
                         htmlspecialchars($tip, ENT_QUOTES), round($l, 2), round(max(1, $r - $l), 2), $h, $dot);
    }
    if (count($run) > 1) $lines[] = $run;
    foreach ($lines as $run) $dots .= '<polyline class="expr-line" points="' . implode(' ', $run) . '"/>';
    return sprintf('<svg class="expr-spark expr-spark-time%s" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="%s">%s%s</svg>',
                   isset($opt['class']) ? ' ' . $opt['class'] : '', $w, $h, $w, $h,
                   htmlspecialchars(($opt['label'] ?? 'Time course.') . ' ' . implode('; ', $label), ENT_QUOTES), $dots, $hits);
}

/** Sample columns that can name a series, in the order they are tried. Pure data. */
const MOOP_EXPRESSION_SERIES_COLUMNS = ['treatment', 'condition', 'genotype', 'strain', 'sex', 'tissue', 'sample_type'];
const MOOP_EXPRESSION_SERIES_MAX = 6;

/**
 * A time course with several series: wild type and treated at the same hours (Bazzini, `treatment`),
 * wild type and mutant (foxA, `condition`), four light colours (Leach). Null unless:
 * every sample's `time` is readable, there are at least 3 distinct times, some time holds 2+ groups,
 * and one column of MOOP_EXPRESSION_SERIES_COLUMNS is the same within every group and different
 * between the groups at each time (so each series has at most one group per time). 2 to
 * MOOP_EXPRESSION_SERIES_MAX series. The first such column wins; series keep sample order. Pure.
 *
 * @param array $samples experiment samples (group_name, attrs)
 * @return array{column: string, names: list<string>, of: array<string,string>, times: array<string,float>}|null
 */
function moop_expression_series(array $samples): ?array
{
    $sum = []; $n = []; $val = [];
    foreach ($samples as $s) {
        $h = moop_expression_hours((string)($s['attrs']['time'] ?? ''));
        if ($h === null) return null;
        $g = $s['group_name'];
        $sum[$g] = ($sum[$g] ?? 0) + $h; $n[$g] = ($n[$g] ?? 0) + 1;
        foreach (MOOP_EXPRESSION_SERIES_COLUMNS as $c) $val[$c][$g][trim((string)($s['attrs'][$c] ?? ''))] = true;
    }
    $times = []; $at = [];
    foreach ($sum as $g => $t) { $times[$g] = $t / $n[$g]; $at[sprintf('%.3f', $times[$g])][] = $g; }
    if (count($at) < 3 || max(array_map('count', $at)) < 2) return null;
    foreach (MOOP_EXPRESSION_SERIES_COLUMNS as $c) {
        $of = [];
        foreach ($val[$c] as $g => $vs) {
            if (count($vs) !== 1) continue 2;                // differs within a group
            $v = (string)array_key_first($vs);
            if ($v === '') continue 2;                       // a group with no value
            $of[$g] = $v;
        }
        foreach ($at as $gs) {                               // one group per series per time
            $here = array_map(fn($g) => $of[$g], $gs);
            if (count(array_unique($here)) !== count($here)) continue 2;
        }
        $names = array_values(array_unique($of));
        if (count($names) < 2 || count($names) > MOOP_EXPRESSION_SERIES_MAX) continue;
        return ['column' => $c, 'names' => $names, 'of' => $of, 'times' => $times];
    }
    return null;
}

/**
 * A series' colour class. A name that says a colour gets it ("red light:dark" -> red), so the chart
 * never draws red light in blue; the rest take the free colours in order, the first series grey (in
 * these experiments the first in the file is the control). Colour-blind-safe set, css/parent.css. Pure.
 *
 * @param list<string> $names
 * @return array<string,string> name => class
 */
function moop_expression_series_classes(array $names): array
{
    $out = []; $used = [];
    foreach ($names as $nm) foreach (['red', 'green', 'blue'] as $c)
        if (!isset($out[$nm]) && !in_array($c, $used, true) && preg_match('/\\b' . $c . '\\b/i', $nm)) { $out[$nm] = "expr-s-$c"; $used[] = $c; }
    $free = array_values(array_diff(['grey', 'blue', 'orange', 'green', 'pink', 'red'], $used));
    foreach ($names as $nm) if (!isset($out[$nm])) $out[$nm] = 'expr-s-' . (array_shift($free) ?? 'grey');
    $ordered = []; foreach ($names as $nm) $ordered[$nm] = $out[$nm];   // in the series' own order
    return $ordered;
}

/**
 * Several series as small strips, one per series, its name beside it (Sofia chose this layout,
 * 2026-12-03, over overlaid lines with a colour key: readable at a glance, no key to look up). All
 * strips share the time range and the scale, so heights compare. '' when there is nothing to draw.
 *
 * @param array $groups from moop_expression_group_means()
 * @param array $series from moop_expression_series()
 */
function moop_expression_series_html(array $groups, string $level, array $series, string $unit): string
{
    if (!$groups || in_array($level, ['off', 'no data'], true)) return '';
    $t0 = min($series['times']); $t1 = max($series['times']);
    $max = MOOP_EXPRESSION_SPARK_FLOOR;
    foreach ($groups as $g) if ($g['mean'] !== null && $g['mean'] > $max) $max = $g['mean'];
    $cls = moop_expression_series_classes($series['names']);
    $html = '';
    foreach ($series['names'] as $nm) {
        $mine = array_values(array_filter($groups, fn($g) => ($series['of'][$g['group']] ?? null) === $nm));
        $svg = moop_expression_timeline_svg($mine, $series['times'], $unit,
                   ['h' => 14, 't0' => $t0, 't1' => $t1, 'max' => $max, 'class' => $cls[$nm], 'label' => $nm . ', time course.']);
        // The hover names the column the series came from ("Sample type: pooled"), and shows a name the
        // strip had to cut ("light:dark, then dark") in full.
        $e = htmlspecialchars($nm, ENT_QUOTES);
        $tip = htmlspecialchars(ucfirst(str_replace('_', ' ', $series['column'])) . ': ' . $nm, ENT_QUOTES);
        $html .= '<div class="expr-series-row ' . $cls[$nm] . '"><span class="expr-series-name" title="' . $tip . '">' . $e . '</span>' . $svg . '</div>';
    }
    return '<div class="expr-series">' . $html . '</div>';
}

// ============================================================================
// Reading bundles straight from disk — notes/EXPRESSION_BUNDLE_SPEC.md
// ============================================================================
//
// The web server only READS. Bundles are built on the compute box and copied over whole; nothing
// here writes. Any experiment that cannot be read is skipped and logged, so a half-copied folder
// never takes a gene page down — but access control fails CLOSED (see the overrides loader).

/** Where a gene set's bundles live: {organism_data}/{org}/{asm}/{gene_set}/expression */
function moop_expression_bundle_dir(string $organism, string $assembly, string $gene_set): string
{
    return rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . "/$organism/$assembly/$gene_set/expression";
}

/**
 * Web-side overrides of experiment.json fields (spec §Overrides). Lives in MOOP's metadata, never in
 * the bundle, so a clean `rsync --delete` of the bundles can never undo it.
 *
 * @return array|null  [] when there is no file; NULL when the file exists but cannot be read — the
 *                     caller must then show NOTHING: an unreadable file that restricted an experiment
 *                     would otherwise silently put it back to its bundle default (usually PUBLIC).
 */
function moop_expression_load_overrides(string $file): ?array
{
    if (!file_exists($file)) return [];
    $raw  = @file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        error_log("expression: $file is unreadable or not a JSON object — hiding all expression data until it is fixed");
        return null;
    }
    return $data;
}

/**
 * Fields a web-side override may replace — the same convention as config_editable.json over
 * site_config.php (ConfigManager::$editableConfigKeys): an allowlist, and an empty value means
 * "keep the default". Unlike ConfigManager, a key outside the list is not silently dropped from
 * view: scripts/check_expression.php reports it (moop_expression_override_problems()).
 */
// access_level is NOT here: who may see an experiment is set in access_rules.json (lib/access_rules.php,
// key "expression:{org}/{asm}/{gene_set}/{experiment}"), one place for every kind of analysis. An override
// that still carries access_level makes its experiment admins-only until it is moved (never wider).
const MOOP_EXPRESSION_OVERRIDABLE = ['label', 'detect_threshold', 'summary', 'citation', 'unit'];

/**
 * Display choices kept in the same overrides file but never part of experiment.json (2026-12-02):
 * 'featured' = position (1, 2, 3...) among the experiments shown first on gene pages; absent = not
 * featured. Set on Admin -> Featured expression experiments (admin/manage_expression.php). A site
 * choice, so it lives web-side: a re-shipped bundle cannot undo it, and a bundle cannot set it.
 */
const MOOP_EXPRESSION_DISPLAY_FIELDS = ['featured'];

/** Where the overrides file lives (site metadata, part of the site-data backup). */
function moop_expression_overrides_file(): string
{
    return rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/expression_overrides.json';
}

/** An override entry's featured position, or 0 when it is not featured. */
function moop_expression_featured_rank($override): int
{
    $n = is_array($override) ? ($override['featured'] ?? 0) : 0;
    return is_int($n) || (is_string($n) && ctype_digit($n)) ? max(0, (int)$n) : 0;
}

/**
 * Set which experiments of ONE gene set are featured, and in what order, keeping every other
 * override field. $slugs_in_order: the featured experiments, first shown first; every other
 * experiment of that gene set ($all_slugs) loses 'featured'. Reads the file it writes (never a
 * cache), refuses to touch a file it cannot read, writes atomically.
 *
 * @return array{ok: bool, error: ?string}
 */
function moop_expression_featured_save(string $file, string $key_prefix, array $all_slugs, array $slugs_in_order): array
{
    $data = [];
    if (file_exists($file)) {
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data)) return ['ok' => false, 'error' => "$file cannot be read, so it was not changed."];
    }
    $rank = array_flip(array_values(array_unique($slugs_in_order)));
    foreach ($all_slugs as $slug) {
        $key = $key_prefix . $slug;
        $entry = is_array($data[$key] ?? null) ? $data[$key] : [];
        if (isset($rank[$slug])) $entry['featured'] = $rank[$slug] + 1; else unset($entry['featured']);
        if ($entry) $data[$key] = $entry; else unset($data[$key]);
    }
    ksort($data);
    $json = json_encode((object)$data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp  = dirname($file) . '/.expression_overrides.' . getmypid() . '.tmp';
    if ($json === false || @file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => "Could not write $file -- the web server cannot write there."];
    }
    @chmod($file, 0664);
    return ['ok' => true, 'error' => null];
}

function moop_expression_apply_override(array $meta, array $override): array
{
    foreach (MOOP_EXPRESSION_OVERRIDABLE as $k) {
        if (array_key_exists($k, $override) && $override[$k] !== '' && $override[$k] !== null) {
            $meta[$k] = $override[$k];
        }
    }
    return $meta;
}

/**
 * Everything wrong with an overrides file for one gene set — for the checker, never the page.
 *
 * @param string[] $experiment_slugs  slugs that exist under this gene set
 * @return string[] one line per problem
 */
function moop_expression_override_problems(array $overrides, string $key_prefix, array $experiment_slugs): array
{
    $problems = [];
    $exists = array_flip($experiment_slugs);
    foreach ($overrides as $key => $ov) {
        if (!str_starts_with((string)$key, $key_prefix)) continue;
        $slug = substr((string)$key, strlen($key_prefix));
        if (!isset($exists[$slug])) $problems[] = "override for '$key' — no such experiment (left over after a reload?)";
        if (!is_array($ov)) { $problems[] = "override for '$key' is not an object"; continue; }
        foreach (array_keys($ov) as $field) {
            if (!in_array($field, MOOP_EXPRESSION_OVERRIDABLE, true) && !in_array($field, MOOP_EXPRESSION_DISPLAY_FIELDS, true)) {
                $problems[] = "override for '$key' sets '$field', which cannot be overridden (allowed: " . implode(', ', MOOP_EXPRESSION_OVERRIDABLE) . ')';
            }
        }
    }
    return $problems;
}

/**
 * The experiments of one gene set that this reader may see, in folder-name order.
 *
 * Only the EXPERIMENT's own rule is checked here (moop_analysis_allows(): access_rules.json, else the
 * bundle's access_level); callers have already settled the gene set itself.
 *
 * Each needs experiment.json (with a label), samples.tsv and tpm.tsv whose header lists exactly the
 * samples in samples.tsv. Overrides for "{$key_prefix}{slug}" replace experiment.json fields.
 *
 * ORDER: featured experiments first, by their position, then the rest in folder-name order (2026-12-02).
 * Every reader -- gene page, Expression tool, API -- gets the same order from here.
 *
 * @param array|null $overrides from moop_expression_load_overrides(); null = fail closed
 * @param array|null $skipped   filled with slug => why, for experiments that could not be read (admin page)
 * @return array<int, array> index => ['slug','label','access_level','detect_threshold','meta','samples','tpm_file','tpm_columns','featured']
 */
function moop_expression_bundle_experiments(string $dir, string $key_prefix, ?array $overrides, ?array &$skipped = null): array
{
    $skipped = [];
    require_once __DIR__ . '/access_rules.php';
    if ($overrides === null || !is_dir($dir)) return [];

    $dirs = glob("$dir/*", GLOB_ONLYDIR) ?: [];
    sort($dirs, SORT_STRING);
    $out = [];
    foreach ($dirs as $d) {
        $slug = basename($d);
        try {
            $meta = json_decode((string)@file_get_contents("$d/experiment.json"), true);
            if (!is_array($meta)) throw new RuntimeException('experiment.json missing or not valid JSON');
            $ov = $overrides[$key_prefix . $slug] ?? [];
            if (!is_array($ov)) throw new RuntimeException('its override entry is not an object');
            $meta = moop_expression_apply_override($meta, $ov);
            if (trim((string)($meta['label'] ?? '')) === '') throw new RuntimeException('experiment.json has no label');

            // Access first: an experiment this reader may not see is not even opened. The bundle's level is
            // only the default; an override still naming one fails closed (see MOOP_EXPRESSION_OVERRIDABLE).
            $access  = (string)($meta['access_level'] ?? '');
            $default = isset($ov['access_level']) ? 'admins' : moop_access_level_to_setting($access);
            if (!moop_analysis_allows('expression:' . $key_prefix . $slug, $default)) continue;

            $tpm = "$d/tpm.tsv";
            $fh  = @fopen($tpm, 'r');
            if (!$fh) throw new RuntimeException('no readable tpm.tsv');
            $header = explode("\t", rtrim((string)fgets($fh), "\r\n"));
            fclose($fh);
            $columns = array_slice($header, 1);
            if (!$columns) throw new RuntimeException('tpm.tsv has no sample columns');

            if (!is_file("$d/samples.tsv")) throw new RuntimeException('no samples.tsv');
            $samples = moop_expression_read_samples("$d/samples.tsv", $columns)['samples'];
            $col_of = array_flip($columns);

            $out[] = [
                'slug'             => $slug,
                'label'            => (string)$meta['label'],
                'access_level'     => $access,
                'detect_threshold' => (float)($meta['detect_threshold'] ?? MOOP_EXPRESSION_DEFAULT_THRESHOLD),
                'unit'             => moop_expression_unit($meta),
                'meta'             => $meta,
                'samples'          => array_map(fn($x) => [
                    'name' => $x['name'], 'group_name' => $x['group'], 'replicate' => $x['replicate'], 'attrs' => $x['attrs'],
                ], $samples),
                'tpm_file'         => $tpm,
                // tpm.tsv column for each sample, in samples.tsv (display) order
                'tpm_columns'      => array_map(fn($x) => $col_of[$x['name']] + 1, $samples),
                'featured'         => moop_expression_featured_rank($ov),
            ];
        } catch (RuntimeException $e) {
            error_log("expression: skipping $d — " . $e->getMessage());
            $skipped[$slug] = $e->getMessage();
        }
    }
    // Featured first, by position; the rest keep folder order (usort is stable since PHP 8.0).
    usort($out, fn($a, $b) => ($a['featured'] ?: PHP_INT_MAX) <=> ($b['featured'] ?: PHP_INT_MAX));
    return $out;
}

/**
 * Values for some features in one experiment, in samples.tsv order.
 *
 * One pass over tpm.tsv, stopping once every requested feature is found (~1 ms for a 1 MB file).
 * A feature not in the file is simply absent from the result — "no data", never zero.
 *
 * @throws RuntimeException on a malformed row — the caller skips the experiment.
 * @return array<string, array<int, float|null>>
 */
function moop_expression_bundle_values(array $experiment, array $features): array
{
    $want = array_fill_keys(array_map('strval', $features), true);
    $out  = [];
    if (!$want) return $out;
    $fh = @fopen($experiment['tpm_file'], 'r');
    if (!$fh) throw new RuntimeException("cannot read {$experiment['tpm_file']}");
    fgets($fh);   // header
    $width = null;
    while (($line = fgets($fh)) !== false) {
        $tab = strpos($line, "\t");
        if ($tab === false) continue;
        $id = substr($line, 0, $tab);
        if (!isset($want[$id])) continue;

        $cells = explode("\t", rtrim($line, "\r\n"));
        $width ??= count($cells);
        $vals  = [];
        foreach ($experiment['tpm_columns'] as $c) {
            $cell = $cells[$c] ?? null;
            if ($cell === null) { fclose($fh); throw new RuntimeException("{$experiment['tpm_file']}: row $id is short"); }
            if ($cell === 'NA' || $cell === '') { $vals[] = null; continue; }
            if (!is_numeric($cell) || (float)$cell < 0) { fclose($fh); throw new RuntimeException("{$experiment['tpm_file']}: row $id has '$cell'"); }
            $vals[] = (float)$cell;
        }
        $out[$id] = $vals;
        unset($want[$id]);
        if (!$want) break;
    }
    fclose($fh);
    return $out;
}

/**
 * One gene's values in every experiment this reader may see, read from the bundles ONCE —
 * the gene page's summary and its TSV download both come from this, so they cannot differ.
 *
 * @return array|null ['experiments' => …, 'values' => id => vals]; null = no bundles, nothing
 *                    visible, or overrides unreadable (the page then shows no section)
 */
function moop_expression_gene_data(string $organism, string $assembly, string $gene_set, string $gene): ?array
{
    $dir = moop_expression_bundle_dir($organism, $assembly, $gene_set);
    if (!is_dir($dir)) return null;
    $overrides = moop_expression_load_overrides(
        rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/expression_overrides.json');

    $experiments = moop_expression_bundle_experiments($dir, "$organism/$assembly/$gene_set/", $overrides);
    $values = [];
    foreach ($experiments as $i => $e) {
        try {
            $v = moop_expression_bundle_values($e, [$gene]);
            if (isset($v[$gene])) $values[$i] = $v[$gene];
        } catch (RuntimeException $ex) {
            error_log("expression: skipping {$e['slug']} — " . $ex->getMessage());
            unset($experiments[$i]);
        }
    }
    return $experiments ? ['experiments' => $experiments, 'values' => $values] : null;
}

/**
 * One gene's expression as a TSV, one row per sample (long format — sorts, filters and pivots
 * in a spreadsheet without reshaping). Pure, so the tests drive it directly.
 *
 * Columns: gene, experiment, experiment_id, sample, condition, replicate, value, unit.
 * The unit is on every row (from experiment.json): a download can mix bulk TPM with single-cell
 * CPM, and a bare number would not say which. (The column was "tpm" until 2026-10-22.)
 * The sample values, not the condition averages the page draws: an average can be rebuilt from
 * the rows, the replicates cannot be rebuilt from an average. A missing value is "NA", never 0
 * (see the file header). An experiment without this gene has no rows — the same experiments the
 * page counts as "without data".
 */
function moop_expression_gene_tsv(string $gene, array $experiments, array $values): string
{
    $cell = fn($s) => str_replace(["\t", "\r", "\n"], ' ', (string)$s);
    $out  = "gene\texperiment\texperiment_id\tsample\tcondition\treplicate\tvalue\tunit\n";
    foreach ($experiments as $eid => $e) {
        if (!isset($values[$eid])) continue;
        foreach ($e['samples'] as $i => $s) {
            $v = $values[$eid][$i] ?? null;
            $out .= implode("\t", array_map($cell, [
                $gene, $e['label'], $e['slug'] ?? '', $s['name'], $s['group_name'], $s['replicate'] ?? '',
                $v === null ? 'NA' : $v, $e['unit'] ?? 'TPM',
            ])) . "\n";
        }
    }
    return $out;
}

// ============================================================================
// The Expression tool (tools/expression.php): a gene list x chosen experiments -> heatmap
// ============================================================================

/** At most this many genes per heatmap: past it the rows stop being readable, not slow. */
const MOOP_EXPRESSION_TOOL_MAX_GENES = 200;

/**
 * Every gene set with expression bundles this reader may see, for the tool's picker.
 * Only gene sets with data are offered: listing every organism would mostly lead nowhere.
 *
 * @return list<array{organism: string, assembly: string, gene_set: string, genome_name: string, experiments: int}>
 */
function moop_expression_gene_sets(string $organism_data): array
{
    require_once __DIR__ . '/../includes/access_control.php';
    require_once __DIR__ . '/functions_access.php';   // getAssemblyInfo()
    $overrides = moop_expression_load_overrides(
        rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/expression_overrides.json');
    $out = [];
    foreach (glob(rtrim($organism_data, '/') . '/*/*/*/expression', GLOB_ONLYDIR) ?: [] as $dir) {
        [$organism, $assembly, $gene_set] = array_slice(explode('/', $dir), -4, 3);
        if (!has_gene_set_access($organism, $assembly, $gene_set)) continue;
        $n = count(moop_expression_bundle_experiments($dir, "$organism/$assembly/$gene_set/", $overrides));
        if (!$n) continue;
        // The genome's name, for the shared gene-set label (gene_set_label()).
        [, $genome_name] = getAssemblyInfo($assembly, dirname($dir, 4) . "/$organism/organism.sqlite");
        $out[] = compact('organism', 'assembly', 'gene_set') + ['genome_name' => (string)$genome_name, 'experiments' => $n];
    }
    return $out;
}

/**
 * The gene each feature belongs to: a transcript or protein id pasted into the tool is answered
 * with its gene's row, because the expression tables are per gene.
 *
 * Walks parent_feature_id upward, at most 6 steps and never through a feature twice -- some
 * databases carry self-loops (bug: parent = self), on which an unguarded walk never ends.
 *
 * @param list<string> $uniquenames features of ONE gene set
 * @return array<string, string> uniquename => its root (gene) uniquename
 */
function moop_expression_root_genes(array $uniquenames, string $db_file, int $gene_set_id): array
{
    $roots = [];
    foreach (array_unique($uniquenames) as $name) {
        $row  = fetchData('SELECT feature_id, feature_uniquename, parent_feature_id FROM feature
                            WHERE gene_set_id = ? AND feature_uniquename = ?', $db_file, [$gene_set_id, $name])[0] ?? null;
        $seen = [];
        for ($step = 0; $row && $step < 6; $step++) {
            $seen[(int)$row['feature_id']] = true;
            $parent = $row['parent_feature_id'];
            if ($parent === null || $parent === '' || $parent === 'NULL' || isset($seen[(int)$parent])) break;
            $up = fetchData('SELECT feature_id, feature_uniquename, parent_feature_id FROM feature WHERE feature_id = ?',
                            $db_file, [(int)$parent])[0] ?? null;
            if (!$up) break;
            $row = $up;
        }
        if ($row) $roots[$name] = (string)$row['feature_uniquename'];
    }
    return $roots;
}

/**
 * Each gene's symbol (TBXT, SOD1) where it has a real one, by the gene page's own rule
 * (moop_gene_symbol(): not blank, not its own or a child's id, not a LOC placeholder). Genes
 * without one are absent. In NV2 that is most genes -- 240 of 24,526 carry a symbol; the rest
 * hold a transcript id in feature_name -- so the heatmap simply shows their id.
 *
 * @param list<string> $genes gene uniquenames of ONE gene set
 * @return array<string, string> gene => symbol
 */
function moop_expression_gene_symbols(array $genes, string $db_file, int $gene_set_id): array
{
    if (!$genes) return [];
    require_once __DIR__ . '/functions_display.php';
    $in   = implode(',', array_fill(0, count($genes), '?'));
    $rows = fetchData("SELECT feature_id, feature_uniquename, feature_name FROM feature
                        WHERE gene_set_id = ? AND feature_uniquename IN ($in)", $db_file, array_merge([$gene_set_id], $genes));
    $kids = [];
    if ($rows) {
        $ids = array_column($rows, 'feature_id');
        foreach (fetchData('SELECT parent_feature_id, feature_uniquename FROM feature WHERE parent_feature_id IN ('
                           . implode(',', array_fill(0, count($ids), '?')) . ')', $db_file, $ids) as $k) {
            $kids[(int)$k['parent_feature_id']][] = (string)$k['feature_uniquename'];
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $sym = moop_gene_symbol($r['feature_name'], (string)$r['feature_uniquename'], $kids[(int)$r['feature_id']] ?? []);
        if ($sym !== '') $out[(string)$r['feature_uniquename']] = $sym;
    }
    return $out;
}

/**
 * Condition averages for each gene in each experiment, read from the bundles once per experiment.
 *
 * @param array $experiments from moop_expression_bundle_experiments()
 * @param list<string> $genes gene ids as the tables use them
 * @return array{experiments: array, matrix: array<string, array<int, list<array>|null>>}
 *         matrix[gene][experiment index] = moop_expression_group_means() rows, or null when the
 *         experiment has no row for that gene ("no data", never zero). An experiment whose file
 *         cannot be read is dropped (and logged), as on the gene page.
 */
function moop_expression_heatmap_matrix(array $experiments, array $genes): array
{
    $matrix = array_fill_keys($genes, []);
    foreach ($experiments as $i => $e) {
        try {
            $vals = moop_expression_bundle_values($e, $genes);
        } catch (RuntimeException $ex) {
            error_log("expression: skipping {$e['slug']} — " . $ex->getMessage());
            unset($experiments[$i]);
            continue;
        }
        foreach ($genes as $g) {
            $matrix[$g][$i] = isset($vals[$g]) ? moop_expression_group_means($e['samples'], $vals[$g]) : null;
        }
    }
    return ['experiments' => $experiments, 'matrix' => $matrix];
}

/**
 * How dark a cell is, 0..1.
 *
 * 'level'   -- absolute, log-scaled: 1, 10, 100 and 1000 TPM at exactly 1/4, 1/2, 3/4 and 1 --
 *             the gene page's off / low / medium / high boundaries -- with 0..1 TPM rising evenly
 *             to the first step, and >= 1000 darkest. (log10(TPM + 1) was used first; the +1
 *             squeezes the low end, so the legend's "even" steps were not.) A linear scale would
 *             let one highly expressed gene wash every other row out.
 * 'pattern' -- this gene's own shape: value / its highest condition, but never divided by less
 *             than MOOP_EXPRESSION_SPARK_FLOOR, the gene page's rule, so a silent gene's 0.1 vs
 *             0.5 TPM is not drawn as dramatically as a real 1 vs 265.
 */
function moop_expression_shade(float $tpm, string $mode, float $row_max): float
{
    if ($mode === 'pattern') {
        return max(0.0, min(1.0, $tpm / max($row_max, MOOP_EXPRESSION_SPARK_FLOOR)));
    }
    if ($tpm <= 1.0) return max(0.0, $tpm * 0.25);
    return min(1.0, 0.25 + 0.25 * log10($tpm));
}

/** A shade (0..1) as a colour: white through the site's teal to deep teal. */
function moop_expression_shade_colour(float $t): string
{
    $stops = [[0.0, [248, 250, 252]], [0.25, [165, 230, 238]], [0.5, [34, 180, 206]], [0.75, [8, 120, 150]], [1.0, [12, 54, 72]]];
    for ($i = 1; $i < count($stops); $i++) {
        [$t1, $c1] = $stops[$i];
        if ($t <= $t1) {
            [$t0, $c0] = $stops[$i - 1];
            $f = $t1 > $t0 ? ($t - $t0) / ($t1 - $t0) : 0;
            return sprintf('#%02x%02x%02x', ...array_map(fn($a, $b) => (int)round($a + ($b - $a) * $f), $c0, $c1));
        }
    }
    return '#0c3648';
}

/**
 * The heatmap as inline SVG: one row per gene, one column per condition, grouped under each
 * experiment. Pure -- the tests drive it directly.
 *
 * A cell with no measurement is hatched grey, never drawn as zero (null != 0 everywhere in this
 * feature). Every cell's hover gives gene, experiment, condition, the average and its replicates.
 *
 * @param list<string> $genes rows, in display order
 * @param array $experiments index => experiment (label, samples)
 * @param array $matrix from moop_expression_heatmap_matrix()
 * @param array $symbols gene => symbol, from moop_expression_gene_symbols()
 * @param callable|null $gene_url gene => its page's URL; the gene's label then links there
 */
function moop_expression_heatmap_svg(array $genes, array $experiments, array $matrix, string $mode = 'level', array $symbols = [],
                                     ?callable $gene_url = null): string
{
    $cell_w = 30; $cell_h = 18; $gap = 14;
    $cond_cap = 40;     // a condition name longer than this is cut (whole in its hover)
    // Row labels: the id, right-aligned next to the cells, and -- only when some gene in the list
    // has one -- a narrow bold symbol column before it. Widths follow the longest of each
    // (~6.6 px a character at 11 px); a symbol longer than 14 characters is cut, whole in the hover.
    $id_w  = 12 + 6.6 * max(array_map('mb_strlen', $genes ?: ['']));
    $sym_n = $symbols ? min(14, max(array_map('mb_strlen', $symbols))) : 0;
    $sym_w = $sym_n ? 10 + 6.8 * $sym_n : 0;
    $label_w = (int)ceil(4 + $sym_w + $id_w);
    // Columns: every condition of every experiment, in samples.tsv order.
    $cols = [];
    foreach ($experiments as $i => $e) {
        foreach (moop_expression_group_means($e['samples'], []) as $g) $cols[] = [$i, $g['group']];
    }
    $x_of = []; $x = $label_w; $prev = null; $spans = [];
    foreach ($cols as $c) {
        if ($prev !== null && $prev !== $c[0]) $x += $gap;
        $x_of[] = $x;
        $spans[$c[0]] ??= [$x, $x];
        $spans[$c[0]][1] = $x + $cell_w;
        $x += $cell_w; $prev = $c[0];
    }
    // The header grows with what it holds, so nothing is cut that fits on a page:
    //  - experiment names, ONE LINE EACH, stepped down in column order: a name starts over its
    //    own columns and may run on past them, because the next name is on the next line --
    //    so names are shown whole and never overprint (they used to be cut to their columns'
    //    width, which left 3-condition experiments as "Gastrula, p…");
    //  - condition names, slanted at 55 degrees, get as much height as the longest needs (~5.1 px
    //    a character), up to $cond_cap characters; longer ones are cut, whole in the hover.
    $longest = 0;
    foreach ($cols as [, $group]) $longest = max($longest, min($cond_cap, mb_strlen($group)));
    $exp_line = 16;
    $exp_h    = $exp_line * count($spans) + 6;
    $cond_h   = max(40, (int)ceil($longest * 5.1) + 14);
    $head_h   = $exp_h + $cond_h;
    // Width: the last column plus the slanted labels' lean, or the furthest a name runs.
    $width = $x + (int)ceil($longest * 6.2 * 0.57) + 8;
    foreach ($spans as $i => [$x0]) $width = max($width, (int)ceil($x0 + 7.2 * mb_strlen((string)$experiments[$i]['label'])) + 8);
    $height = $head_h + count($genes) * $cell_h + 4;
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $fmt = fn(float $v) => $v < 10 ? number_format($v, 1) : number_format($v, 0);

    $svg = sprintf('<svg xmlns="http://www.w3.org/2000/svg" class="expr-heatmap" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="Expression heatmap">',
                   $width, $height, $width, $height)
         . '<defs><pattern id="exprNoData" width="5" height="5" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">'
         . '<rect width="5" height="5" fill="#f1f3f5"/><line x1="0" y1="0" x2="0" y2="5" stroke="#ced4da" stroke-width="2"/></pattern></defs>';
    // Experiment names, each on its own line with a rule over its columns; a faint guide drops
    // from the rule to the columns so a name further up still reads as belonging to them.
    $line = 0;
    foreach ($spans as $i => [$x0, $x1]) {
        $ty = 12 + $exp_line * $line;
        $svg .= sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#0891b2" stroke-opacity="0.25" stroke-width="1"/>',
                        $x0, $ty + 4, $x0, $exp_h)
              . sprintf('<text class="expr-hm-exp" x="%s" y="%s">%s</text>', $x0 + 3, $ty, $esc($experiments[$i]['label']))
              . sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#0891b2" stroke-width="2"/>', $x0, $exp_h, $x1, $exp_h);
        $line++;
    }
    foreach ($cols as $k => [$i, $group]) {
        $cx   = $x_of[$k] + $cell_w / 2;
        $cut  = mb_strlen($group) > $cond_cap ? rtrim(mb_substr($group, 0, $cond_cap - 1)) . '…' : $group;
        $tip  = $cut !== $group ? '<title>' . $esc($group) . '</title>' : '';
        $svg .= sprintf('<text class="expr-hm-cond" transform="translate(%s,%d) rotate(-55)">%s%s</text>', $cx, $head_h - 4, $tip, $esc($cut));
    }
    foreach (array_values($genes) as $r => $gene) {
        $y = $head_h + $r * $cell_h;
        $label = sprintf('<text class="expr-hm-gene" x="%d" y="%s">%s</text>', $label_w - 6, $y + $cell_h - 5, $esc($gene));
        if (isset($symbols[$gene])) {
            $sym = $symbols[$gene];
            $cut = mb_strlen($sym) > 14 ? mb_substr($sym, 0, 13) . '…' : $sym;
            $label .= sprintf('<text class="expr-hm-sym" x="4" y="%s"><title>%s</title>%s</text>', $y + $cell_h - 5, $esc($sym), $esc($cut));
        }
        // The id (and symbol) link to the gene's page -- an SVG <a>, so it works in the inline
        // picture; a downloaded copy keeps working links too.
        $svg .= $gene_url ? sprintf('<a class="expr-hm-link" href="%s">%s</a>', $esc($gene_url($gene)), $label) : $label;
        // This gene's highest condition across everything shown -- the 'pattern' denominator.
        $row_max = 0.0;
        foreach ($matrix[$gene] ?? [] as $groups) foreach ($groups ?? [] as $g) if ($g['mean'] !== null) $row_max = max($row_max, $g['mean']);
        foreach ($cols as $k => [$i, $group]) {
            $mean = null; $n = 0;
            foreach ($matrix[$gene][$i] ?? [] as $g) if ($g['group'] === $group) { $mean = $g['mean']; $n = $g['n']; }
            $tip = $gene . (isset($symbols[$gene]) ? " ({$symbols[$gene]})" : '') . " · {$experiments[$i]['label']} · $group: "
                 . ($mean === null ? 'no data' : $fmt($mean) . ' ' . ($experiments[$i]['unit'] ?? 'TPM') . " (average of $n)");
            $fill = $mean === null ? 'url(#exprNoData)' : moop_expression_shade_colour(moop_expression_shade($mean, $mode, $row_max));
            $svg .= sprintf('<rect x="%s" y="%s" width="%d" height="%d" fill="%s" stroke="#fff"><title>%s</title></rect>',
                            $x_of[$k], $y, $cell_w, $cell_h, $fill, $esc($tip));
        }
    }
    return $svg . '</svg>';
}
