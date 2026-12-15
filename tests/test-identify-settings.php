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
	'a legacy default-on setting cannot expose customer traits through a direct request',
	static function () {
		$settings                     = hardal_test_ready_woo_settings();
		$settings['identify_enabled'] = true;
		hardal_test_set_option( $settings );
		hardal_test_post();
		$GLOBALS['hardal_test']['customer'] = 42;
		$_REQUEST                          = array( 'identify' => '1' );
		$module                            = new Hardal_Analytics_WooCommerce_Module();
		$module->ajax_session();
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['identify'] );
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
	'an explicit opt-in enables the identify-only script attribute',
	static function () {
		$input = hardal_test_submission();
		unset( $input['woocommerce_enabled'] );
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( $input ) );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( 'on', $attrs['data-hardal-identify'] );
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
