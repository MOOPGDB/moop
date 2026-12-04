<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
// For scripts/install_jbrowse_cli.sh: print, as JSON, what the picture service needs to know
// about THIS site -- its queue directory, the data it may read, and the secrets it must never see.
// Run from a site checkout:  php scripts/jbimg_site_info.php

chdir(dirname(__DIR__));
require_once 'includes/config_init.php';
require_once 'lib/jbimg.php';

$config = ConfigManager::getInstance();
$deny = array_values(array_unique(array_filter([
    dirname((string)$config->getPath('users_file')),     // users.json (bcrypt hashes)
    dirname(__DIR__) . '/certs',                          // JWT signing key
    dirname(__DIR__) . '/config',                         // secrets.php
    (string)$config->getPath('site_data_path'),           // site-data backup (has both)
], fn($p) => $p !== '' && $p !== '.' && $p !== '/')));

echo json_encode([
    'site'  => basename(dirname(__DIR__)),
    'queue' => moop_jbimg_queue_dir(),
    'roots' => [(string)$config->getPath('organism_data')],
    'deny'  => $deny,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
