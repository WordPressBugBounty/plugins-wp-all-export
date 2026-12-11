<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove disposable telemetry state while preserving other installed bundles.
require_once __DIR__ . '/vendor/autoload.php';
\Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\Client::uninstall('wpae', __DIR__ . '/wp-all-export.php');
