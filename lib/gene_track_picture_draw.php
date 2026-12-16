<?php
/**
 * Gene page picture -- drawing and the picture cache (step 3 of
 * docs/plans/GENE_PAGE_TRACK_IMAGE_PLAN_2026-12-03.md). Settings: lib/gene_track_picture.php.
 *
 * One picture per gene, drawn only when a visitor asks for it and then kept for everyone:
 *   {cache_path}/gene_track_pictures/{organism}/{assembly}/{gene_set}/{fingerprint}/{gene}.svg.gz
 * The FINGERPRINT covers the assembly's settings, every chosen track's definition file, the gene
 * set's gene-track file (size + time) and MOOP_GTP_RENDER_VERSION -- so a settings change, a track
 * sheet edit or a gene-set reload starts a new folder and old pictures are never shown. What it
 * cannot see is a bigWig replaced under the same name: hence "Redraw all pictures" on the admin card
 * (moop_gtp_clear_cache()), and housekeeping drops pictures older than MOOP_GTP_CACHE_DAYS.
 *
 * The picture as Sofia chose it (12-04, demos 6 / 7a / 8):
 *   - the gene model on top: THIS gene's boxes coloured, its neighbours grey. The region is cut out of
 *     the gene set's annotations.gff3.gz with tabix into the queue folder, the gene and everything
 *     under it tagged focus=1, and the track colours by jexl. (The cut also means the picture service
 *     needs no read access to data/genomes/.)
 *   - one row per chosen track: a grouped track draws its replicates OVERLAID and filled (rep 1 dark,
 *     rep 2 light of the mark's colour) with the group's first input drawn last as a see-through dark
 *     band; a single bigWig draws one filled line. Fixed scale, written in the row's label.
 *   - region: upstream_bp before the gene's START and downstream_bp after its END, by strand; at
 *     least MOOP_GTP_MIN_WIDTH_BP wide.
 * Every track file is signed (lib/jbrowse/track_urls.php) with the REAL tracks-server address: the
 * picture service is not a browser, so the tracks proxy does not apply. Signed addresses live only in
 * the queue request, which the worker deletes; the worker refuses a picture with a drawn error (which
 * would print a signed address).
 */

require_once __DIR__ . '/gene_track_picture.php';
require_once __DIR__ . '/jbimg.php';
require_once __DIR__ . '/feature_coords.php';
require_once __DIR__ . '/gff_gene_model.php';          // moop_gff_attrs(), moop_gff_id_matches(), moop_gff_parents()
require_once __DIR__ . '/functions_system.php';        // moop_tool()
require_once __DIR__ . '/jbrowse/track_urls.php';      // addTokenToAdapterUrls()
require_once __DIR__ . '/jbrowse/gene_track_index.php';

/** Bump when the drawing changes (colours, layout): every cached picture is then redrawn on demand. */
const MOOP_GTP_RENDER_VERSION = 4;   // 2: no per-row legend; 3: a gap above each row's label; 4: unit after the scale (12-04)
const MOOP_GTP_WIDTH_PX       = 1100;
/** Extra space above each row's label, added to the finished SVG (moop_gtp_space_rows()). */
const MOOP_GTP_ROW_GAP_PX     = 10;
const MOOP_GTP_GENE_ROW_PX    = 95;   // room for the gene's name AND description under its boxes
/** How long a request may wait for its picture (the service draws one at a time, 3-5 s each). */
const MOOP_GTP_WAIT_S         = 40;
/** Pictures older than this are dropped by housekeeping (and redrawn when next asked for). */
const MOOP_GTP_CACHE_DAYS     = 30;

/**
 * Colours by MEANING, the same on every site (data colours, never themed): [replicate 1, replicate 2].
 * Keyed by the mark, read from the track's name (its first word) or, failing that, its technique.
 * Green = active promoter marks, amber/brown = enhancer marks, blue = transcription, red/purple =
 * repressive, purple = DNA methylation, grey = input.
 */
const MOOP_GTP_PALETTE = [
    'h3k4me3'  => ['#1a9850', '#74c476'],
    'h3k27ac'  => ['#4d9221', '#a6d96a'],
    'h3k9ac'   => ['#4d9221', '#a6d96a'],
    'h3k4me2'  => ['#7f8c1f', '#c2cc5c'],
    'h3k4me1'  => ['#8c6d31', '#c9a55a'],
    'p300'     => ['#d9822b', '#fdae6b'],
    'pol2'     => ['#08519c', '#4292c6'],
    'polii'    => ['#08519c', '#4292c6'],
    'rnapii'   => ['#08519c', '#4292c6'],
    'h3k36me3' => ['#2166ac', '#6baed6'],
    'h3k27me3' => ['#b2182b', '#ef8a62'],
    'h3k9me3'  => ['#762a83', '#af8dc3'],
    'input'    => ['#737373', '#bdbdbd'],
    // by technique
    'bisulfiteseq' => ['#6a3d9a', '#cab2d6'],
    'wgbs'         => ['#6a3d9a', '#cab2d6'],
    'rnaseq'       => ['#3f6fb0', '#9ecae1'],
    'atacseq'      => ['#00787a', '#66c2a4'],
];
const MOOP_GTP_PALETTE_DEFAULT = ['#525252', '#969696'];
/** The input band drawn over a grouped row: dark and see-through (demo 7a). */
const MOOP_GTP_INPUT_BAND = 'rgba(40,40,40,0.45)';

function moop_gtp_colours(array $track): array
{
    $norm = fn(string $s) => strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s));
    $mark = $norm((string)(preg_split('/[\s_.-]+/', trim((string)($track['name'] ?? '')))[0] ?? ''));
    if (isset(MOOP_GTP_PALETTE[$mark])) return MOOP_GTP_PALETTE[$mark];
    $tech = $norm((string)($track['metadata']['google_sheets_metadata']['technique'] ?? ''));
    return MOOP_GTP_PALETTE[$tech] ?? MOOP_GTP_PALETTE_DEFAULT;
}

/** "10", "2.5" -- a scale maximum as people write it. */
function moop_gtp_num(float $n): string
{
    return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
}

/**
 * The drawn region for a gene: upstream before its start and downstream after its end, BY STRAND,
 * then widened (centred) to at least MOOP_GTP_MIN_WIDTH_BP and kept inside the sequence.
 * @param array $locus ['chr','start','end','strand'] (1-based, inclusive)
 * @return array{chr:string,start:int,end:int}
 */
function moop_gtp_region(array $locus, int $upstream, int $downstream, ?int $chr_len): array
{
    $minus = ($locus['strand'] ?? '+') === '-';
    $start = (int)$locus['start'] - ($minus ? $downstream : $upstream);
    $end   = (int)$locus['end']   + ($minus ? $upstream : $downstream);
    if ($end - $start + 1 < MOOP_GTP_MIN_WIDTH_BP) {
        $mid   = intdiv($start + $end, 2);
        $start = $mid - intdiv(MOOP_GTP_MIN_WIDTH_BP, 2);
        $end   = $start + MOOP_GTP_MIN_WIDTH_BP - 1;
    }
    if ($start < 1) { $end += 1 - $start; $start = 1; }
    if ($chr_len !== null && $end > $chr_len) {
        $start = max(1, $start - ($end - $chr_len));
        $end   = $chr_len;
    }
    return ['chr' => (string)$locus['chr'], 'start' => $start, 'end' => $end];
}

/** A sequence's length from the genome's .fai, or null. */
function moop_gtp_chr_length(string $fai, string $chr): ?int
{
    $fh = @fopen($fai, 'r');
    if (!$fh) return null;
    $prefix = "$chr\t";
    while (($line = fgets($fh)) !== false) {
        if (strncmp($line, $prefix, strlen($prefix)) === 0) {
            fclose($fh);
            return (int)explode("\t", $line)[1];
        }
    }
    fclose($fh);
    return null;
}

/** Where the gene set's gene track lives (the bgzip + tabix copy JBrowse reads). */
function moop_gtp_gene_track_file(string $organism, string $assembly, string $gene_set): string
{
    return rtrim(ConfigManager::getInstance()->getPath('genomes_directory'), '/')
         . "/$organism/$assembly/$gene_set/annotations.gff3.gz";
}

function moop_gtp_cache_dir(string $organism, string $assembly): string
{
    return rtrim(moop_cache_root(), '/') . "/gene_track_pictures/$organism/$assembly";
}

/** A gene id as a file name: itself when plain, else a hash (ids may hold ':' or '|'). */
function moop_gtp_gene_file_name(string $gene): string
{
    return (preg_match('/^[A-Za-z0-9._-]{1,150}$/', $gene) && $gene[0] !== '.') ? $gene : 'h_' . sha1($gene);
}

/**
 * Everything a picture depends on that MOOP can see, as one short hash. null when a chosen track
 * is no longer drawable (removed, made non-public): the picture is then not offered at all, rather
 * than drawn without it.
 */
function moop_gtp_fingerprint(string $organism, string $assembly, string $gene_set, array $settings): ?string
{
    $parts = [MOOP_GTP_RENDER_VERSION, $settings['upstream_bp'], $settings['downstream_bp']];
    foreach ($settings['tracks'] as $t) {
        $def = moop_gtp_track_def($organism, $assembly, (string)$t['trackId'], (string)($t['file'] ?? ''));
        if (!$def) return null;
        $parts[] = [$t['trackId'], $t['label'], $t['height_px'], $t['max'], (string)($t['unit'] ?? ''), md5_file($def[2])];
    }
    $gff = moop_gtp_gene_track_file($organism, $assembly, $gene_set);
    clearstatcache(true, $gff);
    $parts[] = is_file($gff) ? [filesize($gff), filemtime($gff)] : 'no-gene-track';
    return substr(sha1(json_encode($parts)), 0, 16);
}

/** The cache file for this gene under these settings (it may not exist yet). null: not drawable. */
function moop_gtp_cache_file(string $organism, string $assembly, string $gene_set, string $gene, array $settings): ?string
{
    if (!moop_gtp_valid_name($gene_set) || !$settings['tracks']) return null;
    $fp = moop_gtp_fingerprint($organism, $assembly, $gene_set, $settings);
    if ($fp === null) return null;
    return moop_gtp_cache_dir($organism, $assembly) . "/$gene_set/$fp/" . moop_gtp_gene_file_name($gene) . '.svg.gz';
}

/**
 * The gene model for the picture: the region cut out of the gene track, the gene (matched by whole
 * value, lib/gff_gene_model.php rules) and everything under it tagged focus=1, bgzipped + indexed
 * into $dir. Returns the .gff3.gz path or an error string.
 */
function moop_gtp_cut_gene_model(string $organism, string $assembly, string $gene_set, string $gene,
                                 array $region, string $dir)
{
    $src = moop_gtp_gene_track_file($organism, $assembly, $gene_set);
    if (!is_file($src) || gene_track_index_problem(substr($src, 0, -3)) !== null) {
        return 'the gene set\'s genome-browser gene track is missing or out of date (housekeeping rebuilds it)';
    }
    $tabix = moop_tool('tabix');
    $bgzip = moop_tool('bgzip');
    if ($tabix === '' || $bgzip === '') return 'tabix/bgzip not found';

    $lines = [];
    exec(escapeshellarg($tabix) . ' ' . escapeshellarg($src) . ' '
        . escapeshellarg("{$region['chr']}:{$region['start']}-{$region['end']}"), $lines, $rc);
    if ($rc !== 0) return 'could not read the gene track';

    // The gene's own record(s), then every descendant: transcripts, then exons/CDS (and deeper).
    $rows = [];
    $focus = [];
    foreach ($lines as $line) {
        $c = explode("\t", $line, 9);
        if (count($c) < 9) continue;
        $a = moop_gff_attrs($c[8]);
        $rows[] = [$c, $a];
        if (moop_gff_id_matches($a, $gene) && isset($a['ID'])) $focus[$a['ID']] = true;
    }
    if (!$focus) return 'the gene is not in the gene track';
    for ($grew = true, $pass = 0; $grew && $pass < 6; $pass++) {
        $grew = false;
        foreach ($rows as [, $a]) {
            $id = $a['ID'] ?? '';
            if ($id === '' || isset($focus[$id])) continue;
            foreach (moop_gff_parents($a) as $p) {
                if (isset($focus[$p])) { $focus[$id] = true; $grew = true; break; }
            }
        }
    }
    $out = '';
    foreach ($rows as [$c, $a]) {
        $mine = isset($focus[$a['ID'] ?? '']) || array_intersect(moop_gff_parents($a), array_keys($focus));
        if ($mine) $c[8] = rtrim($c[8], ';') . ';focus=1';
        $out .= implode("\t", $c) . "\n";
    }
    $gff = "$dir/genes.gff3";
    if (file_put_contents($gff, $out) === false) return 'could not write the gene model cut';
    exec(escapeshellarg($bgzip) . ' -f ' . escapeshellarg($gff) . ' && '
        . escapeshellarg($tabix) . ' -f -p gff ' . escapeshellarg("$gff.gz") . ' 2>&1', $o2, $rc);
    if ($rc !== 0 || !is_file("$gff.gz.tbi")) return 'could not index the gene model cut';
    return "$gff.gz";
}

/** Signed copy of an adapter for the picture service; error string if a file is not reachable. */
function moop_gtp_sign(array $adapter, string $organism, string $assembly)
{
    $signed = addTokenToAdapterUrls($adapter, $organism, $assembly, 'PUBLIC', false);
    $bad = null;
    array_walk_recursive($signed, function ($v, $k) use (&$bad) {
        if ($k === 'uri' && !preg_match('#^https?://#i', (string)$v)) $bad = $v;
    });
    // A site-local track (a relative /api/... address) cannot be fetched by the service.
    return $bad === null ? $signed : 'a track file is not on a tracks server the picture service can reach';
}

/**
 * The jb2export request (config + session) for one gene.
 * @return array{ok:bool, req?:array, error?:string}
 */
function moop_gtp_build_request(string $organism, string $assembly, string $gene_set, string $gene,
                                array $settings, string $workdir): array
{
    $config  = ConfigManager::getInstance();
    $gs_dir  = rtrim($config->getPath('organism_data'), '/') . "/$organism/$assembly/$gene_set";
    $loc     = moop_feature_coords_loc($gs_dir, $gene);
    if (!$loc) return ['ok' => false, 'error' => 'the gene has no location in this gene set'];

    $asm_dir = rtrim($config->getPath('organism_data'), '/') . "/$organism/$assembly";
    $fasta   = "$asm_dir/" . genome_fasta_filename();
    if (!is_file($fasta) || !is_file("$fasta.fai")) return ['ok' => false, 'error' => 'the genome FASTA or its index is missing'];
    $region  = moop_gtp_region(['chr' => $loc['seqname'], 'start' => $loc['start'], 'end' => $loc['end'], 'strand' => $loc['strand']],
                               (int)$settings['upstream_bp'], (int)$settings['downstream_bp'],
                               moop_gtp_chr_length("$fasta.fai", $loc['seqname']));

    $cut = moop_gtp_cut_gene_model($organism, $assembly, $gene_set, $gene, $region, $workdir);
    if (!str_ends_with($cut, '.gz')) return ['ok' => false, 'error' => $cut];

    $L = fn(string $p) => ['localPath' => $p, 'locationType' => 'LocalPathLocation'];
    $asm_name = "{$organism}_{$assembly}";
    $tracks = [];
    $views  = [];

    $tracks[] = ['type' => 'FeatureTrack', 'trackId' => 'genes', 'name' => "$gene_set genes", 'assemblyNames' => [$asm_name],
        'adapter' => ['type' => 'Gff3TabixAdapter', 'gffGzLocation' => $L($cut), 'index' => ['location' => $L("$cut.tbi")]],
        'displays' => [['type' => 'LinearBasicDisplay', 'displayId' => 'genes-LinearBasicDisplay',
            'renderer' => ['type' => 'SvgFeatureRenderer',
                // This gene coloured, neighbours grey (demo 8).
                'color1' => "jexl:get(feature,'focus')=='1'?'goldenrod':'#d4d4d4'",
                'color3' => "jexl:get(feature,'focus')=='1'?'#357089':'#e6e6e6'"]]]];
    $views[] = ['type' => 'FeatureTrack', 'configuration' => 'genes',
        'displays' => [['type' => 'LinearBasicDisplay', 'configuration' => 'genes-LinearBasicDisplay', 'height' => MOOP_GTP_GENE_ROW_PX]]];

    foreach (array_values($settings['tracks']) as $i => $t) {
        $def = moop_gtp_track_def($organism, $assembly, (string)$t['trackId'], (string)($t['file'] ?? ''));
        if (!$def) return ['ok' => false, 'error' => "track {$t['trackId']} is no longer a public track of this assembly"];
        [$td, $dir] = $def;
        $max  = (float)$t['max'];
        $cols = moop_gtp_colours($td);
        $id   = "row$i";

        if ($dir === 'combo') {
            $subs = [];
            foreach (moop_gtp_sample_parts($td) as $k => $s) {
                $s['color'] = $cols[$k % 2];
                $s['name']  = 'replicate ' . ($k + 1);
                $subs[] = $s;
            }
            $reps  = count($subs);
            $input = moop_gtp_input_part($td);
            if ($input) {                                  // drawn LAST: a see-through band over the replicates
                $input['color'] = MOOP_GTP_INPUT_BAND;
                $input['name']  = 'input (control)';
                $subs[] = $input;
            }
            $adapter = moop_gtp_sign(['type' => 'MultiWiggleAdapter', 'subadapters' => $subs], $organism, $assembly);
            if (is_string($adapter)) return ['ok' => false, 'error' => $adapter];
            $what = $reps === 1 ? '1 replicate' : "$reps replicates";
            $unit = trim((string)($t['unit'] ?? ''));
            $tracks[] = ['type' => 'MultiQuantitativeTrack', 'trackId' => $id,
                'name' => "{$t['label']} · $what" . ($input ? ' + input' : '') . ' · scale 0–' . moop_gtp_num($max) . ($unit !== '' ? " $unit" : ''),
                'assemblyNames' => [$asm_name], 'adapter' => $adapter,
                // Fixed scale must be on the TRACK config for a grouped track (a session min/max is ignored).
                'displays' => [['type' => 'MultiLinearWiggleDisplay', 'displayId' => "$id-MultiLinearWiggleDisplay",
                                'minScore' => 0, 'maxScore' => $max, 'defaultRendering' => 'xyplot']]];
            $views[] = ['type' => 'MultiQuantitativeTrack', 'configuration' => $id,
                'displays' => [['type' => 'MultiLinearWiggleDisplay', 'configuration' => "$id-MultiLinearWiggleDisplay",
                                'height' => (int)$t['height_px'], 'rendererTypeNameState' => 'xyplot',
                                // The legend ("replicate 1 / 2 / input") repeated on every row and covered the
                                // data at the right edge; the label says "2 replicates + input", the (i) the rest.
                                'showSidebar' => false]]];   // JBrowse 4.3's name for it (showLegend is ignored here)
        } else {
            $adapter = moop_gtp_sign($td['adapter'], $organism, $assembly);
            if (is_string($adapter)) return ['ok' => false, 'error' => $adapter];
            $tracks[] = ['type' => 'QuantitativeTrack', 'trackId' => $id,
                'name' => "{$t['label']} · scale 0–" . moop_gtp_num($max) . (trim((string)($t['unit'] ?? '')) !== '' ? ' ' . trim((string)$t['unit']) : ''),
                'assemblyNames' => [$asm_name], 'adapter' => $adapter,
                'displays' => [['type' => 'LinearWiggleDisplay', 'displayId' => "$id-LinearWiggleDisplay", 'color' => $cols[0]]]];
            // A single bigWig's fixed scale is a SESSION constraint.
            $views[] = ['type' => 'QuantitativeTrack', 'configuration' => $id,
                'displays' => [['type' => 'LinearWiggleDisplay', 'configuration' => "$id-LinearWiggleDisplay",
                                'height' => (int)$t['height_px'], 'constraints' => ['min' => 0, 'max' => $max]]]];
        }
    }

    return ['ok' => true, 'region' => $region, 'req' => [
        'assembly' => $asm_name,
        'loc'      => "{$region['chr']}:{$region['start']}-{$region['end']}",
        'width'    => MOOP_GTP_WIDTH_PX,
        'format'   => 'svg',
        'config'   => ['assemblies' => [['name' => $asm_name, 'sequence' => ['type' => 'ReferenceSequenceTrack', 'trackId' => 'ref',
                          'adapter' => ['type' => 'IndexedFastaAdapter', 'fastaLocation' => $L($fasta), 'faiLocation' => $L("$fasta.fai")]]]],
                       'tracks' => $tracks],
        'session'  => ['session' => ['name' => 'gene page picture', 'views' => [['type' => 'LinearGenomeView', 'tracks' => $views]]]],
    ]];
}

/**
 * Space between the rows of a finished picture. JBrowse draws each row's label flush on the baseline of
 * the row above, so in a tall picture a label reads as belonging to the row ABOVE it (12-04: H3K27ac
 * planula peaks read as "adult female"). Its own fixes do not fit: labels on the left take half the
 * width with these labels, and a spacer row cannot be under 20 px (+18 px label band).
 * jb2export 4.3 writes each row as <g transform="translate(0 Y)"><g transform="translate(0 18)">; row k
 * moves down k*$gap and the picture grows by (rows-1)*$gap. If the pattern does not match exactly
 * $rows times (another JBrowse version), the picture is returned UNCHANGED -- never half-shifted.
 */
function moop_gtp_space_rows(string $svg, int $rows, int $gap): string
{
    $re = '#<g transform="translate\(0 ([0-9.]+)\)"><g transform="translate\(0 18\)">#';
    if ($gap <= 0 || preg_match_all($re, $svg) !== $rows) return $svg;
    $k = 0;
    $out = preg_replace_callback($re, function ($m) use (&$k, $gap) {
        $y = (float)$m[1] + $gap * $k++;
        return '<g transform="translate(0 ' . moop_gtp_num($y) . ')"><g transform="translate(0 18)">';
    }, $svg);
    $extra = $gap * ($rows - 1);
    // The picture's own size: <svg height=".." viewBox="0,0,W,H"> and the white background <rect height="..">.
    if (!preg_match('#^<svg width="(\d+)" height="(\d+)"[^>]*viewBox="0,0,(\d+),(\d+)"><rect width="(\d+)" height="(\d+)"#', $out, $h)) return $svg;
    $grow = fn($n) => (string)((int)$n + $extra);
    $head = '<svg width="' . $h[1] . '" height="' . $grow($h[2]) . '"';
    $out  = preg_replace('#^<svg width="\d+" height="\d+"#', $head, $out, 1);
    $out  = preg_replace('#viewBox="0,0,(\d+),(\d+)"><rect width="(\d+)" height="(\d+)"#',
                         'viewBox="0,0,$1,' . $grow($h[4]) . '"><rect width="$3" height="' . $grow($h[6]) . '"', $out, 1);
    return $out;
}

/** Remove a folder of picture-request leftovers (the cut gene model). */
function moop_gtp_rmdir(string $dir): void
{
    foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

/**
 * The cached picture for this gene, drawing it first if needed (and $draw).
 *
 * @param array|null $settings  null = this assembly's saved settings, which must be enabled;
 *                              the admin preview passes them in to draw before enabling.
 * @return array{ok:bool, file?:string, drawn?:bool, ms?:int, error?:string, busy?:bool, off?:bool}
 */
function moop_gtp_picture(string $organism, string $assembly, string $gene_set, string $gene,
                          bool $draw = false, ?array $settings = null, bool $force = false): array
{
    if (!moop_gtp_valid_name($organism) || !moop_gtp_valid_name($assembly) || !moop_gtp_valid_name($gene_set)) {
        return ['ok' => false, 'off' => true, 'error' => 'Unknown assembly or gene set.'];
    }
    if ($settings === null) {
        $settings = moop_gtp_get($organism, $assembly);
        if (!$settings['enabled']) return ['ok' => false, 'off' => true, 'error' => 'No picture is set up for this assembly.'];
    }
    $file = moop_gtp_cache_file($organism, $assembly, $gene_set, $gene, $settings);
    if ($file === null) return ['ok' => false, 'off' => true, 'error' => 'A track chosen for the picture is no longer available; an administrator needs to update it.'];
    if (!$force && is_file($file)) return ['ok' => true, 'file' => $file, 'drawn' => false];
    if (!$draw) return ['ok' => false, 'error' => 'Not drawn yet.'];

    $dir = dirname($file);
    // umask: a folder made from the command line (smr's umask 027) must still be writable by the web server.
    $old_umask = umask(0007);
    $made_dir  = is_dir($dir) || @mkdir($dir, 02770, true) || is_dir($dir);
    umask($old_umask);
    if (!$made_dir) {
        return ['ok' => false, 'error' => 'Could not create the picture cache folder (is the cache writable by the web server?)'];
    }
    // One drawing per gene at a time: a second visitor waits for the first and gets its picture.
    $lock = @fopen("$file.lock", 'c');
    if (!$lock) return ['ok' => false, 'error' => 'Could not lock the picture cache.'];
    $deadline = microtime(true) + MOOP_GTP_WAIT_S + 5;
    while (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (microtime(true) > $deadline) { fclose($lock); return ['ok' => false, 'busy' => true, 'error' => 'Still drawing; try again in a moment.']; }
        usleep(200000);
    }
    try {
        clearstatcache(true, $file);
        if (!$force && is_file($file)) return ['ok' => true, 'file' => $file, 'drawn' => false];

        // The cut gene model goes in the queue folder: the one place the service may read besides organisms/.
        $queue = moop_jbimg_queue_dir();
        foreach (glob("$queue/gtp-*", GLOB_ONLYDIR) ?: [] as $old) {     // leftovers of a request that died
            if (filemtime($old) < time() - 600) moop_gtp_rmdir($old);
        }
        $work = "$queue/gtp-" . bin2hex(random_bytes(8));
        $old_umask = umask(0007);
        $made = @mkdir($work, 02770);
        umask($old_umask);
        if (!$made) return ['ok' => false, 'error' => 'Could not write to the picture queue.'];
        try {
            $b = moop_gtp_build_request($organism, $assembly, $gene_set, $gene, $settings, $work);
            if (!$b['ok']) return ['ok' => false, 'error' => 'Cannot draw this gene: ' . $b['error'] . '.'];
            $r = moop_jbimg_render($b['req'], MOOP_GTP_WAIT_S);
        } finally {
            moop_gtp_rmdir($work);
        }
        if (empty($r['ok'])) return ['ok' => false, 'busy' => !empty($r['busy']), 'error' => (string)($r['error'] ?? 'The picture could not be drawn.')];
        $svg = (string)($r['data'] ?? '');
        // Belt and braces: the worker refuses pictures with a drawn error, which could print a token.
        if (stripos($svg, '<svg') === false || stripos($svg, 'token=') !== false) {
            return ['ok' => false, 'error' => 'The picture service returned something that is not a clean picture.'];
        }
        $svg = moop_gtp_space_rows($svg, count($settings['tracks']) + 1, MOOP_GTP_ROW_GAP_PX);
        $tmp = "$file." . bin2hex(random_bytes(4)) . '.part';
        if (file_put_contents($tmp, gzencode($svg, 6)) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'Could not save the picture (is the cache writable by the web server?)'];
        }
        @chmod($file, 0660);
        // Pictures under an older fingerprint of this gene set can never be shown again.
        foreach (glob(dirname($dir) . '/*', GLOB_ONLYDIR) ?: [] as $sib) {
            if ($sib !== $dir) moop_gtp_rmtree($sib);
        }
        return ['ok' => true, 'file' => $file, 'drawn' => true, 'ms' => (int)($r['ms'] ?? 0)];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        // The .lock file stays: deleting it here would let a waiter lock a deleted file while a third
        // request locks a new one. Housekeeping ages it out with the pictures.
    }
}

/** Delete a cache subtree (only ever under gene_track_pictures/). */
function moop_gtp_rmtree(string $dir): int
{
    $root = rtrim(moop_cache_root(), '/') . '/gene_track_pictures/';
    if (strpos($dir . '/', $root) !== 0 || !is_dir($dir) || is_link($dir)) return 0;
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f->isDir() && !$f->isLink()) { @rmdir($f->getPathname()); }
        elseif (@unlink($f->getPathname()) && str_ends_with($f->getFilename(), '.svg.gz')) { $n++; }
    }
    @rmdir($dir);
    return $n;
}

/** "Redraw all pictures": forget every picture of one assembly. Returns how many were removed. */
function moop_gtp_clear_cache(string $organism, string $assembly): int
{
    if (!moop_gtp_valid_name($organism) || !moop_gtp_valid_name($assembly)) return 0;
    return moop_gtp_rmtree(moop_gtp_cache_dir($organism, $assembly));
}

/**
 * Housekeeping: drop pictures older than MOOP_GTP_CACHE_DAYS (they are redrawn when next asked for,
 * which also catches a bigWig replaced under the same name), and empty folders.
 * @return array{removed:int, kept:int, bytes:int}
 */
function moop_gtp_prune_cache(): array
{
    $root = rtrim(moop_cache_root(), '/') . '/gene_track_pictures';
    $out = ['removed' => 0, 'kept' => 0, 'bytes' => 0];
    if (!is_dir($root)) return $out;
    $cut = time() - MOOP_GTP_CACHE_DAYS * 86400;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                                        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        if ($f->isDir()) { @rmdir($p); continue; }                     // only succeeds when empty
        if ($f->getMTime() < $cut) { if (@unlink($p)) $out['removed']++; continue; }
        if (str_ends_with($p, '.svg.gz')) { $out['kept']++; $out['bytes'] += $f->getSize(); }
    }
    return $out;
}

/**
 * What the gene page's picture card needs, or null when this gene gets no card (picture off for the
 * assembly, a chosen track gone, a transcript "genome", no location). Never draws: it only asks
 * whether the picture is already in the cache, so a cached one can show the moment the card opens.
 *
 * @return array{title:string, cached:bool, rows:int, organism:string, assembly:string, gene_set:string,
 *               gene:string, picture_url:string, download_url:string, browser_url:?string,
 *               region:string, sources:array<int,array{text:string,url:string}>}|null
 */
function moop_gtp_card(string $organism, string $assembly, string $gene_set, string $gene): ?array
{
    if ($gene_set === '' || $gene === '' || !moop_gtp_valid_name($gene_set)) return null;
    $s = moop_gtp_get($organism, $assembly);
    if (!$s['enabled'] || !$s['tracks']) return null;
    $state = moop_gtp_picture($organism, $assembly, $gene_set, $gene, false);
    if (!empty($state['off'])) return null;

    $config = ConfigManager::getInstance();
    $asm_dir = rtrim($config->getPath('organism_data'), '/') . "/$organism/$assembly";
    $loc = moop_feature_coords_loc("$asm_dir/$gene_set", $gene);
    if (!$loc) return null;
    $fai = "$asm_dir/" . genome_fasta_filename() . '.fai';
    // The same region the picture shows, so the genome browser opens on what the visitor just saw.
    $r = moop_gtp_region(['chr' => $loc['seqname'], 'start' => $loc['start'], 'end' => $loc['end'], 'strand' => $loc['strand']],
                         $s['upstream_bp'], $s['downstream_bp'], is_file($fai) ? moop_gtp_chr_length($fai, $loc['seqname']) : null);
    $region = "{$r['chr']}:{$r['start']}-{$r['end']}";

    // Where each row's data comes from: the track sheet's own columns (experiment, lab, citation),
    // one line per study, so the card cites the study without an extra setting to keep in step.
    $sources = [];
    $ids = [];
    foreach ($s['tracks'] as $t) {
        $ids[] = (string)$t['trackId'];
        $def = moop_gtp_track_def($organism, $assembly, (string)$t['trackId'], (string)($t['file'] ?? ''));
        $m = $def[0]['metadata']['google_sheets_metadata'] ?? [];
        $cite = trim((string)($m['citation'] ?? ''));
        $text = implode(' · ', array_filter([trim((string)($m['source'] ?? '')), trim((string)($m['experiment'] ?? ''))], 'strlen'));
        if ($text === '' && $cite === '') continue;
        $url = '';
        if (preg_match('/^PMID:?\s*(\d+)$/i', $cite, $mm)) { $url = "https://pubmed.ncbi.nlm.nih.gov/{$mm[1]}/"; $cite = "PMID {$mm[1]}"; }
        elseif (preg_match('#^(?:doi:\s*|https?://(?:dx\.)?doi\.org/)?(10\.\d{4,9}/\S+)$#i', $cite, $mm)) { $url = "https://doi.org/{$mm[1]}"; }
        $key = $cite !== '' ? $cite : $text;
        $sources[$key] = ['text' => $text !== '' ? $text : $cite, 'cite' => $cite !== $text ? $cite : '', 'url' => $url];
    }

    $q = ['organism' => $organism, 'assembly' => $assembly, 'gene_set' => $gene_set, 'gene' => $gene];
    $api = moop_url('api/gene_track_picture.php');
    return [
        'title'        => $s['title'],
        'cached'       => !empty($state['ok']),
        'rows'         => count($s['tracks']),
        'organism'     => $organism, 'assembly' => $assembly, 'gene_set' => $gene_set, 'gene' => $gene,
        'picture_url'  => $api . '?' . http_build_query($q),
        'download_url' => $api . '?' . http_build_query($q + ['download' => 1]),
        // Every replicate and input of the chosen groups opens with them (sessionTrackId -> &tracks=).
        'browser_url'  => moop_tool_on('genome_browser') ? moop_url('jbrowse2.php') . '?' . http_build_query(
            ['organism' => $organism, 'assembly' => $assembly, 'loc' => $region, 'sessionTrackId' => implode(',', $ids)]) : null,
        'region'       => $region,
        'sources'      => array_values($sources),
    ];
}
