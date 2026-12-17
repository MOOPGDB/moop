<?php
/**
 * Download File API
 *
 * Securely streams an organism assembly file to the user.
 *
 * GET params:
 *   organism  - Organism directory name
 *   assembly  - Assembly directory name
 *   filename  - Filename within the assembly or gene_set directory
 *   gene_set  - Gene set name (optional; when provided, file is served from the gene_set subdir)
 *   older     - '1' = an OLDER VERSION of a gene set, kept for download only (2026-12-11):
 *               organisms/{organism}/.older_versions/{assembly}/{gene_set}/. Not a site gene set
 *               (no database, no gene pages, no JBrowse; the dot-folder keeps every listing and
 *               the background track rebuild away from it), and its assembly is usually not on
 *               the site, so access is decided for the ORGANISM: moop_older_version_access().
 *
 * Security:
 *   - Access checked via has_gene_set_access() (gene_set param) or has_assembly_access()
 *   - Path traversal prevented via realpath() + base-dir check
 *   - Blocked file types rejected by extension
 */

ob_start();
include_once __DIR__ . '/../tools/tool_init.php';
ob_end_clean();

// tool_init.php does not pull this in, and the filename is built below.
require_once __DIR__ . '/../lib/download_filename.php';
require_once __DIR__ . '/../lib/send_file.php';

$blocked_exts = array_flip([
    // BLAST nucleotide DB
    'ndb', 'nhr', 'nin', 'njs', 'nog', 'nos', 'not', 'nsq', 'ntf', 'nto',
    // BLAST protein DB
    'pdb', 'phr', 'pin', 'pjs', 'pog', 'pos', 'pot', 'psq', 'ptf', 'pto',
    // Internal system files
    'sqlite', 'json',
]);

$organism = trim($_GET['organism'] ?? '');
$assembly = trim($_GET['assembly'] ?? '');
$gene_set = trim($_GET['gene_set'] ?? '');
$filename = trim($_GET['filename'] ?? '');
$older    = ($_GET['older'] ?? '') === '1';

if ($organism === '' || $assembly === '' || $filename === '') {
    http_response_code(400);
    exit('Missing required parameters.');
}

// Organism, assembly and gene set are FOLDER names: plain names only. Until 2026-12-02 only
// gene_set and filename were checked, and has_assembly_access() says yes to ANY names for admins
// and institute (IP-range) visitors, so organism=..&assembly=config&filename=secrets.php served
// the site's secrets file to anyone on the institute network. moop_plain_name(): config_init.php.
if (!moop_plain_name($organism) || !moop_plain_name($assembly) || ($gene_set !== '' && !moop_plain_name($gene_set))) {
    http_response_code(400);
    exit('Invalid organism, assembly or gene set.');
}

// Reject any path separator or traversal attempt in filename
if (strpos($filename, '/') !== false || strpos($filename, '\\') !== false || strpos($filename, '..') !== false) {
    http_response_code(400);
    exit('Invalid filename.');
}

// Check extension against blocklist
$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
if (isset($blocked_exts[$ext])) {
    http_response_code(403);
    exit('This file type is not available for download.');
}

// Verify access: organism-level for an older version, gene_set-level when gene_set is provided,
// assembly-level otherwise
if ($older) {
    if ($gene_set === '' || !moop_older_version_access($organism)) {
        http_response_code($gene_set === '' ? 400 : 403);
        exit($gene_set === '' ? 'Missing gene set.' : 'Access denied.');
    }
} elseif ($gene_set !== '') {
    if (!has_gene_set_access($organism, $assembly, $gene_set)) {
        http_response_code(403);
        exit('Access denied.');
    }
} else {
    if (!has_assembly_access($organism, $assembly)) {
        http_response_code(403);
        exit('Access denied.');
    }
}

// Build and validate filesystem path (prevents path traversal)
$organism_data = $config->getPath('organism_data');
$subdir = $older ? "$organism/.older_versions/$assembly/$gene_set"
        : ($gene_set !== '' ? "$organism/$assembly/$gene_set" : "$organism/$assembly");
$base_dir = realpath("$organism_data/$subdir");

if ($base_dir === false || !is_dir($base_dir)) {
    http_response_code(404);
    exit('Assembly directory not found.');
}
// And the folder itself must be inside the organism data tree (a symlink must not lead out).
$real_data = realpath($organism_data);
if ($real_data === false || strpos($base_dir, $real_data . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(400);
    exit('Invalid path.');
}

$file_path = realpath("$base_dir/$filename");

if ($file_path === false) {
    http_response_code(404);
    exit('File not found.');
}

// Ensure resolved path is within the assembly directory
if (strpos($file_path, $base_dir . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(400);
    exit('Invalid file path.');
}

if (!is_file($file_path)) {
    http_response_code(404);
    exit('File not found.');
}

// Map common bioinformatics extensions to MIME types
$mime_map = [
    'fa'    => 'text/plain',
    'fasta' => 'text/plain',
    'faa'   => 'text/plain',
    'fna'   => 'text/plain',
    'ffn'   => 'text/plain',
    'gff'   => 'text/plain',
    'gff3'  => 'text/plain',
    'gtf'   => 'text/plain',
    'bed'   => 'text/plain',
    'vcf'   => 'text/plain',
    'tsv'   => 'text/tab-separated-values',
    'csv'   => 'text/csv',
    'txt'   => 'text/plain',
    'fai'   => 'text/plain',
    'gz'    => 'application/gzip',
    'zip'   => 'application/zip',
    'bz2'   => 'application/x-bzip2',
];
$mime = $mime_map[$ext] ?? (mime_content_type($file_path) ?: 'application/octet-stream');

// Stream the file
$basename = basename($file_path);

// Name the file for where it CAME FROM, not just what it is. Sent as its own basename,
// three organisms' gene models all downloaded as "genes.gff", "genes (1).gff",
// "genes (2).gff" -- which is exactly the collision lib/download_filename.php exists to
// prevent. The organism, assembly and gene set are already in the request.
//
// The original stem is kept as the {what}, so a file the user recognises by name stays
// recognisable; scope and date are appended around it.
// A compressed file keeps its inner extension: "x.nt.gz" -> "x_..._date.nt.gz", not
// "x.nt_..._date.gz", which hid what the file holds (2026-12-17). The inner part must contain
// a letter, so "genome_v3.1.gz" stays "genome_v3.1" + "gz".
$dl_stem = pathinfo($basename, PATHINFO_FILENAME);
$dl_ext  = pathinfo($basename, PATHINFO_EXTENSION) ?: 'txt';
$dl_inner = pathinfo($dl_stem, PATHINFO_EXTENSION);
if (in_array(strtolower($dl_ext), ['gz', 'bz2', 'xz', 'zip'], true)
        && preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9_]{1,8}$/', $dl_inner)) {
    $dl_stem = pathinfo($dl_stem, PATHINFO_FILENAME);
    $dl_ext  = "$dl_inner.$dl_ext";
}
$download_name = moop_download_filename($dl_stem, array_filter([$organism, $assembly, $gene_set]), $dl_ext);

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . str_replace('"', '\\"', $download_name) . '"');
header('Cache-Control: no-store');
header('Pragma: no-cache');

// Access is decided. moop_send_file() releases the session lock (2026-12-11: a slow download held
// 11 of 50 php-fpm workers through it), closes the output buffers, then hands the file to nginx
// when it is proven able (X-Accel-Redirect, 2026-12-16), else streams it here. lib/send_file.php.
moop_send_file($file_path);
