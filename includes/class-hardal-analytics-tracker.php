<?php
/**
 * Renders the public Hardal tracker tag.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the single tracker script tag.
 *
 * The tag depends only on saved settings. Consent is intentionally absent so
 * a full-page cache cannot store one visitor's choice.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Tracker {

	/**
	 * Script handle passed to wp_enqueue_script.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const HANDLE = 'hardal-analytics-tracker';

	/**
	 * Request flags that must not receive the tracker.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const BLOCKED_FLAGS = array(
		'is_admin',
		'is_customize_preview',
		'is_preview',
		'is_feed',
		'doing_ajax',
		'doing_cron',
		'rest_request',
		'xmlrpc_request',
		'is_login',
	);

	/**
	 * Whether this request may print the tracker.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $context Flags from current_request_context().
	 * @return bool
	 */
	public static function should_inject( array $context ) {
		foreach ( self::BLOCKED_FLAGS as $flag ) {
			if ( ! empty( $context[ $flag ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Snapshot of the current request.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,bool>
	 */
	public static function current_request_context() {
		global $pagenow;

		$page = isset( $pagenow ) ? (string) $pagenow : '';

		return array(
			'is_admin'             => function_exists( 'is_admin' ) && is_admin(),
			'is_customize_preview' => function_exists( 'is_customize_preview' ) && is_customize_preview(),
			'is_preview'           => function_exists( 'is_preview' ) && is_preview(),
			'is_feed'              => function_exists( 'is_feed' ) && is_feed(),
			'doing_ajax'           => function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
			'doing_cron'           => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			'rest_request'         => defined( 'REST_REQUEST' ) && REST_REQUEST,
			'xmlrpc_request'       => defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST,
			'is_login'             => ( 'wp-login.php' === $page ),
		);
	}

	/**
	 * One tracker tag, or an empty string when settings are unusable.
	 *
	 * Attributes are always explicit. Omitting `data-auto-track` or `data-spa`
	 * would leave the tracker default of true, so an off switch must print "false".
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Stored settings.
	 * @return string
	 */
	public static function script_tag( array $settings ) {
		$config = Hardal_Analytics_Validator::resolve( $settings );
		if ( null === $config ) {
			return '';
		}

		$src = esc_url( $config['tracking_domain'] . '/tracker.js' );
		if ( '' === $src ) {
			return '';
		}

		return sprintf(
			// Printed from script_loader_tag after wp_enqueue_script(). The markup has to match the Hardal snippet exactly, including async and the data attributes.
			'<script async src="%1$s" data-tenant-id="%2$s" data-source-id="%3$s" data-auto-track="%4$s" data-spa="%5$s"></script>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
			$src,
			esc_attr( $config['tenant_id'] ),
			esc_attr( $config['source_id'] ),
			esc_attr( $config['auto_track'] ? 'true' : 'false' ),
			esc_attr( $config['spa'] ? 'true' : 'false' )
		);
	}
}
