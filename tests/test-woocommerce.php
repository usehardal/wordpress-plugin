<?php
/**
 * WooCommerce event payloads, guards, and purchase dedupe.
 *
 * @package Hardal_Analytics
 */

require_once __DIR__ . '/woocommerce-features-util-stub.php';
require_once __DIR__ . '/woocommerce-page-stubs.php';

/**
 * Product stand-in.
 */
class Hardal_Analytics_Test_Product {
	/** @var int */
	public $id = 0;
	/** @var string */
	public $sku = '';
	/** @var string */
	public $name = 'Product';
	/** @var float */
	public $price = 0;
	/** @var string */
	public $type = 'simple';
	/** @var string */
	public $status = 'publish';
	/** @var bool */
	public $visible = true;
	/** @var string */
	public $catalog_visibility = 'visible';
	/** @var int */
	public $parent_id = 0;
	/** @return int */
	public function get_id() {
		return $this->id;
	}
	/** @return string */
	public function get_status() {
		return $this->status;
	}
	/** @return bool */
	public function is_visible() {
		return $this->visible;
	}
	/** @return string */
	public function get_catalog_visibility() {
		return $this->catalog_visibility;
	}
	/** @return string */
	public function get_sku( $context = 'view' ) {
		return $this->sku;
	}
	/** @return string */
	public function get_name() {
		return $this->name;
	}
	/** @return float */
	public function get_price() {
		return $this->price;
	}
	/**
	 * @param string $type Type.
	 * @return bool
	 */
	public function is_type( $type ) {
		return $this->type === $type;
	}
	/** @return int */
	public function get_parent_id() {
		return $this->parent_id;
	}
}

function get_the_terms( $id, $taxonomy ) {
	$names = $GLOBALS['hardal_test']['terms'][ $id ][ $taxonomy ] ?? array();
	return array_map( static function ( $name ) { return (object) array( 'name' => $name ); }, $names );
}

/**
 * Order line stand-in.
 */
class Hardal_Analytics_Test_Line {
	/** @var object */
	public $product;
	/** @var int */
	public $qty = 1;
	/** @var float */
	public $total = 0;
	/** @return object */
	public function get_product() {
		return $this->product;
	}
	/** @return int */
	public function get_quantity() {
		return $this->qty;
	}
	/** @return float */
	public function get_total() {
		return $this->total;
	}
}

/**
 * Order stand-in with HPOS-style meta CRUD.
 */
class Hardal_Analytics_Test_Order {
	/** @var string */
	public $number = '';
	/** @var string */
	public $currency = 'USD';
	/** @var string */
	public $status = 'processing';
	/** @var string */
	public $key = '';
	/** @var array<int,object> */
	public $items = array();
	/** @var array<string,mixed> */
	public $meta = array();
	/** @var int */
	public $saved = 0;
	/** @var float */
	public $tax = 0;
	/** @var float */
	public $shipping = 0;
	/** @var array<int,string> */
	public $coupons = array();

	/** @return float */
	public function get_total() {
		return array_sum( array_column( $this->items, 'total' ) ) + $this->tax + $this->shipping;
	}
	public function get_order_number() {
		return $this->number;
	}
	/** @return string */
	public function get_currency() {
		return $this->currency;
	}
	/** @return string */
	public function get_order_key() {
		return $this->key;
	}
	/**
	 * @param string $status Status.
	 * @return bool
	 */
	public function has_status( $status ) {
		return $this->status === $status;
	}
	/**
	 * @param string $type Line type.
	 * @return array<int,object>
	 */
	public function get_items( $type = 'line_item' ) {
		unset( $type );
		return $this->items;
	}
	/**
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}
	/**
	 * @param string $key   Meta key.
	 * @param mixed  $value Meta value.
	 * @return void
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	public function save_meta_data() {
		++$this->saved;
	}
	/** @return void */
	public function save() {
		++$this->saved;
	}
	/** @return float */
	public function get_total_tax() {
		return $this->tax;
	}
	/** @return string */
	public function get_shipping_method() {
		return '<span>Next day</span>';
	}
	public function get_payment_method_title() {
		return '<strong>Credit card</strong>';
	}
	/** @return float */
	public function get_shipping_total() {
		return $this->shipping;
	}
	/** @return array<int,string> */
	public function get_coupon_codes() {
		return $this->coupons;
	}
}

/**
 * Cart stand-in.
 */
class Hardal_Analytics_Test_Cart {
	/** @var array<int,array<string,mixed>> */
	public $lines = array();
	/** @var array<int,string> */
	public $coupons = array();
	/** @return array<int,array<string,mixed>> */
	public function get_cart() {
		return $this->lines;
	}
	/** @return array<int,string> */
	public function get_applied_coupons() {
		return $this->coupons;
	}
}

/**
 * @param string $price Ex-tax unit price.
 * @return float
 */
function wc_get_price_excluding_tax( $product, $args = array() ) {
	$qty = isset( $args['qty'] ) ? (float) $args['qty'] : 1.0;
	return (float) ( $args['price'] ?? $product->get_price() ) * $qty / ( $GLOBALS['hardal_test']['rates'][ $product->id ] ?? $GLOBALS['hardal_test']['tax_multiplier'] ?? 1 );
}

/**
 * @return array<string,mixed>
 */
function hardal_test_ready_woo_settings() {
	return array(
		'tracking_domain'     => 'https://analytics.example.com',
		'tenant_id'           => '550e8400-e29b-41d4-a716-446655440000',
		'source_id'           => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
		'auto_track'          => true,
		'spa'                 => true,
		'woocommerce_enabled' => true,
	);
}

hardal_test(
	'woocommerce events run only with WooCommerce, the switch, valid settings, and a public request',
	static function () {
		$settings = hardal_test_ready_woo_settings();
		$public   = array();
		hardal_assert_true( Hardal_Analytics_WooCommerce_Module::is_active( true, $settings, $public ) );
		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::is_active( false, $settings, $public ) );

		$disabled                         = $settings;
		$disabled['woocommerce_enabled']  = false;
		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::is_active( true, $disabled, $public ) );

		$missing = $settings;
		unset( $missing['woocommerce_enabled'] );
		hardal_assert_true( Hardal_Analytics_WooCommerce_Module::is_active( true, $missing, $public ) );

		$invalid                     = $settings;
		$invalid['tracking_domain']  = '';
		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::is_active( true, $invalid, $public ) );

		foreach ( Hardal_Analytics_Tracker::BLOCKED_FLAGS as $flag ) {
			hardal_assert_false(
				Hardal_Analytics_WooCommerce_Module::is_active( true, $settings, array( $flag => true ) ),
				$flag
			);
		}

		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::is_active_for_request() );
	}
);

hardal_test(
	'upgrading a tracker-only install keeps settings and defaults WooCommerce events on',
	static function () {
		hardal_test_set_option(
			array(
				'tracking_domain' => 'https://analytics.example.com',
				'tenant_id'       => '550e8400-e29b-41d4-a716-446655440000',
				'source_id'       => '661f9511-f3ac-4d4c-995b-cbfbcb724111',
				'auto_track'      => false,
				'spa'             => true,
			)
		);
		$settings = Hardal_Analytics_Settings::get();
		hardal_assert_same( 'https://analytics.example.com', $settings['tracking_domain'] );
		hardal_assert_same( '550e8400-e29b-41d4-a716-446655440000', $settings['tenant_id'] );
		hardal_assert_same( '661f9511-f3ac-4d4c-995b-cbfbcb724111', $settings['source_id'] );
		hardal_assert_false( $settings['auto_track'] );
		hardal_assert_true( $settings['spa'] );
		hardal_assert_true( $settings['woocommerce_enabled'] );
		hardal_assert_false( $settings['identify_enabled'] );
		hardal_assert_true( Hardal_Analytics_WooCommerce_Module::is_active( true, $settings, array() ) );
		hardal_assert_true( Hardal_Analytics_WooCommerce_Module::should_enqueue_script( false, $settings, array() ) );
	}
);

hardal_test(
	'item builder uses SKU, falls back to id, and inherits variation category and brand',
	static function () {
		$simple             = new Hardal_Analytics_Test_Product();
		$simple->id         = 15;
		$simple->sku        = 'TEE-1';
		$simple->name       = 'Tee';
		$simple->price      = 19.99;
		$GLOBALS['hardal_test']['terms'][ $simple->id ] = array( 'product_cat' => array( 'Shirts', 'Sale' ) );
		$item               = Hardal_Analytics_WooCommerce_Items::item_from_product( $simple, 1, null );
		hardal_assert_item_fields( $item );
		hardal_assert_same( 'TEE-1', $item['item_id'] );
		hardal_assert_same( 'Tee', $item['item_name'] );
		hardal_assert_same( 19.99, $item['price'] );
		hardal_assert_same( 1, $item['quantity'] );
		hardal_assert_same( 'Shirts', $item['item_category'] );
		hardal_assert_same( '', $item['item_brand'] );

		$plain        = new Hardal_Analytics_Test_Product();
		$plain->id    = 8;
		$plain->sku   = '   ';
		$plain->name  = 'Cap';
		$plain->price = 12;
		$plain_item   = Hardal_Analytics_WooCommerce_Items::item_from_product( $plain, 2, null );
		hardal_assert_same( '8', $plain_item['item_id'] );
		hardal_assert_same( '', $plain_item['item_category'] );

		$parent              = new Hardal_Analytics_Test_Product();
		$parent->id          = 10;
		$parent->sku         = 'PARENT';
		$parent->name        = 'Hoodie';
		$GLOBALS['hardal_test']['terms'][ $parent->id ] = array(
			'product_cat'   => array( 'Hoodies' ),
			'product_brand' => array( 'Hardal' ),
		);
		$variation           = new Hardal_Analytics_Test_Product();
		$variation->id       = 77;
		$variation->sku      = '';
		$variation->name     = 'Hoodie - Blue';
		$variation->price    = 10;
		$variation->type     = 'variation';
		$variation->parent_id = $parent->id;
		$variation_item      = Hardal_Analytics_WooCommerce_Items::item_from_product( $variation, 3, 8.0 );
		hardal_assert_item_fields( $variation_item );
		hardal_assert_same( '77', $variation_item['item_id'] );
		hardal_assert_same( 'Hoodie - Blue', $variation_item['item_name'] );
		hardal_assert_same( 8.0, $variation_item['price'] );
		hardal_assert_same( 3, $variation_item['quantity'] );
		hardal_assert_same( 'Hoodies', $variation_item['item_category'] );
		hardal_assert_same( 'Hardal', $variation_item['item_brand'] );

		$variation->sku = 'VAR-1';
		hardal_assert_same( 'VAR-1', Hardal_Analytics_WooCommerce_Items::item_from_product( $variation, 1, null )['item_id'] );
	}
);

hardal_test(
	'view_item uses the ex-tax product price',
	static function () {
		$product        = new Hardal_Analytics_Test_Product();
		$product->id    = 15;
		$product->sku   = 'TEE-1';
		$product->name  = 'Tee';
		$product->price = 19.99;
		$GLOBALS['hardal_test']['terms'][ $product->id ] = array( 'product_cat' => array( 'Shirts' ) );
		$payload        = Hardal_Analytics_WooCommerce_Items::view_item( $product, 'USD' );
		hardal_assert_same( 'USD', $payload['currency'] );
		hardal_assert_same( 19.99, $payload['value'] );
		hardal_assert_same( 1, count( $payload['items'] ) );
		hardal_assert_same( 'TEE-1', $payload['items'][0]['item_id'] );
		hardal_assert_same( 19.99, $payload['items'][0]['price'] );
	}
);

hardal_test(
	'add_to_cart value is unit price times quantity',
	static function () {
		$product        = new Hardal_Analytics_Test_Product();
		$product->id    = 15;
		$product->sku   = 'TEE-1';
		$product->name  = 'Tee';
		$product->price = 19.99;
		$payload        = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, 2, 'USD' );
		hardal_assert_same( 39.98, $payload['value'] );
		hardal_assert_same( 2, $payload['items'][0]['quantity'] );
		hardal_assert_same( 19.99, $payload['items'][0]['price'] );

		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		hardal_assert_false( in_array( 'woocommerce_loop_add_to_cart_args', array_column( $GLOBALS['hardal_test']['filters'], 'hook' ), true ) );
	}
);

hardal_test(
	'begin_checkout sums discounted line totals and excludes a separate shipping amount',
	static function () {
		$first         = new Hardal_Analytics_Test_Product();
		$first->id     = 1;
		$first->sku    = 'A';
		$first->name   = 'Alpha';
		$first->price  = 10;
		$second        = new Hardal_Analytics_Test_Product();
		$second->id    = 2;
		$second->sku   = 'B';
		$second->name  = 'Beta';
		$second->price = 5;
		$cart          = new Hardal_Analytics_Test_Cart();
		$cart->lines   = array(
			array(
				'data'       => $first,
				'quantity'   => 2,
				'line_total' => 18.0,
			),
			array(
				'data'       => $second,
				'quantity'   => 1,
				'line_total' => 5.0,
			),
		);
		$payload = Hardal_Analytics_WooCommerce_Items::begin_checkout( $cart, 'EUR' );
		hardal_assert_same( 'EUR', $payload['currency'] );
		hardal_assert_same( 23.0, $payload['value'] );
		hardal_assert_same( 9.0, $payload['items'][0]['price'] );
		hardal_assert_same( 2, $payload['items'][0]['quantity'] );
		hardal_assert_same( 5.0, $payload['items'][1]['price'] );
	}
);

hardal_test(
	'purchase reports a coupon, variation, and quantity 3 once, then ignores reloads and failed orders',
	static function () {
		$parent                  = new Hardal_Analytics_Test_Product();
		$parent->id              = 10;
		$parent->name            = 'Hoodie';
		$GLOBALS['hardal_test']['terms'][ $parent->id ] = array(
			'product_cat'   => array( 'Hoodies' ),
			'product_brand' => array( 'Hardal' ),
		);
		$variation               = new Hardal_Analytics_Test_Product();
		$variation->id           = 77;
		$variation->sku          = '';
		$variation->name         = 'Hoodie - Blue';
		$variation->price        = 10;
		$variation->type         = 'variation';
		$variation->parent_id = $parent->id;
		$line                    = new Hardal_Analytics_Test_Line();
		$line->product           = $variation;
		$line->qty               = 3;
		$line->total             = 24.0;
		$order                   = new Hardal_Analytics_Test_Order();
		$order->number           = 1001;
		$order->currency         = 'USD';
		$order->status           = 'processing';
		$order->key              = 'wc_order_abc';
		$order->items            = array( $line );

		hardal_assert_true( Hardal_Analytics_WooCommerce_Items::order_key_matches( $order, 'wc_order_abc' ) );
		hardal_assert_false( Hardal_Analytics_WooCommerce_Items::order_key_matches( $order, 'nope' ) );

		hardal_assert_same( '', $order->get_meta( '_hardal_purchase_tracked' ) );
		$payload = Hardal_Analytics_WooCommerce_Items::purchase( $order );
		hardal_assert_same( '1001', $payload['transaction_id'] );
		hardal_assert_same( 24.0, $payload['value'] );
		hardal_assert_same( 'USD', $payload['currency'] );
		hardal_assert_same( '77', $payload['items'][0]['item_id'] );
		hardal_assert_same( 'Hoodie - Blue', $payload['items'][0]['item_name'] );
		hardal_assert_same( 8.0, $payload['items'][0]['price'] );
		hardal_assert_same( 3, $payload['items'][0]['quantity'] );
		hardal_assert_same( 'Hoodies', $payload['items'][0]['item_category'] );
		hardal_assert_same( 'Hardal', $payload['items'][0]['item_brand'] );
		Hardal_Analytics_WooCommerce_Items::mark_purchase_served( $order );
		hardal_assert_same( '1', $order->get_meta( '_hardal_purchase_tracked' ) );
		hardal_assert_same( 1, $order->saved );
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Items::purchase( $order ) );
		hardal_assert_same( 1, $order->saved );

		$failed                 = new Hardal_Analytics_Test_Order();
		$failed->number         = '1002';
		$failed->status         = 'failed';
		$failed->items          = array( $line );
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Items::purchase( $failed ) );
		hardal_assert_same( 0, $failed->saved );
	}
);

hardal_test(
	'the module declares WooCommerce HPOS compatibility and registers on the module action',
	static function () {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::$calls = array();
		Hardal_Analytics_WooCommerce_Module::declare_compatibility();
		hardal_assert_same( 'custom_order_tables', \Automattic\WooCommerce\Utilities\FeaturesUtil::$calls[0][0] );
		hardal_assert_same( HARDAL_ANALYTICS_FILE, \Automattic\WooCommerce\Utilities\FeaturesUtil::$calls[0][1] );
		hardal_assert_true( \Automattic\WooCommerce\Utilities\FeaturesUtil::$calls[0][2] );

		$source = file_get_contents( HARDAL_ANALYTICS_PATH . 'includes/class-hardal-analytics-woocommerce-module.php' );
		hardal_assert_contains( 'before_woocommerce_init', $source );
		hardal_assert_contains( 'hardal_analytics_register_modules', $source );
		hardal_assert_contains( 'function endpoint_settings_allow', $source );
		hardal_assert_not_contains( 'refund', $source );
		hardal_assert_not_contains( 'refund', file_get_contents( HARDAL_ANALYTICS_PATH . 'assets/js/woocommerce-events.js' ) );
		hardal_assert_not_contains( 'hrd.consent(', file_get_contents( HARDAL_ANALYTICS_PATH . 'assets/js/woocommerce-events.js' ) );

		add_action( 'hardal_analytics_register_modules', array( 'Hardal_Analytics_WooCommerce_Module', 'register_with_plugin' ) );
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->register_hooks();
		hardal_assert_true( $plugin->module( 'woocommerce' ) instanceof Hardal_Analytics_WooCommerce_Module );
		$plugin->register_hooks();
		hardal_assert_same( 1, count( $plugin->modules() ) );
	}
);

function hardal_assert_item_fields( $item ) {
	$fields = array_keys( $item );
	sort( $fields );
	hardal_assert_same( array( 'item_brand', 'item_category', 'item_id', 'item_name', 'price', 'quantity' ), $fields );
}

hardal_test(
	'lists, checkout coupons, removals and purchase totals use canonical fields',
	static function () {
		$first            = new Hardal_Analytics_Test_Product();
		$first->id        = 1;
		$first->sku       = 'A';
		$first->name      = 'Alpha';
		$first->price     = 10;
		$GLOBALS['hardal_test']['terms'][ $first->id ] = array( 'product_cat' => array( 'Tops', 'Sale', 'New' ) );
		$second           = new Hardal_Analytics_Test_Product();
		$second->id       = 2;
		$second->name     = 'Beta';
		$second->price    = 5;
		$second->type     = 'variation';
		$list             = Hardal_Analytics_WooCommerce_Items::view_item_list( array( $first, $second ), 'product_cat:tops', 'Tops' );
		hardal_assert_same( 'product_cat:tops', $list['item_list_id'] );
		hardal_assert_same( 'Tops', $list['item_list_name'] );
		hardal_assert_same( 'Tops', $list['items'][0]['item_category'] );
		hardal_assert_same( array( 'A', '2' ), array_column( $list['items'], 'item_id' ) );

		$selected = Hardal_Analytics_WooCommerce_Items::select_item( $first, 'search_results', 'Search Results' );
		hardal_assert_same( array( 'item_list_id' => 'search_results', 'item_list_name' => 'Search Results', 'items' => array( $list['items'][0] ) ), $selected );
		$cart            = new Hardal_Analytics_Test_Cart();
		$cart->coupons   = array( 'WELCOME10' );
		$cart->lines     = array(
			array(
				'data'          => $first,
				'quantity'      => 1,
				'line_subtotal' => 10,
				'line_total'    => 9,
			),
		);
		$checkout = Hardal_Analytics_WooCommerce_Items::begin_checkout( $cart, 'EUR' );
		hardal_assert_same( 'WELCOME10', $checkout['coupon'] );
		hardal_assert_same( 9.0, $checkout['value'] );
		hardal_assert_same( 9.0, $checkout['items'][0]['price'] );

		$removed = Hardal_Analytics_WooCommerce_Items::remove_from_cart( $cart->lines[0], 'EUR' );
		hardal_assert_same( 9.0, $removed['value'] );
		hardal_assert_false( isset( $removed['coupon'] ) );
		hardal_assert_false( isset( Hardal_Analytics_WooCommerce_Items::view_cart( $cart, 'EUR' )['coupon'] ) );

		$line            = new Hardal_Analytics_Test_Line();
		$line->product   = $first;
		$line->qty       = 1;
		$line->total     = 9;
		$order           = new Hardal_Analytics_Test_Order();
		$order->number   = 'ORD-1';
		$order->currency = 'USD';
		$order->status   = 'processing';
		$order->items    = array( $line );
		$order->tax      = 1.5;
		$order->shipping = 4;
		$order->coupons  = array( 'SUMMER20' );
		$purchase        = Hardal_Analytics_WooCommerce_Items::purchase( $order );
		hardal_assert_same( 'ORD-1', $purchase['transaction_id'] );
		hardal_assert_same( 9.0, $purchase['value'] );
		hardal_assert_same( 1.5, $purchase['tax'] );
		hardal_assert_same( 4.0, $purchase['shipping'] );
		hardal_assert_same( 'SUMMER20', $purchase['coupon'] );
		hardal_assert_same( 'Next day', $purchase['shipping_tier'] );
		hardal_assert_same( 'Credit card', $purchase['payment_type'] );
		$keys = array_keys( $purchase );
		sort( $keys );
		hardal_assert_same( array( 'coupon', 'currency', 'items', 'payment_type', 'shipping', 'shipping_tier', 'tax', 'transaction_id', 'value' ), $keys );
		$view = Hardal_Analytics_WooCommerce_Items::view_item( $first, 'EUR' );
		$add  = Hardal_Analytics_WooCommerce_Items::add_to_cart( $first, 1, 'EUR' );
		$cart_view = Hardal_Analytics_WooCommerce_Items::view_cart( $cart, 'EUR' );
		foreach ( array( $view, $add, $removed, $cart_view ) as $payload ) {
			hardal_assert_same( array( 'currency', 'value', 'items' ), array_keys( $payload ) );
		}
		foreach ( array( $list, $selected, $checkout, $removed, $purchase, $view, $add, $cart_view ) as $payload ) {
			foreach ( $payload['items'] as $item ) {
				hardal_assert_item_fields( $item );
			}
		}
	}
);

function home_url( $path ) {
	return 'https://example.com/store' . $path;
}

hardal_test(
	'lead tracking loads on configured public pages without WooCommerce or identify',
	static function () {
		$settings = hardal_test_ready_woo_settings();
		$settings['identify_enabled'] = false;
		hardal_test_set_option( $settings );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		hardal_assert_same( $module::SCRIPT_HANDLE, $GLOBALS['hardal_test']['enqueued_scripts'][0]['handle'] );
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( 'off', $attrs['data-hardal-commerce'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
		hardal_assert_false( $module::should_enqueue_script( false, array(), array() ) );
		foreach ( Hardal_Analytics_Tracker::BLOCKED_FLAGS as $flag ) {
			hardal_assert_false( $module::should_enqueue_script( false, $settings, array( $flag => true ) ), $flag );
		}
	}
);

hardal_test(
	'without WooCommerce only the storefront script receives home and commerce settings',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		hardal_assert_same( '1.4.0', $GLOBALS['hardal_test']['enqueued_scripts'][0]['ver'] );
		$other = array( 'id' => 'another-js' );
		hardal_assert_same( $other, apply_filters( 'wp_script_attributes', $other ) );
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( home_url( '/' ), $attrs['data-hardal-home'] );
		hardal_assert_false( isset( $attrs['data-hardal-admin-ajax'] ) );
		hardal_assert_same( 'off', $attrs['data-hardal-commerce'] );
		hardal_assert_same( array( 'events' => array() ), hardal_test_page( $module ) );
	}
);

function hardal_test_post() {
	$_POST['nonce'] = wp_create_nonce( 'hardal_analytics_woocommerce' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_X_HARDAL_REQUEST'] = '1';
	$_SERVER['HTTP_ORIGIN'] = 'https://example.com';
}

function WC() {
	return $GLOBALS['hardal_test']['woocommerce'] ?? null;
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( $value );
}

function get_woocommerce_currency() {
	return $GLOBALS['hardal_test']['currency'] ?? 'USD';
}

function wc_get_price_decimals() {
	return $GLOBALS['hardal_test']['decimals'] ?? 2;
}

function nocache_headers() {
	$GLOBALS['hardal_test']['nocache'] = true;
}

function set_transient( $key, $value, $ttl ) {
	$GLOBALS['hardal_test']['transients'][ $key ] = $value;
	$GLOBALS['hardal_test']['ttl'][ $key ] = $ttl;
	return true;
}

function get_transient( $key ) {
	$GLOBALS['hardal_test']['transient_reads'][] = $key;
	return $GLOBALS['hardal_test']['transients'][ $key ] ?? false;
}

function delete_transient( $key ) {
	$found = isset( $GLOBALS['hardal_test']['transients'][ $key ] );
	unset( $GLOBALS['hardal_test']['transients'][ $key ] );
	return $found;
}

function wp_send_json_success( $data ) {
	$GLOBALS['hardal_test']['json'] = $data;
}

function wp_send_json_error( $data, $status ) {
	$GLOBALS['hardal_test']['json'] = $data;
	$GLOBALS['hardal_test']['error_status'] = $status;
}

function wp_is_serving_rest_request() {
	return ! empty( $GLOBALS['hardal_test']['rest'] );
}

class Hardal_Test_Woo_Session {
	public $writes = 0;
	private $values = array();

	public function get_customer_id() {
		return spl_object_hash( $this );
	}

	public function get( $key, $default = null ) {
		return $this->values[ $key ] ?? $default;
	}

	public function set( $key, $value ) {
		++$this->writes;
		$this->values[ $key ] = $value;
	}
}

hardal_test(
	'guest removals preserve the discounted payload once per session only after confirmed removal',
	static function () {
		class WooCommerce {}
		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module  = new Hardal_Analytics_WooCommerce_Module();
		$cart    = new Hardal_Analytics_Test_Cart();
		$session = new Hardal_Test_Woo_Session();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => $session );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$cart->coupons = array( 'SAVE' );
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		$line = array( 'data' => $product, 'product_id' => 42, 'quantity' => 2, 'line_total' => 18, 'line_subtotal' => 20 );
		$expected = array( 'event' => 'remove_from_cart', 'payload' => Hardal_Analytics_WooCommerce_Items::remove_from_cart( $line, 'USD' ) );
		$cart->lines['key'] = $line;
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		do_action( 'woocommerce_remove_cart_item', 'key', $cart );
		$key = 'hardal_analytics_cart_' . hash( 'sha256', '1:' . $session->get_customer_id() );
		hardal_assert_same( array( $key ), array_keys( $GLOBALS['hardal_test']['transients'] ) );
		$cart->lines = array();
		WC()->session = new Hardal_Test_Woo_Session();
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		WC()->session = $session;
		$module->ajax_session();
		hardal_assert_same( array( $expected ), $GLOBALS['hardal_test']['json']['events'] );
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		$cart->lines['key'] = $line;
		do_action( 'woocommerce_remove_cart_item', 'key', $cart );
		$cart->lines = array();
		$module->ajax_session();
		hardal_assert_same( array( $expected ), $GLOBALS['hardal_test']['json']['events'] );
	}
);

hardal_test(
	'cart changes need a WooCommerce session and a nonempty customer ID even for deferred edits',
	static function () {
		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$cart->lines['line'] = array( 'data' => $product, 'quantity' => 2 );
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart );
		$empty = new class() extends Hardal_Test_Woo_Session {
			public function get_customer_id() { return ''; }
		};
		foreach ( array( null, $empty ) as $session ) {
			WC()->session = new Hardal_Test_Woo_Session();
			$module->capture_quantity_edit( 'line', 2, 1, $cart );
			WC()->session = $session;
			$module->capture_deferred( $cart );
			$module->ajax_session();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
			hardal_assert_true( empty( $GLOBALS['hardal_test']['transient_reads'] ) );
			hardal_assert_true( empty( $GLOBALS['hardal_test']['transients'] ) );
		}
	}
);

hardal_test(
	'only a successful matching form add is consumed once in the submitting session',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module  = new Hardal_Analytics_WooCommerce_Module();
		$cart    = new Hardal_Analytics_Test_Cart();
		$session = new Hardal_Test_Woo_Session();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => $session );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 43;
		$product->type = 'variation';
		$product->parent_id = 42;
		$cart->lines['key'] = array( 'data' => $product, 'product_id' => 42, 'variation_id' => 43, 'quantity' => 5 );
		hardal_test_post();
		$_REQUEST = array( 'add-to-cart' => '42', 'variation_id' => '43' );
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		do_action( 'woocommerce_add_to_cart', 'key', 42, 2, 43 );
		WC()->session = new Hardal_Test_Woo_Session();
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		WC()->session = $session;
		$module->ajax_session();
		$expected = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, 2, 'USD' );
		hardal_assert_same( '43', $expected['items'][0]['item_id'] );
		hardal_assert_item_fields( $expected['items'][0] );
		hardal_assert_same( array( array( 'event' => 'add_to_cart', 'payload' => $expected ) ), $GLOBALS['hardal_test']['json']['events'] );
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
	}
);

function absint( $value ) {
	return abs( (int) $value );
}

function wc_get_product( $id ) {
	return $GLOBALS['hardal_test']['products'][ $id ] ?? false;
}

function get_post_field( $field, $id, $context ) {
	return $GLOBALS['hardal_test'][ $field ][ $id ] ?? '';
}

hardal_test(
	'storefront script leaves confirmation routing to WooCommerce',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$GLOBALS['hardal_test']['options']['woocommerce_checkout_order_received_endpoint'] = 'thanks';
		$GLOBALS['hardal_test']['woocommerce'] = (object) array(
			'query' => new class() {
				public function get_query_vars() {
					return array( 'order-received' => get_option( 'woocommerce_checkout_order_received_endpoint' ) );
				}
			},
		);
		$GLOBALS['wp_rewrite'] = (object) array( 'search_base' => 'find' );
		$GLOBALS['hardal_test']['options'][ Hardal_Analytics_Settings::OPTION ]['identify_enabled'] = false;
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_test_post();
		hardal_assert_false( isset( $attrs['data-hardal-order-received'] ) );
		hardal_assert_same( 'find', $attrs['data-hardal-search-base'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
		unset( $GLOBALS['wp_rewrite'] );
	}
);

hardal_test(
	'product endpoints omit unpublished, protected and hidden products and their variations',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$products = array();
		for ( $id = 1; $id <= 7; ++$id ) {
			$products[ $id ] = new Hardal_Analytics_Test_Product();
			$products[ $id ]->id = $id;
		}
		$products[2]->status = 'draft';
		$products[3]->status = 'private';
		$products[4]->catalog_visibility = 'hidden';
		$GLOBALS['hardal_test']['post_password'][5] = 'protected';
		$products[6]->type = 'variation';
		$products[6]->parent_id = 1;
		$products[6]->catalog_visibility = 'hidden';
		$products[7]->type = 'variation';
		$products[7]->parent_id = 1;
		$products[7]->status = 'private';
		$GLOBALS['hardal_test']['products'] = $products;
		$empty = array( 'event' => null, 'payload' => null );
		foreach ( array( 'view_item', 'item_list' ) as $action ) {
			$method = 'ajax_' . $action;
			foreach ( array( 2, 3, 4, 5, 6, 7, 99 ) as $id ) {
				$_REQUEST = array( 'product_id' => (string) $id, 'product_ids' => (string) $id );
				$module->$method();
				hardal_assert_same( $empty, $GLOBALS['hardal_test']['json'] );
			}
			$_REQUEST = array( 'product_id' => '1', 'product_ids' => '2,1,3,4,5,7' );
			$module->$method();
			hardal_assert_same( 'item_list' === $action ? 'view_item_list' : $action, $GLOBALS['hardal_test']['json']['event'] );
			hardal_assert_item_fields( $GLOBALS['hardal_test']['json']['payload']['items'][0] );
			hardal_assert_same( array( '1' ), array_column( $GLOBALS['hardal_test']['json']['payload']['items'], 'item_id' ) );
		}
		$module->protect_page();
		$module->enqueue_script();
		foreach ( $products as $product ) {
			apply_filters( 'woocommerce_post_class', array(), $product );
		}
		hardal_assert_same( array( 1 ), array_keys( hardal_test_page( $module )['products'] ) );
		$products[6]->catalog_visibility = 'visible';
		hardal_assert_same( '6', hardal_test_page( $module )['products'][6]['items'][0]['item_id'] );
		foreach ( array( 2, 3, 4, 5, 99 ) as $parent_id ) {
			$products[6]->parent_id = $parent_id;
			hardal_assert_false( isset( hardal_test_page( $module )['products'][6] ) );
		}
	}
);

hardal_test(
	'wishlist lookups return payloads for published out-of-stock and search-only products',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		// Simulate a store hiding out-of-stock items and a non-search AJAX request.
		foreach ( array( 8 => 'visible', 9 => 'search' ) as $id => $visibility ) {
			$product = new Hardal_Analytics_Test_Product();
			$product->id = $id;
			$product->visible = false;
			$product->catalog_visibility = $visibility;
			$GLOBALS['hardal_test']['products'][ $id ] = $product;
			$_REQUEST = array( 'product_id' => (string) $id );
			$module->ajax_view_item();
			hardal_assert_same( 'view_item', $GLOBALS['hardal_test']['json']['event'] );
			hardal_assert_same( (string) $id, $GLOBALS['hardal_test']['json']['payload']['items'][0]['item_id'] );
		}
	}
);

function get_current_user_id() {
	return $GLOBALS['hardal_test']['customer'] ?? 0;
}

function get_userdata( $id ) {
	return (object) array( 'user_email' => 'buyer@example.org' );
}

function get_current_blog_id() {
	return $GLOBALS['hardal_test']['site'] ?? 1;
}

function get_user_meta( $id, $key, $single ) {
	return $GLOBALS['hardal_test']['user_meta'][ $id ][ $key ] ?? '';
}

function wc_get_order( $id ) {
	$GLOBALS['hardal_test']['order_reads'][] = $id;
	return $GLOBALS['hardal_test']['orders'][ $id ] ?? false;
}

hardal_test(
	'private requests require same origin POST and explicit identity opt-in, including on multisite',
	static function () {
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( hardal_test_submission() ) );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$GLOBALS['hardal_test']['customer'] = 42;
		$module->on_created_customer( 42 );
		$module->on_logged_in_cookie( '', 0, 0, 42 );
		$module->on_login( 'buyer', (object) array( 'ID' => 42 ) );
		$_REQUEST = array( 'identify' => '1', 'user_id' => '99' );
		foreach ( array( 'REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://other.example.org', 'HTTP_X_HARDAL_REQUEST' => '' ) as $field => $bad ) {
			hardal_test_post();
			$_SERVER[ $field ] = $bad;
			$module->ajax_session();
			hardal_assert_false( isset( $GLOBALS['hardal_test']['json']['identify'] ) );
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		}
		hardal_test_post();
		$GLOBALS['hardal_test']['site'] = 2;
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
		hardal_assert_true( $GLOBALS['hardal_test']['nocache'] );
		$_REQUEST = array();
		$GLOBALS['hardal_test']['site'] = 1;
		unset( $_POST['nonce'] );
		$module->ajax_session();
		hardal_assert_false( isset( $GLOBALS['hardal_test']['json']['identify'] ) );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		hardal_test_post();
		$page = hardal_test_page( $module );
		hardal_assert_same( '42', $page['identify']['userId'] );
		hardal_assert_same( array( 'sign_up', 'login' ), array_column( $page['events'], 'event' ) );
		$page = hardal_test_page( $module );
		hardal_assert_false( isset( $page['identify'] ) );
		hardal_assert_same( array(), $page['events'] );
	}
);

hardal_test(
	'purchase requires the key, owner, a confirmed status, valid items and a valid route, and rendering it marks nothing',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$order = new class() extends Hardal_Analytics_Test_Order {
			public function get_customer_id() {
				return 42;
			}
		};
		$order->number = '100';
		$order->key = 'order-key';
		$line = new Hardal_Analytics_Test_Line();
		$line->product = new Hardal_Analytics_Test_Product();
		$line->product->id = 42;
		$line->total = 15;
		$order->items = array( $line );
		$GLOBALS['hardal_test']['orders'][100] = $order;
		hardal_test_post();
		$_REQUEST = array( 'order_id' => '100', 'key' => 'order-key' );
		$GLOBALS['hardal_test']['customer'] = 99;
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		$GLOBALS['hardal_test']['customer'] = 42;
		foreach ( array( 'pending', 'cancelled', 'refunded', 'failed', 'checkout-draft' ) as $status ) {
			$order->status = $status;
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		}
		foreach ( array( 'completed', 'on-hold', 'processing' ) as $status ) {
			$order->status = $status;
			hardal_assert_true( Hardal_Analytics_WooCommerce_Items::should_track_purchase( $order ) );
		}
		$order->items = array();
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		$order->items = array( $line );
		$_REQUEST['key'] = 'wrong';
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		$_REQUEST['key'] = 'order-key';
		foreach ( array( null, '100x', '0100', array(), '-100' ) as $invalid ) {
			$_REQUEST['order_id'] = $invalid;
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		}
		hardal_assert_same( 0, $order->saved );
		$_REQUEST['order_id'] = '100';
		hardal_test_purchase_page( $module );
		hardal_assert_same( 'purchase', $GLOBALS['hardal_test']['json']['event'] );
		hardal_assert_not_contains( 'order-key', json_encode( $GLOBALS['hardal_test']['json'] ) );
		hardal_assert_same( 0, $order->saved );
	}
);

hardal_test(
	'an order-received page resends purchase until the page reports it handed to the tracker, then never again',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		hardal_assert_true( in_array( 'wc_ajax_hardal_analytics_purchase_sent', array_column( $GLOBALS['hardal_test']['actions'], 'hook' ), true ) );
		$order = new class() extends Hardal_Analytics_Test_Order {
			public function get_customer_id() {
				return 42;
			}
		};
		$order->number = '100';
		$order->key = 'order-key';
		$line = new Hardal_Analytics_Test_Line();
		$line->product = new Hardal_Analytics_Test_Product();
		$line->product->id = 42;
		$line->total = 15;
		$order->items = array( $line );
		$GLOBALS['hardal_test']['orders'][100] = $order;
		$GLOBALS['hardal_test']['customer'] = 42;
		$_REQUEST = array( 'order_id' => '100', 'key' => 'order-key' );

		// The first page closed before the tracker took the event: the next view sends it again.
		foreach ( array( 1, 2 ) as $view ) {
			$page = hardal_test_page( $module );
			hardal_assert_same( 'purchase', $page['events'][0]['event'], (string) $view );
			hardal_assert_same( 100, $page['order'] );
			hardal_assert_not_contains( 'order-key', wp_json_encode( $page ) );
		}
		hardal_assert_same( '', $order->get_meta( '_hardal_purchase_tracked' ) );

		$sent = static function ( array $fields ) use ( $module ) {
			$fields['nonce'] = wp_create_nonce( 'hardal_analytics_woocommerce' );
			$_REQUEST = $fields;
			$_POST    = $fields;
			$module->ajax_purchase_sent();
			$_REQUEST = array( 'order_id' => '100', 'key' => 'order-key' );
		};
		hardal_test_post();
		$_SERVER['HTTP_ORIGIN'] = 'https://other.example.org';
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		$_SERVER['HTTP_ORIGIN'] = 'https://example.com';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		foreach ( array( array( 'order_id' => '100', 'key' => 'wrong' ), array( 'order_id' => '100' ), array( 'order_id' => '0100', 'key' => 'order-key' ), array( 'key' => 'order-key' ) ) as $fields ) {
			$sent( $fields );
		}
		$GLOBALS['hardal_test']['customer'] = 99;
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		$GLOBALS['hardal_test']['customer'] = 42;
		$order->status = 'pending';
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		$order->status = 'processing';
		hardal_assert_same( 0, $order->saved );
		hardal_assert_same( 'purchase', hardal_test_page( $module )['events'][0]['event'] );

		$GLOBALS['hardal_test']['nocache'] = false;
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		hardal_assert_true( $GLOBALS['hardal_test']['nocache'] );
		hardal_assert_same( '1', $order->get_meta( '_hardal_purchase_tracked' ) );
		hardal_assert_same( 1, $order->saved );
		$page = hardal_test_page( $module );
		hardal_assert_same( array(), $page['events'] );
		hardal_assert_false( isset( $page['order'] ) );
		$sent( array( 'order_id' => '100', 'key' => 'order-key' ) );
		hardal_assert_same( 1, $order->saved );
	}
);

hardal_test(
	'a pending order-received page asks for the purchase until the order is paid, with the order key only in the POST',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		hardal_assert_true( in_array( 'wc_ajax_hardal_analytics_paid_purchase', array_column( $GLOBALS['hardal_test']['actions'], 'hook' ), true ) );
		$order = new class() extends Hardal_Analytics_Test_Order {
			public function get_customer_id() {
				return 42;
			}
		};
		$order->number = '100';
		$order->key = 'order-key';
		$order->status = 'pending';
		$line = new Hardal_Analytics_Test_Line();
		$line->product = new Hardal_Analytics_Test_Product();
		$line->product->id = 42;
		$line->total = 15;
		$order->items = array( $line );
		$GLOBALS['hardal_test']['orders'][100] = $order;
		$GLOBALS['hardal_test']['customer'] = 42;
		$_REQUEST = array( 'order_id' => '100', 'key' => 'order-key' );

		$page = hardal_test_page( $module );
		hardal_assert_same( array(), $page['events'] );
		hardal_assert_same( 100, $page['pending_order'] );
		hardal_assert_false( isset( $page['order'] ) );
		hardal_assert_not_contains( 'order-key', wp_json_encode( $page ) );
		foreach ( array( 'failed', 'cancelled' ) as $status ) {
			$order->status = $status;
			hardal_assert_false( isset( hardal_test_page( $module )['pending_order'] ), $status );
		}
		$order->status = 'pending';
		$GLOBALS['hardal_test']['customer'] = 99;
		hardal_assert_false( isset( hardal_test_page( $module )['pending_order'] ) );
		$GLOBALS['hardal_test']['customer'] = 42;

		$ask = static function ( array $fields ) use ( $module ) {
			$fields['nonce'] = wp_create_nonce( 'hardal_analytics_woocommerce' );
			$_REQUEST = $fields;
			$_POST    = $fields;
			$module->ajax_paid_purchase();
			$_REQUEST = array( 'order_id' => '100', 'key' => 'order-key' );
			return $GLOBALS['hardal_test']['json'];
		};
		hardal_test_post();
		$fields = array( 'order_id' => '100', 'key' => 'order-key' );
		hardal_assert_same( null, $ask( $fields )['event'], 'still pending' );
		$order->status = 'processing';
		$_SERVER['HTTP_ORIGIN'] = 'https://other.example.org';
		hardal_assert_same( null, $ask( $fields )['event'], 'other origin' );
		$_SERVER['HTTP_ORIGIN'] = 'https://example.com';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		hardal_assert_same( null, $ask( $fields )['event'], 'GET' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		hardal_assert_same( null, $ask( array( 'order_id' => '100', 'key' => 'wrong' ) )['event'], 'wrong key' );
		$GLOBALS['hardal_test']['customer'] = 99;
		hardal_assert_same( null, $ask( $fields )['event'], 'other customer' );
		$GLOBALS['hardal_test']['customer'] = 42;
		$GLOBALS['hardal_test']['nocache'] = false;
		$paid = $ask( $fields );
		hardal_assert_true( $GLOBALS['hardal_test']['nocache'] );
		hardal_assert_same( 'purchase', $paid['event'] );
		hardal_assert_same( '100', $paid['payload']['transaction_id'] );
		hardal_assert_same( 15.0, $paid['payload']['value'] );
		hardal_assert_same( 1, count( $paid['payload']['items'] ) );
		hardal_assert_same( 0, $order->saved, 'answering does not mark the order sent' );
		$order->meta['_hardal_purchase_tracked'] = '1';
		hardal_assert_same( null, $ask( $fields )['event'], 'already sent' );
	}
);

hardal_test(
	'discounted cart changes use fractional unit values, current precision and no item coupons',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		hardal_test_post();
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$GLOBALS['hardal_test']['currency'] = 'KWD';
		$GLOBALS['hardal_test']['decimals'] = 3;
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 17;
		$product->price = 8.123;
		$cart->coupons = array( 'SAVE' );
		$cart->lines['key'] = array( 'data' => $product, 'product_id' => 17, 'quantity' => 3, 'line_subtotal' => 12, 'line_total' => 10.001 );
		$cart->lines['other'] = array( 'data' => $product, 'product_id' => 17, 'quantity' => 1, 'line_subtotal' => 2, 'line_total' => 2 );
		$payload = Hardal_Analytics_WooCommerce_Items::view_cart( $cart, 'KWD' );
		hardal_assert_same( 12.001, $payload['value'] );
		hardal_assert_same( 10.001, round( $payload['items'][0]['price'] * 3, 3 ) );
		hardal_assert_false( isset( $payload['items'][1]['coupon'] ) );
		hardal_assert_false( isset( $payload['items'][1]['discount'] ) );
		$module->capture_form_add( 'key', 17, 2, 0 );
		$module->ajax_session();
		$event = $GLOBALS['hardal_test']['json']['events'][0];
		hardal_assert_same( 'add_to_cart', $event['event'] );
		hardal_assert_same( 6.667, $event['payload']['value'] );
		hardal_assert_item_fields( $event['payload']['items'][0] );
		hardal_assert_same( 2, $event['payload']['items'][0]['quantity'] );
		hardal_assert_same( 'KWD', $event['payload']['currency'] );
	}
);

hardal_test(
	'variation identity uses the raw SKU, variable parents use the minimum price, and phone keeps its country code',
	static function () {
		$product = new class() extends Hardal_Analytics_Test_Product {
			public function get_sku( $context = 'view' ) {
				return 'edit' === $context ? '' : 'PARENT';
			}
			public function get_variation_prices( $display ) {
				return array( 'price' => array( 43 => 12.75 ) );
			}
		};
		$product->id = 42;
		$product->type = 'variation';
		$item = Hardal_Analytics_WooCommerce_Items::item_from_product( $product, 1, null );
		hardal_assert_same( '42', $item['item_id'] );
		$product->type = 'variable';
		$GLOBALS['hardal_test']['products'][43] = new Hardal_Analytics_Test_Product();
		hardal_assert_same( 12.75, Hardal_Analytics_WooCommerce_Items::view_item( $product, 'USD' )['value'] );
		$identity = Hardal_Analytics_WooCommerce_Items::identity( 42, array( 'phone' => '+1 (415) 555-1234' ) );
		hardal_assert_same( '+1 (415) 555-1234', $identity['traits']['phone'] );
		$identity = Hardal_Analytics_WooCommerce_Items::identity( 42, array( 'phone' => '  0532 123 45 67 ' ) );
		hardal_assert_same( '0532 123 45 67', $identity['traits']['phone'] );
	}
);

hardal_test(
	'empty carts, malformed requests, invalid currency and removed endpoints do not issue events',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => new Hardal_Analytics_Test_Cart() );
		hardal_test_post();
		$GLOBALS['hardal_test']['cart_page'] = true;
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
		$parent = new Hardal_Analytics_Test_Product();
		$parent->id = 42;
		$child = new Hardal_Analytics_Test_Product();
		$child->id = 43;
		$child->parent_id = 42;
		$child->type = 'variation';
		$GLOBALS['hardal_test']['products'] = array( 42 => $parent, 43 => $child );
		hardal_assert_false( method_exists( $module, 'ajax_add_to_cart' ) );
		$_REQUEST = array( 'product_id' => '42', 'nonce' => array() );
		$module->ajax_view_item();
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		$_REQUEST = array( 'product_id' => '42' );
		$GLOBALS['hardal_test']['currency'] = 'INVALID';
		$module->ajax_view_item();
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
	}
);

hardal_test(
	'order totals preserve fees, deleted variations and the precision of a different currency',
	static function () {
		$order = new class() extends Hardal_Analytics_Test_Order {
			public function get_total() {
				return '30.123';
			}
		};
		$line = new class() extends Hardal_Analytics_Test_Line {
			public function get_variation_id() {
				return 77;
			}
			public function get_product_id() {
				return 42;
			}
			public function get_name() {
				return 'Former product';
			}
		};
		$line->total = 21;
		$line->qty = 3;
		$order->items = array( $line );
		$order->number = 'ORD';
		$order->currency = 'KWD';
		$order->tax = 3.001;
		$order->shipping = 5.002;
		$payload = Hardal_Analytics_WooCommerce_Items::purchase( $order );
		hardal_assert_same( 22.12, $payload['value'] );
		hardal_assert_same( 3.001, $payload['tax'] );
		hardal_assert_same( 5.002, $payload['shipping'] );
		hardal_assert_same( '77', $payload['items'][0]['item_id'] );
		hardal_assert_same( 'Former product', $payload['items'][0]['item_name'] );
		hardal_assert_item_fields( $payload['items'][0] );
	}
);

hardal_test(
	'catalog sale prices exclude tax and use store decimals',
	static function () {
		$product = new class() extends Hardal_Analytics_Test_Product {
			public function is_on_sale() {
				return true;
			}
			public function get_regular_price() {
				return 119.88;
			}
		};
		$GLOBALS['hardal_test']['tax_multiplier'] = 1.2;
		$GLOBALS['hardal_test']['decimals'] = 0;
		$product->id = 42;
		$product->price = 95.88;
		$payload = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, 2, 'JPY' );
		hardal_assert_same( 160.0, $payload['value'] );
		hardal_assert_same( 80.0, $payload['items'][0]['price'] );
		hardal_assert_item_fields( $payload['items'][0] );
	}
);

hardal_test(
	'private cart endpoints reject cross-site requests even with a live cart',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 50;
		$cart->lines = array( array( 'data' => $product, 'quantity' => 1, 'line_total' => 10 ) );
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart );
		$_REQUEST = array();
		foreach ( array( 'cart_page' => 'view_cart', 'checkout_page' => 'begin_checkout' ) as $flag => $event ) {
			$GLOBALS['hardal_test'][ $flag ] = true;
			$page = hardal_test_page( $module );
			hardal_assert_same( $event, $page['events'][0]['event'] );
			hardal_assert_same( 10, $page['events'][0]['payload']['value'] );
			unset( $GLOBALS['hardal_test'][ $flag ] );
		}
		hardal_test_post();
		$_SERVER['HTTP_ORIGIN'] = 'https://unrelated.example.org';
		$module->ajax_begin_checkout();
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		hardal_test_post();
		$module->ajax_begin_checkout();
		hardal_assert_same( 10.0, $GLOBALS['hardal_test']['json']['payload']['value'] );
	}
);

function is_user_member_of_blog( $id, $site ) {
	return ! empty( $GLOBALS['hardal_test']['members'][ $site ][ $id ] );
}

hardal_test(
	'multisite requires local membership and never attributes network billing metadata to a site',
	static function () {
		update_user_meta( 42, 'billing_email', 'elsewhere@example.org' );
		update_user_meta( 42, 'billing_first_name', 'Elsewhere' );
		update_user_meta( 42, 'billing_city', 'Paris' );
		$single = Hardal_Analytics_WooCommerce_Module::identity_for_user( 42 );
		hardal_assert_same( 'Paris', $single['traits']['city'] );
		$GLOBALS['hardal_test']['wp']['multisite'] = true;
		$GLOBALS['hardal_test']['site'] = 2;
		$GLOBALS['hardal_test']['members'][1][42] = true;
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Module::identity_for_user( 42 ) );
		$GLOBALS['hardal_test']['members'][2][42] = true;
		$identity = Hardal_Analytics_WooCommerce_Module::identity_for_user( 42 );
		hardal_assert_same( array( 'email' => 'buyer@example.org' ), $identity['traits'] );
	}
);

hardal_test(
	'Store API additions use the confirmed increment and recalculated price without duplicating classic adds',
	static function () {
		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$cart->lines['x'] = array( 'data' => $product, 'quantity' => 5, 'line_total' => 30 );
		do_action( 'woocommerce_store_api_validate_add_to_cart', $product, array( 'quantity' => 2 ) );
		do_action( 'woocommerce_after_cart_item_quantity_update', 'x', 5, 3, $cart );
		$cart->lines['x']['line_total'] = 40;
		do_action( 'woocommerce_cart_item_set_quantity', 'x', 5, $cart );
		$module->ajax_session();
		$events = $GLOBALS['hardal_test']['json']['events'];
		hardal_assert_same( array( 'add_to_cart' ), array_column( $events, 'event' ) );
		hardal_assert_same( 2, $events[0]['payload']['items'][0]['quantity'] );
		hardal_assert_same( 16.0, $events[0]['payload']['value'] );
		do_action( 'woocommerce_after_cart_item_quantity_update', 'x', 4, 5, $cart );
		do_action( 'woocommerce_cart_item_set_quantity', 'x', 4, $cart );
		do_action( 'woocommerce_after_cart_item_quantity_update', 'x', 5, 4, $cart );
		do_action( 'woocommerce_cart_item_set_quantity', 'x', 5, $cart );
		do_action( 'woocommerce_add_to_cart', 'x', 42, 1, 0 );
		$module->ajax_session();
		hardal_assert_same( 1, count( $GLOBALS['hardal_test']['json']['events'] ) );
	}
);

hardal_test(
	'grouped forms confirm only children of the submitted group after totals are calculated',
	static function () {
		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$group = new class() extends Hardal_Analytics_Test_Product {
			public function get_children() {
				return array( 42, 43 );
			}
		};
		$group->type = 'grouped';
		$GLOBALS['hardal_test']['products'][50] = $group;
		$_REQUEST = array( 'add-to-cart' => '50' );
		foreach ( array( 42, 43, 44 ) as $id ) {
			$product = new Hardal_Analytics_Test_Product();
			$product->id = $id;
			$cart->lines[ $id ] = array( 'data' => $product, 'quantity' => 1 );
			$module->capture_form_add( $id, $id, 1, 0 );
		}
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		$cart->lines[42]['quantity'] = 2;
		$cart->lines[42]['line_total'] = 36;
		$cart->lines[42]['line_subtotal'] = 40;
		$cart->lines[43]['line_total'] = 15;
		$cart->coupons = array( 'SAVE' );
		$module->capture_deferred( $cart );
		$module->capture_deferred( $cart );
		$module->ajax_session();
		$payloads = array_column( $GLOBALS['hardal_test']['json']['events'], 'payload' );
		hardal_assert_same( array( 18.0, 15.0 ), array_column( $payloads, 'value' ) );
		hardal_assert_item_fields( $payloads[0]['items'][0] );
		hardal_assert_same( array( '42', '43' ), array_column( array_merge( ...array_column( $payloads, 'items' ) ), 'item_id' ) );
	}
);

hardal_test(
	'variable catalog prices compare each visible variation after its own tax is removed',
	static function () {
		$product = new class() extends Hardal_Analytics_Test_Product {
			public function get_variation_prices( $display ) {
				return array( 'price' => array( 2 => 105, 3 => 114, 4 => 90 ) );
			}
			public function get_variation_price( $which, $display ) {
				return 105;
			}
		};
		$product->id = 1;
		$product->type = 'variable';
		$GLOBALS['hardal_test']['rates'] = array( 1 => 1.2, 2 => 1.05, 3 => 1.2 );
		foreach ( array( 2, 3 ) as $id ) {
			$child = new Hardal_Analytics_Test_Product();
			$child->id = $id;
			$GLOBALS['hardal_test']['products'][ $id ] = $child;
		}
		hardal_assert_same( 95.0, Hardal_Analytics_WooCommerce_Items::view_item( $product, 'GBP' )['value'] );
		unset( $GLOBALS['hardal_test']['products'][3] );
		hardal_assert_same( 100.0, Hardal_Analytics_WooCommerce_Items::view_item( $product, 'GBP' )['value'] );
	}
);

function wp_strip_all_tags( $value ) {
	return strip_tags( $value );
}

hardal_test(
	'list payloads keep repeated public products and skip missing products',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$GLOBALS['hardal_test']['products'][42] = $product;
		$_REQUEST = array( 'product_ids' => '42,99,42' );
		$module->ajax_item_list();
		hardal_assert_same( array( '42', '42' ), array_column( $GLOBALS['hardal_test']['json']['payload']['items'], 'item_id' ) );
	}
);

function hardal_test_guest_order() {
	hardal_test_set_option( hardal_test_ready_woo_settings() );
	hardal_test_post();
	$order = new class() extends Hardal_Analytics_Test_Order {
		public $created;
		public function get_id() { return 90; }
		public function get_customer_id() { return 0; }
		public function get_date_created() { return $this->created; }
		public function get_billing_email() { return 'buyer@example.org'; }
	};
	$order->number = '90';
	$order->key = 'test-key';
	$line = new Hardal_Analytics_Test_Line();
	$line->product = new Hardal_Analytics_Test_Product();
	$line->product->id = 42;
	$order->items = array( $line );
	$GLOBALS['hardal_test']['orders'][90] = $order;
	$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'session' => new Hardal_Test_Woo_Session() );
	$_REQUEST = array( 'order_id' => '90', 'key' => 'test-key', 'email' => 'buyer@example.org' );
	return $order;
}

hardal_test(
	'private checkout and purchase requests reject missing and invalid nonces before reading the cart or order',
	static function () {
		$module = new Hardal_Analytics_WooCommerce_Module();
		$order = hardal_test_guest_order();
		$order->created = new DateTime( '-30 seconds' );
		WC()->cart = new class() extends Hardal_Analytics_Test_Cart {
			public function get_cart() {
				throw new Hardal_Test_Assertion( 'Read cart before verifying the nonce' );
			}
		};
		$fields = $_REQUEST;
		foreach ( array( 'ajax_begin_checkout', 'ajax_paid_purchase', 'ajax_purchase_sent' ) as $method ) {
			foreach ( array( array(), array( 'nonce' => 'expired' ), array( 'nonce' => array() ) ) as $input ) {
				$_POST = $fields + $input;
				$_REQUEST = $_POST;
				unset( $GLOBALS['hardal_test']['error_status'], $GLOBALS['hardal_test']['json'] );
				$module->$method();
				$error = $GLOBALS['hardal_test']['json'];
				hardal_assert_same( 403, $GLOBALS['hardal_test']['error_status'] ?? null, $method );
				hardal_assert_same( 'invalid_nonce', $error['code'] );
				hardal_assert_true( wp_verify_nonce( $error['nonce'], 'hardal_analytics_woocommerce' ) );
				hardal_assert_false( isset( $error['payload'] ) );
				hardal_assert_true( empty( $GLOBALS['hardal_test']['order_reads'] ) );
				hardal_assert_same( '', $order->get_meta( '_hardal_purchase_tracked' ) );
				hardal_assert_same( 0, $order->saved );
			}
		}
	}
);

hardal_test(
	'guest purchases require a matching key and a creation date within the filtered order-received grace period',
	static function () {
		$module = new Hardal_Analytics_WooCommerce_Module();
		$order = hardal_test_guest_order();
		WC()->session->set( 'customer', array( 'email' => 'buyer@example.org' ) );
		foreach ( array( null, new DateTime( '-11 minutes' ), new DateTime( '+1 minute' ) ) as $created ) {
			$order->created = $created;
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		}
		add_filter(
			'woocommerce_order_email_verification_grace_period',
			static function ( $seconds ) {
				hardal_assert_same( 600, $seconds );
				return 3600;
			}
		);
		$order->created = new DateTime( '-11 minutes' );
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		$order->created = new DateTime( '-9 minutes' );
		$_REQUEST['key'] = 'wrong';
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		$_REQUEST['key'] = $order->key;
		$GLOBALS['hardal_test']['customer'] = 42;
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		$GLOBALS['hardal_test']['customer'] = 0;
		hardal_test_purchase_page( $module );
		hardal_assert_same( 'purchase', $GLOBALS['hardal_test']['json']['event'] );
		$order->meta = array();
		add_filter(
			'woocommerce_order_email_verification_grace_period',
			static function ( $seconds, $actual, $context ) use ( $order ) {
				hardal_assert_same( 3600, $seconds );
				hardal_assert_same( $order, $actual );
				hardal_assert_same( 'order-received', $context );
				return 60;
			},
			10,
			3
		);
		hardal_test_purchase_page( $module );
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
		$order->created = new DateTime( '-30 seconds' );
		hardal_test_purchase_page( $module );
		hardal_assert_same( 'purchase', $GLOBALS['hardal_test']['json']['event'] );
	}
);

hardal_test(
	'only the same user on the same site can consume a pending login and only once',
	static function () {
		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$_REQUEST = array();
		$module->on_login( '', (object) array( 'ID' => 53 ) );
		hardal_assert_true( empty( $GLOBALS['hardal_test']['transients'] ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$module->on_logged_in_cookie( '', 0, 0, 53 );
			$module->on_login( '', (object) array( 'ID' => 53 ) );
		}
		$key = 'hardal_analytics_account_' . hash( 'sha256', '1:53' );
		hardal_assert_same( array( $key => 300 ), $GLOBALS['hardal_test']['ttl'] );
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
		$GLOBALS['hardal_test']['customer'] = 54;
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
		$GLOBALS['hardal_test']['customer'] = 53;
		$GLOBALS['hardal_test']['site'] = 2;
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
		$GLOBALS['hardal_test']['site'] = 1;
		$events = hardal_test_page( $module )['events'];
		hardal_assert_same( array( 'login' ), array_column( $events, 'event' ) );
		hardal_assert_false( get_transient( $key ) );
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
	}
);

hardal_test(
	'registration waits for authentication and delivers sign_up once without a login hook',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->on_created_customer( 55 );
		hardal_assert_same( array( 300 ), array_values( $GLOBALS['hardal_test']['ttl'] ) );
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
		$module->on_logged_in_cookie( '', 0, 0, 55 );
		$GLOBALS['hardal_test']['customer'] = 55;
		hardal_assert_same( array( 'sign_up' ), array_column( hardal_test_page( $module )['events'], 'event' ) );
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );
	}
);

hardal_test(
	'rendered variations use the net price',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$GLOBALS['hardal_test']['product_page'] = 42;
		$parent = new class() extends Hardal_Analytics_Test_Product {
			public function get_visible_children() { return array( 55 ); }
			public function get_variation_prices( $display ) { return array( 'price' => array( 55 => 108 ) ); }
		};
		$parent->id = 42;
		$variant = new Hardal_Analytics_Test_Product();
		$variant->type = 'variation';
		$variant->parent_id = 42;
		$variant->id = 55;
		$variant->price = 108;
		$variant->sku = 'BLUE';
		$GLOBALS['hardal_test']['tax_multiplier'] = 1.2;
		$GLOBALS['hardal_test']['products'] = array( 42 => $parent, 55 => $variant );
		$parent->type = 'variable';
		$item = hardal_test_page( $module )['products'][55]['items'][0];
		hardal_assert_same( 'BLUE', $item['item_id'] );
		hardal_assert_item_fields( $item );
		hardal_assert_same( 90, $item['price'] );
	}
);

hardal_test(
	'fractional quantities represent the whole measured line or delta as one item with its actual total',
	static function () {
		$product = new Hardal_Analytics_Test_Product();
		$product->price = 10;
		$line = new Hardal_Analytics_Test_Line();
		$line->product = $product;
		$line->qty = 2.5;
		$line->total = 20;
		$order = new Hardal_Analytics_Test_Order();
		$order->number = '100';
		$order->items = array( $line );
		$cart = array( 'data' => $product, 'quantity' => 2.5, 'line_total' => 20, 'line_subtotal' => 25 );
		foreach ( array( Hardal_Analytics_WooCommerce_Items::purchase( $order ), Hardal_Analytics_WooCommerce_Items::remove_from_cart( $cart, 'USD' ) ) as $payload ) {
			hardal_assert_same( 1, $payload['items'][0]['quantity'] );
			hardal_assert_same( 20.0, $payload['items'][0]['price'] );
			hardal_assert_item_fields( $payload['items'][0] );
		}
		$delta = Hardal_Analytics_WooCommerce_Items::cart_change( $cart, 'USD', 0.5 );
		hardal_assert_same( 4.0, $delta['value'] );
		hardal_assert_same( 4.0, $delta['items'][0]['price'] );
		$add = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, 1.5, 'USD' );
		hardal_assert_same( 15.0, $add['items'][0]['price'] );
	}
);

hardal_test(
	'identify omits empty traits and account events fire once',
	static function () {
		$identity = Hardal_Analytics_WooCommerce_Items::identity(
			42,
			array(
				'email'     => 'alex@example.com',
				'firstName' => 'Alex',
				'lastName'  => ' ',
				'phone'     => '',
				'city'      => 'Izmir',
			)
		);
		hardal_assert_same( '42', $identity['userId'] );
		hardal_assert_same( 'alex@example.com', $identity['traits']['email'] );
		hardal_assert_same( 'Alex', $identity['traits']['firstName'] );
		hardal_assert_same( 'Izmir', $identity['traits']['city'] );
		hardal_assert_false( isset( $identity['traits']['lastName'] ) );
		hardal_assert_false( isset( $identity['traits']['phone'] ) );
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Items::identity( 0, array( 'email' => 'a@b.c' ) ) );

		hardal_test_post();
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$GLOBALS['hardal_test']['customer'] = 42;
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->on_created_customer( 42 );
		$module->on_logged_in_cookie( '', 0, 0, 42 );
		$module->on_login( 'buyer', (object) array( 'ID' => 42 ) );
		$events = hardal_test_page( $module )['events'];
		hardal_assert_same( 'sign_up', $events[0]['event'] );
		hardal_assert_same( array( 'method' => 'WordPress' ), $events[0]['payload'] );
		hardal_assert_same( 'login', $events[1]['event'] );
		hardal_assert_same( array( 'method' => 'WordPress' ), $events[1]['payload'] );
		hardal_assert_same( array(), hardal_test_page( $module )['events'] );

		$off = hardal_test_ready_woo_settings();
		$off['identify_enabled'] = false;
		$off['woocommerce_enabled'] = false;
		hardal_assert_true( Hardal_Analytics_WooCommerce_Module::should_enqueue_script( true, $off, array() ) );
		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::is_active( true, $off, array() ) );
	}
);

hardal_test(
	'outside grace only the matching classic or Blocks session order and order key unlock a guest purchase',
	static function () {
		$module = new Hardal_Analytics_WooCommerce_Module();
		foreach ( array( 'order_awaiting_payment', 'store_api_draft_order' ) as $field ) {
			$order = hardal_test_guest_order();
			$order->created = new DateTime( '-1 day' );
			$session = WC()->session;
			$session->set( $field, 91 );
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
			$session->set( $field, '90' );
			WC()->session = new Hardal_Test_Woo_Session();
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
			WC()->session = $session;
			$_REQUEST['key'] = 'wrong';
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
			hardal_assert_same( 0, $order->saved );
			$_REQUEST['key'] = $order->key;
			hardal_test_purchase_page( $module );
			hardal_assert_same( 'purchase', $GLOBALS['hardal_test']['json']['event'] );
		}
	}
);

hardal_test(
	'an expired same-origin session nonce returns a replacement without consuming events or exposing identity',
	static function () {
		hardal_test_set_option( Hardal_Analytics_Settings::sanitize( hardal_test_submission() ) );
		hardal_test_post();
		$module = new Hardal_Analytics_WooCommerce_Module();
		$GLOBALS['hardal_test']['customer'] = 42;
		$module->on_logged_in_cookie( '', 0, 0, 42 );
		$module->on_login( 'buyer', (object) array( 'ID' => 42 ) );
		$_REQUEST = array( 'identify' => '1' );
		$_POST['nonce'] = 'expired';
		$_SERVER['HTTP_ORIGIN'] = 'https://elsewhere.example';
		$module->ajax_session();
		hardal_assert_false( isset( $GLOBALS['hardal_test']['json']['nonce'] ) );
		$_SERVER['HTTP_ORIGIN'] = 'https://example.com';
		$module->ajax_session();
		$error = $GLOBALS['hardal_test']['json'];
		hardal_assert_same( 403, $GLOBALS['hardal_test']['error_status'] ?? null );
		hardal_assert_same( 'invalid_nonce', $error['code'] );
		hardal_assert_false( isset( $error['identify'] ) );
		hardal_assert_same( array(), $error['events'] );
		$_POST['nonce'] = $error['nonce'];
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		$page = hardal_test_page( $module );
		hardal_assert_same( '42', $page['identify']['userId'] );
		hardal_assert_same( array( 'login' ), array_column( $page['events'], 'event' ) );
	}
);

hardal_test(
	'private commerce interactions share a server-rendered nonce',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		hardal_assert_true( wp_verify_nonce( hardal_test_page( $module )['nonce'], 'hardal_analytics_woocommerce' ) );
		$hooks = array_column( $GLOBALS['hardal_test']['actions'], 'hook' );
		foreach ( array( 'wp_ajax_hardal_analytics_session', 'wc_ajax_hardal_analytics_nonce', 'wc_ajax_hardal_analytics_purchase', 'wc_ajax_hardal_analytics_select_item' ) as $hook ) {
			hardal_assert_false( in_array( $hook, $hooks, true ) );
		}
	}
);

hardal_test(
	'disabled commerce still permits authenticated identify on registration and never records changes',
	static function () {
		$settings = Hardal_Analytics_Settings::sanitize( hardal_test_submission() );
		$settings['woocommerce_enabled'] = false;
		hardal_test_set_option( $settings );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		$module->enqueue_script();
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( 'off', $attrs['data-hardal-commerce'] );
		hardal_assert_false( isset( $attrs['data-hardal-admin-ajax'] ) );
		$cart = new Hardal_Analytics_Test_Cart();
		$cart->lines['line'] = array( 'quantity' => 1, 'data' => new Hardal_Analytics_Test_Product() );
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$GLOBALS['hardal_test']['customer'] = 42;
		do_action( 'woocommerce_add_to_cart', 'line', 42, 1, 0 );
		do_action( 'woocommerce_remove_cart_item', 'line', $cart );
		hardal_assert_same( null, WC()->session->get( 'hardal_changes' ) );
		hardal_assert_true( empty( $GLOBALS['hardal_test']['transients'] ) );
		$module->on_created_customer( 42 );
		$module->on_logged_in_cookie( '', 0, 0, 42 );
		$page = hardal_test_page( $module );
		hardal_assert_same( '42', $page['identify']['userId'] );
		hardal_assert_same( array(), $page['events'] );
		hardal_assert_false( isset( hardal_test_page( $module )['identify'] ) );
	}
);

hardal_test(
	'consuming cart changes skips expired entries and preserves the latest 50 confirmations',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		hardal_test_post();
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$product->price = 2;
		for ( $i = 1; $i <= 51; $i++ ) {
			$cart->lines['line'] = array( 'data' => $product, 'quantity' => $i );
			$module->capture_form_add( 'line', 42, $i, 0 );
		}
		hardal_assert_same( 0, WC()->session->writes );
		$key = array_key_first( $GLOBALS['hardal_test']['transients'] );
		hardal_assert_same( 300, $GLOBALS['hardal_test']['ttl'][ $key ] );
		$changes = get_transient( $key );
		hardal_assert_same( 50, count( $changes ) );
		$first = array_key_first( $changes );
		hardal_assert_same( 4.0, $changes[ $first ]['payload']['value'] );
		$changes[ $first ]['expires'] = time() - 1;
		set_transient( $key, $changes, 300 );
		$GLOBALS['hardal_test']['site'] = 2;
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		$GLOBALS['hardal_test']['site'] = 1;
		$module->ajax_session();
		hardal_assert_same( 0, WC()->session->writes );
		hardal_assert_false( get_transient( $key ) );
		hardal_assert_same( 49, count( $GLOBALS['hardal_test']['json']['events'] ) );
		hardal_assert_same( 102.0, $GLOBALS['hardal_test']['json']['events'][48]['payload']['value'] );
	}
);

hardal_test(
	'classic cart and Store API edits report only the signed delta after repricing',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		hardal_test_post();
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$hook = 'internal_woocommerce_cart_item_updated_from_user_request';
		foreach ( array( false, true ) as $rest ) {
			$GLOBALS['hardal_test']['rest'] = $rest;
			foreach ( array( array( 2, 5, 'add_to_cart' ), array( 5, 3, 'remove_from_cart' ) ) as list( $old, $new, $name ) ) {
				$cart->lines['x'] = array( 'data' => $product, 'quantity' => $new, 'line_total' => 50 );
				do_action( 'woocommerce_after_cart_item_quantity_update', 'x', $new, $old, $cart );
				if ( $rest ) {
					$cart->lines['x']['line_total'] = $new * 8;
					do_action( 'woocommerce_after_calculate_totals', $cart );
				}
				do_action( 'woocommerce_cart_item_set_quantity', 'x', $new, $cart );
				do_action( $hook, 'x', $new, $old, $cart );
				if ( ! $rest ) {
					$module->ajax_session();
					hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
					$cart->lines['x']['line_total'] = $new * 8;
					do_action( 'woocommerce_after_calculate_totals', $cart );
				}
				$module->ajax_session();
				$events = $GLOBALS['hardal_test']['json']['events'];
				hardal_assert_same( array( $name ), array_column( $events, 'event' ) );
				hardal_assert_same( abs( $new - $old ), $events[0]['payload']['items'][0]['quantity'] );
				hardal_assert_same( 8.0 * abs( $new - $old ), $events[0]['payload']['value'] );
			}
			do_action( $hook, 'x', 3, 3, $cart );
			do_action( 'woocommerce_remove_cart_item', 'x', $cart );
			unset( $cart->lines['x'] );
			do_action( $hook, 'x', 0, 3, $cart );
			do_action( 'woocommerce_after_calculate_totals', $cart );
			$module->ajax_session();
			hardal_assert_same( array( 'remove_from_cart' ), array_column( $GLOBALS['hardal_test']['json']['events'], 'event' ) );
		}
	}
);

hardal_test(
	'classic and Store API guest checkouts survive cart cleanup only in the original session with the right key',
	static function () {
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		foreach ( array( 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed' ) as $hook ) {
			$order = hardal_test_guest_order();
			$order->created = new DateTime( '-30 minutes' );
			$session = WC()->session;
			do_action( $hook, 'woocommerce_checkout_order_processed' === $hook ? 90 : $order );
			$session->set( 'order_awaiting_payment', null );
			$session->set( 'store_api_draft_order', null );
			WC()->session = new Hardal_Test_Woo_Session();
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
			WC()->session = $session;
			$_REQUEST['key'] = 'wrong';
			hardal_test_purchase_page( $module );
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['payload'] );
			$_REQUEST['key'] = $order->key;
			hardal_test_purchase_page( $module );
			hardal_assert_same( 'purchase', $GLOBALS['hardal_test']['json']['event'], $hook );
		}
	}
);

hardal_test(
	'classic Undo records the full restored quantity after cart totals are recalculated',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		hardal_test_post();
		$module = new Hardal_Analytics_WooCommerce_Module();
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$cart->lines['line'] = array( 'data' => $product, 'quantity' => 3, 'line_total' => 30, 'line_subtotal' => 30 );
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		do_action( 'woocommerce_remove_cart_item', 'line', $cart );
		add_action(
			'woocommerce_cart_item_restored',
			static function ( $key, $cart ) {
				$cart->lines[ $key ]['line_total'] = 24;
			},
			20,
			2
		);
		do_action( 'woocommerce_cart_item_restored', 'line', $cart );
		$module->ajax_session();
		$events = $GLOBALS['hardal_test']['json']['events'];
		hardal_assert_same( array( 'remove_from_cart', 'add_to_cart' ), array_column( $events, 'event' ) );
		hardal_assert_same( 3, $events[1]['payload']['items'][0]['quantity'] );
		hardal_assert_same( 24.0, $events[1]['payload']['value'] );
	}
);

hardal_test(
	'classic AJAX renders escaped cart snapshots without queuing a duplicate change',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->register_hooks( new Hardal_Analytics_Plugin() );
		$cart = new Hardal_Analytics_Test_Cart();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => new Hardal_Test_Woo_Session() );
		$product = new Hardal_Analytics_Test_Product();
		$product->sku = 'Tea" & <green>';
		$cart->lines['x'] = array( 'data' => $product, 'quantity' => 3, 'line_total' => 24, 'private' => 'omit-me' );
		$render = static function ( $hook ) {
			ob_start();
			do_action( $hook );
			$html = ob_get_clean();
			hardal_assert_not_contains( '<green>', $html );
			hardal_assert_not_contains( 'omit-me', $html );
			hardal_assert_same( 1, preg_match( '/data-hardal-cart="([^"]+)"/', $html, $matches ) );
			return json_decode( html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' ), true );
		};
		$state = $render( 'woocommerce_before_cart_table' );
		hardal_assert_same( 3, $state['lines']['x']['quantity'] );
		hardal_assert_same( 8, $state['lines']['x']['item']['price'] );
		hardal_assert_same( $product->sku, $state['lines']['x']['item']['item_id'] );
		$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
		try {
			$_REQUEST['update_cart'] = 'Update Cart';
			do_action( 'internal_woocommerce_cart_item_updated_from_user_request', 'x', 3, 1, $cart );
			do_action( 'woocommerce_after_calculate_totals', $cart );
			unset( $_REQUEST['update_cart'] );
			$_REQUEST['remove_item'] = 'x';
			do_action( 'woocommerce_remove_cart_item', 'x', $cart );
			unset( $cart->lines['x'] );
			hardal_assert_same( array(), $render( 'woocommerce_cart_is_empty' )['lines'] );
		} finally {
			unset( $_SERVER['HTTP_X_REQUESTED_WITH'], $_REQUEST['remove_item'], $_REQUEST['update_cart'] );
		}
		hardal_test_post();
		$module->ajax_session();
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
	}
);
