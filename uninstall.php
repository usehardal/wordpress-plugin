<?php
/**
 * Uninstall Hardal Analytics.
 *
 * Deletes saved settings. The tracker tag disappears on deactivation because
 * its hooks are no longer registered; options are removed only here.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-hardal-analytics-settings.php';
require_once __DIR__ . '/includes/class-hardal-analytics-uninstaller.php';

Hardal_Analytics_Uninstaller::uninstall();
