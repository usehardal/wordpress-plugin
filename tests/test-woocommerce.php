<?php
/**
 * WooCommerce event payloads, guards, and purchase dedupe.
 *
 * @package Hardal_Analytics
 */

require_once __DIR__ . '/woocommerce-features-util-stub.php';

/**
 * Product stand-in.
 */
class Hardal_Analytics_Test_Product {
	/** @var int */
	public $id = 0;
	/** @var string */
	public $sku = '';
	/** @var string */
	public $name = '';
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
	/** @var object|null */
	public $parent = null;
	/** @var array<string,array<int,string>> */
	public $terms = array();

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
	public function get_sku() {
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
	/** @return object|null */
	public function get_hardal_parent() {
		return $this->parent;
	}
	/**
	 * @param string $taxonomy Taxonomy.
	 * @return array<int,string>
	 */
	public function get_hardal_terms( $taxonomy ) {
		return isset( $this->terms[ $taxonomy ] ) ? $this->terms[ $taxonomy ] : array();
	}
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
	/** @var float */
	public $subtotal = 0;
	/** @return float */
	public function get_subtotal() {
		return $this->subtotal ? $this->subtotal : $this->total;
	}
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
	/** @var array<string,string> */
	public $meta = array();
	/** @var int */
	public $saved = 0;
	/** @var float */
	public $tax = 0;
	/** @var float */
	public $shipping = 0;
	/** @var array<int,string> */
	public $coupons = array();

	/** @return string */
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
	 * @return string
	 */
	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}
	/**
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @return void
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = (string) $value;
	}
	/** @return void */
	public function save() {
		++$this->saved;
	}
	/** @return float */
	public function get_total_tax() {
		return $this->tax;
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
	return (float) $product->get_price() * $qty;
}

/**
 * @return array<string,mixed>
 */
function hardal_test_ready_woo_settings() {
	return array(
		'tracking_domain'     => 'https://analytics.example.com',
		'tenant_id'           => 'tenant',
		'source_id'           => 'source',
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
				'tenant_id'       => 'tenant',
				'source_id'       => 'source',
				'auto_track'      => false,
				'spa'             => true,
			)
		);
		$settings = Hardal_Analytics_Settings::get();
		hardal_assert_same( 'https://analytics.example.com', $settings['tracking_domain'] );
		hardal_assert_same( 'tenant', $settings['tenant_id'] );
		hardal_assert_same( 'source', $settings['source_id'] );
		hardal_assert_false( $settings['auto_track'] );
		hardal_assert_true( $settings['spa'] );
		hardal_assert_true( $settings['woocommerce_enabled'] );
		hardal_assert_true( $settings['identify_enabled'] );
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
		$simple->terms      = array( 'product_cat' => array( 'Shirts', 'Sale' ) );
		$item               = Hardal_Analytics_WooCommerce_Items::item_from_product( $simple, 1, null );
		hardal_assert_same( 'TEE-1', $item['item_id'] );
		hardal_assert_same( 'Tee', $item['item_name'] );
		hardal_assert_same( 19.99, $item['price'] );
		hardal_assert_same( 1, $item['quantity'] );
		hardal_assert_same( 'Shirts', $item['item_category'] );
		hardal_assert_false( isset( $item['item_brand'] ) );

		$plain        = new Hardal_Analytics_Test_Product();
		$plain->id    = 8;
		$plain->sku   = '   ';
		$plain->name  = 'Cap';
		$plain->price = 12;
		$plain_item   = Hardal_Analytics_WooCommerce_Items::item_from_product( $plain, 2, null );
		hardal_assert_same( '8', $plain_item['item_id'] );
		hardal_assert_false( isset( $plain_item['item_category'] ) );

		$parent              = new Hardal_Analytics_Test_Product();
		$parent->id          = 10;
		$parent->sku         = 'PARENT';
		$parent->name        = 'Hoodie';
		$parent->terms       = array(
			'product_cat'   => array( 'Hoodies' ),
			'product_brand' => array( 'Hardal' ),
		);
		$variation           = new Hardal_Analytics_Test_Product();
		$variation->id       = 77;
		$variation->sku      = '';
		$variation->name     = 'Hoodie - Blue';
		$variation->price    = 10;
		$variation->type     = 'variation';
		$variation->parent_id = 10;
		$variation->parent   = $parent;
		$variation_item      = Hardal_Analytics_WooCommerce_Items::item_from_product( $variation, 3, 8.0 );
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
		$product->terms = array( 'product_cat' => array( 'Shirts' ) );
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

		$attributes = Hardal_Analytics_WooCommerce_Module::button_attributes( $product );
		hardal_assert_same( 'TEE-1', $attributes['data-hardal-item-id'] );
		hardal_assert_same( '19.99', $attributes['data-hardal-price'] );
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
		$parent->terms           = array(
			'product_cat'   => array( 'Hoodies' ),
			'product_brand' => array( 'Hardal' ),
		);
		$variation               = new Hardal_Analytics_Test_Product();
		$variation->id           = 77;
		$variation->sku          = '';
		$variation->name         = 'Hoodie - Blue';
		$variation->price        = 10;
		$variation->type         = 'variation';
		$variation->parent       = $parent;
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

		$payload = Hardal_Analytics_WooCommerce_Items::claim_purchase( $order );
		hardal_assert_same( '1001', $payload['transaction_id'] );
		hardal_assert_same( 24.0, $payload['value'] );
		hardal_assert_same( 'USD', $payload['currency'] );
		hardal_assert_same( '77', $payload['items'][0]['item_id'] );
		hardal_assert_same( 'Hoodie - Blue', $payload['items'][0]['item_name'] );
		hardal_assert_same( 8.0, $payload['items'][0]['price'] );
		hardal_assert_same( 3, $payload['items'][0]['quantity'] );
		hardal_assert_same( 'Hoodies', $payload['items'][0]['item_category'] );
		hardal_assert_same( 'Hardal', $payload['items'][0]['item_brand'] );
		hardal_assert_same( '1', $order->get_meta( '_hardal_purchase_tracked' ) );
		hardal_assert_same( 1, $order->saved );
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Items::claim_purchase( $order ) );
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
		hardal_assert_not_contains( 'hrd.consent(', file_get_contents( HARDAL_ANALYTICS_PATH . 'assets/js/woocommerce-events.js' ) );

		add_action( 'hardal_analytics_register_modules', array( 'Hardal_Analytics_WooCommerce_Module', 'register_with_plugin' ) );
		$plugin = new Hardal_Analytics_Plugin();
		$plugin->register_hooks();
		hardal_assert_true( $plugin->module( 'woocommerce' ) instanceof Hardal_Analytics_WooCommerce_Module );
		$plugin->register_hooks();
		hardal_assert_same( 1, count( $plugin->modules() ) );
	}
);

hardal_test(
	'lists, search, checkout coupons, shipping, payment, and purchase totals use canonical fields',
	static function () {
		$first            = new Hardal_Analytics_Test_Product();
		$first->id        = 1;
		$first->sku       = 'A';
		$first->name      = 'Alpha';
		$first->price     = 10;
		$first->terms     = array( 'product_cat' => array( 'Tops', 'Sale', 'New' ) );
		$second           = new Hardal_Analytics_Test_Product();
		$second->id       = 2;
		$second->name     = 'Beta';
		$second->price    = 5;
		$second->variant  = 'Blue / M';
		$second->type     = 'variation';
		$list             = Hardal_Analytics_WooCommerce_Items::view_item_list( array( $first, $second ), 'product_cat:tops', 'Tops' );
		hardal_assert_same( 'product_cat:tops', $list['item_list_id'] );
		hardal_assert_same( 0, $list['items'][0]['index'] );
		hardal_assert_same( 1, $list['items'][1]['index'] );
		hardal_assert_same( 'Tops', $list['items'][0]['item_category'] );
		hardal_assert_same( 'Sale', $list['items'][0]['item_category2'] );
		hardal_assert_same( 'New', $list['items'][0]['item_category3'] );
		hardal_assert_same( 'A', $list['items'][0]['item_sku'] );

		$selected = Hardal_Analytics_WooCommerce_Items::select_item( $first, 'search_results', 'Search Results', 2 );
		hardal_assert_same( 1, count( $selected['items'] ) );
		hardal_assert_same( 2, $selected['items'][0]['index'] );
		hardal_assert_same( array( 'search_term' => 'bluetooth speaker' ), Hardal_Analytics_WooCommerce_Items::search_event( ' bluetooth speaker ' ) );
		hardal_assert_same( null, Hardal_Analytics_WooCommerce_Items::search_event( '  ' ) );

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
		hardal_assert_same( 1.0, $checkout['items'][0]['discount'] );
		hardal_assert_same( 'WELCOME10', $checkout['items'][0]['coupon'] );

		$shipping = Hardal_Analytics_WooCommerce_Items::add_shipping_info( $cart, 'EUR', 'Next-day' );
		hardal_assert_same( 'Next-day', $shipping['shipping_tier'] );
		$payment = Hardal_Analytics_WooCommerce_Items::add_payment_info( $cart, 'EUR', 'Credit Card' );
		hardal_assert_same( 'Credit Card', $payment['payment_type'] );

		$removed = Hardal_Analytics_WooCommerce_Items::remove_from_cart( $cart->lines[0], 'EUR', 'WELCOME10' );
		hardal_assert_same( 9.0, $removed['value'] );
		hardal_assert_same( 'WELCOME10', $removed['coupon'] );

		$line            = new Hardal_Analytics_Test_Line();
		$line->product   = $first;
		$line->qty       = 1;
		$line->total     = 9;
		$line->subtotal  = 10;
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

		$flags = array(
			'signup' => '1',
			'login'  => '1',
		);
		$events = Hardal_Analytics_WooCommerce_Items::consume_account_flags( $flags );
		hardal_assert_same( 'sign_up', $events[0]['event'] );
		hardal_assert_same( array( 'method' => 'WordPress' ), $events[0]['payload'] );
		hardal_assert_same( 'login', $events[1]['event'] );
		hardal_assert_same( array( 'method' => 'WordPress' ), $events[1]['payload'] );
		hardal_assert_same( array(), Hardal_Analytics_WooCommerce_Items::consume_account_flags( $flags ) );

		$off = hardal_test_ready_woo_settings();
		$off['identify_enabled'] = false;
		$off['woocommerce_enabled'] = false;
		hardal_assert_false( Hardal_Analytics_WooCommerce_Module::should_enqueue_script( true, $off, array() ) );
	}
);

function home_url( $path ) {
	return 'https://example.com/store' . $path;
}

hardal_test(
	'without WooCommerce only the storefront script receives home, admin AJAX and commerce settings',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		$other = array( 'id' => 'another-js' );
		hardal_assert_same( $other, apply_filters( 'wp_script_attributes', $other ) );
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( home_url( '/' ), $attrs['data-hardal-home'] );
		hardal_assert_same( admin_url( 'admin-ajax.php' ), $attrs['data-hardal-admin-ajax'] );
		hardal_assert_same( 'off', $attrs['data-hardal-commerce'] );
		$module->ajax_session();
		hardal_assert_same( null, $GLOBALS['hardal_test']['json']['identify'] );
		hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
	}
);

function WC() {
	return $GLOBALS['hardal_test']['woocommerce'] ?? null;
}

function wp_verify_nonce( $nonce, $action ) {
	return false;
}

function wp_unslash( $value ) {
	return $value;
}

function wp_send_json_success( $data ) {
	$GLOBALS['hardal_test']['json'] = $data;
}

class Hardal_Test_Woo_Session {
	private $values = array();

	public function get( $key, $default = null ) {
		return $this->values[ $key ] ?? $default;
	}

	public function set( $key, $value ) {
		$this->values[ $key ] = $value;
	}
}

hardal_test(
	'guest removals preserve the discounted payload once per line and session before or after removal',
	static function () {
		class WooCommerce {}
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module  = new Hardal_Analytics_WooCommerce_Module();
		$cart    = new Hardal_Analytics_Test_Cart();
		$session = new Hardal_Test_Woo_Session();
		$GLOBALS['hardal_test']['woocommerce'] = (object) array( 'cart' => $cart, 'session' => $session );
		$product = new Hardal_Analytics_Test_Product();
		$product->id = 42;
		$cart->coupons = array( 'SAVE' );
		$line = array( 'data' => $product, 'product_id' => 42, 'quantity' => 2, 'line_total' => 18, 'line_subtotal' => 20 );
		$expected = Hardal_Analytics_WooCommerce_Items::remove_from_cart( $line, '', 'SAVE' );
		$_REQUEST['cart_item_key'] = 'key';
		try {
			$cart->lines['key'] = $line;
			$module->ajax_session();
			hardal_assert_same( 2, $GLOBALS['hardal_test']['json']['cart']['key']['quantity'] );
			$module->capture_removal( 'key', $cart );
			$cart->lines = array();
			WC()->session = new Hardal_Test_Woo_Session();
			$module->ajax_remove_from_cart();
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
			WC()->session = $session;
			$module->ajax_remove_from_cart();
			hardal_assert_same( 'remove_from_cart', $GLOBALS['hardal_test']['json']['event'] );
			hardal_assert_same( $expected, $GLOBALS['hardal_test']['json']['payload'] );
			$module->ajax_remove_from_cart();
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );

			$cart->lines['key'] = $line;
			$module->reset_removal( 'key' );
			$module->ajax_remove_from_cart();
			hardal_assert_same( $expected, $GLOBALS['hardal_test']['json']['payload'] );
			$module->capture_removal( 'key', $cart );
			$cart->lines = array();
			$module->ajax_remove_from_cart();
			hardal_assert_same( null, $GLOBALS['hardal_test']['json']['event'] );
		} finally {
			unset( $_REQUEST['cart_item_key'] );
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
		$cart->lines['key'] = array( 'data' => $product, 'product_id' => 42, 'variation_id' => 43, 'quantity' => 5 );
		$request = $_REQUEST;
		try {
			$_REQUEST = array( 'hardal_form_add' => 'rejected' );
			$module->ajax_session();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );

			$_REQUEST = array( 'hardal_form_add' => 'accepted', 'add-to-cart' => '42', 'variation_id' => '44' );
			$module->capture_form_add( 'key', 42, 2, 43 );
			$module->ajax_session();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
			$_REQUEST['variation_id'] = '43';
			$module->capture_form_add( 'key', 42, 2, 43 );
			$_REQUEST = array( 'hardal_form_add' => 'accepted' );
			WC()->session = new Hardal_Test_Woo_Session();
			$module->ajax_session();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
			WC()->session = $session;
			$module->ajax_session();
			$expected = Hardal_Analytics_WooCommerce_Items::add_to_cart( $product, 2, '' );
			hardal_assert_same( array( array( 'event' => 'add_to_cart', 'payload' => $expected ) ), $GLOBALS['hardal_test']['json']['events'] );
			$module->ajax_session();
			hardal_assert_same( array(), $GLOBALS['hardal_test']['json']['events'] );
		} finally {
			$_REQUEST = $request;
		}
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
	'storefront script receives the configured order-received endpoint',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$GLOBALS['hardal_test']['options']['woocommerce_checkout_order_received_endpoint'] = 'thanks';
		$module = new Hardal_Analytics_WooCommerce_Module();
		$module->enqueue_script();
		$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
		hardal_assert_same( 'thanks', $attrs['data-hardal-order-received'] );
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
		$request = $_REQUEST;
		try {
			foreach ( array( 'view_item', 'add_to_cart', 'select_item', 'item_list' ) as $action ) {
				$method = 'ajax_' . $action;
				foreach ( array( 2, 3, 4, 5, 7, 99 ) as $id ) {
					$_REQUEST = array( 'product_id' => (string) $id, 'product_ids' => (string) $id );
					$module->$method();
					hardal_assert_same( $empty, $GLOBALS['hardal_test']['json'] );
				}
				$_REQUEST = array( 'product_id' => '1', 'product_ids' => '2,1,3,4,5,7' );
				$module->$method();
				hardal_assert_same( 'item_list' === $action ? 'view_item_list' : $action, $GLOBALS['hardal_test']['json']['event'] );
				hardal_assert_same( array( '1' ), array_column( $GLOBALS['hardal_test']['json']['payload']['items'], 'item_id' ) );
			}
			$_REQUEST = array( 'product_id' => '1', 'variation_id' => '7' );
			$module->ajax_add_to_cart();
			hardal_assert_same( $empty, $GLOBALS['hardal_test']['json'] );
			$_REQUEST['variation_id'] = '6';
			$module->ajax_add_to_cart();
			hardal_assert_same( '6', $GLOBALS['hardal_test']['json']['payload']['items'][0]['item_id'] );
			foreach ( array( 2, 3, 4, 5, 99 ) as $parent_id ) {
				$products[6]->parent_id = $parent_id;
				$module->ajax_add_to_cart();
				hardal_assert_same( $empty, $GLOBALS['hardal_test']['json'] );
			}
		} finally {
			$_REQUEST = $request;
		}
	}
);

hardal_test(
	'view and select return payloads for published out-of-stock and search-only products',
	static function () {
		hardal_test_set_option( hardal_test_ready_woo_settings() );
		$module = new Hardal_Analytics_WooCommerce_Module();
		$request = $_REQUEST;
		try {
			// Simulate a store hiding out-of-stock items and a non-search AJAX request.
			foreach ( array( 8 => 'visible', 9 => 'search' ) as $id => $visibility ) {
				$product = new Hardal_Analytics_Test_Product();
				$product->id = $id;
				$product->visible = false;
				$product->catalog_visibility = $visibility;
				$GLOBALS['hardal_test']['products'][ $id ] = $product;
				$_REQUEST = array( 'product_id' => (string) $id );
				foreach ( array( 'view_item', 'select_item' ) as $action ) {
					$method = 'ajax_' . $action;
					$module->$method();
					hardal_assert_same( $action, $GLOBALS['hardal_test']['json']['event'] );
					hardal_assert_same( (string) $id, $GLOBALS['hardal_test']['json']['payload']['items'][0]['item_id'] );
				}
			}
		} finally {
			$_REQUEST = $request;
		}
	}
);
