<?php
/**
 * Extension point for optional Hardal feature modules.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A feature module that attaches itself to the core plugin.
 *
 * WooCommerce events (DEV-5083) should implement this interface and register
 * from the `hardal_analytics_register_modules` action. Modules must not change
 * the public tracker tag or write consent into HTML.
 *
 * @since 1.0.0
 */
interface Hardal_Analytics_Module {

	/**
	 * Stable module identifier, for example "woocommerce".
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Attach module hooks.
	 *
	 * @since 1.0.0
	 *
	 * @param Hardal_Analytics_Plugin $plugin Core plugin instance.
	 * @return void
	 */
	public function register_hooks( Hardal_Analytics_Plugin $plugin );
}
