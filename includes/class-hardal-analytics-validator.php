<?php
/**
 * Validates the tracking domain and Hardal identifiers.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes Beacon Setup values before they are stored or printed.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Validator {

	/**
	 * Maximum accepted length of a tracking-domain field, in bytes.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const DOMAIN_MAX_LENGTH = 300;

	/**
	 * Maximum accepted length of a tenant or source id.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const ID_MAX_LENGTH = 128;

	/**
	 * Normalize a tracking domain to `https://host[:port]`.
	 *
	 * `http://`, a trailing slash, and a path are normalized. Invalid hosts,
	 * other schemes, userinfo, query strings, and fragments are rejected.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Raw admin input.
	 * @return array{valid:bool,value:string,message:string,normalized:bool}
	 */
	public static function normalize_domain( $input ) {
		if ( ! is_string( $input ) ) {
			return self::failure( __( 'Tracking domain is required.', 'hardal-analytics' ) );
		}

		$trimmed = trim( $input );
		if ( '' === $trimmed ) {
			return self::failure( __( 'Tracking domain is required.', 'hardal-analytics' ) );
		}

		if ( strlen( $trimmed ) > self::DOMAIN_MAX_LENGTH ) {
			return self::failure( __( 'Tracking domain is too long.', 'hardal-analytics' ) );
		}

		if ( preg_match( '/[\s\x00-\x1F\x7F]/', $trimmed ) ) {
			return self::failure( __( 'Tracking domain cannot contain spaces or control characters.', 'hardal-analytics' ) );
		}

		if ( false !== strpos( $trimmed, '\\' ) ) {
			return self::failure( __( 'Tracking domain is not a valid URL.', 'hardal-analytics' ) );
		}

		if ( preg_match( '#^(javascript|data|vbscript|file|ftp|ftps|mailto|ssh|tel):#i', $trimmed ) ) {
			return self::failure( __( 'Tracking domain must use https://.', 'hardal-analytics' ) );
		}

		if ( 0 === strpos( $trimmed, '//' ) ) {
			$candidate = 'https:' . $trimmed;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $trimmed ) ) {
			$candidate = 'https://' . $trimmed;
		} else {
			$candidate = $trimmed;
		}

		$parts = wp_parse_url( $candidate );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
			return self::failure( __( 'Tracking domain is not a valid URL.', 'hardal-analytics' ) );
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return self::failure( __( 'Tracking domain must use https://.', 'hardal-analytics' ) );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::failure( __( 'Tracking domain cannot include a username or password.', 'hardal-analytics' ) );
		}

		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return self::failure( __( 'Tracking domain must be an origin without a query string or fragment.', 'hardal-analytics' ) );
		}

		if ( empty( $parts['host'] ) || ! is_string( $parts['host'] ) ) {
			return self::failure( __( 'Tracking domain host is not valid.', 'hardal-analytics' ) );
		}

		$port = null;
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port < 1 || $port > 65535 ) {
				return self::failure( __( 'Tracking domain port is not valid.', 'hardal-analytics' ) );
			}
			if ( 443 === $port || ( 80 === $port && 'http' === $scheme ) ) {
				$port = null;
			}
		}

		$host = self::canonicalize_host( $parts['host'] );
		if ( null === $host ) {
			return self::failure( __( 'Tracking domain host is not valid.', 'hardal-analytics' ) );
		}

		$url = 'https://' . $host;
		if ( null !== $port ) {
			$url .= ':' . $port;
		}

		return self::success( $url, $url !== $trimmed );
	}

	/**
	 * Sanitize a tenant id or source id.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $input Raw admin input.
	 * @param string $field Either "tenant" or "source".
	 * @return array{valid:bool,value:string,message:string,normalized:bool}
	 */
	public static function sanitize_identifier( $input, $field ) {
		$required = 'source' === $field
			? __( 'Source ID is required.', 'hardal-analytics' )
			: __( 'Tenant ID is required.', 'hardal-analytics' );
		$invalid  = 'source' === $field
			? __( 'Source ID can only contain letters, numbers, dots, underscores, and hyphens, and must start with a letter or number.', 'hardal-analytics' )
			: __( 'Tenant ID can only contain letters, numbers, dots, underscores, and hyphens, and must start with a letter or number.', 'hardal-analytics' );

		if ( is_array( $input ) || is_object( $input ) ) {
			return self::failure( $invalid );
		}

		$original = trim( (string) $input );
		if ( '' === $original ) {
			return self::failure( $required );
		}

		$value = $original;
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $original );
			if ( $value !== $original ) {
				return self::failure( $invalid );
			}
		}

		$pattern = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,' . ( self::ID_MAX_LENGTH - 1 ) . '}$/';
		if ( ! preg_match( $pattern, $value ) ) {
			return self::failure( $invalid );
		}

		return self::success( $value, false );
	}

	/**
	 * Resolved tracker settings, or null when any required value is unusable.
	 *
	 * Boolean switches default to true when the key is absent, matching the
	 * tracker defaults for `data-auto-track` and `data-spa`.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Stored or submitted settings.
	 * @return array<string,mixed>|null
	 */
	public static function resolve( array $settings ) {
		$domain = self::normalize_domain( isset( $settings['tracking_domain'] ) ? $settings['tracking_domain'] : '' );
		$tenant = self::sanitize_identifier( isset( $settings['tenant_id'] ) ? $settings['tenant_id'] : '', 'tenant' );
		$source = self::sanitize_identifier( isset( $settings['source_id'] ) ? $settings['source_id'] : '', 'source' );

		if ( ! $domain['valid'] || ! $tenant['valid'] || ! $source['valid'] ) {
			return null;
		}

		return array(
			'tracking_domain' => $domain['value'],
			'tenant_id'       => $tenant['value'],
			'source_id'       => $source['value'],
			'auto_track'      => array_key_exists( 'auto_track', $settings ) ? self::to_bool( $settings['auto_track'] ) : true,
			'spa'             => array_key_exists( 'spa', $settings ) ? self::to_bool( $settings['spa'] ) : true,
		);
	}

	/**
	 * Human-readable problems for the settings screen.
	 *
	 * A value that can be normalized to a valid origin is not a problem.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Stored settings.
	 * @return string[]
	 */
	public static function problems( array $settings ) {
		$problems = array();

		$domain = self::normalize_domain( isset( $settings['tracking_domain'] ) ? $settings['tracking_domain'] : '' );
		if ( ! $domain['valid'] ) {
			$problems[] = $domain['message'];
		}

		$tenant = self::sanitize_identifier( isset( $settings['tenant_id'] ) ? $settings['tenant_id'] : '', 'tenant' );
		if ( ! $tenant['valid'] ) {
			$problems[] = $tenant['message'];
		}

		$source = self::sanitize_identifier( isset( $settings['source_id'] ) ? $settings['source_id'] : '', 'source' );
		if ( ! $source['valid'] ) {
			$problems[] = $source['message'];
		}

		return $problems;
	}

	/**
	 * Cast a stored or submitted switch to a boolean.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public static function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 1 === $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}

	/**
	 * Reduce a parsed host to a canonical host, or null when it is invalid.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host Host from parse_url, possibly bracketed IPv6.
	 * @return string|null
	 */
	private static function canonicalize_host( $host ) {
		if ( '.' === substr( $host, -1 ) ) {
			$host = substr( $host, 0, -1 );
		}

		if ( preg_match( '/[^\x00-\x7F]/', $host ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return null;
			}
			$ascii = idn_to_ascii( $host );
			if ( ! is_string( $ascii ) || '' === $ascii ) {
				return null;
			}
			$host = $ascii;
		}

		$host = strtolower( $host );

		if ( '' === $host || strlen( $host ) > 253 ) {
			return null;
		}

		if ( '[' === substr( $host, 0, 1 ) ) {
			if ( ']' !== substr( $host, -1 ) || strlen( $host ) < 4 ) {
				return null;
			}
			$ip = substr( $host, 1, -1 );
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			return '[' . strtolower( $ip ) . ']';
		}

		if ( false !== strpos( $host, ':' ) ) {
			return null;
		}

		if ( preg_match( '/^\d{1,3}(?:\.\d{1,3}){3}$/', $host ) ) {
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return null;
			}
			return $host;
		}

		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			$length = strlen( $label );
			if ( $length < 1 || $length > 63 ) {
				return null;
			}
			if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label ) ) {
				return null;
			}
		}

		return $host;
	}

	/**
	 * Failed validation result.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Admin-facing error.
	 * @return array{valid:bool,value:string,message:string,normalized:bool}
	 */
	private static function failure( $message ) {
		return array(
			'valid'      => false,
			'value'      => '',
			'message'    => $message,
			'normalized' => false,
		);
	}

	/**
	 * Successful validation result.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value      Canonical value.
	 * @param bool   $normalized Whether the stored value differs from the input.
	 * @return array{valid:bool,value:string,message:string,normalized:bool}
	 */
	private static function success( $value, $normalized ) {
		return array(
			'valid'      => true,
			'value'      => $value,
			'message'    => '',
			'normalized' => (bool) $normalized,
		);
	}
}
