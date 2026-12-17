<?php
/**
 * JBrowse Admin API: Register Assembly
 *
 * Prepares genome files and creates the assembly metadata JSON for a
 * previously unregistered organism/assembly. Equivalent to running
 * setup_jbrowse_assembly.sh + add_assembly_to_jbrowse.sh.
 *
 * POST params:
 *   organism  - organism directory name (e.g. Anoura_caudifer)
 *   assembly  - assembly ID (e.g. GCA_004027475.1)
 */

// admin_init.php rather than admin_access_check.php: it performs the same admin-role
// check AND verifies the CSRF token on POST. Using the bare access check left this
// endpoint authenticated but forgeable.
require_once __DIR__ . '/../admin_init.php';
require_once __DIR__ . '/../../lib/jbrowse/gene_set_functions.php';

// Release the session lock now: this job runs for minutes, and PHP holds the session file
// locked for the whole request, so every other page this admin opened (dashboard, other tabs,
// the next register/re-prep in a batch) waited behind it -- 2026-11-19 21:03-21:06, a batch of
// 10 queued jobs made the permissions page take 106 s and the dashboard 166 s. Nothing below
// writes $_SESSION (reading it still works after this).
session_write_close();

set_time_limit(300);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$organism = trim($_POST['organism'] ?? '');
$assembly = trim($_POST['assembly'] ?? '');

if (empty($organism) || empty($assembly)) {
    echo json_encode(['success' => false, 'error' => 'Organism and assembly are required']);
    exit;
}

if (!moop_plain_name($organism) || !moop_plain_name($assembly)) {
    echo json_encode(['success' => false, 'error' => 'Invalid organism or assembly name']);
    exit;
}

$config = ConfigManager::getInstance();
$site        = $config->getString('site');
$site_path   = $config->getPath('site_path');
$organisms_dir  = $config->getPath('organism_data');
$metadata_path  = $config->getPath('metadata_path');

$log = [];

// ── Validate source ──────────────────────────────────────────────────────────

$source_dir = "$organisms_dir/$organism/$assembly";
if (!is_dir($source_dir)) {
    echo json_encode(['success' => false, 'error' => "Assembly directory not found: $source_dir"]);
    exit;
}

$assembly_json = "$metadata_path/jbrowse2-configs/assemblies/{$organism}_{$assembly}.json";
if (file_exists($assembly_json)) {
    echo json_encode(['success' => false, 'error' => "Assembly already registered: {$organism}_{$assembly}"]);
    exit;
}

$genome_file  = genome_fasta_filename();
$source_fasta = "$source_dir/$genome_file";
if (!file_exists($source_fasta)) {
    echo json_encode(['success' => false, 'error' => "$genome_file not found in $source_dir"]);
    exit;
}

// ── Step 1: Create data/genomes directory ────────────────────────────────────

$genomes_dir = "$site_path/data/genomes/$organism/$assembly";
if (!is_dir($genomes_dir)) {
    if (!mkdir($genomes_dir, 0755, true)) {
        echo json_encode(['success' => false, 'error' => "Failed to create directory: $genomes_dir"]);
        exit;
    }
    $log[] = "Created: data/genomes/$organism/$assembly/";
}

// ── Step 2: Symlink reference.fasta ─────────────────────────────────────────

$target_fasta = "$genomes_dir/reference.fasta";
if (!file_exists($target_fasta) && !is_link($target_fasta)) {
    if (!symlink($source_fasta, $target_fasta)) {
        echo json_encode(['success' => false, 'error' => 'Failed to create symlink for reference.fasta']);
        exit;
    }
    $log[] = 'Symlinked reference.fasta';
} else {
    $log[] = 'reference.fasta already exists';
}

// ── Step 2b: Symlink aliases.txt (sequence-name aliases), when the genome has one ──
// organisms/{org}/{asm}/aliases.txt beside genome.fa; JBrowse reads it as refNameAliases
// (moop_jbrowse_ref_name_aliases()), so tracks naming sequences differently still draw.
$source_aliases = dirname($source_fasta) . '/aliases.txt';
$target_aliases = "$genomes_dir/aliases.txt";
if (is_file($source_aliases) && !file_exists($target_aliases) && !is_link($target_aliases)) {
    $log[] = @symlink($source_aliases, $target_aliases) ? 'Symlinked aliases.txt' : 'Could not symlink aliases.txt (sequence-name aliases will not be used)';
}

// ── Step 3: samtools faidx ───────────────────────────────────────────────────

if (!file_exists("$target_fasta.fai")) {
    $samtools = moop_tool('samtools', 'blast_tools');
    if ($samtools === '') {
        echo json_encode(['success' => false, 'error' => "samtools is not installed or not on the web server's PATH"]);
        exit;
    }
    $cmd = escapeshellarg($samtools) . ' faidx ' . escapeshellarg($target_fasta) . ' 2>&1';
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        echo json_encode(['success' => false, 'error' => 'samtools faidx failed: ' . implode("\n", $out)]);
        exit;
    }
    $log[] = 'Indexed FASTA (samtools faidx)';
} else {
    $log[] = 'FASTA index already exists';
}

// ── Step 4: (reserved — GFF prep is now per-gene-set, handled below) ─────────

// ── Step 5: Create assembly metadata JSON ────────────────────────────────────

$assemblies_dir = "$metadata_path/jbrowse2-configs/assemblies";
if (!is_dir($assemblies_dir)) {
    mkdir($assemblies_dir, 0755, true);
}

$assembly_name = "{$organism}_{$assembly}";
$display_name  = str_replace('_', ' ', $organism) . ' (' . $assembly . ')';
$uri_base      = '/' . $site . '/data/genomes/' . $organism . '/' . $assembly;

// Gene tracks are registered per-gene-set after the assembly JSON is created.
// primaryGeneTracks starts empty and is populated by prepareGeneSetForJBrowse.
$assembly_data = [
    'name'               => $assembly_name,
    'displayName'        => $display_name,
    'organism'           => $organism,
    'assemblyId'         => $assembly,
    'aliases'            => [$assembly],
    'primaryGeneTracks'  => [],
    'sequence'           => [
        'type'    => 'ReferenceSequenceTrack',
        'trackId' => $assembly_name . '-ReferenceSequenceTrack',
        'adapter' => [
            'type'         => 'IndexedFastaAdapter',
            'fastaLocation' => [
                'uri'          => $uri_base . '/reference.fasta',
                'locationType' => 'UriLocation',
            ],
            'faiLocation'   => [
                'uri'          => $uri_base . '/reference.fasta.fai',
                'locationType' => 'UriLocation',
            ],
        ],
    ],
    'metadata' => [
        'createdAt'   => date('c'),
        'source'      => 'MOOP admin UI',
        'description' => "Assembly definition for $organism $assembly",
    ],
];

if (file_put_contents($assembly_json, json_encode($assembly_data, JSON_PRETTY_PRINT)) === false) {
    echo json_encode(['success' => false, 'error' => "Failed to write assembly JSON to $assembly_json"]);
    exit;
}
$log[] = "Created assembly definition: {$organism}_{$assembly}.json";

// ── Step 5b: Prep all detected gene sets ─────────────────────────────────────
// prepareGeneSetForJBrowse handles bgzip, tabix, track JSON,
// primaryGeneTracks update, and feature_coords.tsv for each gene set.
$gs_count = 0;
foreach (glob("$source_dir/*/" . genes_gff_filename()) ?: [] as $gs_gff) {
    $detected_gs = basename(dirname($gs_gff));
    if (prepareGeneSetForJBrowse($organism, $assembly, $detected_gs, $config, $log)) {
        $gs_count++;
    }
}
if ($gs_count === 0) {
    $log[] = "No gene sets with " . genes_gff_filename() . " found — register gene sets separately after uploading GFF files";
}

echo json_encode([
    'success'       => true,
    'output'        => implode("\n", $log),
    'assembly_name' => $assembly_name,
]);
