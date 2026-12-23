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
 * Sends storefront events through the browser.
 *
 * Render initial events with the page. Only subsequent interactions use AJAX.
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
	 * Empty response for private event requests from an untrusted origin or method.
	 */
	private const EMPTY_EVENT = array(
		'event'   => null,
		'payload' => null,
	);

	/**
	 * Catalog data shared by page rendering and interactive lookups.
	 *
	 * @var Hardal_Analytics_WooCommerce_Products
	 */
	private $products;

	/**
	 * Whether this instance has attached its hooks.
	 *
	 * @since 1.1.0
	 * @var bool
	 */
	private $hooks_registered = false;

	/**
	 * Product being added through the Store API.
	 *
	 * @var int
	 */
	private $store_product = 0;

	/**
	 * Cart increments awaiting recalculated totals.
	 *
	 * @var array
	 */
	private $increments = array();

	/**
	 * Grouped additions and classic cart edits awaiting final totals.
	 *
	 * @var array
	 */
	private $deferred = array();

	/**
	 * Account indexes for users issued a login cookie during this request.
	 *
	 * @var array
	 */
	private static $issued_sessions = array();

	/**
	 * Site-local registration awaiting its first authenticated session.
	 *
	 * @var string
	 */
	const REGISTRATION_PREFIX = 'hardal_analytics_registration_';

	/**
	 * Collect products for this request only.
	 */
	public function __construct() {
		$this->products = new Hardal_Analytics_WooCommerce_Products();
	}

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

		add_action( 'template_redirect', array( $this, 'protect_page' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_script' ), 20 );
		add_action( 'woocommerce_before_cart_table', array( $this, 'render_classic_cart' ) );
		add_action( 'woocommerce_cart_is_empty', array( $this, 'render_classic_cart' ) );
		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', array( $this, 'capture_quantity_edit' ), 10, 4 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'capture_deferred' ) );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'capture_removal' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'capture_restoration' ), 30, 2 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'capture_form_add' ), 100, 4 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( $this, 'store_add_started' ) );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'remember_increment' ), 10, 4 );
		add_action( 'woocommerce_cart_item_set_quantity', array( $this, 'capture_increment' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'remember_checkout_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remember_checkout_order' ) );

		// WooCommerce dispatches the same wc-ajax hook for customers and guests.
		add_action( 'wc_ajax_hardal_analytics_view_item', array( $this, 'ajax_view_item' ) );
		add_action( 'wc_ajax_hardal_analytics_begin_checkout', array( $this, 'ajax_begin_checkout' ) );
		add_action( 'wc_ajax_hardal_analytics_item_list', array( $this, 'ajax_item_list' ) );
		add_action( 'wc_ajax_hardal_analytics_session', array( $this, 'ajax_session' ) );
		add_action( 'wc_ajax_hardal_analytics_purchase_sent', array( $this, 'ajax_purchase_sent' ) );
		add_action( 'wc_ajax_hardal_analytics_paid_purchase', array( $this, 'ajax_paid_purchase' ) );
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
		return $woocommerce_active && self::setting_flag( $settings, 'woocommerce_enabled' )
			&& null !== Hardal_Analytics_Validator::resolve( $settings )
			&& Hardal_Analytics_Tracker::should_inject( $context );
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
	 * Load lead tracking on every public page that receives the tracker.
	 *
	 * @since 1.2.0
	 *
	 * @param bool                $woocommerce_active Retained for backwards compatibility.
	 * @param array<string,mixed> $settings           Plugin settings.
	 * @param array<string,mixed> $context            Request context.
	 * @return bool
	 */
	public static function should_enqueue_script( $woocommerce_active, array $settings, array $context ) {
		unset( $woocommerce_active );
		return null !== Hardal_Analytics_Validator::resolve( $settings )
			&& Hardal_Analytics_Tracker::should_inject( $context );
	}

	/**
	 * Boolean setting with its default when the key was never saved.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @param string              $key      Setting key.
	 * @return bool
	 */
	public static function setting_flag( array $settings, $key ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return Hardal_Analytics_Settings::defaults()[ $key ] ?? false;
		}
		return Hardal_Analytics_Validator::to_bool( $settings[ $key ] );
	}

	/**
	 * Enqueue the storefront event script with the tracker.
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

		$commerce = $active && self::setting_flag( $settings, 'woocommerce_enabled' );
		add_filter(
			'wp_script_attributes',
			function ( $attributes ) use ( $commerce, $settings ) {
				if ( isset( $attributes['id'] ) && self::SCRIPT_HANDLE . '-js' === $attributes['id'] ) {
					global $wp_rewrite;
					$attributes['data-hardal-home']        = home_url( '/' );
					$attributes['data-hardal-search-base'] = $wp_rewrite->search_base ?? 'search';
					if ( ! $commerce ) {
						$attributes['data-hardal-commerce'] = 'off';
					}
					$attributes['data-hardal-page'] = wp_json_encode( $this->page_data( $commerce, $settings['identify_enabled'] ), JSON_HEX_AMP );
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
	 * Capture product loops before block themes render and protect private HTML.
	 */
	public function protect_page() {
		$settings = Hardal_Analytics_Settings::get();
		if ( ! self::should_enqueue_script( class_exists( 'WooCommerce' ), $settings, Hardal_Analytics_Tracker::current_request_context() ) ) {
			return;
		}
		$commerce = class_exists( 'WooCommerce' ) && $settings['woocommerce_enabled'];
		if ( $commerce ) {
			$this->products->collect();
		}
		$account = get_current_user_id() && ( $commerce || $settings['identify_enabled'] );
		$store   = $commerce && ( is_cart() || is_checkout() || is_order_received_page() || ( isset( WC()->session ) && WC()->session->has_session() ) );
		if ( ! $account && ! $store ) {
			return;
		}
		if ( function_exists( 'wc_nocache_headers' ) ) {
			wc_nocache_headers();
		} else {
			nocache_headers();
		}
	}

	/**
	 * Consume account events only on the next authenticated page.
	 *
	 * @param bool $commerce Store tracking enabled.
	 * @param bool $identify Identification enabled.
	 * @return array
	 */
	private function page_data( $commerce, $identify ) {
		$page = array( 'events' => array() );
		$user = get_current_user_id();
		if ( $user && ( $commerce || $identify ) ) {
			$key     = self::account_index( $user );
			$account = get_transient( $key );
			if ( $account && delete_transient( $key ) ) {
				if ( $identify ) {
					$page['identify'] = self::identity_for_user( $user );
				}
				if ( $commerce ) {
					$page['events'] = $account;
				}
			}
		}
		if ( ! $commerce ) {
			return $page;
		}

		$page['nonce']    = wp_create_nonce( 'hardal_analytics_woocommerce' );
		$page['events']   = array_merge( $page['events'], $this->take_events() );
		$currency         = Hardal_Analytics_WooCommerce_Items::store_currency();
		$page['products'] = $this->products->payloads( $currency );

		if ( is_order_received_page() ) {
			$event   = 'purchase';
			$id      = get_query_var( 'order-received' );
			$order   = $this->viewable_order( $id, $this->request_value( 'key' ) );
			$payload = $order ? Hardal_Analytics_WooCommerce_Items::purchase( $order ) : null;
			if ( $payload ) {
				// The page reports the order back once the tracker has taken the event.
				$page['order'] = (int) $id;
			} elseif ( $order && $order->has_status( 'pending' ) ) {
				// The page asks for the purchase until the gateway confirms payment.
				$page['pending_order'] = (int) $id;
			}
		} elseif ( isset( WC()->cart ) && is_cart() ) {
			$event   = 'view_cart';
			$payload = Hardal_Analytics_WooCommerce_Items::view_cart( WC()->cart, $currency );
		} elseif ( isset( WC()->cart ) && is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) ) {
			$event   = 'begin_checkout';
			$payload = Hardal_Analytics_WooCommerce_Items::begin_checkout( WC()->cart, $currency );
		}
		if ( ! empty( $payload['items'] ) && Hardal_Analytics_WooCommerce_Items::valid_currency( $payload['currency'] ) ) {
			$page['events'][] = compact( 'event', 'payload' );
		}
		return $page;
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
		$product    = $this->products->public_product( $product_id );
		$payload    = null;
		if ( $product && $this->endpoint_settings_allow() ) {
			$payload = Hardal_Analytics_WooCommerce_Items::view_item( $product, Hardal_Analytics_WooCommerce_Items::store_currency() );
		}
		$this->send_event( 'view_item', $payload );
	}

	/**
	 * JSON begin_checkout for the current cart.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function ajax_begin_checkout() {
		if ( ! $this->verify_private_request( self::EMPTY_EVENT ) ) {
			return;
		}
		$payload = null;
		if ( $this->endpoint_settings_allow() && isset( WC()->cart ) ) {
			$payload = Hardal_Analytics_WooCommerce_Items::begin_checkout( WC()->cart, Hardal_Analytics_WooCommerce_Items::store_currency() );
		}
		$this->send_event( 'begin_checkout', $payload );
	}

	/**
	 * Order the visitor may see, from its order-received ID and order key.
	 *
	 * @param mixed  $id  Order ID.
	 * @param string $key Order key.
	 * @return object|null
	 */
	private function viewable_order( $id, $key ) {
		if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) || '' === $key ) {
			return null;
		}
		$id    = (int) $id;
		$order = wc_get_order( $id );
		if ( Hardal_Analytics_WooCommerce_Items::order_key_matches( $order, $key ) && $this->can_view_order( $id, $order ) ) {
			return $order;
		}
		return null;
	}

	/**
	 * JSON purchase for an order shown as received once it is paid, else no event.
	 *
	 * Does not mark the order; the page reports it once the tracker takes it.
	 */
	public function ajax_paid_purchase() {
		if ( ! $this->verify_private_request( self::EMPTY_EVENT ) ) {
			return;
		}
		$payload = null;
		if ( $this->endpoint_settings_allow() ) {
			$order   = $this->viewable_order( $this->request_value( 'order_id' ), $this->request_value( 'key' ) );
			$payload = $order ? Hardal_Analytics_WooCommerce_Items::purchase( $order ) : null;
		}
		$this->send_event( 'purchase', $payload );
	}

	/**
	 * Mark a purchase sent once the order-received page has handed it to the tracker.
	 *
	 * Until then every view of that page sends the purchase again.
	 */
	public function ajax_purchase_sent() {
		if ( ! $this->verify_private_request( array() ) ) {
			return;
		}
		if ( $this->endpoint_settings_allow() ) {
			$order = $this->viewable_order( $this->request_value( 'order_id' ), $this->request_value( 'key' ) );
			if ( $order && Hardal_Analytics_WooCommerce_Items::should_track_purchase( $order ) ) {
				Hardal_Analytics_WooCommerce_Items::mark_purchase_served( $order );
			}
		}
		wp_send_json_success( array() );
	}

	/**
	 * Keep the guest order ID when WooCommerce clears its cart session fields.
	 *
	 * @param int|object $order Classic checkout order ID or Store API order.
	 */
	public function remember_checkout_order( $order ) {
		if ( isset( WC()->session ) && ! get_current_user_id() && $this->endpoint_settings_allow() ) {
			$id = is_object( $order ) ? $order->get_id() : $order;
			WC()->session->set( 'hardal_analytics_checkout_order', (int) $id );
		}
	}

	/**
	 * Require the signed-in owner, or a recent guest order or its checkout session.
	 *
	 * @param int    $id    Order ID.
	 * @param object $order Order with a matching key.
	 * @return bool
	 */
	private function can_view_order( $id, $order ) {
		$owner = (int) $order->get_customer_id();
		$user  = get_current_user_id();
		if ( $owner || $user ) {
			return $owner === $user;
		}
		$session = WC()->session ?? null;
		if ( $session ) {
			foreach ( array( 'order_awaiting_payment', 'store_api_draft_order', 'hardal_analytics_checkout_order' ) as $field ) {
				if ( $id === (int) $session->get( $field ) ) {
					return true;
				}
			}
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce owns this filter.
		$grace   = (int) apply_filters( 'woocommerce_order_email_verification_grace_period', 10 * MINUTE_IN_SECONDS, $order, 'order-received' );
		$created = $order->get_date_created();
		$age     = $created ? time() - $created->getTimestamp() : -1;
		return $age >= 0 && $age <= min( $grace, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Include confirmed quantities and discounted unit prices in both classic templates.
	 */
	public function render_classic_cart() {
		if ( ! isset( WC()->cart ) || ! self::is_active_for_request() ) {
			return;
		}
		$currency = Hardal_Analytics_WooCommerce_Items::store_currency();
		if ( ! Hardal_Analytics_WooCommerce_Items::valid_currency( $currency ) ) {
			return;
		}
		$decimals = wc_get_price_decimals();
		$lines    = array();
		foreach ( WC()->cart->get_cart() as $key => $line ) {
			$unit = Hardal_Analytics_WooCommerce_Items::cart_change( $line, $currency, 1 );
			if ( $unit ) {
				$lines[ $key ] = array(
					'quantity' => (float) $line['quantity'],
					'item'     => $unit['items'][0],
				);
			}
		}
		echo '<span hidden data-hardal-cart="' . esc_attr( wp_json_encode( compact( 'currency', 'decimals', 'lines' ), JSON_HEX_AMP ) ) . '"></span>';
	}

	/**
	 * Capture the priced line just before WooCommerce drops its product object.
	 *
	 * @param string $key  Cart line key.
	 * @param object $cart WooCommerce cart.
	 */
	public function capture_removal( $key, $cart ) {
		if ( ! $this->endpoint_settings_allow() || ! isset( WC()->session ) ) {
			return;
		}
		$line = $cart->get_cart()[ $key ] ?? null;
		if ( $line ) {
			$this->record_change( $line, -$line['quantity'] );
		}
	}

	/**
	 * WooCommerce recalculates the restored line at priority 20.
	 *
	 * @param string $key  Cart line key.
	 * @param object $cart WooCommerce cart.
	 */
	public function capture_restoration( $key, $cart ) {
		$line = $cart->get_cart()[ $key ] ?? null;
		if ( $line && isset( WC()->session ) && $this->endpoint_settings_allow() ) {
			$this->record_change( $line, $line['quantity'] );
		}
	}

	/**
	 * Distinguish a Store API add from a cart edit or classic add.
	 *
	 * @param object $product Requested product or variation.
	 */
	public function store_add_started( $product ) {
		$this->store_product = (int) $product->get_id();
	}

	/**
	 * WooCommerce reports the old quantity before it recalculates totals.
	 *
	 * @param string $key      Cart line key.
	 * @param int    $quantity New quantity.
	 * @param int    $old      Previous quantity.
	 * @param object $cart     WooCommerce cart.
	 */
	public function remember_increment( $key, $quantity, $old, $cart ) {
		if ( ! $this->store_product ) {
			return;
		}
		$product = $cart->get_cart()[ $key ]['data'] ?? null;
		if ( $quantity > $old && $product && $this->store_product === (int) $product->get_id() ) {
			$this->increments[ $key ] = $quantity - $old;
		}
		$this->store_product = 0;
	}

	/**
	 * Record only the added units at the confirmed line price.
	 *
	 * @param string $key      Cart line key.
	 * @param int    $quantity New quantity.
	 * @param object $cart     WooCommerce cart.
	 */
	public function capture_increment( $key, $quantity, $cart ) {
		if ( ! isset( $this->increments[ $key ] ) ) {
			return;
		}
		$delta = $this->increments[ $key ];
		unset( $this->increments[ $key ] );
		$line = $cart->get_cart()[ $key ] ?? null;
		if ( $line && $line['quantity'] === $quantity && isset( WC()->session ) && $this->endpoint_settings_allow() ) {
			$this->record_change( $line, $delta );
		}
	}

	/**
	 * Use the successful WooCommerce hook for forms, AJAX and Store API adds.
	 *
	 * @param string $key          Cart line key.
	 * @param int    $product_id   Product ID.
	 * @param int    $quantity     Added quantity.
	 * @param int    $variation_id Variation ID.
	 */
	public function capture_form_add( $key, $product_id, $quantity, $variation_id ) {
		$this->store_product = 0;
		if ( ! isset( WC()->session, WC()->cart ) || ! $this->endpoint_settings_allow() ) {
			return;
		}
		$submitted = absint( $this->request_value( 'add-to-cart' ) );
		if ( $submitted && $submitted !== (int) $product_id && $submitted !== (int) $variation_id ) {
			$group = wc_get_product( $submitted );
			if ( $group && $group->is_type( 'grouped' ) && in_array( (int) $product_id, $group->get_children(), true ) ) {
				$this->deferred[] = compact( 'key', 'quantity' );
			}
			return;
		}
		$line = WC()->cart->get_cart()[ $key ] ?? null;
		if ( $line ) {
			$this->record_change( $line, $quantity );
		}
	}

	/**
	 * Only user edits fire this hook. Zero is already handled by capture_removal.
	 *
	 * @param string    $key      Cart line key.
	 * @param int|float $quantity New quantity.
	 * @param int|float $old      Previous quantity.
	 * @param object    $cart     WooCommerce cart.
	 */
	public function capture_quantity_edit( $key, $quantity, $old, $cart ) {
		$delta = $quantity - $old;
		if ( ! $delta || $quantity <= 0 || ! isset( WC()->session ) || ! $this->endpoint_settings_allow() ) {
			return;
		}
		$this->deferred[] = array(
			'key'      => $key,
			'quantity' => $delta,
		);
		// Store API set_quantity() has already repriced the cart. Classic forms defer it.
		if ( wp_is_serving_rest_request() ) {
			$this->capture_deferred( $cart );
		}
	}

	/**
	 * Record grouped additions and edits at the final line price.
	 *
	 * @param object $cart Repriced cart.
	 */
	public function capture_deferred( $cart ) {
		$changes        = $this->deferred;
		$this->deferred = array();
		foreach ( $changes as $change ) {
			$line = $cart->get_cart()[ $change['key'] ] ?? null;
			if ( $line ) {
				$this->record_change( $line, $change['quantity'] );
			}
		}
	}

	/**
	 * Bind short-lived confirmations to this site's WooCommerce session.
	 *
	 * @return string
	 */
	private function cart_index() {
		$customer = isset( WC()->session ) ? WC()->session->get_customer_id() : '';
		return $customer ? 'hardal_analytics_cart_' . hash( 'sha256', get_current_blog_id() . ':' . $customer ) : '';
	}

	/**
	 * Keep the price at mutation time, even when the cart is emptied later.
	 *
	 * @param array     $line  Cart line.
	 * @param int|float $delta Signed quantity change.
	 */
	private function record_change( array $line, $delta ) {
		// Classic AJAX replaces the form in place. Its page script would consume
		// a queued change in the discarded HTML or replay it on a later refresh.
		if ( isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& 'XMLHttpRequest' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) )
			&& ! wp_is_serving_rest_request()
			&& ( $this->request_value( 'update_cart' ) || $this->request_value( 'remove_item' ) || $this->request_value( 'undo_item' ) ) ) {
			return;
		}
		$currency = Hardal_Analytics_WooCommerce_Items::store_currency();
		if ( ! Hardal_Analytics_WooCommerce_Items::valid_currency( $currency ) ) {
			return;
		}
		$payload = Hardal_Analytics_WooCommerce_Items::cart_change( $line, $currency, abs( $delta ) );
		if ( ! $payload ) {
			return;
		}
		$key = $this->cart_index();
		if ( ! $key ) {
			return;
		}
		$changes = get_transient( $key );
		$changes = $changes ? $changes : array();

		$changes[] = array(
			'event'   => $delta > 0 ? 'add_to_cart' : 'remove_from_cart',
			'payload' => $payload,
			'expires' => time() + 300,
		);
		set_transient( $key, array_slice( $changes, -50 ), 300 );
	}

	/**
	 * JSON view_item_list for product ids already visible on the page.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function ajax_item_list() {
		$products = array();
		if ( $this->endpoint_settings_allow() ) {
			$ids = explode( ',', $this->request_value( 'product_ids' ) );
			foreach ( array_slice( $ids, 0, 100 ) as $id ) {
				$product = $this->products->public_product( absint( $id ) );
				if ( $product ) {
					$products[] = $product;
				}
			}
		}

		$payload = Hardal_Analytics_WooCommerce_Items::view_item_list(
			$products,
			$this->request_value( 'item_list_id' ),
			$this->request_value( 'item_list_name' )
		);
		$this->send_event( 'view_item_list', $payload );
	}

	/**
	 * Verify the posted WooCommerce nonce.
	 *
	 * @return bool
	 */
	private function valid_nonce() {
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		return (bool) wp_verify_nonce( $nonce, 'hardal_analytics_woocommerce' );
	}

	/**
	 * Require a same-origin POST for private data.
	 *
	 * @return bool
	 */
	private function private_request() {
		nocache_headers();
		$site   = wp_parse_url( home_url( '/' ) );
		$origin = $site['scheme'] . '://' . $site['host'];
		if ( isset( $site['port'] ) ) {
			$origin .= ':' . $site['port'];
		}
		return isset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_HARDAL_REQUEST'], $_SERVER['HTTP_ORIGIN'] )
			&& 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			&& '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_HARDAL_REQUEST'] ) )
			&& sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) === $origin;
	}

	/**
	 * Only offer a replacement nonce to a same-origin POST.
	 *
	 * @param array $fallback Empty response for requests that fail the origin or method check.
	 * @return bool
	 */
	private function verify_private_request( array $fallback ) {
		if ( ! $this->private_request() ) {
			wp_send_json_success( $fallback );
			return false;
		}
		if ( ! $this->valid_nonce() ) {
			wp_send_json_error(
				array(
					'events' => array(),
					'code'   => 'invalid_nonce',
					'nonce'  => wp_create_nonce( 'hardal_analytics_woocommerce' ),
				),
				403
			);
			return false;
		}
		return true;
	}

	/**
	 * Return confirmed cart changes after a store interaction.
	 */
	public function ajax_session() {
		$result = array( 'events' => array() );
		if ( ! $this->verify_private_request( $result ) ) {
			return;
		}
		if ( $this->endpoint_settings_allow() ) {
			$result['events'] = $this->take_events();
		}
		wp_send_json_success( $result );
	}

	/**
	 * Read and clear changes for this WooCommerce session.
	 *
	 * @return array
	 */
	private function take_events() {
		$events  = array();
		$key     = $this->cart_index();
		$changes = $key ? get_transient( $key ) : false;
		if ( $changes && delete_transient( $key ) ) {
			foreach ( $changes as $change ) {
				if ( $change['expires'] > time() ) {
					unset( $change['expires'] );
					$events[] = $change;
				}
			}
		}
		return $events;
	}

	/**
	 * Build the account event index for this site and user.
	 *
	 * @param int $user_id User ID.
	 * @return string Site- and user-specific lookup key.
	 */
	private static function account_index( $user_id ) {
		return 'hardal_analytics_account_' . hash( 'sha256', get_current_blog_id() . ':' . $user_id );
	}

	/**
	 * Whether login or registration can produce events or identity.
	 *
	 * @return bool
	 */
	private static function account_enabled() {
		$settings = Hardal_Analytics_Settings::get();
		$commerce = class_exists( 'WooCommerce' ) && $settings['woocommerce_enabled'];
		return ( $commerce || $settings['identify_enabled'] ) && null !== Hardal_Analytics_Validator::resolve( $settings );
	}

	/**
	 * Queue an account event after a login cookie has been issued.
	 *
	 * @param int    $user_id User ID.
	 * @param string $name    Account event.
	 */
	private static function record_account( $user_id, $name ) {
		$index = self::$issued_sessions[ $user_id ] ?? '';
		if ( ! $index || ! self::account_enabled() ) {
			return;
		}
		$events = get_transient( $index );
		$events = $events ? $events : array();
		if ( in_array( $name, array_column( $events, 'event' ), true ) ) {
			return;
		}
		$events[] = array(
			'event'   => $name,
			'payload' => array( 'method' => 'WordPress' ),
		);
		set_transient( $index, $events, 300 );
	}

	/**
	 * Record the user receiving a login cookie and queue any pending registration.
	 *
	 * @param string $cookie     Unused.
	 * @param int    $expire     Unused.
	 * @param int    $expiration Unused.
	 * @param int    $user_id    User ID.
	 */
	public static function on_logged_in_cookie( $cookie, $expire, $expiration, $user_id ) {
		self::$issued_sessions[ $user_id ] = self::account_index( $user_id );
		$registration                      = self::REGISTRATION_PREFIX . $user_id;
		if ( get_transient( $registration ) && delete_transient( $registration ) ) {
			self::record_account( $user_id, 'sign_up' );
		}
	}

	/**
	 * Queue a login event for the authenticated user.
	 *
	 * @param string $user_login User login. Unused.
	 * @param object $user       User object.
	 */
	public static function on_login( $user_login, $user ) {
		if ( isset( $user->ID ) ) {
			self::record_account( (int) $user->ID, 'login' );
		}
	}

	/**
	 * Remember the registration until a session is issued.
	 *
	 * @param int $customer_id New customer ID.
	 */
	public static function on_created_customer( $customer_id ) {
		if ( self::account_enabled() ) {
			set_transient( self::REGISTRATION_PREFIX . $customer_id, true, 300 );
		}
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
		if ( $user_id < 1 || ( is_multisite() && ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}

		$traits = array(
			'email'     => $user->user_email ?? '',
			'firstName' => $user->first_name ?? '',
			'lastName'  => $user->last_name ?? '',
		);
		// Shared billing metadata has no store provenance on multisite.
		if ( ! is_multisite() ) {
			$fields = array(
				'email'     => 'email',
				'firstName' => 'first_name',
				'lastName'  => 'last_name',
				'phone'     => 'phone',
				'city'      => 'city',
				'state'     => 'state',
				'zip'       => 'postcode',
				'country'   => 'country',
			);
			foreach ( $fields as $trait => $field ) {
				$value = get_user_meta( $user_id, 'billing_' . $field, true );
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$traits[ $trait ] = $value;
				}
			}
		}
		return Hardal_Analytics_WooCommerce_Items::identity( $user_id, $traits );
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
		return self::setting_flag( $settings, 'woocommerce_enabled' ) && null !== Hardal_Analytics_Validator::resolve( $settings );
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
		nocache_headers();
		if ( empty( $payload['items'] ) || ( isset( $payload['currency'] ) && ! Hardal_Analytics_WooCommerce_Items::valid_currency( $payload['currency'] ) ) ) {
			$event   = null;
			$payload = null;
		}
		wp_send_json_success(
			array(
				'event'   => $event,
				'payload' => $payload,
			)
		);
	}

	/**
	 * Read one storefront request field.
	 *
	 * Public catalog reads have no nonce. Mutations also require valid_nonce().
	 *
	 * @since 1.1.0
	 *
	 * @param string $key Request key.
	 * @return string Sanitized text.
	 */
	private function request_value( $key ) {
		$nonce = isset( $_REQUEST['nonce'] ) && is_string( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$valid = wp_verify_nonce( $nonce, 'hardal_analytics_woocommerce' );
		if ( isset( $_REQUEST['nonce'] ) && ! $valid ) {
			return '';
		}
		if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
	}
}

add_action( 'before_woocommerce_init', array( 'Hardal_Analytics_WooCommerce_Module', 'declare_compatibility' ) );
add_action( 'hardal_analytics_register_modules', array( 'Hardal_Analytics_WooCommerce_Module', 'register_with_plugin' ) );
add_action( 'set_logged_in_cookie', array( 'Hardal_Analytics_WooCommerce_Module', 'on_logged_in_cookie' ), 10, 4 );
add_action( 'wp_login', array( 'Hardal_Analytics_WooCommerce_Module', 'on_login' ), 10, 2 );
add_action( 'user_register', array( 'Hardal_Analytics_WooCommerce_Module', 'on_created_customer' ) );
add_action( 'woocommerce_created_customer', array( 'Hardal_Analytics_WooCommerce_Module', 'on_created_customer' ) );
