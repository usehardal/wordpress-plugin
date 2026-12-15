<?php
/**
 * Plugin bootstrap and public hooks.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires settings, the tracker tag, the consent bridge, and feature modules.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Plugin {

	/**
	 * Most recently booted instance.
	 *
	 * @since 1.0.0
	 * @var Hardal_Analytics_Plugin|null
	 */
	private static $current = null;

	/**
	 * Registered modules keyed by id.
	 *
	 * @since 1.0.0
	 * @var array<string,Hardal_Analytics_Module>
	 */
	private $modules = array();

	/**
	 * Whether register_hooks() has already run for this instance.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private $hooks_registered = false;

	/**
	 * Boot on plugins_loaded.
	 *
	 * @since 1.0.0
	 *
	 * @return Hardal_Analytics_Plugin
	 */
	public static function boot() {
		$plugin = new self();
		$plugin->register_hooks();
		return $plugin;
	}

	/**
	 * Instance created by boot(), if any.
	 *
	 * @since 1.0.0
	 *
	 * @return Hardal_Analytics_Plugin|null
	 */
	public static function current() {
		return self::$current;
	}

	/**
	 * Register WordPress hooks once.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_hooks() {
		if ( $this->hooks_registered ) {
			return;
		}
		$this->hooks_registered = true;
		self::$current          = $this;

		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( 'Hardal_Analytics_Settings', 'register' ) );
		add_action( 'admin_enqueue_scripts', array( 'Hardal_Analytics_Settings', 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_public_assets' ) );
		add_filter( 'script_loader_tag', array( $this, 'filter_tracker_script_tag' ), 10, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( HARDAL_ANALYTICS_FILE ), array( $this, 'plugin_action_links' ) );

		// The hook name is defined by WP Consent API and cannot use our prefix.
		add_filter( Hardal_Analytics_Consent::registration_hook( plugin_basename( HARDAL_ANALYTICS_FILE ) ), '__return_true' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

		$this->register_bundled_modules();
	}

	/**
	 * Add the Settings → Hardal page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_settings_page() {
		add_options_page(
			__( 'Hardal Analytics', 'hardal-analytics' ),
			__( 'Hardal', 'hardal-analytics' ),
			'manage_options',
			Hardal_Analytics_Settings::PAGE,
			array( 'Hardal_Analytics_Settings', 'render_page' )
		);
	}

	/**
	 * Settings link on the Plugins list.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int,string> $links Existing action links.
	 * @return array<int,string>
	 */
	public function plugin_action_links( $links ) {
		if ( ! is_array( $links ) ) {
			$links = array();
		}

		$url  = admin_url( 'options-general.php?page=' . Hardal_Analytics_Settings::PAGE );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'hardal-analytics' ) . '</a>';
		array_unshift( $links, $link );

		return $links;
	}

	/**
	 * Enqueue the tracker and, when appropriate, the consent bridge.
	 *
	 * Both files are the same for every visitor. The bridge reads consent
	 * after the HTML is delivered.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function enqueue_public_assets() {
		$context = Hardal_Analytics_Tracker::current_request_context();
		if ( ! Hardal_Analytics_Tracker::should_inject( $context ) ) {
			return;
		}

		$config = $this->tracking_config();
		if ( null === $config ) {
			return;
		}

		$src = $config['tracking_domain'] . '/tracker.js';
		if ( function_exists( 'esc_url_raw' ) ) {
			$src = esc_url_raw( $src );
		}
		if ( ! is_string( $src ) || '' === $src ) {
			return;
		}

		$wp_consent = Hardal_Analytics_Consent::is_api_active();
		$identify   = Hardal_Analytics_Settings::get()['identify_enabled'];
		if ( Hardal_Analytics_Consent::should_enqueue( $wp_consent, true, true, $identify ) ) {
			if ( ! $wp_consent ) {
				add_filter(
					'wp_script_attributes',
					static function ( $attributes ) {
						if ( Hardal_Analytics_Consent::HANDLE . '-js' === ( $attributes['id'] ?? '' ) ) {
							$attributes['data-hardal-consent'] = 'native';
						}
						return $attributes;
					}
				);
			}

			wp_enqueue_script(
				Hardal_Analytics_Consent::HANDLE,
				plugins_url( 'assets/js/consent-bridge.js', HARDAL_ANALYTICS_FILE ),
				array(),
				HARDAL_ANALYTICS_VERSION,
				false
			);
		}

		wp_register_script(
			Hardal_Analytics_Tracker::HANDLE,
			$src,
			array(),
			HARDAL_ANALYTICS_VERSION,
			false
		);

		if ( function_exists( 'wp_script_add_data' ) ) {
			wp_script_add_data( Hardal_Analytics_Tracker::HANDLE, 'strategy', 'async' );
		}

		wp_enqueue_script( Hardal_Analytics_Tracker::HANDLE );
	}

	/**
	 * Replace WordPress's generated tracker tag with the Beacon Setup tag.
	 *
	 * WordPress would otherwise add an id and a version query argument. The
	 * printed tag stays a single async script with the Hardal data attributes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tag    Generated tag.
	 * @param string $handle Script handle.
	 * @param string $src    Script URL.
	 * @return string
	 */
	public function filter_tracker_script_tag( $tag, $handle, $src ) {
		if ( ! is_string( $tag ) || ! is_string( $handle ) || ! is_string( $src ) ) {
			return is_string( $tag ) ? $tag : '';
		}

		if ( Hardal_Analytics_Tracker::HANDLE !== $handle ) {
			return $tag;
		}

		$html = Hardal_Analytics_Tracker::script_tag( Hardal_Analytics_Settings::get() );
		if ( '' === $html ) {
			return '';
		}

		// Let the head bridge set the saved decision before automatic events.
		if ( Hardal_Analytics_Consent::is_api_active() ) {
			$html = str_replace( ' src=', ' data-hardal-src=', $html );
		}
		return $html . "\n";
	}

	/**
	 * Normalized tracker settings, or null when the tag must not print.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,mixed>|null
	 */
	public function tracking_config() {
		return Hardal_Analytics_Validator::resolve( Hardal_Analytics_Settings::get() );
	}

	/**
	 * Script handle modules can depend on.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function tracker_handle() {
		return Hardal_Analytics_Tracker::HANDLE;
	}

	/**
	 * Register a feature module.
	 *
	 * @since 1.0.0
	 *
	 * @param Hardal_Analytics_Module $module Module instance.
	 * @return void
	 */
	public function register_module( Hardal_Analytics_Module $module ) {
		$this->modules[ $module->id() ] = $module;
		$module->register_hooks( $this );
	}

	/**
	 * Registered modules keyed by id.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,Hardal_Analytics_Module>
	 */
	public function modules() {
		return $this->modules;
	}

	/**
	 * One registered module, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Module id.
	 * @return Hardal_Analytics_Module|null
	 */
	public function module( $id ) {
		if ( isset( $this->modules[ $id ] ) ) {
			return $this->modules[ $id ];
		}
		return null;
	}

	/**
	 * Give bundled and third-party modules a place to register.
	 *
	 * DEV-5083 should add the WooCommerce module from this method, or from the
	 * action below, without editing the tracker or settings classes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function register_bundled_modules() {
		/**
		 * Fires when feature modules may register.
		 *
		 * @since 1.0.0
		 *
		 * @param Hardal_Analytics_Plugin $plugin Core plugin instance.
		 */
		do_action( 'hardal_analytics_register_modules', $this );
	}
}
