<?php
/**
 * WP Consent API compatibility.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides when the client-side consent bridge should load.
 *
 * The PHP consent helper provided by WP Consent API is never called. Calling
 * it would bake one visitor's choice into the HTML, and a full-page cache
 * would reuse that choice.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Consent {

	/**
	 * Script handle for the consent bridge.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const HANDLE = 'hardal-analytics-consent';

	/**
	 * Filter name WP Consent API uses to detect a compatible plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_basename Plugin basename.
	 * @return string
	 */
	public static function registration_hook( $plugin_basename ) {
		return 'wp_consent_api_registered_' . ltrim( (string) $plugin_basename, '/' );
	}

	/**
	 * Whether the WP Consent API plugin is loaded.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_api_active() {
		$active = ( defined( 'WP_CONSENT_API_VERSION' ) && WP_CONSENT_API_VERSION ) || function_exists( 'wp_has_consent' );

		/**
		 * Filters whether Hardal treats the WP Consent API as active.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $active True when the WP Consent API plugin is loaded.
		 */
		return (bool) apply_filters( 'hardal_analytics_consent_api_active', $active );
	}

	/**
	 * Whether the consent bridge script should be enqueued.
	 *
	 * All three arguments must be true. When the consent API is inactive the
	 * bridge is omitted and the tracker receives no `hrd.consent()` call.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $consent_api_active WP Consent API is active.
	 * @param bool $configured         Required tracker settings are valid.
	 * @param bool $injecting          This request is allowed to print the tracker.
	 * @return bool
	 */
	public static function should_enqueue( $consent_api_active, $configured, $injecting ) {
		return (bool) $consent_api_active && (bool) $configured && (bool) $injecting;
	}
}
