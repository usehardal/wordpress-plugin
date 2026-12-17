<?php
/**
 * Uninstall cleanup.
 *
 * @package Hardal_Analytics
 */

hardal_test(
	'uninstall deletes the settings option on a single site',
	static function () {
		hardal_test_set_option( array( 'tracking_domain' => 'https://analytics.example.com' ) );
		Hardal_Analytics_Uninstaller::uninstall();
		hardal_assert_same( array( 'hardal_analytics_settings' ), $GLOBALS['hardal_test']['deleted_options'] );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['deleted_blog_options'] );
		hardal_assert_false( array_key_exists( 'hardal_analytics_settings', $GLOBALS['hardal_test']['options'] ) );
	}
);

hardal_test(
	'uninstall deletes the option on every site in a network',
	static function () {
		$GLOBALS['hardal_test']['wp']['multisite'] = true;
		$GLOBALS['hardal_test']['wp']['sites']     = array( 1, 4, 0 );
		$site                                      = new stdClass();
		$site->blog_id                             = 9;
		$GLOBALS['hardal_test']['wp']['sites'][]   = $site;

		Hardal_Analytics_Uninstaller::uninstall();

		hardal_assert_same(
			array(
				array( 1, 'hardal_analytics_settings' ),
				array( 4, 'hardal_analytics_settings' ),
				array( 9, 'hardal_analytics_settings' ),
			),
			$GLOBALS['hardal_test']['deleted_blog_options']
		);
		hardal_assert_same( array( 'hardal_analytics_settings' ), $GLOBALS['hardal_test']['deleted_options'] );
	}
);

hardal_test(
	'uninstall.php removes saved settings and does nothing on a direct request',
	static function () {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		hardal_test_set_option( array( 'tenant_id' => '550e8400-e29b-41d4-a716-446655440000' ) );
		require HARDAL_ANALYTICS_PATH . 'uninstall.php';
		hardal_assert_contains( 'hardal_analytics_settings', implode( ' ', $GLOBALS['hardal_test']['deleted_options'] ) );

		$uninstall = var_export( HARDAL_ANALYTICS_PATH . 'uninstall.php', true );
		$body      = "<?php\ndefine('ABSPATH', '/tmp/wp/');\ninclude {$uninstall};\necho 'ran';\n";
		list( $code, $output ) = hardal_test_php( $body );
		hardal_assert_same( 0, $code, $output );
		hardal_assert_same( '', $output );

		$source = file_get_contents( HARDAL_ANALYTICS_PATH . 'uninstall.php' );
		hardal_assert_contains( 'WP_UNINSTALL_PLUGIN', $source );
		hardal_assert_contains( 'Hardal_Analytics_Uninstaller::uninstall', $source );
	}
);

hardal_test(
	'package metadata documents the external service and the GPL',
	static function () {
		$readme  = file_get_contents( HARDAL_ANALYTICS_PATH . 'readme.txt' );
		$license = file_get_contents( HARDAL_ANALYTICS_PATH . 'LICENSE' );
		hardal_assert_contains( '=== Hardal Analytics ===', $readme );
		hardal_assert_contains( 'Stable tag: 1.4.0', $readme );
		hardal_assert_contains( 'Requires at least: 6.7', $readme );
		hardal_assert_contains( 'Tested up to: 7.2', $readme );
		hardal_assert_contains( 'Requires PHP: 7.4', $readme );
		hardal_assert_contains( 'License: GPLv2 or later', $readme );
		hardal_assert_contains( '== External services ==', $readme );
		hardal_assert_contains( 'https://usehardal.com/legal/privacy', $readme );
		hardal_assert_contains( 'https://usehardal.com/legal/terms', $readme );
		hardal_assert_contains( 'https://usehardal.com/legal/data-collection', $readme );
		hardal_assert_contains( 'statistics', $readme );
		hardal_assert_contains( 'GNU GENERAL PUBLIC LICENSE', $license );
		hardal_assert_contains( 'Version 2, June 1991', $license );
		hardal_assert_contains( 'either version 2 of the License, or', $license );
		hardal_assert_contains( '(at your option) any later version.', $license );
		hardal_assert_true( is_file( HARDAL_ANALYTICS_PATH . 'scripts/build-zip.sh' ) );
	}
);
