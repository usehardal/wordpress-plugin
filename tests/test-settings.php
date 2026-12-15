<?php
/**
 * Settings sanitization and the settings screen.
 *
 * @package Hardal_Analytics
 */

/**
 * @return array<string,mixed>
 */
function hardal_test_submission() {
	return array(
		'tracking_domain' => 'https://analytics.example.com',
		'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
		'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
		'auto_track'          => '1',
		'spa'                 => '1',
		'woocommerce_enabled' => '1',
		'identify_opt_in'     => '1',
	);
}

hardal_test(
	'sanitize stores a normalized domain and explicit switches',
	static function () {
		$input                     = hardal_test_submission();
		$input['tracking_domain']  = 'http://analytics.example.com/tracker.js';
		$input['spa']              = null;
		unset( $input['spa'] );

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( '550e8400-e29b-41d4-a716-446655440000', $clean['tenant_id'] );
		hardal_assert_same( '661f9511-f3ac-4d4c-995b-cbfbcb724111', $clean['source_id'] );
		hardal_assert_true( $clean['auto_track'] );
		hardal_assert_false( $clean['spa'] );

		$codes = array();
		foreach ( $GLOBALS['hardal_test']['errors'] as $error ) {
			$codes[] = $error['code'];
			hardal_assert_same( 'info', $error['type'] );
			hardal_assert_contains( 'https://analytics.example.com', $error['message'] );
		}
		hardal_assert_same( array( 'hardal_analytics_domain_normalized' ), $codes );
	}
);

hardal_test(
	'an invalid domain preserves the entire previous destination',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
				'auto_track'      => true,
				'spa'             => true,
			)
		);
		$input                    = hardal_test_submission();
		$input['tracking_domain'] = 'ftp://analytics.example.com';
		$input['tenant_id']       = '77777777-e29b-41d4-a716-446655440000';
		$input['source_id']       = '88888888-e29b-41d4-a716-446655440000';

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( '550e8400-e29b-41d4-a716-446655440000', $clean['tenant_id'] );
		hardal_assert_same( '661f9511-f3ac-4d4c-995b-cbfbcb724111', $clean['source_id'] );
		hardal_assert_false( $clean['identify_enabled'] );
		hardal_assert_same( 'hardal_analytics_domain', $GLOBALS['hardal_test']['errors'][0]['code'] );
		hardal_assert_same( 'error', $GLOBALS['hardal_test']['errors'][0]['type'] );
		hardal_assert_contains( 'https://', $GLOBALS['hardal_test']['errors'][0]['message'] );
	}
);

hardal_test(
	'sanitize reports each missing identifier and does not invent one',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => '77777777-e29b-41d4-a716-446655440000',
				'source_id'       => '88888888-e29b-41d4-a716-446655440000',
			)
		);
		$input               = hardal_test_submission();
		$input['tenant_id']  = ' ';
		$input['source_id']  = 'bad id';

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_false( $clean['identify_enabled'] );
		hardal_assert_same( '77777777-e29b-41d4-a716-446655440000', $clean['tenant_id'] );
		hardal_assert_same( '88888888-e29b-41d4-a716-446655440000', $clean['source_id'] );

		$messages = array();
		foreach ( $GLOBALS['hardal_test']['errors'] as $error ) {
			$messages[ $error['code'] ] = $error['message'];
		}
		hardal_assert_same( 'Tenant ID is required.', $messages['hardal_analytics_tenant'] );
		hardal_assert_contains( 'Source ID must be a UUID', $messages['hardal_analytics_source'] );
	}
);

hardal_test(
	'sanitize refuses users who cannot manage options',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
			)
		);
		$GLOBALS['hardal_test']['wp']['user_can'] = false;
		$clean = Hardal_Analytics_Settings::sanitize( hardal_test_submission() );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( '550e8400-e29b-41d4-a716-446655440000', $clean['tenant_id'] );
		hardal_assert_same( 'hardal_analytics_forbidden', $GLOBALS['hardal_test']['errors'][0]['code'] );
	}
);

hardal_test(
	'settings page tells the admin what is missing and when tracking is on',
	static function () {
		Hardal_Analytics_Settings::register();
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$empty = ob_get_clean();
		hardal_assert_contains( 'Hardal is not running', $empty );
		hardal_assert_contains( 'Tracking domain is required.', $empty );
		hardal_assert_contains( 'Tenant ID is required.', $empty );
		hardal_assert_contains( 'Source ID is required.', $empty );
		hardal_assert_contains( 'name="option_page"', $empty );
		hardal_assert_contains( 'name="_wpnonce" value="test-hardal_analytics-options"', $empty );
		hardal_assert_contains( 'action="' . esc_url( admin_url( 'options-general.php?page=hardal-analytics' ) ) . '" method="post"', $empty );
		hardal_assert_contains( 'hardal_analytics', $empty );
		hardal_assert_contains( 'role="switch"', $empty );
		hardal_assert_contains( 'usehardal.com/legal/privacy', $empty );

		hardal_test_reset();
		hardal_test_set_option( hardal_test_submission() );
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$ready = ob_get_clean();
		hardal_assert_contains( 'Hardal is active', $ready );
		hardal_assert_contains( 'https://analytics.example.com', $ready );
		hardal_assert_not_contains( 'Hardal is not running', $ready );
	}
);

hardal_test(
	'settings page denies users without manage_options',
	static function () {
		$GLOBALS['hardal_test']['wp']['user_can'] = false;
		$denied = false;
		try {
			Hardal_Analytics_Settings::render_page();
		} catch ( Hardal_Test_Exit $e ) {
			$denied = true;
			hardal_assert_contains( 'permission', $e->getMessage() );
		}
		hardal_assert_true( $denied );
	}
);

hardal_test(
	'admin stylesheet loads only on the Hardal settings screen',
	static function () {
		Hardal_Analytics_Settings::enqueue_admin_assets( 'index.php' );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['styles'] );

		Hardal_Analytics_Settings::enqueue_admin_assets( 'settings_page_hardal-analytics' );
		hardal_assert_same( 'hardal-analytics-admin', $GLOBALS['hardal_test']['styles'][0]['handle'] );
		hardal_assert_contains( 'assets/css/admin.css', $GLOBALS['hardal_test']['styles'][0]['src'] );
		$css = file_get_contents( HARDAL_ANALYTICS_PATH . 'assets/css/admin.css' );
		hardal_assert_same( 1, preg_match( '/#hardal-analytics-tracking-domain\s*\{[^}]*width:\s*100%/', $css ) );
	}
);

hardal_test(
	'multisite restricts domain changes, including the first save, with an admin notice',
	static function () {
		$GLOBALS['hardal_test']['wp']['multisite'] = true;
		$input = hardal_test_submission();
		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_false( $clean['identify_enabled'] );
		hardal_assert_same( '', $clean['tracking_domain'] );
		hardal_assert_same( '', $clean['tenant_id'] );
		hardal_assert_contains( 'unfiltered_html', $GLOBALS['hardal_test']['errors'][0]['message'] );
		ob_start();
		Hardal_Analytics_Settings::field_tracking_domain();
		$field = ob_get_clean();
		hardal_assert_contains( 'readonly', $field );
		hardal_assert_contains( 'unfiltered_html', $field );
		hardal_test_set_option( $input );
		$input['auto_track'] = '0';
		hardal_assert_false( Hardal_Analytics_Settings::sanitize( $input )['auto_track'] );
		$input['tracking_domain'] = 'https://new.example.org';
		hardal_assert_same( 'https://analytics.example.com', Hardal_Analytics_Settings::sanitize( $input )['tracking_domain'] );
		$GLOBALS['hardal_test']['wp']['unfiltered_html'] = true;
		hardal_assert_same( $input['tracking_domain'], Hardal_Analytics_Settings::sanitize( $input )['tracking_domain'] );
	}
);

hardal_test(
	'invalid UUIDs disable resolution and prevent partial destination saves',
	static function () {
		$original = hardal_test_submission();
		hardal_test_set_option( $original );
		foreach ( array( 'tenant_id', 'source_id' ) as $field ) {
			$input = $original;
			$input['tracking_domain'] = 'http://new.example.org';
			$input[ $field ] = 'slug';
			hardal_assert_same( null, Hardal_Analytics_Validator::resolve( $input ) );
			$clean = Hardal_Analytics_Settings::sanitize( $input );
			hardal_assert_same( $original['tracking_domain'], $clean['tracking_domain'] );
			hardal_assert_same( $original[ $field ], $clean[ $field ] );
			ob_start();
			call_user_func( array( 'Hardal_Analytics_Settings', 'field_' . $field ) );
			$html = ob_get_clean();
			hardal_assert_contains( 'maxlength="36"', $html );
			hardal_assert_contains( 'UUID', $html );
		}
		hardal_assert_same( array( 'error', 'error' ), array_column( $GLOBALS['hardal_test']['errors'], 'type' ) );
	}
);

function get_settings_errors( $setting ) {
	return array_filter( $GLOBALS['hardal_test']['errors'], static function ( $error ) use ( $setting ) {
		return $error['setting'] === $setting;
	} );
}

function has_filter( $hook ) {
	return in_array( $hook, array_column( $GLOBALS['hardal_test']['filters'], 'hook' ), true );
}

hardal_test(
	'custom settings permissions stay with options.php and cannot be bypassed by direct POST',
	static function () {
		Hardal_Analytics_Settings::register();
		add_filter( 'option_page_capability_hardal_analytics', '__return_true' );
		$_POST[ Hardal_Analytics_Settings::OPTION ] = hardal_test_submission();
		$_POST['_wpnonce'] = wp_create_nonce( 'hardal_analytics-options' );
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$html = ob_get_clean();
		hardal_assert_contains( 'action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post"', $html );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['options'] );
	}
);

function check_admin_referer( $action ) {
	if ( ! wp_verify_nonce( $_POST['_wpnonce'] ?? '', $action ) ) {
		wp_die( 'Invalid nonce' );
	}
}

function sanitize_option( $name, $value ) {
	$setting = $GLOBALS['hardal_test']['settings'][0];
	hardal_assert_same( $setting['name'], $name );
	return call_user_func( $setting['args']['sanitize_callback'], $value );
}

function update_option( $name, $value ) {
	hardal_test_set_option( sanitize_option( $name, $value ) );
}

hardal_test(
	'failed save shows escaped fields once without persisting a draft or activating identify',
	static function () {
		Hardal_Analytics_Settings::register();
		$input = hardal_test_submission();
		$input['tracking_domain'] = 'ftp://invalid.example.com';
		$input['source_id'] = 'bad" autofocus="yes';
		$_POST[ Hardal_Analytics_Settings::OPTION ] = array_map( 'addslashes', $input );
		$_POST['_wpnonce'] = wp_create_nonce( 'hardal_analytics-options' );
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$html = ob_get_clean();
		hardal_assert_same( array( 'hardal_analytics_domain', 'hardal_analytics_source' ), array_column( $GLOBALS['hardal_test']['errors'], 'code' ) );
		hardal_assert_same( null, Hardal_Analytics_Validator::resolve( Hardal_Analytics_Settings::get() ) );
		hardal_assert_false( Hardal_Analytics_Settings::get()['identify_enabled'] );
		hardal_assert_same( 1, substr_count( $html, 'settings-errors' ) );
		hardal_assert_not_contains( ' autofocus="yes', $html );
		hardal_assert_contains( $input['tenant_id'], $html );
		hardal_assert_contains( esc_attr( $input['source_id'] ), $html );
		hardal_assert_contains( $input['tracking_domain'], $html );
		hardal_assert_not_contains( 'is required.', $html );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['transients'] ?? array() );
		$_POST = array();
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$html = ob_get_clean();
		hardal_assert_not_contains( $input['tenant_id'], $html );
		hardal_assert_not_contains( 'settings-errors', $html );
	}
);

hardal_test(
	'same-page save requires a nonce and uses the registered validator',
	static function () {
		Hardal_Analytics_Settings::register();
		$input = hardal_test_submission();
		$input['tracking_domain'] = 'analytics.example.com';
		$_POST[ Hardal_Analytics_Settings::OPTION ] = $input;
		try {
			Hardal_Analytics_Settings::render_page();
			throw new RuntimeException( 'Accepted missing nonce' );
		} catch ( Hardal_Test_Exit $e ) {
			hardal_assert_same( array(), $GLOBALS['hardal_test']['options'] );
		}
		$_POST['_wpnonce'] = wp_create_nonce( 'hardal_analytics-options' );
		ob_start();
		Hardal_Analytics_Settings::render_page();
		$html = ob_get_clean();
		hardal_assert_same( 'https://analytics.example.com', Hardal_Analytics_Settings::get()['tracking_domain'] );
		hardal_assert_same( 1, substr_count( $html, 'settings-errors' ) );
		hardal_assert_same( array( 'hardal_analytics_domain_normalized' ), array_column( $GLOBALS['hardal_test']['errors'], 'code' ) );
	}
);

hardal_test(
	'bare host reaches validation and only one normalization notice is registered',
	static function () {
		$input = hardal_test_submission();
		$input['tracking_domain'] = 'analytics.example.com';
		$clean = Hardal_Analytics_Settings::sanitize( Hardal_Analytics_Settings::sanitize( $input ) );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( array( 'hardal_analytics_domain_normalized' ), array_column( $GLOBALS['hardal_test']['errors'], 'code' ) );
		ob_start();
		Hardal_Analytics_Settings::field_tracking_domain();
		Hardal_Analytics_Settings::field_identify_enabled();
		$html = ob_get_clean();
		hardal_assert_contains( 'type="text" inputmode="url"', $html );
		hardal_assert_contains( 'aria-describedby="hardal-analytics-tracking-domain-description"', $html );
		hardal_assert_contains( 'email, first name, last name, phone, city, state, postcode', $html );
	}
);

hardal_test(
	'failed saves never echo URL credentials or query values',
	static function () {
		Hardal_Analytics_Settings::register();
		$_POST['_wpnonce'] = wp_create_nonce( 'hardal_analytics-options' );
		foreach ( array( 'user:private@example.com', 'example.com?token=private' ) as $address ) {
			$input = hardal_test_submission();
			$input['tracking_domain'] = $address;
			$_POST[ Hardal_Analytics_Settings::OPTION ] = $input;
			ob_start();
			Hardal_Analytics_Settings::render_page();
			$html = ob_get_clean();
			hardal_assert_not_contains( 'private', $html );
			hardal_assert_contains( $input['source_id'], $html );
		}
	}
);
