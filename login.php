<?php
/**
 * MOOP Login Page
 * 
 * Handles user authentication.
 * Processes form submissions before rendering page.
 */

require_once __DIR__ . '/includes/session_init.php';
moop_session_start();

include_once __DIR__ . '/includes/config_init.php';
include_once __DIR__ . '/includes/access_control.php';
include_once __DIR__ . '/includes/layout.php';
include_once __DIR__ . '/lib/functions_login_protection.php';

$config = ConfigManager::getInstance();
$usersFile = $config->getPath('users_file');
$users = loadJsonFile($usersFile, []);
if (!$users) {
    // Fails closed either way, but without this every login just says "invalid
    // credentials" with nothing to explain why the user list never loaded.
    error_log("login: user list is empty — users.json missing, unreadable, or corrupt: $usersFile");
}
$siteTitle = $config->getString('siteTitle');

$error = "";

// Show a message when the admin session expired due to inactivity
if (!empty($_GET['timeout'])) {
    $error = "Your session expired after 8 hours of inactivity. Please log in again.";
}

// Read and validate optional return URL (used by auth_gateway.php after session expiry)
$raw_return = $_GET['return'] ?? $_POST['return_url'] ?? '';
$return_url = '';
if ($raw_return !== '') {
    $parsed = parse_url($raw_return);
    $same_host = isset($parsed['host']) && $parsed['host'] === $_SERVER['HTTP_HOST']
                 && in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true);
    // A path on this site -- but not "//host" or "/\host", which browsers read as ANOTHER site
    // (an open redirect after login until 2026-12-02), and no backslashes or control characters.
    $relative  = !isset($parsed['host']) && str_starts_with($raw_return, '/')
                 && !in_array($raw_return[1] ?? '', ['/', '\\'], true)
                 && strpos($raw_return, '\\') === false && !preg_match('/[\x00-\x1f\x7f]/', $raw_return);
    if ($same_host || $relative) {
        $return_url = $raw_return;
    }
}

// Process login form submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_protect();

    $username   = $_POST["username"] ?? '';
    $password   = $_POST["password"] ?? '';
    $visitor_ip = $_SERVER['REMOTE_ADDR'] ?? '';

    // Check for lockout / rate-limiting before touching the password
    $lockout = check_login_lockout($username, $visitor_ip);
    if ($lockout['locked']) {
        $error = $lockout['message'];
    } elseif (moop_login_password_ok($users, (string) $username, (string) $password)) {
        // Successful login: clear failure counters and regenerate session
        reset_login_failures($username, $visitor_ip);
        session_regenerate_id(true);
        // When and how often each account logs in (Manage Users shows it). Never blocks the login.
        require_once __DIR__ . '/lib/user_activity.php';
        moop_user_activity_login($username);
        // Store login info in session
        $_SESSION["logged_in"] = true;
        $_SESSION["username"] = $username;
        $_SESSION["access"]   = $users[$username]["access"];
        $_SESSION["role"]     = $users[$username]["role"] ?? null;
        // Set access level based on role
        if (isset($users[$username]["role"]) && $users[$username]["role"] === 'admin') {
            $_SESSION["access_level"] = 'ADMIN';
        } else {
            $_SESSION["access_level"] = 'COLLABORATOR';
        }

        header("Location: " . ($return_url ?: "index.php"));
        exit;
    } else {
        record_login_failure($username, $visitor_ip);
        $error = "Invalid username or password.";
    }
}

// Render page using layout system
echo render_display_page(
    __DIR__ . '/tools/pages/login.php',
    [
        'siteTitle'  => $siteTitle,
        'error'      => $error,
        'return_url' => $return_url,
    ],
    'Login - ' . $siteTitle
);
?>
