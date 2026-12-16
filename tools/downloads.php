<?php
/**
 * DOWNLOADS - File Download Tool
 *
 * Allows users to browse and download files (FASTA, GFF, and custom files)
 * for organisms/assemblies they have access to.
 * Context-aware: filters by organism, assembly, or group when provided.
 */

ob_start();
include_once __DIR__ . '/tool_init.php';
include_once __DIR__ . '/../lib/extract_search_helpers.php';

$siteTitle = $config->getString('siteTitle');

ob_end_clean();

// Parse context parameters
$context          = parseContextParameters();
$context_organism = $context['organism'];
$context_assembly = $context['assembly'];
$context_gene_set = $context['gene_set'];
$context_group    = $context['group'];
$display_name     = $context['display_name'];

// Extensions excluded from listing (BLAST DB index files + internal system files)
$excluded_exts = array_flip([
    // BLAST nucleotide DB
    'ndb', 'nhr', 'nin', 'njs', 'nog', 'nos', 'not', 'nsq', 'ntf', 'nto',
    // BLAST protein DB
    'pdb', 'phr', 'pin', 'pjs', 'pog', 'pos', 'pot', 'psq', 'ptf', 'pto',
    // Sequence index — regenerable from the FASTA beside it (samtools faidx, or MOOP's
    // own moop_fasta_ensure_index), meaningless on its own, and stale the moment the
    // FASTA it points into is rebuilt. Offering it invites someone to download a .fai
    // without its .fa, or an old pair whose byte offsets no longer line up.
    'fai',
    // Internal system files
    'sqlite', 'json',
]);

// Filenames excluded from listing (internal data files not intended for download)
$excluded_filenames = array_flip([
    'feature_coords.tsv',
    'exon_coords.tsv',
    'annotated_feature_types.json',
    'jbrowse_tracks_sheet.txt',
]);

function _downloads_format_size(int $bytes): string {
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . ' GB';
    if ($bytes >= 1048576)    return round($bytes / 1048576,    1) . ' MB';
    if ($bytes >= 1024)       return round($bytes / 1024,       1) . ' KB';
    return $bytes . ' B';
}

/**
 * List the downloadable files directly inside $dir (not recursive), sorted with the
 * priority extensions first. Used for both a gene-set directory and its assembly
 * directory, so the two can never disagree about what is offered.
 */
function _downloads_list_files(string $dir, array $excluded_exts, array $excluded_filenames, array $ext_priority): array {
    $files = [];
    foreach (scandir($dir) as $fname) {
        if ($fname === '.' || $fname === '..') continue;
        $fpath = "$dir/$fname";
        if (!is_file($fpath)) continue;
        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        if (isset($excluded_exts[$ext]))       continue;
        if (isset($excluded_filenames[$fname])) continue;

        $size = (int) filesize($fpath);

        // Determine display color class from the CONFIGURED sequence-type patterns.
        // These four filenames used to be hardcoded here, which made this comment untrue:
        // renaming a pattern in Site Configuration left the matching files uncoloured.
        // The colour per type stays local — it is a download-list text colour, deliberately
        // not the badge background in sequence_types[*]['color'].
        static $seq_type_colors = [
            'protein'    => 'feature-color-protein',
            'transcript' => 'feature-color-mrna',
            'cds'        => 'feature-color-gene',
            'genome'     => 'text-assembly',
        ];
        $color_class = '';
        $fname_lower = strtolower($fname);
        foreach (ConfigManager::getInstance()->getSequenceTypes() as $seq_type => $seq_config) {
            $pattern = strtolower($seq_config['pattern'] ?? '');
            if ($pattern !== '' && isset($seq_type_colors[$seq_type]) && str_contains($fname_lower, $pattern)) {
                $color_class = $seq_type_colors[$seq_type];
                break;
            }
        }
        if ($color_class === '' && in_array($ext, ['gff', 'gff3', 'gtf'])) $color_class = 'text-success';

        $files[] = [
            'name'        => $fname,
            'size'        => $size,
            'size_label'  => _downloads_format_size($size),
            'color_class' => $color_class,
        ];
    }

    usort($files, function ($a, $b) use ($ext_priority) {
        $ea = strtolower(pathinfo($a['name'], PATHINFO_EXTENSION));
        $eb = strtolower(pathinfo($b['name'], PATHINFO_EXTENSION));
        $pa = $ext_priority[$ea] ?? 999;
        $pb = $ext_priority[$eb] ?? 999;
        return $pa !== $pb ? $pa - $pb : strcmp($a['name'], $b['name']);
    });

    return $files;
}

// Get accessible assemblies
$sources_by_group   = getAccessibleGeneSets(null, null, null, true);   // + BLAST-only genomes: their genome is downloadable
$accessible_sources = flattenSourcesList($sources_by_group);

// Handle organisms[] POSTed from groups page (same pattern as retrieve_sequences/blast)
$organisms_param   = $_GET['organisms'] ?? $_POST['organisms'] ?? '';
$organism_result   = parseOrganismParameter($organisms_param, $context_organism);
$filter_organisms  = $organism_result['organisms']; // array, may be empty

// Apply context filters — organisms list takes priority, then individual context params
if (!empty($filter_organisms)) {
    $accessible_sources = array_values(array_filter(
        $accessible_sources, fn($s) => in_array($s['organism'], $filter_organisms)
    ));
} elseif (!empty($context_organism)) {
    $accessible_sources = array_values(array_filter(
        $accessible_sources, fn($s) => $s['organism'] === $context_organism
    ));
}
if (!empty($context_assembly)) {
    $accessible_sources = array_values(array_filter(
        $accessible_sources, fn($s) => $s['assembly'] === $context_assembly
    ));
}
if (!empty($context_gene_set)) {
    $accessible_sources = array_values(array_filter(
        $accessible_sources, fn($s) => ($s['gene_set'] ?? '') === $context_gene_set
    ));
}
if (!empty($context_group)) {
    $accessible_sources = array_values(array_filter(
        $accessible_sources, fn($s) => in_array($context_group, $s['groups'] ?? [])
    ));
}

// De-duplicate (same assembly can appear under multiple groups)
$seen           = [];
$unique_sources = [];
foreach ($accessible_sources as $source) {
    $key = $source['organism'] . "\0" . $source['assembly'] . "\0" . ($source['gene_set'] ?? '');
    if (!isset($seen[$key])) {
        $seen[$key]       = true;
        $unique_sources[] = $source;
    }
}

// Sort: priority extensions first, then alphabetical within each assembly
$ext_priority = array_flip(['fa', 'fasta', 'faa', 'gff', 'gff3', 'gtf', 'bed', 'vcf']);

// Build download tree: $download_tree[organism][assembly] = ['files' => [...], 'file_count' => N, 'total_label' => '...']
$download_tree = [];
$assembly_labels = [];   // [organism][accession] => "Name (Accession)"
$assembly_files  = [];   // [organism][accession] => same shape as a gene-set entry
$assembly_files_seen = [];

foreach ($unique_sources as $source) {
    $organism      = $source['organism'];
    $assembly      = $source['assembly'];
    $gene_set      = $source['gene_set'] ?? '';
    $gene_set_path = $source['path'];   // already points to {organism}/{assembly}/{gene_set}

    if (!is_dir($gene_set_path)) continue;

    // A BLAST-only genome (gene_set 'blast_only'): its path IS the assembly directory, and it has no
    // gene-set files -- only the assembly-level ones below.
    $blast_only = !empty($source['blast_only']);
    $assembly_dir = $blast_only ? $gene_set_path : dirname($gene_set_path);
    $files = $blast_only ? [] : _downloads_list_files($gene_set_path, $excluded_exts, $excluded_filenames, $ext_priority);

    // The genome FASTA lives one level up, at the ASSEMBLY, shared by every gene set
    // under it -- so a gene-set-only scan never offered it (the page listed no genome
    // for any organism). Scanned once per assembly, served with no gene_set param,
    // which download_file.php gates on has_assembly_access(). That passes for anyone
    // who can see a gene set of this assembly, which is what put it in this loop.
    $asm_key = $organism . "\0" . $assembly;
    if (!isset($assembly_files_seen[$asm_key])) {
        $assembly_files_seen[$asm_key] = true;
        $asm_files = _downloads_list_files($assembly_dir, $excluded_exts, $excluded_filenames, $ext_priority);
        if (!empty($asm_files)) {
            $assembly_files[$organism][$assembly] = [
                'files'       => $asm_files,
                'file_count'  => count($asm_files),
                'total_label' => _downloads_format_size(array_sum(array_column($asm_files, 'size'))),
            ];
            $assembly_labels[$organism][$assembly] = assembly_label($source['genome_name'] ?? '', $assembly);
            $download_tree[$organism][$assembly] ??= [];
        }
    }

    if (empty($files)) continue;

    $total_size = array_sum(array_column($files, 'size'));

    if (!isset($download_tree[$organism])) {
        $download_tree[$organism] = [];
    }
    if (!isset($download_tree[$organism][$assembly])) {
        $download_tree[$organism][$assembly] = [];
    }
    // Display label for the assembly heading, via the ONE formatter — assembly_label()
    // gives "Name (Accession)", or the accession alone when there is no distinct name.
    // The tree is keyed by accession because that is what identifies the directory, so
    // the human-readable form has to be carried alongside rather than derived in the view.
    $assembly_labels[$organism][$assembly] = assembly_label($source['genome_name'] ?? '', $assembly);
    $download_tree[$organism][$assembly][$gene_set] = [
        'files'       => $files,
        'file_count'  => count($files),
        'total_label' => _downloads_format_size($total_size),
    ];
}

ksort($download_tree);

// OLDER VERSIONS (2026-12-16): download-only archives of replaced gene sets, kept in
// organisms/{organism}/.older_versions/{assembly}/{gene_set}/ (see api/download_file.php older=1).
// They are not site gene sets -- no database, gene pages or genome browser -- so they are listed
// apart, under their organism, and only for an organism already in the tree. Access is the
// organism's (moop_older_version_access), the same rule download_file.php enforces.
// What each one is comes from its README.txt header ("Gene set:" / "Genome:" lines), the file
// shipped with the data, so the page and the download can never describe it differently.
$older_versions = [];   // [organism] => list of ['assembly','gene_set','gene_set_label','genome','genome_url','files','file_count','total_label']
$organism_data_root = $config->getPath('organism_data');
foreach (array_keys($download_tree) as $organism) {
    $older_root = "$organism_data_root/$organism/.older_versions";
    if (!is_dir($older_root) || !moop_older_version_access($organism)) continue;
    foreach (scandir($older_root) as $asm) {
        if (!moop_plain_name($asm) || !is_dir("$older_root/$asm")) continue;
        foreach (scandir("$older_root/$asm") as $gs) {
            $gs_dir = "$older_root/$asm/$gs";
            if (!moop_plain_name($gs) || !is_dir($gs_dir)) continue;
            $files = _downloads_list_files($gs_dir, $excluded_exts, $excluded_filenames, $ext_priority);
            if (empty($files)) continue;
            // README first: it is what explains the rest.
            usort($files, fn($a, $b) => ($b['name'] === 'README.txt') <=> ($a['name'] === 'README.txt'));

            $gs_label = $gs;
            $genome   = $asm;
            $readme   = "$gs_dir/README.txt";
            if (is_readable($readme)) {
                foreach (array_slice(file($readme, FILE_IGNORE_NEW_LINES) ?: [], 0, 15) as $line) {
                    if (preg_match('/^\s*Gene set:\s*(.+?)\s*$/', $line, $m)) $gs_label = $m[1];
                    if (preg_match('/^\s*Genome:\s*(.+?)\s*$/',   $line, $m)) $genome   = $m[1];
                }
            }
            // The folder name is the assembly accession; link it at NCBI when it is one.
            $genome_url = preg_match('/^GC[AF]_\d+\.\d+$/', $asm)
                ? 'https://www.ncbi.nlm.nih.gov/datasets/genome/' . $asm . '/' : '';

            $older_versions[$organism][] = [
                'assembly'       => $asm,
                'gene_set'       => $gs,
                'gene_set_label' => $gs_label,
                'genome'         => $genome,
                'genome_url'     => $genome_url,
                'files'          => $files,
                'file_count'     => count($files),
                'total_label'    => _downloads_format_size(array_sum(array_column($files, 'size'))),
            ];
        }
    }
}

// Load common names for organisms that have downloadable files
$organism_common_names = [];
$organism_data_path = $config->getPath('organism_data');
foreach (array_keys($download_tree) as $organism) {
    $json_file = "$organism_data_path/$organism/organism.json";
    if (file_exists($json_file)) {
        $meta = @json_decode(@file_get_contents($json_file), true);
        $organism_common_names[$organism] = $meta['common_name'] ?? '';
    }
}

// Build page title
$page_title = 'Downloads';
if (!empty($display_name)) {
    $page_title .= ' — ' . $display_name;
} elseif (!empty($context_organism)) {
    $page_title .= ' — ' . str_replace('_', ' ', $context_organism);
} elseif (!empty($context_group)) {
    $page_title .= ' — ' . $context_group;
}

$display_config = [
    'title'          => $page_title,
    'content_file'   => __DIR__ . '/pages/downloads.php',
    'page_script'    => [moop_url_base() . '/js/modules/downloads.js'],
    'inline_scripts' => [
        "const sitePath = '" . moop_url_base() . "';",
    ],
];

$data = [
    'site'             => $site,
    'siteTitle'        => $siteTitle,
    'download_tree'    => $download_tree,
    'assembly_labels'  => $assembly_labels,
    'assembly_files'   => $assembly_files,
    'older_versions'   => $older_versions,
    'context_organism' => $context_organism,
    'context_assembly' => $context_assembly,
    'context_gene_set' => $context_gene_set,
    'context_group'    => $context_group,
    'display_name'     => $display_name,
    'filter_organisms'       => $filter_organisms,
    'page_title'             => $page_title,
    'organism_common_names'  => $organism_common_names,
];

include_once __DIR__ . '/display-template.php';
