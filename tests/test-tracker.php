<?php
/**
 * Script tag rendering and request suppression.
 *
 * @package Hardal_Analytics
 */

/**
 * @param bool $auto Auto-track.
 * @param bool $spa  SPA tracking.
 * @return string
 */
function hardal_test_expected_tag( $auto, $spa ) {
	return sprintf(
		'<script async src="https://analytics.example.com/tracker.js" data-tenant-id="550e8400-e29b-41d4-a716-446655440000" data-source-id="661f9511-f3ac-4d4c-995b-cbfbcb724111" data-auto-track="%s" data-spa="%s"></script>',
		$auto ? 'true' : 'false',
		$spa ? 'true' : 'false'
	);
}

/**
 * @return array<string,mixed>
 */
function hardal_test_ready_settings() {
	return array(
		'tracking_domain' => 'https://analytics.example.com',
		'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
		'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
		'auto_track'      => true,
		'spa'             => true,
	);
}

hardal_test(
	'script tag is one cache-stable element with explicit attributes',
	static function () {
		$settings = hardal_test_ready_settings();
		$first    = Hardal_Analytics_Tracker::script_tag( $settings );
		$second   = Hardal_Analytics_Tracker::script_tag( $settings );
		hardal_assert_same( hardal_test_expected_tag( true, true ), $first );
		hardal_assert_same( $first, $second );
		hardal_assert_same( 1, substr_count( $first, '<script' ) );
		hardal_assert_not_contains( 'granted', $first );
		hardal_assert_not_contains( 'denied', $first );
		hardal_assert_not_contains( 'data-consent', $first );
		hardal_assert_not_contains( 'wp_has_consent', $first );
		hardal_assert_not_contains( 'hrd', $first );
		hardal_assert_not_contains( '?', $first );

		$off = $settings;
		$off['auto_track'] = false;
		$off['spa']        = false;
		hardal_assert_same( hardal_test_expected_tag( false, false ), Hardal_Analytics_Tracker::script_tag( $off ) );
	}
);

hardal_test(
	'script tag normalizes the domain and stays empty when config is invalid',
	static function () {
		$settings                     = hardal_test_ready_settings();
		$settings['tracking_domain']  = 'http://analytics.example.com/tracker.js';
		hardal_assert_same( hardal_test_expected_tag( true, true ), Hardal_Analytics_Tracker::script_tag( $settings ) );

		foreach ( array( '', 'ftp://analytics.example.com', 'https://analytics.example.com?x=1' ) as $domain ) {
			$broken                     = hardal_test_ready_settings();
			$broken['tracking_domain']  = $domain;
			hardal_assert_same( '', Hardal_Analytics_Tracker::script_tag( $broken ), $domain );
		}

		$missing_tenant               = hardal_test_ready_settings();
		$missing_tenant['tenant_id']  = '';
		$missing_source               = hardal_test_ready_settings();
		$missing_source['source_id']  = 'bad id';
		hardal_assert_same( '', Hardal_Analytics_Tracker::script_tag( array() ) );
		hardal_assert_same( '', Hardal_Analytics_Tracker::script_tag( $missing_tenant ) );
		hardal_assert_same( '', Hardal_Analytics_Tracker::script_tag( $missing_source ) );
	}
);

hardal_test(
	'script tag keeps a non-default port',
	static function () {
		$settings                    = hardal_test_ready_settings();
		$settings['tracking_domain'] = 'https://analytics.example.com:8443/';
		$tag                         = Hardal_Analytics_Tracker::script_tag( $settings );
		hardal_assert_contains( 'src="https://analytics.example.com:8443/tracker.js"', $tag );
	}
);

hardal_test(
	'public requests inject and admin, preview, customizer, feed, ajax, cron, and login do not',
	static function () {
		hardal_assert_true( Hardal_Analytics_Tracker::should_inject( array() ) );

		foreach ( Hardal_Analytics_Tracker::BLOCKED_FLAGS as $flag ) {
			hardal_assert_false(
				Hardal_Analytics_Tracker::should_inject( array( $flag => true ) ),
				$flag
			);
		}
	}
);

hardal_test(
	'request context maps WordPress conditionals',
	static function () {
		$open = Hardal_Analytics_Tracker::current_request_context();
		hardal_assert_true( Hardal_Analytics_Tracker::should_inject( $open ) );

		$flags = array(
			'is_admin'             => 'is_admin',
			'is_customize_preview' => 'is_customize_preview',
			'is_preview'           => 'is_preview',
			'is_feed'              => 'is_feed',
			'doing_ajax'           => 'doing_ajax',
			'doing_cron'           => 'doing_cron',
		);
		foreach ( $flags as $wp_flag => $context_flag ) {
			hardal_test_reset();
			$GLOBALS['hardal_test']['wp'][ $wp_flag ] = true;
			$context = Hardal_Analytics_Tracker::current_request_context();
			hardal_assert_true( $context[ $context_flag ], $context_flag );
			hardal_assert_false( Hardal_Analytics_Tracker::should_inject( $context ), $context_flag );
		}

		hardal_test_reset();
		$GLOBALS['pagenow'] = 'wp-login.php';
		$login              = Hardal_Analytics_Tracker::current_request_context();
		hardal_assert_true( $login['is_login'] );
		hardal_assert_false( Hardal_Analytics_Tracker::should_inject( $login ) );
	}
);

hardal_test(
	'REST and XML-RPC requests are suppressed',
	static function () {
		$tracker = var_export( HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-tracker.php', true );
		$cases   = array(
			'REST_REQUEST'   => 'rest_request',
			'XMLRPC_REQUEST' => 'xmlrpc_request',
		);
		foreach ( $cases as $constant => $flag ) {
			$body = "<?php\n"
				. "define('ABSPATH', '/tmp/wp/');\n"
				. "define('{$constant}', true);\n"
				. "function is_admin() { return false; }\n"
				. "function is_customize_preview() { return false; }\n"
				. "function is_preview() { return false; }\n"
				. "function is_feed() { return false; }\n"
				. "function wp_doing_ajax() { return false; }\n"
				. "function wp_doing_cron() { return false; }\n"
				. "\$pagenow = 'index.php';\n"
				. "require {$tracker};\n"
				. "\$ctx = Hardal_Analytics_Tracker::current_request_context();\n"
				. "echo ( ! empty( \$ctx['{$flag}'] ) && ! Hardal_Analytics_Tracker::should_inject( \$ctx ) ) ? 'blocked' : 'open';\n";
			list( $code, $output ) = hardal_test_php( $body );
			hardal_assert_same( 0, $code, $output );
			hardal_assert_same( 'blocked', $output, $constant );
		}
	}
);
