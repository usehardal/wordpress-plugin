<?php
/**
 * Stubs and loader for the Hardal Analytics unit tests.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/hardal-wordpress/' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HARDAL_ANALYTICS_VERSION' ) ) {
	define( 'HARDAL_ANALYTICS_VERSION', '1.3.0' );
}

if ( ! defined( 'HARDAL_ANALYTICS_FILE' ) ) {
	define( 'HARDAL_ANALYTICS_FILE', dirname( __DIR__ ) . '/hardal-analytics.php' );
}

if ( ! defined( 'HARDAL_ANALYTICS_PATH' ) ) {
	define( 'HARDAL_ANALYTICS_PATH', dirname( __DIR__ ) . '/' );
}

/**
 * Assertion failure.
 */
class Hardal_Test_Assertion extends Exception {}

/**
 * Thrown when privileged admin code calls wp_die().
 */
class Hardal_Test_Exit extends Exception {}

/**
 * @return void
 */
function hardal_test_reset() {
	$_REQUEST = array();
	$_POST = array();
	$GLOBALS['hardal_test'] = array(
		'actions'               => array(),
		'filters'               => array(),
		'applied_filters'       => array(),
		'filter_overrides'      => array(),
		'did_action'            => array(),
		'registered_scripts'    => array(),
		'enqueued_scripts'      => array(),
		'script_data'           => array(),
		'styles'                => array(),
		'errors'                => array(),
		'options'               => array(),
		'user_meta'             => array(),
		'deleted_options'       => array(),
		'deleted_blog_options'  => array(),
		'pages'                 => array(),
		'sections'              => array(),
		'fields'                => array(),
		'settings'              => array(),
		'wp'                    => array(
			'is_admin'             => false,
			'is_customize_preview' => false,
			'is_preview'           => false,
			'is_feed'              => false,
			'doing_ajax'           => false,
			'doing_cron'           => false,
			'multisite'            => false,
			'sites'                => array(),
			'user_can'             => true,
		),
	);
	$GLOBALS['pagenow'] = 'index.php';
}

/**
 * @param array<string,mixed> $settings Settings to store.
 * @return void
 */
function hardal_test_set_option( array $settings ) {
	$GLOBALS['hardal_test']['options'][ Hardal_Analytics_Settings::OPTION ] = $settings;
}

/**
 * @param string   $name Test name.
 * @param callable $fn   Test body.
 * @return void
 */
function hardal_test( $name, $fn ) {
	$GLOBALS['hardal_tests'][] = array(
		'name' => $name,
		'fn'   => $fn,
	);
}

/**
 * @param mixed  $expected Expected value.
 * @param mixed  $actual   Actual value.
 * @param string $message  Optional message.
 * @return void
 */
function hardal_assert_same( $expected, $actual, $message = '' ) {
	if ( $expected !== $actual ) {
		throw new Hardal_Test_Assertion(
			trim( $message . ' expected ' . var_export( $expected, true ) . ' got ' . var_export( $actual, true ) )
		);
	}
}

/**
 * @param bool   $value   Value that must be true.
 * @param string $message Optional message.
 * @return void
 */
function hardal_assert_true( $value, $message = '' ) {
	if ( true !== $value ) {
		throw new Hardal_Test_Assertion( '' === $message ? 'expected true' : $message );
	}
}

/**
 * @param bool   $value   Value that must be false.
 * @param string $message Optional message.
 * @return void
 */
function hardal_assert_false( $value, $message = '' ) {
	if ( false !== $value ) {
		throw new Hardal_Test_Assertion( '' === $message ? 'expected false' : $message );
	}
}

/**
 * @param string $needle   Expected substring.
 * @param string $haystack Actual text.
 * @return void
 */
function hardal_assert_contains( $needle, $haystack ) {
	if ( false === strpos( (string) $haystack, (string) $needle ) ) {
		throw new Hardal_Test_Assertion( 'expected [' . $needle . '] in [' . $haystack . ']' );
	}
}

/**
 * @param string $needle   Absent substring.
 * @param string $haystack Actual text.
 * @return void
 */
function hardal_assert_not_contains( $needle, $haystack ) {
	if ( false !== strpos( (string) $haystack, (string) $needle ) ) {
		throw new Hardal_Test_Assertion( 'did not expect [' . $needle . '] in [' . $haystack . ']' );
	}
}

/**
 * Run a PHP snippet in a fresh process.
 *
 * @param string $body PHP source, including the opening tag.
 * @return array{0:int,1:string}
 */
function hardal_test_php( $body ) {
	$file = tempnam( sys_get_temp_dir(), 'hardal' );
	if ( false === $file ) {
		throw new Hardal_Test_Assertion( 'temp file failed' );
	}
	file_put_contents( $file, $body );
	$output = array();
	$code   = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $code );
	unlink( $file );
	return array( $code, implode( "\n", $output ) );
}

if ( ! function_exists( '__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return (string) $text;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^https://#i', $url ) ) {
			return '';
		}
		return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	/**
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url_raw( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^https://#i', $url ) ) {
			return '';
		}
		return $url;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = 'default' ) {
		unset( $domain );
		return esc_html( $text );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return void
	 */
	function esc_html_e( $text, $domain = 'default' ) {
		unset( $domain );
		echo esc_html( $text );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function esc_attr__( $text, $domain = 'default' ) {
		unset( $domain );
		return esc_attr( $text );
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * @param string               $content Content.
	 * @param array<string,mixed> $allowed Allowed tags.
	 * @return string
	 */
	function wp_kses( $content, $allowed ) {
		$tags = '<' . implode( '><', array_keys( $allowed ) ) . '>';
		return strip_tags( (string) $content, $tags );
	}
}

function update_user_meta( $id, $key, $value ) {
	$GLOBALS['hardal_test']['user_meta'][ $id ][ $key ] = $value;
	return true;
}

function wp_create_nonce( $action ) {
	return 'test-' . $action;
}

function wp_verify_nonce( $nonce, $action ) {
	return wp_create_nonce( $action ) === $nonce;
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * @param string $str Raw text.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		$str = strip_tags( (string) $str );
		$str = preg_replace( '/%[a-f0-9]{2}/i', '', $str );
		$str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
		return trim( (string) $str );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * @param string $url       URL.
	 * @param int    $component parse_url component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		$parsed = parse_url( (string) $url, $component );
		if ( -1 === $component && false === $parsed ) {
			return false;
		}
		return $parsed;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 * @return true
	 */
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['hardal_test']['actions'][] = array(
			'hook'     => $hook,
			'callback' => $callback,
			'priority' => $priority,
			'args'     => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 * @return true
	 */
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['hardal_test']['filters'][] = array(
			'hook'     => $hook,
			'callback' => $callback,
			'priority' => $priority,
			'args'     => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * @param string $hook Hook.
	 * @return void
	 */
	function do_action( $hook ) {
		$args = func_get_args();
		array_shift( $args );
		$GLOBALS['hardal_test']['did_action'][] = $hook;
		$callbacks = array();
		foreach ( $GLOBALS['hardal_test']['actions'] as $action ) {
			if ( $action['hook'] === $hook && is_callable( $action['callback'] ) ) {
				$callbacks[ $action['priority'] ][] = $action;
			}
		}
		ksort( $callbacks );
		foreach ( $callbacks as $group ) {
			foreach ( $group as $action ) {
				call_user_func_array( $action['callback'], array_slice( $args, 0, $action['args'] ) );
			}
		}
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * @param string $hook  Hook.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value, ...$args ) {
		$GLOBALS['hardal_test']['applied_filters'][] = $hook;
		foreach ( $GLOBALS['hardal_test']['filters'] as $filter ) {
			if ( $filter['hook'] === $hook && is_callable( $filter['callback'] ) ) {
				$value = call_user_func( $filter['callback'], $value, ...array_slice( $args, 0, $filter['args'] - 1 ) );
			}
		}
		if ( isset( $GLOBALS['hardal_test']['filter_overrides'][ $hook ] ) ) {
			return $GLOBALS['hardal_test']['filter_overrides'][ $hook ];
		}
		return $value;
	}
}

if ( ! function_exists( '__return_true' ) ) {
	/**
	 * @return true
	 */
	function __return_true() {
		return true;
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	/**
	 * @param string $file File.
	 * @return string
	 */
	function plugin_basename( $file ) {
		unset( $file );
		return 'hardal-analytics/hardal-analytics.php';
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	/**
	 * @param string $path   Relative path.
	 * @param string $plugin Plugin file.
	 * @return string
	 */
	function plugins_url( $path = '', $plugin = '' ) {
		unset( $plugin );
		return 'https://example.com/wp-content/plugins/hardal-analytics/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	/**
	 * @param string $path Path.
	 * @return string
	 */
	function admin_url( $path = '' ) {
		return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * @param string $cap Capability.
	 * @return bool
	 */
	function current_user_can( $cap ) {
		if ( empty( $GLOBALS['hardal_test']['wp']['user_can'] ) ) {
			return false;
		}
		return 'manage_options' === $cap || ( 'unfiltered_html' === $cap && ! empty( $GLOBALS['hardal_test']['wp']['unfiltered_html'] ) );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $option  Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $option, $default = false ) {
		if ( array_key_exists( $option, $GLOBALS['hardal_test']['options'] ) ) {
			return $GLOBALS['hardal_test']['options'][ $option ];
		}
		return $default;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * @param string $option Option name.
	 * @return true
	 */
	function delete_option( $option ) {
		$GLOBALS['hardal_test']['deleted_options'][] = $option;
		unset( $GLOBALS['hardal_test']['options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'delete_blog_option' ) ) {
	/**
	 * @param int    $id     Site id.
	 * @param string $option Option name.
	 * @return true
	 */
	function delete_blog_option( $id, $option ) {
		$GLOBALS['hardal_test']['deleted_blog_options'][] = array( (int) $id, $option );
		return true;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	/**
	 * @return bool
	 */
	function is_multisite() {
		return ! empty( $GLOBALS['hardal_test']['wp']['multisite'] );
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	/**
	 * @param array<string,mixed> $args Query.
	 * @return array<int,mixed>
	 */
	function get_sites( $args = array() ) {
		unset( $args );
		return $GLOBALS['hardal_test']['wp']['sites'];
	}
}

if ( ! function_exists( 'add_settings_error' ) ) {
	/**
	 * @param string $setting Setting.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param string $type    Type.
	 * @return void
	 */
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['hardal_test']['errors'][] = array(
			'setting' => $setting,
			'code'    => $code,
			'message' => $message,
			'type'    => $type,
		);
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	/** @return bool */
	function is_admin() {
		return ! empty( $GLOBALS['hardal_test']['wp']['is_admin'] );
	}
}

if ( ! function_exists( 'is_customize_preview' ) ) {
	/** @return bool */
	function is_customize_preview() {
		return ! empty( $GLOBALS['hardal_test']['wp']['is_customize_preview'] );
	}
}

if ( ! function_exists( 'is_preview' ) ) {
	/** @return bool */
	function is_preview() {
		return ! empty( $GLOBALS['hardal_test']['wp']['is_preview'] );
	}
}

if ( ! function_exists( 'is_feed' ) ) {
	/** @return bool */
	function is_feed() {
		return ! empty( $GLOBALS['hardal_test']['wp']['is_feed'] );
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	/** @return bool */
	function wp_doing_ajax() {
		return ! empty( $GLOBALS['hardal_test']['wp']['doing_ajax'] );
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	/** @return bool */
	function wp_doing_cron() {
		return ! empty( $GLOBALS['hardal_test']['wp']['doing_cron'] );
	}
}

if ( ! function_exists( 'wp_register_script' ) ) {
	/**
	 * @param string $handle    Handle.
	 * @param string $src       Source.
	 * @param array  $deps      Dependencies.
	 * @param mixed  $ver       Version.
	 * @param bool   $in_footer Footer.
	 * @return true
	 */
	function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
		$GLOBALS['hardal_test']['registered_scripts'][ $handle ] = array(
			'handle'    => $handle,
			'src'       => $src,
			'deps'      => $deps,
			'ver'       => $ver,
			'in_footer' => $in_footer,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	/**
	 * @param string $handle    Handle.
	 * @param string $src       Source.
	 * @param array  $deps      Dependencies.
	 * @param mixed  $ver       Version.
	 * @param bool   $in_footer Footer.
	 * @return true
	 */
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $in_footer = false ) {
		$GLOBALS['hardal_test']['enqueued_scripts'][] = array(
			'handle'    => $handle,
			'src'       => $src,
			'deps'      => $deps,
			'ver'       => $ver,
			'in_footer' => $in_footer,
		);
		if ( is_string( $src ) && '' !== $src ) {
			wp_register_script( $handle, $src, $deps, $ver, $in_footer );
		}
		return true;
	}
}

if ( ! function_exists( 'wp_script_add_data' ) ) {
	/**
	 * @param string $handle Handle.
	 * @param string $key    Key.
	 * @param mixed  $value  Value.
	 * @return true
	 */
	function wp_script_add_data( $handle, $key, $value ) {
		$GLOBALS['hardal_test']['script_data'][] = array(
			'handle' => $handle,
			'key'    => $key,
			'value'  => $value,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	/**
	 * @param string $handle Handle.
	 * @param string $src    Source.
	 * @param array  $deps   Dependencies.
	 * @param mixed  $ver    Version.
	 * @return true
	 */
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
		unset( $deps );
		$GLOBALS['hardal_test']['styles'][] = array(
			'handle' => $handle,
			'src'    => $src,
			'ver'    => $ver,
		);
		return true;
	}
}

if ( ! function_exists( 'add_options_page' ) ) {
	/**
	 * @param string   $page_title Page title.
	 * @param string   $menu_title Menu title.
	 * @param string   $capability Capability.
	 * @param string   $menu_slug  Slug.
	 * @param callable $callback   Callback.
	 * @return string
	 */
	function add_options_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '' ) {
		unset( $callback );
		$GLOBALS['hardal_test']['pages'][] = array(
			'page_title' => $page_title,
			'menu_title' => $menu_title,
			'capability' => $capability,
			'menu_slug'  => $menu_slug,
		);
		return 'settings_page_' . $menu_slug;
	}
}

if ( ! function_exists( 'register_setting' ) ) {
	/**
	 * @param string               $group Group.
	 * @param string               $name  Option.
	 * @param array<string,mixed> $args  Args.
	 * @return void
	 */
	function register_setting( $group, $name, $args = array() ) {
		$GLOBALS['hardal_test']['settings'][] = array(
			'group' => $group,
			'name'  => $name,
			'args'  => $args,
		);
	}
}

if ( ! function_exists( 'add_settings_section' ) ) {
	/**
	 * @param string   $id       Id.
	 * @param string   $title    Title.
	 * @param callable $callback Callback.
	 * @param string   $page     Page.
	 * @return void
	 */
	function add_settings_section( $id, $title, $callback, $page ) {
		$GLOBALS['hardal_test']['sections'][] = compact( 'id', 'title', 'callback', 'page' );
	}
}

if ( ! function_exists( 'add_settings_field' ) ) {
	/**
	 * @param string   $id       Id.
	 * @param string   $title    Title.
	 * @param callable $callback Callback.
	 * @param string   $page     Page.
	 * @param string   $section  Section.
	 * @return void
	 */
	function add_settings_field( $id, $title, $callback, $page, $section = 'default' ) {
		$GLOBALS['hardal_test']['fields'][] = compact( 'id', 'title', 'callback', 'page', 'section' );
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	/**
	 * @param string $group Group.
	 * @return void
	 */
	function settings_fields( $group ) {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $group . '-options' ) ) . '" />';
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '" />';
	}
}

if ( ! function_exists( 'do_settings_sections' ) ) {
	/**
	 * @param string $page Page.
	 * @return void
	 */
	function do_settings_sections( $page ) {
		foreach ( $GLOBALS['hardal_test']['sections'] as $section ) {
			if ( $section['page'] === $page && is_callable( $section['callback'] ) ) {
				call_user_func( $section['callback'] );
			}
		}
		foreach ( $GLOBALS['hardal_test']['fields'] as $field ) {
			if ( $field['page'] === $page && is_callable( $field['callback'] ) ) {
				call_user_func( $field['callback'] );
			}
		}
	}
}

if ( ! function_exists( 'settings_errors' ) ) {
	/**
	 * @return void
	 */
	function settings_errors() {
		echo '<!-- settings-errors -->';
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	/**
	 * @param string|null $text Label.
	 * @return void
	 */
	function submit_button( $text = null ) {
		echo esc_html( (string) $text );
	}
}

if ( ! function_exists( 'get_admin_page_title' ) ) {
	/**
	 * @return string
	 */
	function get_admin_page_title() {
		return 'Hardal Analytics';
	}
}

if ( ! function_exists( 'checked' ) ) {
	/**
	 * @param mixed $checked Checked value.
	 * @param mixed $current Current value.
	 * @param bool  $echo    Whether to echo.
	 * @return string
	 */
	function checked( $checked, $current = true, $echo = true ) {
		$result = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	/**
	 * @param string $message Message.
	 * @return void
	 */
	function wp_die( $message = '' ) {
		throw new Hardal_Test_Exit( (string) $message );
	}
}

$GLOBALS['hardal_tests'] = array();
hardal_test_reset();

require_once HARDAL_ANALYTICS_PATH . 'includes/interface-hardal-analytics-module.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-validator.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-tracker.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-consent.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-settings.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-uninstaller.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-items.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-products.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-module.php';
require_once HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-plugin.php';
