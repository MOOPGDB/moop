<?php
/**
 * ALL SITES ON THIS MACHINE — controller. Content: admin/pages/all_sites.php. Logic: lib/site_fleet.php.
 * Shows only the sites where the logged-in username is also an admin.
 */
include_once __DIR__ . '/admin_init.php';
include_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/site_fleet.php';

$overview = moop_fleet_overview((string) ($_SESSION['username'] ?? ''), (string) $config->getPath('site_path'));

echo render_display_page(__DIR__ . '/pages/all_sites.php', [
    'sites'      => $overview['sites'],
    'hidden'     => $overview['hidden'],
    'host'       => moop_fleet_host_alerts(moop_read_security_report() ?? ($_SESSION['security_updates'] ?? null)),
    'host_name'  => php_uname('n'),
    'siteTitle'  => $config->getString('siteTitle'),
], 'All Sites');
