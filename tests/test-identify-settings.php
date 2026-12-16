<?php
/**
 * Customer identification settings and access.
 *
 * @package Hardal_Analytics
 */

hardal_test(
	'identify requires a fresh opt-in even with a legacy saved true',
	static function () {
		hardal_assert_false( Hardal_Analytics_Settings::get()['identify_enabled'] );
		hardal_test_set_option( array( 'identify_enabled' => true ) );
		hardal_assert_false( Hardal_Analytics_Settings::get()['identify_enabled'] );

		ob_start();
		Hardal_Analytics_Settings::field_identify_enabled();
		$field = ob_get_clean();
		hardal_assert_contains( '[identify_opt_in]', $field );

		$input  = hardal_test_submission();
		$legacy = $input;
		unset( $legacy['identify_opt_in'] );
		$legacy['identify_enabled'] = '1';
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $legacy ) );
		hardal_assert_false( Hardal_Analytics_Settings::get()['identify_enabled'] );

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $clean ) );
		hardal_assert_true( Hardal_Analytics_Settings::get()['identify_enabled'] );
		unset( $input['identify_opt_in'] );
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $input ) );
		hardal_assert_false( Hardal_Analytics_Settings::get()['identify_enabled'] );
	}
);

hardal_test(
	'invalid destinations still allow disabling identify',
	static function () {
		$input = hardal_test_submission();
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $input ) );
		$input['source_id'] = 'invalid';
		hardal_assert_true( Hardal_Analytics_Settings::sanitize( $input )['identify_enabled'] );
		unset( $input['identify_opt_in'] );
		hardal_assert_false( Hardal_Analytics_Settings::sanitize( $input )['identify_enabled'] );
	}
);

hardal_test(
	'a legacy default-on setting cannot expose customer traits on login',
	static function () {
		$settings                     = hardal_test_ready_woo_settings();
		$settings['identify_enabled'] = true;
		hardal_test_set_option( $settings );
		$GLOBALS['hardal_test']['customer'] = 42;
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->on_logged_in_cookie( '', 0, 0, 42, 'logged_in', wp_get_session_token() );
		$module->on_login( '', (object) array( 'ID' => 42 ) );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
	}
);

hardal_test(
	'an explicit programmatic disable wins over the stored opt-in marker',
	static function () {
		$settings = Hardal_Analytics_Settings::sanitize( hardal_test_submission() );
		hardal_assert_true( $settings['identify_opt_in'] );
		hardal_test_set_option( $settings );
		$settings['identify_enabled'] = false;
		$clean                        = Hardal_Analytics_Settings::sanitize( $settings );
		hardal_assert_false( $clean['identify_enabled'] );
		hardal_assert_false( $clean['identify_opt_in'] );
	}
);

hardal_test(
	'an explicit opt-in renders identity once after login without commerce',
	static function () {
		$input = hardal_test_submission();
		unset( $input['woocommerce_enabled'] );
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $input ) );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$GLOBALS['hardal_test']['customer'] = 42;
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
		$module->on_logged_in_cookie( '', 0, 0, 42, 'logged_in', wp_get_session_token() );
		$module->on_login( '', (object) array( 'ID' => 42 ) );
		hardal_assert_same( '42', hardal_test_page( $module )['identify']['userId'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
	}
);

hardal_test(
	'identify opt-in loads the consent bridge before the tracker even without WP Consent API',
	static function () {
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( hardal_test_submission() ) );
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->enqueue_public_assets();
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => Hardal_Analytics_Consent::HANDLE . '-js' ) );
		hardal_assert_same( 'native', $attrs['data-hardal-consent'] );
		$tag = $plugin->filter_tracker_script_tag( 'generated', Hardal_Analytics_Tracker::HANDLE, 'https://analytics.example.com/tracker.js' );
		hardal_assert_contains( ' src=', $tag );
		hardal_assert_not_contains( 'data-consent=', $tag );
		hardal_assert_same(
			array( Hardal_Analytics_Consent::HANDLE, Hardal_Analytics_Tracker::HANDLE ),
			array_column( $GLOBALS['hardal_test']['enqueued_scripts'], 'handle' )
		);
	}
);

hardal_test(
	'WordPress and WooCommerce registration share one pending sign-up for the new user',
	static function () {
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( hardal_test_submission() ) );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->on_created_customer( 81 );
		$module->on_created_customer( 81 );
		hardal_assert_same( 1, count( $GLOBALS['hardal_test']['transients'] ) );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
		$GLOBALS['hardal_test']['customer'] = 81;
		$module->on_logged_in_cookie( '', 0, 0, 81, 'logged_in', wp_get_session_token() );
		$module->protect_page();
		hardal_assert_true( $GLOBALS['hardal_test']['nocache'] );
		hardal_assert_same( '81', hardal_test_page( $module )['identify']['userId'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
	}
);
