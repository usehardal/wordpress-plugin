<?php
/**
 * Plugin Name:       Hardal Analytics
 * Plugin URI:        https://usehardal.com
 * Description:       Adds the Hardal tracker to public pages and honors the WP Consent API statistics category.
 * Version:           1.3.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            Hardal
 * Author URI:        https://usehardal.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hardal-analytics
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'HARDAL_ANALYTICS_VERSION' ) ) {
	define( 'HARDAL_ANALYTICS_VERSION', '1.3.0' );
}
if ( ! defined( 'HARDAL_ANALYTICS_FILE' ) ) {
	define( 'HARDAL_ANALYTICS_FILE', __FILE__ );
}
if ( ! defined( 'HARDAL_ANALYTICS_PATH' ) ) {
	define( 'HARDAL_ANALYTICS_PATH', __DIR__ . '/' );
}

require_once HARDAL_ANALYTICS_PATH . 'includes/interface-hardal-analytics-module.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-validator.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-tracker.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-consent.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-settings.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-uninstaller.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-items.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-products.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-module.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-plugin.php';

add_action( 'plugins_loaded', array( 'Hardal_Analytics_Plugin', 'boot' ) );
