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
		'tenant_id'       => 'tenant',
		'source_id'       => 'source',
		'auto_track'          => '1',
		'spa'                 => '1',
		'woocommerce_enabled' => '1',
		'identify_enabled'    => '1',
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
		hardal_assert_same( 'tenant', $clean['tenant_id'] );
		hardal_assert_same( 'source', $clean['source_id'] );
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
	'sanitize rejects an invalid domain and keeps the previous one',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => 'tenant',
				'source_id'       => 'source',
				'auto_track'      => true,
				'spa'             => true,
			)
		);
		$input                    = hardal_test_submission();
		$input['tracking_domain'] = 'ftp://analytics.example.com';
		$input['tenant_id']       = 'next-tenant';

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( 'next-tenant', $clean['tenant_id'] );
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
				'tenant_id'       => 'kept-tenant',
				'source_id'       => 'kept-source',
			)
		);
		$input               = hardal_test_submission();
		$input['tenant_id']  = ' ';
		$input['source_id']  = 'bad id';

		$clean = Hardal_Analytics_Settings::sanitize( $input );
		hardal_assert_same( 'kept-tenant', $clean['tenant_id'] );
		hardal_assert_same( 'kept-source', $clean['source_id'] );

		$messages = array();
		foreach ( $GLOBALS['hardal_test']['errors'] as $error ) {
			$messages[ $error['code'] ] = $error['message'];
		}
		hardal_assert_same( 'Tenant ID is required.', $messages['hardal_analytics_tenant'] );
		hardal_assert_contains( 'Source ID can only contain', $messages['hardal_analytics_source'] );
	}
);

hardal_test(
	'sanitize refuses users who cannot manage options',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => 'tenant',
				'source_id'       => 'source',
			)
		);
		$GLOBALS['hardal_test']['wp']['user_can'] = false;
		$clean = Hardal_Analytics_Settings::sanitize( hardal_test_submission() );
		hardal_assert_same( 'https://analytics.example.com', $clean['tracking_domain'] );
		hardal_assert_same( 'tenant', $clean['tenant_id'] );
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
	}
);
