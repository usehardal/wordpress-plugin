<?php
/**
 * Hook wiring, script printing, and the module extension point.
 *
 * @package Hardal_Analytics
 */

/**
 * Test module used to prove the DEV-5083 extension point.
 */
class Hardal_Analytics_Test_Module implements Hardal_Analytics_Module {

	/**
	 * Whether register_hooks ran.
	 *
	 * @var bool
	 */
	public $hooked = false;

	/**
	 * @return string
	 */
	public function id() {
		return 'test';
	}

	/**
	 * @param Hardal_Analytics_Plugin $plugin Plugin.
	 * @return void
	 */
	public function register_hooks( Hardal_Analytics_Plugin $plugin ) {
		$this->hooked = true;
		if ( 'hardal-analytics-tracker' !== $plugin->tracker_handle() ) {
			throw new Hardal_Test_Assertion( 'unexpected tracker handle' );
		}
	}
}

/**
 * @return void
 */
function hardal_test_store_valid_settings() {
	hardal_test_set_option(
		array(
			'tracking_domain' => 'https://analytics.example.com',
			'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
			'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
			'auto_track'      => true,
			'spa'             => false,
		)
	);
}

hardal_test(
	'a configured public request prints one tracker and no consent bridge',
	static function () {
		hardal_test_store_valid_settings();
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();

		$handles = array();
		foreach ( $GLOBALS['hardal_test']['enqueued_scripts'] as $script ) {
			$handles[] = $script['handle'];
		}
		hardal_assert_same( array( 'hardal-analytics-tracker' ), $handles );

		$registered = $GLOBALS['hardal_test']['registered_scripts']['hardal-analytics-tracker'];
		hardal_assert_same( 'https://analytics.example.com/tracker.js', $registered['src'] );
		hardal_assert_same( '1.3.0', $registered['ver'] );
		hardal_assert_false( $registered['in_footer'] );
		hardal_assert_same( 'async', $GLOBALS['hardal_test']['script_data'][0]['value'] );

		$tag = $plugin->filter_tracker_script_tag(
			'<script src="https://analytics.example.com/tracker.js?ver=6.7" id="hardal-analytics-tracker-js"></script>',
			'hardal-analytics-tracker',
			'https://analytics.example.com/tracker.js?ver=6.7'
		);
		hardal_assert_same(
			'<script async src="https://analytics.example.com/tracker.js" data-tenant-id="550e8400-e29b-41d4-a716-446655440000" data-source-id="661f9511-f3ac-4d4c-995b-cbfbcb724111" data-auto-track="true" data-spa="false"></script>' . "\n",
			$tag
		);
		hardal_assert_same( 1, substr_count( $tag, '<script' ) );

		$other = $plugin->filter_tracker_script_tag( '<script src="https://example.com/a.js"></script>', 'other', 'https://example.com/a.js' );
		hardal_assert_contains( 'example.com/a.js', $other );
	}
);

hardal_test(
	'missing config and non-public requests enqueue nothing',
	static function () {
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['enqueued_scripts'] );
		hardal_assert_same(
			'',
			$plugin->filter_tracker_script_tag( '<script src="x"></script>', 'hardal-analytics-tracker', 'x' )
		);

		$blocked = array( 'is_admin', 'is_customize_preview', 'is_preview', 'is_feed', 'doing_ajax', 'doing_cron' );
		foreach ( $blocked as $flag ) {
			hardal_test_reset();
			hardal_test_store_valid_settings();
			$GLOBALS['hardal_test']['wp'][ $flag ] = true;
			$plugin = new Hardal_Analytics_Plugin();
			$plugin->enqueue_public_assets();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['enqueued_scripts'], $flag );
		}

		hardal_test_reset();
		hardal_test_store_valid_settings();
		$GLOBALS['pagenow'] = 'wp-login.php';
		$plugin             = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['enqueued_scripts'] );
	}
);

hardal_test(
	'consent bridge is added in the head only when the consent API is active',
	static function () {
		hardal_test_store_valid_settings();
		$GLOBALS['hardal_test']['filter_overrides']['hardal_analytics_consent_api_active'] = true;

		$plugin = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();

		$handles = array();
		foreach ( $GLOBALS['hardal_test']['enqueued_scripts'] as $script ) {
			$handles[] = $script['handle'];
			if ( 'hardal-analytics-consent' === $script['handle'] ) {
				hardal_assert_contains( 'assets/js/consent-bridge.js', $script['src'] );
				hardal_assert_false( $script['in_footer'] );
				hardal_assert_same( '1.3.0', $script['ver'] );
			}
		}
		hardal_assert_same(
			array( 'hardal-analytics-consent', 'hardal-analytics-tracker' ),
			$handles
		);

		$tag = $plugin->filter_tracker_script_tag( 'generated', 'hardal-analytics-tracker', 'https://analytics.example.com/tracker.js' );
		hardal_assert_contains( 'data-hardal-src="https://analytics.example.com/tracker.js"', $tag );
		hardal_assert_not_contains( ' src=', $tag );
		hardal_assert_not_contains( 'granted', $tag );
		hardal_assert_not_contains( 'consent-bridge', $tag );
	}
);

hardal_test(
	'the consent bridge is not enqueued for a blocked request even if the API is active',
	static function () {
		hardal_test_store_valid_settings();
		$GLOBALS['hardal_test']['filter_overrides']['hardal_analytics_consent_api_active'] = true;
		$GLOBALS['hardal_test']['wp']['is_customize_preview'] = true;
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['enqueued_scripts'] );
	}
);

hardal_test(
	'plugins list includes a Settings link and the page requires manage_options',
	static function () {
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->register_hooks();
		$plugin->register_settings_page();

		hardal_assert_same( 'manage_options', $GLOBALS['hardal_test']['pages'][0]['capability'] );
		hardal_assert_same( 'Hardal', $GLOBALS['hardal_test']['pages'][0]['menu_title'] );
		hardal_assert_same( 'hardal-analytics', $GLOBALS['hardal_test']['pages'][0]['menu_slug'] );

		$links = $plugin->plugin_action_links( array( '<a href="https://example.com/deactivate">Deactivate</a>' ) );
		hardal_assert_contains( 'Settings', $links[0] );
		hardal_assert_contains( 'options-general.php?page=hardal-analytics', $links[0] );
		hardal_assert_contains( 'Deactivate', $links[1] );

		$hooks = array();
		foreach ( $GLOBALS['hardal_test']['filters'] as $filter ) {
			$hooks[] = $filter['hook'];
		}
		hardal_assert_contains( 'wp_consent_api_registered_hardal-analytics/hardal-analytics.php', implode( ' ', $hooks ) );
		hardal_assert_contains( 'plugin_action_links_hardal-analytics/hardal-analytics.php', implode( ' ', $hooks ) );
	}
);

hardal_test(
	'modules register without changing the tracker tag',
	static function () {
		$plugin = new Hardal_Analytics_Plugin();
		$module = new Hardal_Analytics_Test_Module();
		add_action(
			'hardal_analytics_register_modules',
			static function ( $registered ) use ( $module ) {
				$registered->register_module( $module );
			}
		);
		$plugin->register_hooks();

		hardal_assert_true( $module->hooked );
		hardal_assert_same( $module, $plugin->module( 'test' ) );
		hardal_assert_same( array( 'test' => $module ), $plugin->modules() );
		hardal_assert_same( null, $plugin->tracking_config() );

		$plugin->register_hooks();
		hardal_assert_same( 1, count( $plugin->modules() ) );
	}
);

hardal_test(
	'public PHP never localizes consent or reads the current user',
	static function () {
		$files = glob( HARDAL_ANALYTICS_PATH . 'includes/*.php' );
		$files[] = HARDAL_ANALYTICS_PATH . 'hardal-analytics.php';
		foreach ( $files as $file ) {
			$source = file_get_contents( $file );
			hardal_assert_not_contains( 'wp_localize_script', $source );
			hardal_assert_not_contains( 'wp_add_inline_script', $source );
			hardal_assert_not_contains( 'is_user_logged_in', $source );
			hardal_assert_not_contains( 'wp_get_current_user', $source );
			hardal_assert_not_contains( 'wp_has_consent(', $source );
		}
		$main = file_get_contents( HARDAL_ANALYTICS_PATH . 'hardal-analytics.php' );
		hardal_assert_not_contains( 'register_deactivation_hook', $main );
		hardal_assert_contains( "define( 'HARDAL_ANALYTICS_VERSION', '1.3.0' )", $main );
		hardal_assert_contains( 'Version:           1.3.0', $main );
		hardal_assert_contains( 'Requires at least: 6.7', $main );
		hardal_assert_contains( 'Requires PHP:      7.4', $main );
		hardal_assert_contains( 'GPL-2.0-or-later', $main );
		hardal_assert_contains( 'Text Domain:       hardal-analytics', $main );
	}
);
