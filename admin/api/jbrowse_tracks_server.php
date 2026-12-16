<?php
/**
 * JBrowse Admin API: Tracks Server Configuration
 *
 * Actions:
 *   get_config  - return current tracks server config + JWT public key
 *   save_config - persist settings to config_editable.json
 *   save_session_track_urls - switch jbrowse2.session_track_urls (track files checked against the
 *                 visitor's login instead of a token in the address; lib/jbrowse/track_allow.php)
 *   test_jwt    - verify JWT key pair works
 */

// admin_init.php rather than admin_access_check.php: it performs the same admin-role
// check AND verifies the CSRF token on POST. Using the bare access check left this
// endpoint authenticated but forgeable.
require_once __DIR__ . '/../admin_init.php';
require_once __DIR__ . '/../../lib/jbrowse/track_token.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$action = $_POST['action'] ?? '';
$config  = ConfigManager::getInstance();

switch ($action) {

    // ------------------------------------------------------------------ //
    case 'get_config':
        $tracks_server = $config->get('tracks_server', []);
        $pub_key_path  = moop_jwt_key_paths()['public'];
        $pub_key       = file_exists($pub_key_path) ? trim(file_get_contents($pub_key_path)) : null;

        echo json_encode([
            'success'      => true,
            'tracks_server' => [
                'enabled'       => !empty($tracks_server['enabled']),
                'url'           => $tracks_server['url'] ?? '',
                'validate_jwt'  => $tracks_server['validate_jwt'] ?? true,
            ],
            'session_track_urls' => $config->getBoolean('jbrowse2.session_track_urls', false),
            // Remote files go token-free only when nginx's tracks-auth location is set too.
            'session_auth_path'  => (string) ($tracks_server['session_auth_path'] ?? ''),
            'jwt_public_key' => $pub_key,
            'jwt_key_exists' => $pub_key !== null,
        ]);
        break;

    // ------------------------------------------------------------------ //
    case 'save_config':
        $enabled = filter_var($_POST['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $url     = trim($_POST['url'] ?? '');

        // Validate URL if enabling
        if ($enabled && $url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
            echo json_encode(['success' => false, 'error' => 'Invalid server URL']);
            exit;
        }

        // Load current config_editable.json
        $config_dir  = $config->getPath('root_path') . '/' . $config->getString('site') . '/config';
        $config_file = $config_dir . '/config_editable.json';

        if (!file_exists($config_file)) {
            echo json_encode(['success' => false, 'error' => 'config_editable.json not found']);
            exit;
        }

        $editable = loadJsonFile($config_file, []);

        // Merge, don't replace: this form edits only these fields. Replacing the whole setting
        // silently dropped the rest -- e.g. proxy_path, without which outside visitors lose every
        // remote track (docs/security/TRACK_FILE_ACCESS.md).
        $editable['tracks_server'] = array_merge((array)($editable['tracks_server'] ?? []), [
            'enabled'      => $enabled,
            'url'          => $url,
            'validate_jwt' => true,
            'sync_method'  => 'manual',
        ]);

        // Also keep trusted_tracks_servers in sync with the configured URL
        if ($enabled && $url !== '') {
            $existing_trusted = $editable['jbrowse2']['trusted_tracks_servers'] ?? [];
            if (!in_array(rtrim($url, '/'), array_map(fn($s) => rtrim($s, '/'), $existing_trusted))) {
                $editable['jbrowse2']['trusted_tracks_servers'][] = rtrim($url, '/');
            }
        }

        if (file_put_contents($config_file, json_encode($editable, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            echo json_encode(['success' => false, 'error' => 'Failed to write config file']);
            exit;
        }

        echo json_encode(['success' => true, 'message' => 'Tracks server configuration saved.']);
        break;

    // ------------------------------------------------------------------ //
    case 'save_session_track_urls':
        $on = filter_var($_POST['on'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $config_file = $config->getPath('root_path') . '/' . $config->getString('site') . '/config/config_editable.json';
        if (!file_exists($config_file)) {
            echo json_encode(['success' => false, 'error' => 'config_editable.json not found']);
            exit;
        }
        $editable = loadJsonFile($config_file, []);
        $jb = (array) ($editable['jbrowse2'] ?? []);
        // Store only a value that differs from the shipped default (false).
        if ($on) { $jb['session_track_urls'] = true; } else { unset($jb['session_track_urls']); }
        if ($jb) { $editable['jbrowse2'] = $jb; } else { unset($editable['jbrowse2']); }
        if (file_put_contents($config_file, json_encode($editable, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            echo json_encode(['success' => false, 'error' => 'Failed to write config file']);
            exit;
        }
        echo json_encode(['success' => true, 'message' => $on
            ? 'Track files are now checked against each visitor\'s login. Pages opened before this keep working.'
            : 'Track files are now sent with a token in their address.']);
        break;

    // ------------------------------------------------------------------ //
    case 'test_jwt':
        $organism = 'TestOrganism';
        $assembly = 'TestAssembly';

        try {
            $token    = generateTrackToken($organism, $assembly);
            $verified = verifyTrackToken($token);

            if (!$verified) {
                echo json_encode(['success' => false, 'error' => 'Token generated but verification failed']);
                exit;
            }

            echo json_encode([
                'success'     => true,
                'message'     => 'JWT key pair works correctly',
                'token_scope' => "{$verified->organism}/{$verified->assembly}",
                'expires_in'  => ($verified->exp - time()) . ' seconds',
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        break;

    // ------------------------------------------------------------------ //
    default:
        echo json_encode(['success' => false, 'error' => 'Unknown action: ' . htmlspecialchars($action)]);
}
?>
