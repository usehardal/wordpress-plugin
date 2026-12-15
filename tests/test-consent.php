<?php
/**
 * Consent bridge enqueue rules.
 *
 * @package Hardal_Analytics
 */

hardal_test(
	'consent bridge requires a configured public request and either WP Consent API or identify',
	static function () {
		hardal_assert_false( Hardal_Analytics_Consent::should_enqueue( false, true, true ) );
		hardal_assert_true( Hardal_Analytics_Consent::should_enqueue( false, true, true, true ) );
		hardal_assert_false( Hardal_Analytics_Consent::should_enqueue( false, true, false, true ) );
		hardal_assert_false( Hardal_Analytics_Consent::should_enqueue( true, false, true ) );
		hardal_assert_false( Hardal_Analytics_Consent::should_enqueue( true, true, false ) );
		hardal_assert_true( Hardal_Analytics_Consent::should_enqueue( true, true, true ) );
	}
);

hardal_test(
	'consent registration hook matches WP Consent API',
	static function () {
		hardal_assert_same(
			'wp_consent_api_registered_hardal-analytics/hardal-analytics.php',
			Hardal_Analytics_Consent::registration_hook( 'hardal-analytics/hardal-analytics.php' )
		);
	}
);

hardal_test(
	'consent API detection does not call wp_has_consent and defaults to inactive',
	static function () {
		hardal_assert_false( function_exists( 'wp_has_consent' ) );
		hardal_assert_false( Hardal_Analytics_Consent::is_api_active() );

		$source = file_get_contents( HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-consent.php' );
		hardal_assert_not_contains( 'wp_has_consent(', $source );

		$bridge = file_get_contents( HARDAL_ANALYTICS_PATH . 'assets/js/consent-bridge.js' );
		hardal_assert_contains( 'wp_has_consent', $bridge );
		hardal_assert_contains( 'wp_listen_for_consent_change', $bridge );
		hardal_assert_contains( 'hrd.consent', $bridge );
		hardal_assert_not_contains( '<?php', $bridge );
	}
);

hardal_test(
	'plugins can observe consent API detection without changing the default',
	static function () {
		$GLOBALS['hardal_test']['filter_overrides']['hardal_analytics_consent_api_active'] = true;
		hardal_assert_true( Hardal_Analytics_Consent::is_api_active() );
		hardal_assert_contains( 'hardal_analytics_consent_api_active', implode( ' ', $GLOBALS['hardal_test']['applied_filters'] ) );
	}
);
