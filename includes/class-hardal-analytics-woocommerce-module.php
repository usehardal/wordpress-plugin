<?php
/**
 * Optional WooCommerce ecommerce events.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends view_item, add_to_cart, begin_checkout, and purchase through hrd.track.
 *
 * The storefront script is static. Product, cart, and order payloads are loaded
 * from uncached WooCommerce AJAX endpoints so a full-page cache cannot reuse one
 * visitor's cart or order.
 *
 * @since 1.1.0
 */
class Hardal_Analytics_WooCommerce_Module implements Hardal_Analytics_Module {

	/**
	 * Front-end script handle.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const SCRIPT_HANDLE = 'hardal-analytics-woocommerce';

	/**
	 * Whether this instance has attached its hooks.
	 *
	 * @since 1.1.0
	 * @var bool
	 */
	private $hooks_registered = false;

	/**
	 * Declare High-Performance Order Storage compatibility.
	 *
	 * WooCommerce fires before_woocommerce_init before plugins_loaded callbacks.
	 * The callback is registered when this file loads.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HARDAL_ANALYTICS_FILE, true );
	}

	/**
	 * Register the module on the core plugin action.
	 *
	 * @since 1.1.0
	 *
	 * @param Hardal_Analytics_Plugin $plugin Core plugin.
	 * @return void
	 */
	public static function register_with_plugin( $plugin ) {
		if ( $plugin instanceof Hardal_Analytics_Plugin ) {
			$plugin->register_module( new self() );
		}
	}

	/**
	 * Module id.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public function id() {
		return 'woocommerce';
	}

	/**
	 * Attach storefront hooks.
	 *
	 * @since 1.1.0
	 *
	 * @param Hardal_Analytics_Plugin $plugin Core plugin.
	 * @return void
	 */
	public function register_hooks( Hardal_Analytics_Plugin $plugin ) {
		unset( $plugin );
		if ( $this->hooks_registered ) {
			return;
		}
		$this->hooks_registered = true;

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_script' ), 20 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( $this, 'loop_add_to_cart_args' ), 10, 2 );

		add_action( 'woocommerce_remove_cart_item', array( $this, 'capture_removal' ), 10, 2 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'reset_removal' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'capture_form_add' ), 10, 4 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'reset_removal' ) );

		// WooCommerce names these wc-ajax hooks. They are not Hardal hooks.
		add_action( 'wc_ajax_hardal_analytics_view_item', array( $this, 'ajax_view_item' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_view_item', array( $this, 'ajax_view_item' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_add_to_cart', array( $this, 'ajax_add_to_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_add_to_cart', array( $this, 'ajax_add_to_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_begin_checkout', array( $this, 'ajax_begin_checkout' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_begin_checkout', array( $this, 'ajax_begin_checkout' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_purchase', array( $this, 'ajax_purchase' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_purchase', array( $this, 'ajax_purchase' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_view_cart', array( $this, 'ajax_view_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_view_cart', array( $this, 'ajax_view_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_remove_from_cart', array( $this, 'ajax_remove_from_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_remove_from_cart', array( $this, 'ajax_remove_from_cart' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_shipping_info', array( $this, 'ajax_shipping_info' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_shipping_info', array( $this, 'ajax_shipping_info' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_payment_info', array( $this, 'ajax_payment_info' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_payment_info', array( $this, 'ajax_payment_info' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_item_list', array( $this, 'ajax_item_list' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_item_list', array( $this, 'ajax_item_list' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_select_item', array( $this, 'ajax_select_item' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_select_item', array( $this, 'ajax_select_item' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_hardal_analytics_session', array( $this, 'ajax_session' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wc_ajax_nopriv_hardal_analytics_session', array( $this, 'ajax_session' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_action( 'wp_ajax_hardal_analytics_session', array( $this, 'ajax_session' ) );
		add_action( 'wp_ajax_nopriv_hardal_analytics_session', array( $this, 'ajax_session' ) );
	}

	/**
	 * Whether ecommerce events may run for this request.
	 *
	 * Requires WooCommerce, the settings switch, a valid tracker configuration,
	 * and a public front-end request. Missing woocommerce_enabled defaults to on
	 * so an upgrade from the tracker-only release keeps the new events enabled.
	 *
	 * @since 1.1.0
	 *
	 * @param bool                $woocommerce_active WooCommerce is loaded.
	 * @param array<string,mixed> $settings           Plugin settings.
	 * @param array<string,mixed> $context            Request context from the tracker.
	 * @return bool
	 */
	public static function is_active( $woocommerce_active, array $settings, array $context ) {
		if ( ! $woocommerce_active ) {
			return false;
		}
		$enabled = array_key_exists( 'woocommerce_enabled', $settings )
			? Hardal_Analytics_Validator::to_bool( $settings['woocommerce_enabled'] )
			: true;
		if ( ! $enabled ) {
			return false;
		}
		if ( null === Hardal_Analytics_Validator::resolve( $settings ) ) {
			return false;
		}
		return Hardal_Analytics_Tracker::should_inject( $context );
	}

	/**
	 * Active state for the current WordPress request.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public static function is_active_for_request() {
		return self::is_active(
			class_exists( 'WooCommerce' ),
			Hardal_Analytics_Settings::get(),
			Hardal_Analytics_Tracker::current_request_context()
		);
	}

	/**
	 * Load the storefront script for commerce events or consented identify.
	 *
	 * Missing identify_enabled defaults to on so existing installs keep the new behavior.
	 *
	 * @since 1.2.0
	 *
	 * @param bool                $woocommerce_active WooCommerce is loaded.
	 * @param array<string,mixed> $settings           Plugin settings.
	 * @param array<string,mixed> $context            Request context.
	 * @return bool
	 */
	public static function should_enqueue_script( $woocommerce_active, array $settings, array $context ) {
		if ( null === Hardal_Analytics_Validator::resolve( $settings ) ) {
			return false;
		}
		if ( ! Hardal_Analytics_Tracker::should_inject( $context ) ) {
			return false;
		}
		$commerce = $woocommerce_active && self::setting_flag( $settings, 'woocommerce_enabled' );
		$identify = self::setting_flag( $settings, 'identify_enabled' );
		return $commerce || $identify;
	}

	/**
	 * Boolean setting, defaulting to on when the key was never saved.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @param string              $key      Setting key.
	 * @return bool
	 */
	public static function setting_flag( array $settings, $key ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return true;
		}
		return Hardal_Analytics_Validator::to_bool( $settings[ $key ] );
	}

	/**
	 * Enqueue the storefront event script when the module is active.
	 *
	 * The file is identical for every visitor. Payloads are requested separately.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function enqueue_script() {
		$settings = Hardal_Analytics_Settings::get();
		$active   = class_exists( 'WooCommerce' );
		if ( ! self::should_enqueue_script( $active, $settings, Hardal_Analytics_Tracker::current_request_context() ) ) {
			return;
		}

		add_filter(
			'wp_script_attributes',
			static function ( $attributes ) use ( $active, $settings ) {
				if ( isset( $attributes['id'] ) && self::SCRIPT_HANDLE . '-js' === $attributes['id'] ) {
					$attributes['data-hardal-home'] = home_url( '/' );
					if ( $active ) {
						$attributes['data-hardal-order-received'] = get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' );
					} else {
						$attributes['data-hardal-admin-ajax'] = admin_url( 'admin-ajax.php' );
					}
					if ( ! $active || ! self::setting_flag( $settings, 'woocommerce_enabled' ) ) {
						$attributes['data-hardal-commerce'] = 'off';
					}
				}
				return $attributes;
			}
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/woocommerce-events.js', HARDAL_ANALYTICS_FILE ),
			array(),
			HARDAL_ANALYTICS_VERSION,
			true
		);
	}

	/**
	 * Add catalog data attributes to loop add-to-cart buttons.
	 *
	 * The attributes describe the product, not the visitor, so a cached shop
	 * page stays the same for everyone.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string,mixed> $args    Button arguments.
	 * @param object              $product Product.
	 * @return array<string,mixed>
	 */
	public function loop_add_to_cart_args( $args, $product ) {
		if ( ! self::is_active_for_request() || ! is_array( $args ) ) {
			return $args;
		}
		if ( ! isset( $args['attributes'] ) || ! is_array( $args['attributes'] ) ) {
			$args['attributes'] = array();
		}

		$args['attributes'] = array_merge( $args['attributes'], self::button_attributes( $product ) );

		return $args;
	}

	/**
	 * Catalog data attributes for an add-to-cart control.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product.
	 * @return array<string,string>
	 */
	public static function button_attributes( $product ) {
		$item       = Hardal_Analytics_WooCommerce_Items::item_from_product( $product, 1, null );
		$attributes = array(
			'data-hardal-item-id'   => (string) $item['item_id'],
			'data-hardal-item-name' => (string) $item['item_name'],
			'data-hardal-price'     => (string) $item['price'],
			'data-hardal-currency'  => Hardal_Analytics_WooCommerce_Items::store_currency(),
		);
		if ( isset( $item['item_category'] ) ) {
			$attributes['data-hardal-item-category'] = (string) $item['item_category'];
		}
		if ( isset( $item['item_brand'] ) ) {
			$attributes['data-hardal-item-brand'] = (string) $item['item_brand'];
		}
		return $attributes;
	}

	/**
	 * JSON view_item for a public product id.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function ajax_view_item() {
		$product_id = absint( $this->request_value( 'product_id' ) );
		$product    = $this->public_product( $product_id );
		$event      = null;
		$payload    = null;
		if ( $product && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::view_item( $product, Hardal_Analytics_WooCommerce_Items::store_currency() );
			$event   = 'view_item';
		}
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * JSON add_to_cart for a product or selected variation.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function ajax_add_to_cart() {
		$variation_id = absint( $this->request_value( 'variation_id' ) );
		$product_id   = absint( $this->request_value( 'product_id' ) );
		$quantity     = absint( $this->request_value( 'quantity' ) );
		$product      = $this->public_product( $variation_id > 0 ? $variation_id : $product_id );
		$event        = null;
		$payload      = null;
		if ( $product && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, $quantity, Hardal_Analytics_WooCommerce_Items::store_currency() );
			$event   = 'add_to_cart';
		}
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * JSON begin_checkout for the current cart.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function ajax_begin_checkout() {
		$this->request_value( 'currency' );
		$event   = null;
		$payload = null;
		$cart    = null;
		if ( function_exists( 'WC' ) ) {
			$woocommerce = WC();
			if ( is_object( $woocommerce ) && isset( $woocommerce->cart ) ) {
				$cart = $woocommerce->cart;
			}
		}
		if ( $cart && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::begin_checkout( $cart, Hardal_Analytics_WooCommerce_Items::store_currency() );
			$event   = 'begin_checkout';
		}
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * JSON purchase for an order-received URL, once per order.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function ajax_purchase() {
		$order_id = absint( $this->request_value( 'order_id' ) );
		$key      = $this->request_value( 'key' );
		$event    = null;
		$payload  = null;
		$order    = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( $order && $this->endpoint_settings_allow() && Hardal_Analytics_WooCommerce_Items::order_key_matches( $order, $key ) ) {
			$payload = Hardal_Analytics_WooCommerce_Items::claim_purchase( $order );
			if ( null !== $payload ) {
				$event = 'purchase';
			}
		}
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * JSON view_cart for the current cart.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_view_cart() {
		$this->send_cart_event( 'view_cart' );
	}

	/**
	 * Build the same payload before a click or during WooCommerce removal.
	 *
	 * @param object $cart WooCommerce cart.
	 * @param string $key Cart line key.
	 * @return array|null
	 */
	private function removal_payload( $cart, $key ) {
		$lines = $cart->get_cart();
		if ( ! isset( $lines[ $key ] ) ) {
			return null;
		}
		return Hardal_Analytics_WooCommerce_Items::remove_from_cart(
			$lines[ $key ],
			Hardal_Analytics_WooCommerce_Items::store_currency(),
			Hardal_Analytics_WooCommerce_Items::coupon_codes( $cart )
		);
	}

	/**
	 * Preserve the priced line before WooCommerce drops its product object.
	 *
	 * @param string $key  Cart line key.
	 * @param object $cart WooCommerce cart.
	 */
	public function capture_removal( $key, $cart ) {
		if ( ! $this->endpoint_settings_allow() || ! isset( WC()->session ) ) {
			return;
		}
		$pending = WC()->session->get( 'hardal_removals', array() );
		// A classic click may already have reported this live line.
		if ( true === ( $pending[ $key ] ?? null ) ) {
			unset( $pending[ $key ] );
		} else {
			$pending[ $key ] = $this->removal_payload( $cart, $key );
		}
		WC()->session->set( 'hardal_removals', array_slice( $pending, -50, null, true ) );
	}

	/**
	 * A restored or re-added line can be removed again.
	 *
	 * @param string $key Cart line key.
	 */
	public function reset_removal( $key ) {
		if ( ! isset( WC()->session ) || ! $this->endpoint_settings_allow() ) {
			return;
		}
		$pending = WC()->session->get( 'hardal_removals', array() );
		if ( isset( $pending[ $key ] ) ) {
			unset( $pending[ $key ] );
			WC()->session->set( 'hardal_removals', $pending );
		}
	}

	/**
	 * JSON remove_from_cart for one cart line.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_remove_from_cart() {
		$key     = $this->request_value( 'cart_item_key' );
		$cart    = $this->current_cart();
		$payload = null;
		if ( $cart && $key && $this->endpoint_settings_allow() ) {
			$session = WC()->session ?? null;
			$pending = $session ? $session->get( 'hardal_removals', array() ) : array();
			if ( true !== ( $pending[ $key ] ?? null ) ) {
				$payload = $this->removal_payload( $cart, $key );
				if ( $payload ) {
					$pending[ $key ] = true;
				} else {
					$payload = $pending[ $key ] ?? null;
					unset( $pending[ $key ] );
				}
				if ( $session ) {
					$session->set( 'hardal_removals', $pending );
				}
			}
		}
		$this->send_event( $payload ? 'remove_from_cart' : null, $payload );
	}

	/**
	 * JSON add_shipping_info for the selected shipping method.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_shipping_info() {
		$tier    = $this->request_value( 'shipping_tier' );
		$cart    = $this->current_cart();
		$event   = null;
		$payload = null;
		if ( $cart && '' !== $tier && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::add_shipping_info( $cart, Hardal_Analytics_WooCommerce_Items::store_currency(), $tier );
			$event   = 'add_shipping_info';
		}
		$this->send_event( $event, $payload );
	}

	/**
	 * JSON add_payment_info for the selected payment method.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_payment_info() {
		$type    = $this->request_value( 'payment_type' );
		$cart    = $this->current_cart();
		$event   = null;
		$payload = null;
		if ( $cart && '' !== $type && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::add_payment_info( $cart, Hardal_Analytics_WooCommerce_Items::store_currency(), $type );
			$event   = 'add_payment_info';
		}
		$this->send_event( $event, $payload );
	}

	/**
	 * JSON view_item_list for product ids already visible on the page.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_item_list() {
		$ids       = $this->id_list( $this->request_value( 'product_ids' ) );
		$list_id   = $this->request_value( 'item_list_id' );
		$list_name = $this->request_value( 'item_list_name' );
		$products  = $this->products_from_ids( $ids );
		$event     = null;
		$payload   = null;
		if ( $this->endpoint_settings_allow() && $products ) {
			$payload = Hardal_Analytics_WooCommerce_Items::view_item_list( $products, $list_id, $list_name );
			$event   = 'view_item_list';
		}
		$this->send_event( $event, $payload );
	}

	/**
	 * JSON select_item for one product in a list.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_select_item() {
		$product_id = absint( $this->request_value( 'product_id' ) );
		$index      = absint( $this->request_value( 'index' ) );
		$list_id    = $this->request_value( 'item_list_id' );
		$list_name  = $this->request_value( 'item_list_name' );
		$product    = $this->public_product( $product_id );
		$event      = null;
		$payload    = null;
		if ( $product && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::select_item( $product, $list_id, $list_name, $index );
			$event   = 'select_item';
		}
		$this->send_event( $event, $payload );
	}

	/**
	 * Minimal cart snapshot for Blocks events without line details.
	 *
	 * @return array
	 */
	private function cart_snapshot() {
		$cart  = $this->current_cart();
		$items = array();
		if ( $cart && $this->endpoint_settings_allow() ) {
			foreach ( $cart->get_cart() as $key => $line ) {
				$items[ $key ] = array(
					'product_id'   => $line['product_id'],
					'variation_id' => $line['variation_id'] ?? 0,
					'quantity'     => $line['quantity'],
				);
			}
		}
		return $items;
	}

	/**
	 * Confirm only the submitted product, excluding AJAX and Store API adds.
	 *
	 * @param string $key          Cart line key.
	 * @param int    $product_id   Product ID.
	 * @param int    $quantity     Added quantity.
	 * @param int    $variation_id Variation ID.
	 * @return void
	 */
	public function capture_form_add( $key, $product_id, $quantity, $variation_id ) {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! isset( WC()->session, WC()->cart ) ) {
			return;
		}
		$token = $this->request_value( 'hardal_form_add' );
		if ( ! preg_match( '/^[a-z0-9]{1,32}$/', $token ) || ! $this->endpoint_settings_allow() ) {
			return;
		}
		if ( (int) $this->request_value( 'add-to-cart' ) !== (int) $product_id || (int) $this->request_value( 'variation_id' ) !== (int) $variation_id ) {
			return;
		}
		$product = WC()->cart->get_cart()[ $key ]['data'] ?? null;
		if ( ! $product ) {
			return;
		}
		$pending           = WC()->session->get( 'hardal_form_adds', array() );
		$pending[ $token ] = array(
			'expires' => time() + 300,
			'payload' => Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, $quantity, Hardal_Analytics_WooCommerce_Items::store_currency() ),
		);
		WC()->session->set( 'hardal_form_adds', array_slice( $pending, -20, null, true ) );
	}

	/**
	 * Consume this navigation's confirmation and discard expired entries.
	 *
	 * @return array|null
	 */
	private function consume_form_add() {
		if ( ! $this->endpoint_settings_allow() || ! isset( WC()->session ) ) {
			return null;
		}
		$pending = WC()->session->get( 'hardal_form_adds', array() );
		if ( ! $pending ) {
			return null;
		}
		$token   = $this->request_value( 'hardal_form_add' );
		$payload = null;
		$count   = count( $pending );
		foreach ( $pending as $key => $entry ) {
			if ( $entry['expires'] <= time() ) {
				unset( $pending[ $key ] );
			} elseif ( (string) $key === $token ) {
				$payload = $entry['payload'];
				unset( $pending[ $key ] );
			}
		}
		if ( count( $pending ) !== $count ) {
			WC()->session->set( 'hardal_form_adds', $pending );
		}
		return $payload;
	}

	/**
	 * JSON session: consented identify traits and one-time login or signup events.
	 *
	 * Identity is returned only to the authenticated request. It is never printed
	 * into the page HTML.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_session() {
		if ( '1' === $this->request_value( 'cart_only' ) ) {
			wp_send_json_success( array( 'cart' => $this->cart_snapshot() ) );
			return;
		}
		$user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$events   = array();
		$identify = null;
		if ( $user_id > 0 ) {
			if ( $this->endpoint_settings_allow() ) {
				$events = self::consume_user_events( $user_id );
			} else {
				self::discard_user_events( $user_id );
			}
			if ( $this->identify_allowed() ) {
				$identify = self::identity_for_user( $user_id );
			}
		}
		$add = $this->consume_form_add();
		if ( $add ) {
			$events[] = array(
				'event'   => 'add_to_cart',
				'payload' => $add,
			);
		}
		wp_send_json_success(
			array(
				'identify' => $identify,
				'events'   => $events,
				'cart'     => $this->cart_snapshot(),
			)
		);
	}

	/**
	 * Remember a front-end login so the next page can emit it once.
	 *
	 * @since 1.2.0
	 *
	 * @param string $user_login User login. Unused.
	 * @param object $user       User object.
	 * @return void
	 */
	public static function on_login( $user_login, $user ) {
		unset( $user_login );
		$user_id = ( is_object( $user ) && isset( $user->ID ) ) ? (int) $user->ID : 0;
		self::mark_user_flag( $user_id, '_hardal_pending_login' );
	}

	/**
	 * Remember account registration so the next page can emit sign_up once.
	 *
	 * @since 1.2.0
	 *
	 * @param int $customer_id New customer id.
	 * @return void
	 */
	public static function on_created_customer( $customer_id ) {
		self::mark_user_flag( (int) $customer_id, '_hardal_pending_signup' );
	}

	/**
	 * Identify payload for a user id. Empty traits are omitted.
	 *
	 * @since 1.2.0
	 *
	 * @param int $user_id User id.
	 * @return array<string,mixed>|null
	 */
	public static function identity_for_user( $user_id ) {
		if ( $user_id < 1 || ! function_exists( 'get_userdata' ) ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}
		$email = self::user_meta_value( $user_id, 'billing_email' );
		if ( '' === $email && isset( $user->user_email ) ) {
			$email = (string) $user->user_email;
		}
		$first = self::user_meta_value( $user_id, 'billing_first_name' );
		if ( '' === $first && isset( $user->first_name ) ) {
			$first = (string) $user->first_name;
		}
		$last = self::user_meta_value( $user_id, 'billing_last_name' );
		if ( '' === $last && isset( $user->last_name ) ) {
			$last = (string) $user->last_name;
		}
		return Hardal_Analytics_WooCommerce_Items::identity(
			$user_id,
			array(
				'email'     => $email,
				'firstName' => $first,
				'lastName'  => $last,
				'phone'     => self::user_meta_value( $user_id, 'billing_phone' ),
				'city'      => self::user_meta_value( $user_id, 'billing_city' ),
				'state'     => self::user_meta_value( $user_id, 'billing_state' ),
				'zip'       => self::user_meta_value( $user_id, 'billing_postcode' ),
				'country'   => self::user_meta_value( $user_id, 'billing_country' ),
			)
		);
	}

	/**
	 * Settings allow ecommerce collection, ignoring the AJAX request flag.
	 *
	 * These requests are AJAX by definition. The public page that calls them
	 * has already passed the front-end guard before this script was enqueued.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	private function endpoint_settings_allow() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}
		$settings = Hardal_Analytics_Settings::get();
		$enabled  = array_key_exists( 'woocommerce_enabled', $settings )
			? Hardal_Analytics_Validator::to_bool( $settings['woocommerce_enabled'] )
			: true;
		return $enabled && null !== Hardal_Analytics_Validator::resolve( $settings );
	}

	/**
	 * Send a cart-shaped event.
	 *
	 * @since 1.2.0
	 *
	 * @param string $event Event name.
	 * @return void
	 */
	private function send_cart_event( $event ) {
		$this->request_value( 'nonce' );
		$cart    = $this->current_cart();
		$payload = null;
		$name    = null;
		if ( $cart && $this->endpoint_settings_allow() ) {
			if ( 'view_cart' === $event ) {
				$payload = Hardal_Analytics_WooCommerce_Items::view_cart( $cart, Hardal_Analytics_WooCommerce_Items::store_currency() );
			} else {
				$payload = Hardal_Analytics_WooCommerce_Items::begin_checkout( $cart, Hardal_Analytics_WooCommerce_Items::store_currency() );
			}
			$name = $event;
		}
		$this->send_event( $name, $payload );
	}

	/**
	 * Current WooCommerce cart, or null.
	 *
	 * @since 1.2.0
	 *
	 * @return object|null
	 */
	private function current_cart() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$woocommerce = WC();
		if ( is_object( $woocommerce ) && isset( $woocommerce->cart ) ) {
			return $woocommerce->cart;
		}
		return null;
	}

	/**
	 * JSON success envelope used by every storefront endpoint.
	 *
	 * @since 1.2.0
	 *
	 * @param string|null              $event   Event name.
	 * @param array<string,mixed>|null $payload Payload.
	 * @return void
	 */
	private function send_event( $event, $payload ) {
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * Product ids from a comma-separated list.
	 *
	 * @since 1.2.0
	 *
	 * @param string $raw Raw ids.
	 * @return int[]
	 */
	private function id_list( $raw ) {
		$ids = array();
		foreach ( explode( ',', (string) $raw ) as $part ) {
			$id = absint( $part );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Load a publicly readable product for a visitor-supplied ID.
	 *
	 * @since 1.2.0
	 *
	 * @param int $id Product or variation ID.
	 * @return WC_Product|null
	 */
	private function public_product( $id ) {
		if ( ! $id || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product || 'publish' !== $product->get_status() || '' !== get_post_field( 'post_password', $id, 'raw' ) ) {
			return null;
		}

		$catalog_product = $product;
		if ( $product->is_type( 'variation' ) ) {
			$parent_id       = $product->get_parent_id();
			$catalog_product = $parent_id ? wc_get_product( $parent_id ) : null;
			if ( ! $catalog_product || 'publish' !== $catalog_product->get_status() || '' !== get_post_field( 'post_password', $parent_id, 'raw' ) ) {
				return null;
			}
		}
		return 'hidden' === $catalog_product->get_catalog_visibility() ? null : $product;
	}

	/**
	 * Load products in the given order.
	 *
	 * @since 1.2.0
	 *
	 * @param int[] $ids Product ids.
	 * @return object[]
	 */
	private function products_from_ids( array $ids ) {
		$products = array();
		foreach ( $ids as $id ) {
			$product = $this->public_product( $id );
			if ( $product ) {
				$products[] = $product;
			}
		}
		return $products;
	}

	/**
	 * Whether identify may return traits for this authenticated request.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	private function identify_allowed() {
		$settings = Hardal_Analytics_Settings::get();
		return self::setting_flag( $settings, 'identify_enabled' ) && null !== Hardal_Analytics_Validator::resolve( $settings );
	}

	/**
	 * Read and clear one-time account events.
	 *
	 * @since 1.2.0
	 *
	 * @param int $user_id User id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function consume_user_events( $user_id ) {
		$flags  = array(
			'signup' => self::user_meta_value( $user_id, '_hardal_pending_signup' ),
			'login'  => self::user_meta_value( $user_id, '_hardal_pending_login' ),
		);
		$events = Hardal_Analytics_WooCommerce_Items::consume_account_flags( $flags );
		if ( '' === $flags['signup'] ) {
			self::delete_user_flag( $user_id, '_hardal_pending_signup' );
		}
		if ( '' === $flags['login'] ) {
			self::delete_user_flag( $user_id, '_hardal_pending_login' );
		}
		return $events;
	}

	/**
	 * Drop pending account events without emitting them.
	 *
	 * @since 1.2.0
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	private static function discard_user_events( $user_id ) {
		self::delete_user_flag( $user_id, '_hardal_pending_signup' );
		self::delete_user_flag( $user_id, '_hardal_pending_login' );
	}

	/**
	 * Store a one-time account flag.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	private static function mark_user_flag( $user_id, $key ) {
		if ( $user_id < 1 || ! function_exists( 'update_user_meta' ) ) {
			return;
		}
		update_user_meta( $user_id, $key, '1' );
	}

	/**
	 * Delete a one-time account flag.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	private static function delete_user_flag( $user_id, $key ) {
		if ( $user_id < 1 || ! function_exists( 'delete_user_meta' ) ) {
			return;
		}
		delete_user_meta( $user_id, $key );
	}

	/**
	 * One user meta value as a string.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return string
	 */
	private static function user_meta_value( $user_id, $key ) {
		if ( ! function_exists( 'get_user_meta' ) ) {
			return '';
		}
		$value = get_user_meta( $user_id, $key, true );
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}
		return trim( (string) $value );
	}

	/**
	 * Read one storefront request field.
	 *
	 * A nonce is verified when present. Cached pages do not embed a per-visitor
	 * nonce; purchase requests are authorized by the order key instead.
	 *
	 * @since 1.1.0
	 *
	 * @param string $key Request key.
	 * @return string
	 */
	private function request_value( $key ) {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$valid = wp_verify_nonce( $nonce, 'hardal_analytics_woocommerce' );
		if ( '' !== $nonce && ! $valid ) {
			return '';
		}
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
	}
}

add_action( 'before_woocommerce_init', array( 'Hardal_Analytics_WooCommerce_Module', 'declare_compatibility' ) );
add_action( 'hardal_analytics_register_modules', array( 'Hardal_Analytics_WooCommerce_Module', 'register_with_plugin' ) );
add_action( 'wp_login', array( 'Hardal_Analytics_WooCommerce_Module', 'on_login' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
add_action( 'woocommerce_created_customer', array( 'Hardal_Analytics_WooCommerce_Module', 'on_created_customer' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
