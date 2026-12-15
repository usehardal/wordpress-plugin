<?php
/**
 * Domain and identifier validation.
 *
 * @package Hardal_Analytics
 */

hardal_test(
	'tracking domain accepts a canonical https origin',
	static function () {
		$result = Hardal_Analytics_Validator::normalize_domain( 'https://analytics.example.com' );
		hardal_assert_true( $result['valid'] );
		hardal_assert_false( $result['normalized'] );
		hardal_assert_same( 'https://analytics.example.com', $result['value'] );
	}
);

hardal_test(
	'tracking domain normalizes http, trailing slash, path, case, and bare hosts',
	static function () {
		$cases = array(
			'https://analytics.example.com/'           => 'https://analytics.example.com',
			'http://analytics.example.com'             => 'https://analytics.example.com',
			'http://analytics.example.com/'            => 'https://analytics.example.com',
			'https://analytics.example.com/tracker.js' => 'https://analytics.example.com',
			'http://analytics.example.com/a/b'         => 'https://analytics.example.com',
			'HTTPS://Analytics.Example.com'            => 'https://analytics.example.com',
			'analytics.example.com'                    => 'https://analytics.example.com',
			'analytics.example.com/tracker.js'         => 'https://analytics.example.com',
			'//analytics.example.com/foo'              => 'https://analytics.example.com',
			'https://analytics.example.com:443'        => 'https://analytics.example.com',
			'https://analytics.example.com:443/'       => 'https://analytics.example.com',
			'http://analytics.example.com:80/foo'      => 'https://analytics.example.com',
			'https://analytics.example.com.'           => 'https://analytics.example.com',
			'  https://analytics.example.com/  '       => 'https://analytics.example.com',
			'https://127.0.0.1:8080/tracker.js'        => 'https://127.0.0.1:8080',
			'https://[::1]/'                           => 'https://[::1]',
			'https://[::1]:8443/tracker.js'            => 'https://[::1]:8443',
			'localhost'                                => 'https://localhost',
			'https://analytics.example.com:8443'       => 'https://analytics.example.com:8443',
		);

		foreach ( $cases as $input => $expected ) {
			$result = Hardal_Analytics_Validator::normalize_domain( $input );
			hardal_assert_true( $result['valid'], $input . ' ' . $result['message'] );
			hardal_assert_same( $expected, $result['value'], $input );
			if ( $input !== $expected && trim( $input ) !== $expected ) {
				hardal_assert_true( $result['normalized'], $input );
			}
		}

		$unchanged = Hardal_Analytics_Validator::normalize_domain( 'https://analytics.example.com:8443' );
		hardal_assert_false( $unchanged['normalized'] );
	}
);

hardal_test(
	'tracking domain converts international hosts to punycode',
	static function () {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			return;
		}
		$result = Hardal_Analytics_Validator::normalize_domain( 'https://münchen.example/' );
		hardal_assert_true( $result['valid'], $result['message'] );
		hardal_assert_same( 'https://xn--mnchen-3ya.example', $result['value'] );
		hardal_assert_true( $result['normalized'] );
	}
);

hardal_test(
	'tracking domain rejects invalid hosts and schemes',
	static function () {
		$result = Hardal_Analytics_Validator::normalize_domain( array( 'https://analytics.example.com' ) );
		hardal_assert_false( $result['valid'] );
		hardal_assert_same( 'Tracking domain is required.', $result['message'] );

		$cases = array(
			''                                      => 'Tracking domain is required.',
			'   '                                   => 'Tracking domain is required.',
			'ftp://analytics.example.com'           => 'Tracking domain must use https://.',
			'javascript:alert(1)'                   => 'Tracking domain must use https://.',
			'data:text/html,hi'                     => 'Tracking domain must use https://.',
			'https://user:pass@analytics.example.com' => 'Tracking domain cannot include a username or password.',
			'https://analytics.example.com?x=1'     => 'Tracking domain must be an origin without a query string or fragment.',
			'https://analytics.example.com#frag'    => 'Tracking domain must be an origin without a query string or fragment.',
			'https://analytics.example.com/foo?x=1' => 'Tracking domain must be an origin without a query string or fragment.',
			'https://256.256.256.256'               => 'Tracking domain host is not valid.',
			'https://-bad.example.com'              => 'Tracking domain host is not valid.',
			'https://example..com'                  => 'Tracking domain host is not valid.',
			'https://exam_ple.com'                  => 'Tracking domain host is not valid.',
			'https://'                              => 'Tracking domain is not a valid URL.',
			'http://'                               => 'Tracking domain is not a valid URL.',
			'https://host:abc'                      => 'Tracking domain is not a valid URL.',
			'https://host:99999'                    => 'Tracking domain is not a valid URL.',
			'https://host:0'                        => 'Tracking domain port is not valid.',
			'https://exa mple.com'                  => 'Tracking domain cannot contain spaces or control characters.',
			'not a url'                             => 'Tracking domain cannot contain spaces or control characters.',
			str_repeat( 'a', 301 )                  => 'Tracking domain is too long.',
		);

		foreach ( $cases as $input => $message ) {
			$result = Hardal_Analytics_Validator::normalize_domain( $input );
			hardal_assert_false( $result['valid'], var_export( $input, true ) );
			hardal_assert_same( '', $result['value'] );
			hardal_assert_same( $message, $result['message'], var_export( $input, true ) );
		}
	}
);

hardal_test(
	'identifiers accept collector UUIDs and reject everything else',
	static function () {
		$valid = array(
			'550e8400-e29b-41d4-a716-446655440000',
			' 550E8400-E29B-41D4-A716-446655440000 ',
		);
		foreach ( $valid as $input ) {
			$result = Hardal_Analytics_Validator::sanitize_identifier( $input, 'tenant' );
			hardal_assert_true( $result['valid'], $result['message'] );
			hardal_assert_same( trim( $input ), $result['value'] );
		}

		$invalid = array(
			'tenant',
			'source',
			'a',
			'a.b_c-1',
			'550e8400-e29b-71d4-a716-446655440000',
			'550e8400-e29b-41d4-c716-446655440000',
			str_repeat( 'a', 128 ),
			'',
			'   ',
			'ab cd',
			'-abc',
			'.abc',
			'abc/def',
			'abc<script>',
			'<b>tenant</b>',
			str_repeat( 'a', 129 ),
			array( 'tenant' ),
		);
		foreach ( $invalid as $input ) {
			$result = Hardal_Analytics_Validator::sanitize_identifier( $input, 'source' );
			hardal_assert_false( $result['valid'], var_export( $input, true ) );
			hardal_assert_same( '', $result['value'] );
		}

		hardal_assert_same(
			'Tenant ID is required.',
			Hardal_Analytics_Validator::sanitize_identifier( '', 'tenant' )['message']
		);
		hardal_assert_same(
			'Source ID is required.',
			Hardal_Analytics_Validator::sanitize_identifier( '', 'source' )['message']
		);
		hardal_assert_contains(
			'Source ID must be a UUID',
			Hardal_Analytics_Validator::sanitize_identifier( 'bad id', 'source' )['message']
		);
	}
);

hardal_test(
	'resolve normalizes a usable config and rejects an incomplete one',
	static function () {
		$resolved = Hardal_Analytics_Validator::resolve(
			array(
				'tracking_domain' => 'http://analytics.example.com/tracker.js',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
			)
		);
		hardal_assert_same( 'https://analytics.example.com', $resolved['tracking_domain'] );
		hardal_assert_true( $resolved['auto_track'] );
		hardal_assert_true( $resolved['spa'] );

		$off = Hardal_Analytics_Validator::resolve(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
				'auto_track'      => false,
				'spa'             => '0',
			)
		);
		hardal_assert_false( $off['auto_track'] );
		hardal_assert_false( $off['spa'] );

		hardal_assert_same( null, Hardal_Analytics_Validator::resolve( array() ) );
		hardal_assert_same(
			null,
			Hardal_Analytics_Validator::resolve(
				array(
					'tracking_domain' => 'ftp://analytics.example.com',
					'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
					'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
				)
			)
		);
	}
);

hardal_test(
	'problems lists each missing required value',
	static function () {
		$problems = Hardal_Analytics_Validator::problems( array() );
		hardal_assert_same(
			array(
				'Tracking domain is required.',
				'Tenant ID is required.',
				'Source ID is required.',
			),
			$problems
		);

		$ready = Hardal_Analytics_Validator::problems(
			array(
				'tracking_domain' => 'http://analytics.example.com/',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
			)
		);
		hardal_assert_same( array(), $ready );
	}
);
