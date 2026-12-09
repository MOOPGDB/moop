<?php
/**
 * JBrowse Admin API: Register/Test Google Sheet
 * 
 * Validates and saves Google Sheet configuration for track syncing.
 */

// admin_init.php rather than admin_access_check.php: it performs the same admin-role
// check AND verifies the CSRF token on POST. Using the bare access check left this
// endpoint authenticated but forgeable.
require_once __DIR__ . '/../admin_init.php';
require_once __DIR__ . '/../../lib/functions_data.php';
require_once __DIR__ . '/../../lib/jbrowse/GoogleSheetsParser.php';

header('Content-Type: application/json');

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$action = $_POST['action'] ?? 'test';
$organism = $_POST['organism'] ?? '';
$assembly = $_POST['assembly'] ?? '';
$sheetUrl = $_POST['sheetUrl'] ?? '';
$gid = $_POST['gid'] ?? '0';

// Validate inputs
if (empty($organism) || empty($assembly) || empty($sheetUrl)) {
    echo json_encode(['success' => false, 'error' => 'Missing required fields']);
    exit;
}

// A sheet only adds tracks to an assembly JBrowse already knows. Without this the sheet
// registers and syncs "successfully" against nothing, and the browser has no assembly to
// open them in.
if (!isJBrowseAssemblyRegistered($organism, $assembly)) {
    echo json_encode([
        'success' => false,
        'error'   => "$organism / $assembly is not registered in JBrowse. "
                   . 'Register the assembly first (Register Assemblies in JBrowse), then add its sheet.',
    ]);
    exit;
}

// Extract sheet ID from URL or use as-is
$sheetId = $sheetUrl;
if (preg_match('/\/d\/([a-zA-Z0-9-_]+)/', $sheetUrl, $matches)) {
    $sheetId = $matches[1];
}

// Extract GID from URL if present
if (preg_match('/[#&]gid=(\d+)/', $sheetUrl, $matches)) {
    $gid = $matches[1];
}

try {
    $parser = new GoogleSheetsParser();
    
    // Download and parse sheet
    $content = $parser->download($sheetId, $gid);
    $lines = explode("\n", $content);
    
    if (empty($lines)) {
        throw new RuntimeException('Sheet is empty');
    }
    $dup = GoogleSheetsParser::duplicateColumnsError($content);
    if ($dup !== '') throw new RuntimeException($dup);
    
    // Parse header
    $header = str_getcsv(trim($lines[0]), "\t");
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // Remove BOM
    $header = array_map([GoogleSheetsParser::class, 'normalizeColumnName'], $header);
    
    // Check required columns
    $requiredColumns = ['track_id', 'name', 'track_path'];
    $missingColumns = [];
    foreach ($requiredColumns as $col) {
        if (!in_array($col, $header)) {
            $missingColumns[] = $col;
        }
    }
    
    if (!empty($missingColumns)) {
        echo json_encode([
            'success' => false,
            'error' => 'Missing required columns: ' . implode(', ', $missingColumns),
            'foundColumns' => $header
        ]);
        exit;
    }
    
    // Count tracks (non-empty, non-comment rows)
    $trackCount = 0;
    for ($i = 1; $i < count($lines); $i++) {
        $line = trim($lines[$i]);
        if (!empty($line) && !preg_match('/^#/', $line)) {
            $trackCount++;
        }
    }
    
    // If just testing, return validation results
    if ($action === 'test') {
        echo json_encode([
            'success' => true,
            'columns' => $requiredColumns,
            'trackCount' => $trackCount,
            'message' => 'Sheet validated successfully'
        ]);
        exit;
    }
    
    // Register: Save sheet configuration
    if ($action === 'register') {
        $config          = ConfigManager::getInstance();
        $sheetConfigPath = jbrowseSheetConfigPath($organism, $assembly);
        $site            = $config->getString('site', 'moop');

        // Ensure directory exists
        $dir = dirname($sheetConfigPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            echo json_encode([
                'success' => false,
                'error'   => "Cannot create directory $dir — check that the web server has write access to metadata/jbrowse2-configs/. "
                           . "Visit " . moop_url_base() . "/admin/manage_filesystem_permissions.php to diagnose and fix permissions.",
            ]);
            exit;
        }

        if (!is_writable($dir)) {
            echo json_encode([
                'success' => false,
                'error'   => "Directory $dir is not writable by the web server. "
                           . "Visit " . moop_url_base() . "/admin/manage_filesystem_permissions.php to diagnose and fix permissions.",
            ]);
            exit;
        }

        // Keep LAST_SYNC when only the link changes: the tracks on disk still date from it.
        $previous = getJBrowseSheetStatus($organism, $assembly);
        $sheetCfg = [
            'SHEET_ID'        => $sheetId,
            'GID'             => $gid,
            'REGISTERED_DATE' => date('Y-m-d H:i:s'),
        ];
        if ($previous['last_sync'] !== '') {
            $sheetCfg['LAST_SYNC'] = $previous['last_sync'];
        }

        if (!writeJBrowseSheetConfig($organism, $assembly, $sheetCfg)) {
            echo json_encode([
                'success' => false,
                'error'   => "Write failed for $sheetConfigPath even though the directory appears writable — check disk space and SELinux/AppArmor. "
                           . "Visit " . moop_url_base() . "/admin/manage_filesystem_permissions.php for diagnostics.",
            ]);
            exit;
        }
        
        echo json_encode([
            'success' => true,
            'message' => "Sheet registered for $organism/$assembly with $trackCount tracks",
            'trackCount' => $trackCount,
            'sheet' => getJBrowseSheetStatus($organism, $assembly)
        ]);
        exit;
    }
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
    exit;
}
