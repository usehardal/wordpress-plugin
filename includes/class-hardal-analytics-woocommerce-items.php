<?php
/**
 * Builds Hardal ecommerce item and event payloads from WooCommerce objects.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps products, cart lines, and orders onto Hardal standard events.
 *
 * Prices exclude tax and shipping. Purchase dedupe uses order meta so a
 * reloaded thank-you page cannot emit a second purchase.
 *
 * @since 1.1.0
 */
class Hardal_Analytics_WooCommerce_Items {

	/**
	 * Order meta flag set after the first purchase payload is issued.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const PURCHASE_META_KEY = '_hardal_purchase_tracked';

	/**
	 * Product view payload for one product.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product  Product or variation.
	 * @param string $currency Store currency code.
	 * @return array<string,mixed>
	 */
	public static function view_item( $product, $currency ) {
		$item = self::item_from_product( $product, 1, null );
		return self::event_payload( $currency, array( $item ), (float) $item['price'] );
	}

	/**
	 * Add-to-cart payload. Value is the unit price times quantity.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product  Product or variation that was added.
	 * @param int    $quantity Quantity added.
	 * @param string $currency Store currency code.
	 * @return array<string,mixed>
	 */
	public static function add_to_cart( $product, $quantity, $currency ) {
		$quantity = self::quantity( $quantity );
		$item     = self::item_from_product( $product, $quantity, null );
		$value    = round( (float) $item['price'] * $quantity, 2 );
		return self::event_payload( $currency, array( $item ), $value );
	}

	/**
	 * Checkout payload from a WooCommerce cart.
	 *
	 * Value is the sum of line totals after item discounts, excluding shipping and tax.
	 *
	 * @since 1.1.0
	 *
	 * @param object $cart     Cart with get_cart().
	 * @param string $currency Store currency code.
	 * @return array<string,mixed>
	 */
	public static function begin_checkout( $cart, $currency ) {
		$items = array();
		$value = 0.0;
		$lines = ( is_object( $cart ) && method_exists( $cart, 'get_cart' ) ) ? $cart->get_cart() : array();
		if ( ! is_array( $lines ) ) {
			$lines = array();
		}

		$coupon = self::coupon_list( $cart );
		foreach ( $lines as $line ) {
			$built = self::line_item( $line, $coupon );
			if ( null === $built ) {
				continue;
			}
			$value  += $built['line_total'];
			$items[] = $built['item'];
		}

		return self::with_coupon( self::event_payload( $currency, $items, round( $value, 2 ) ), $coupon );
	}

	/**
	 * Cart page payload. Same monetary fields as checkout.
	 *
	 * @since 1.2.0
	 *
	 * @param object $cart     Cart with get_cart().
	 * @param string $currency Store currency code.
	 * @return array<string,mixed>
	 */
	public static function view_cart( $cart, $currency ) {
		return self::begin_checkout( $cart, $currency );
	}

	/**
	 * Shipping-method payload. Adds shipping_tier to the checkout shape.
	 *
	 * @since 1.2.0
	 *
	 * @param object $cart     Cart.
	 * @param string $currency Currency code.
	 * @param string $tier     Selected shipping method label.
	 * @return array<string,mixed>
	 */
	public static function add_shipping_info( $cart, $currency, $tier ) {
		$payload                  = self::begin_checkout( $cart, $currency );
		$payload['shipping_tier'] = (string) $tier;
		return $payload;
	}

	/**
	 * Payment-method payload. Adds payment_type to the checkout shape.
	 *
	 * @since 1.2.0
	 *
	 * @param object $cart     Cart.
	 * @param string $currency Currency code.
	 * @param string $type     Selected payment method label.
	 * @return array<string,mixed>
	 */
	public static function add_payment_info( $cart, $currency, $type ) {
		$payload                 = self::begin_checkout( $cart, $currency );
		$payload['payment_type'] = (string) $type;
		return $payload;
	}

	/**
	 * Remove-from-cart payload for one cart line.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $line     Cart line.
	 * @param string              $currency Currency code.
	 * @param string              $coupon   Applied coupon codes, if any.
	 * @return array<string,mixed>|null
	 */
	public static function remove_from_cart( array $line, $currency, $coupon = '' ) {
		$built = self::line_item( $line, $coupon );
		if ( null === $built ) {
			return null;
		}
		return self::with_coupon(
			self::event_payload( $currency, array( $built['item'] ), round( $built['line_total'], 2 ) ),
			$coupon
		);
	}

	/**
	 * Product list payload with a zero-based index on each item.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int,object> $products Products in list order.
	 * @param string            $list_id  Stable list id.
	 * @param string            $list_name Visible list name.
	 * @return array<string,mixed>
	 */
	public static function view_item_list( array $products, $list_id, $list_name ) {
		$items = array();
		$index = 0;
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) ) {
				continue;
			}
			$items[] = self::item_from_product( $product, 1, null, array( 'index' => $index ) );
			++$index;
		}
		return array(
			'item_list_id'   => (string) $list_id,
			'item_list_name' => (string) $list_name,
			'items'          => $items,
		);
	}

	/**
	 * One selected list item.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product   Product.
	 * @param string $list_id   List id.
	 * @param string $list_name List name.
	 * @param int    $index     Zero-based position.
	 * @return array<string,mixed>
	 */
	public static function select_item( $product, $list_id, $list_name, $index ) {
		return array(
			'item_list_id'   => (string) $list_id,
			'item_list_name' => (string) $list_name,
			'items'          => array(
				self::item_from_product( $product, 1, null, array( 'index' => (int) $index ) ),
			),
		);
	}

	/**
	 * Site search payload.
	 *
	 * @since 1.2.0
	 *
	 * @param string $term Search query.
	 * @return array<string,string>|null
	 */
	public static function search_event( $term ) {
		$term = trim( (string) $term );
		if ( '' === $term ) {
			return null;
		}
		return array(
			'search_term' => $term,
		);
	}

	/**
	 * Account event payload. Method is always WordPress for this plugin.
	 *
	 * @since 1.2.0
	 *
	 * @param string $event Event name, login or sign_up.
	 * @return array<string,string>|null
	 */
	public static function account_event( $event ) {
		if ( 'login' !== $event && 'sign_up' !== $event ) {
			return null;
		}
		return array(
			'method' => 'WordPress',
		);
	}

	/**
	 * Take pending login and signup flags once.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $flags Flags with login and signup keys. Cleared when consumed.
	 * @return array<int,array<string,mixed>>
	 */
	public static function consume_account_flags( array &$flags ) {
		$events = array();
		if ( ! empty( $flags['signup'] ) ) {
			$events[]        = array(
				'event'   => 'sign_up',
				'payload' => self::account_event( 'sign_up' ),
			);
			$flags['signup'] = '';
		}
		if ( ! empty( $flags['login'] ) ) {
			$events[]       = array(
				'event'   => 'login',
				'payload' => self::account_event( 'login' ),
			);
			$flags['login'] = '';
		}
		return $events;
	}

	/**
	 * Identify payload. Empty traits are omitted.
	 *
	 * @since 1.2.0
	 *
	 * @param int|string          $user_id Stable user id.
	 * @param array<string,mixed> $traits  Candidate traits.
	 * @return array<string,mixed>|null
	 */
	public static function identity( $user_id, array $traits ) {
		if ( (int) $user_id < 1 ) {
			return null;
		}
		$allowed = array( 'email', 'firstName', 'lastName', 'phone', 'city', 'state', 'zip', 'country' );
		$clean   = array();
		foreach ( $allowed as $key ) {
			if ( ! isset( $traits[ $key ] ) ) {
				continue;
			}
			$value = trim( (string) $traits[ $key ] );
			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}
		return array(
			'userId' => (string) $user_id,
			'traits' => $clean,
		);
	}

	/**
	 * Purchase payload, or null when the order must not be tracked.
	 *
	 * Does not write order meta. Callers persist the dedupe flag after issuing the payload.
	 *
	 * @since 1.1.0
	 *
	 * @param object $order Order object.
	 * @return array<string,mixed>|null
	 */
	public static function purchase( $order ) {
		if ( ! self::should_track_purchase( $order ) ) {
			return null;
		}

		$items  = array();
		$value  = 0.0;
		$coupon = self::coupon_list( $order );
		$lines  = method_exists( $order, 'get_items' ) ? $order->get_items( 'line_item' ) : array();
		if ( ! is_array( $lines ) ) {
			$lines = array();
		}

		foreach ( $lines as $line ) {
			if ( ! is_object( $line ) || ! method_exists( $line, 'get_product' ) ) {
				continue;
			}
			$product = $line->get_product();
			if ( ! $product ) {
				continue;
			}
			$quantity = self::quantity( method_exists( $line, 'get_quantity' ) ? $line->get_quantity() : 1 );
			$total    = method_exists( $line, 'get_total' ) ? (float) $line->get_total() : 0.0;
			$subtotal = method_exists( $line, 'get_subtotal' ) ? (float) $line->get_subtotal() : $total;
			$unit     = round( $total / $quantity, 2 );
			$value   += $total;
			$context  = array();
			if ( '' !== $coupon ) {
				$context['coupon'] = $coupon;
			}
			$discount = round( ( $subtotal - $total ) / $quantity, 2 );
			if ( $discount > 0 ) {
				$context['discount'] = $discount;
			}
			$items[] = self::item_from_product( $product, $quantity, $unit, $context );
		}

		$number = method_exists( $order, 'get_order_number' ) ? $order->get_order_number() : '';
		if ( '' === (string) $number && method_exists( $order, 'get_id' ) ) {
			$number = $order->get_id();
		}

		$payload = array(
			'transaction_id' => (string) $number,
			'value'          => round( $value, 2 ),
			'currency'       => method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '',
			'tax'            => method_exists( $order, 'get_total_tax' ) ? round( (float) $order->get_total_tax(), 2 ) : 0.0,
			'shipping'       => method_exists( $order, 'get_shipping_total' ) ? round( (float) $order->get_shipping_total(), 2 ) : 0.0,
			'items'          => $items,
		);
		return self::with_coupon( $payload, $coupon );
	}

	/**
	 * Whether this order should emit purchase.
	 *
	 * Failed orders are excluded. An existing dedupe flag suppresses repeats.
	 *
	 * @since 1.1.0
	 *
	 * @param object $order Order object.
	 * @return bool
	 */
	public static function should_track_purchase( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'has_status' ) ) {
			return false;
		}
		if ( $order->has_status( 'failed' ) ) {
			return false;
		}
		if ( method_exists( $order, 'get_meta' ) && '1' === (string) $order->get_meta( self::PURCHASE_META_KEY ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Persist the purchase dedupe flag with HPOS-compatible order CRUD.
	 *
	 * @since 1.1.0
	 *
	 * @param object $order Order object.
	 * @return void
	 */
	public static function mark_purchase_tracked( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		$order->update_meta_data( self::PURCHASE_META_KEY, '1' );
		if ( method_exists( $order, 'save' ) ) {
			$order->save();
		}
	}

	/**
	 * Issue one purchase payload and mark the order so it cannot be issued again.
	 *
	 * @since 1.1.0
	 *
	 * @param object $order Order object.
	 * @return array<string,mixed>|null
	 */
	public static function claim_purchase( $order ) {
		$payload = self::purchase( $order );
		if ( null === $payload ) {
			return null;
		}
		self::mark_purchase_tracked( $order );
		return $payload;
	}

	/**
	 * True when the supplied key matches the order key.
	 *
	 * @since 1.1.0
	 *
	 * @param object $order Order object.
	 * @param string $key   Key from the order-received URL.
	 * @return bool
	 */
	public static function order_key_matches( $order, $key ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_key' ) ) {
			return false;
		}
		$actual = (string) $order->get_order_key();
		$given  = (string) $key;
		if ( '' === $actual || '' === $given ) {
			return false;
		}
		return hash_equals( $actual, $given );
	}

	/**
	 * One Hardal item.
	 *
	 * Variation SKUs win over the parent SKU. An empty SKU falls back to the
	 * variation id, or the product id for a simple product. Category is read
	 * from the parent of a variation.
	 *
	 * @since 1.1.0
	 *
	 * @param object              $product    Product or variation.
	 * @param int                 $quantity   Quantity.
	 * @param float|null          $unit_price Discounted unit price, or null to use the catalog price.
	 * @param array<string,mixed> $context    Optional index, coupon, and discount.
	 * @return array<string,mixed>
	 */
	public static function item_from_product( $product, $quantity, $unit_price, array $context = array() ) {
		$quantity = self::quantity( $quantity );
		$catalog  = self::catalog_price( $product );
		$price    = null === $unit_price ? $catalog : round( (float) $unit_price, 2 );
		$sku      = self::raw_sku( $product );
		$item     = array(
			'item_id'   => '' !== $sku ? $sku : self::item_id( $product ),
			'item_name' => self::item_name( $product ),
			'price'     => $price,
			'quantity'  => $quantity,
		);
		if ( '' !== $sku ) {
			$item['item_sku'] = $sku;
		}

		$categories = self::category_names( $product );
		if ( isset( $categories[0] ) ) {
			$item['item_category'] = $categories[0];
		}
		if ( isset( $categories[1] ) ) {
			$item['item_category2'] = $categories[1];
		}
		if ( isset( $categories[2] ) ) {
			$item['item_category3'] = $categories[2];
		}
		$brand = self::first_brand( $product );
		if ( '' !== $brand ) {
			$item['item_brand'] = $brand;
		}
		$variant = self::variant_label( $product );
		if ( '' !== $variant ) {
			$item['item_variant'] = $variant;
		}
		$url = self::product_url( $product );
		if ( '' !== $url ) {
			$item['item_url'] = $url;
		}

		if ( isset( $context['discount'] ) ) {
			$discount = round( (float) $context['discount'], 2 );
		} else {
			$discount = round( $catalog - $price, 2 );
		}
		if ( $discount > 0 ) {
			$item['discount'] = $discount;
		}
		if ( array_key_exists( 'index', $context ) ) {
			$item['index'] = (int) $context['index'];
		}
		if ( ! empty( $context['coupon'] ) ) {
			$item['coupon'] = (string) $context['coupon'];
		}

		return $item;
	}

	/**
	 * Store currency, or an empty string when WooCommerce is unavailable.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public static function store_currency() {
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			return (string) get_woocommerce_currency();
		}
		return '';
	}

	/**
	 * Catalog unit price excluding tax.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product or variation.
	 * @return float
	 */
	private static function catalog_price( $product ) {
		if ( function_exists( 'wc_get_price_excluding_tax' ) ) {
			return round( (float) wc_get_price_excluding_tax( $product, array( 'qty' => 1 ) ), 2 );
		}
		if ( is_object( $product ) && method_exists( $product, 'get_price' ) ) {
			return round( (float) $product->get_price(), 2 );
		}
		return 0.0;
	}

	/**
	 * SKU, or the variation or product id when the SKU is empty.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function item_id( $product ) {
		$sku = self::raw_sku( $product );
		if ( '' !== $sku ) {
			return $sku;
		}
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			return (string) $product->get_id();
		}
		return '';
	}

	/**
	 * Trimmed SKU, or an empty string.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function raw_sku( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_sku' ) ) {
			return trim( (string) $product->get_sku() );
		}
		return '';
	}

	/**
	 * Build one cart line into an item and its ex-tax line total.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed  $line   Cart line.
	 * @param string $coupon Applied coupons.
	 * @return array{item:array<string,mixed>,line_total:float}|null
	 */
	private static function line_item( $line, $coupon ) {
		if ( ! is_array( $line ) || empty( $line['data'] ) ) {
			return null;
		}
		$quantity   = self::quantity( isset( $line['quantity'] ) ? $line['quantity'] : 1 );
		$line_total = isset( $line['line_total'] ) ? (float) $line['line_total'] : null;
		$subtotal   = isset( $line['line_subtotal'] ) ? (float) $line['line_subtotal'] : null;
		$unit       = null;
		if ( null !== $line_total ) {
			$unit = round( $line_total / $quantity, 2 );
		}
		$context = array();
		if ( '' !== $coupon ) {
			$context['coupon'] = $coupon;
		}
		if ( null !== $line_total && null !== $subtotal ) {
			$discount = round( ( $subtotal - $line_total ) / $quantity, 2 );
			if ( $discount > 0 ) {
				$context['discount'] = $discount;
			}
		}
		$item = self::item_from_product( $line['data'], $quantity, $unit, $context );
		if ( null === $line_total ) {
			$line_total = (float) $item['price'] * $quantity;
		}
		return array(
			'item'       => $item,
			'line_total' => (float) $line_total,
		);
	}

	/**
	 * Comma-joined coupon codes from a cart or order.
	 *
	 * @since 1.2.0
	 *
	 * @param object $source Cart or order.
	 * @return string
	 */
	public static function coupon_codes( $source ) {
		return self::coupon_list( $source );
	}

	/**
	 * Comma-joined coupon codes from a cart or order.
	 *
	 * @since 1.2.0
	 *
	 * @param object $source Cart or order.
	 * @return string
	 */
	private static function coupon_list( $source ) {
		$codes = array();
		if ( is_object( $source ) && method_exists( $source, 'get_applied_coupons' ) ) {
			$codes = $source->get_applied_coupons();
		} elseif ( is_object( $source ) && method_exists( $source, 'get_coupon_codes' ) ) {
			$codes = $source->get_coupon_codes();
		}
		if ( ! is_array( $codes ) ) {
			return '';
		}
		$clean = array();
		foreach ( $codes as $code ) {
			$code = trim( (string) $code );
			if ( '' !== $code ) {
				$clean[] = $code;
			}
		}
		return implode( ',', $clean );
	}

	/**
	 * Add coupon to a payload when a code exists.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $payload Event payload.
	 * @param string              $coupon  Coupon codes.
	 * @return array<string,mixed>
	 */
	private static function with_coupon( array $payload, $coupon ) {
		if ( '' !== $coupon ) {
			$payload['coupon'] = $coupon;
		}
		return $payload;
	}

	/**
	 * Up to three category names. Variations inherit the parent list.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product Product or variation.
	 * @return string[]
	 */
	private static function category_names( $product ) {
		$source = $product;
		if ( self::is_variation( $product ) ) {
			$parent = self::parent_of( $product );
			if ( $parent ) {
				$source = $parent;
			}
		}
		$names = self::term_names( $source, 'product_cat' );
		return array_slice( $names, 0, 3 );
	}

	/**
	 * Formatted variation attributes.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function variant_label( $product ) {
		if ( ! self::is_variation( $product ) ) {
			return '';
		}
		if ( method_exists( $product, 'get_hardal_variant' ) ) {
			return trim( (string) $product->get_hardal_variant() );
		}
		if ( function_exists( 'wc_get_formatted_variation' ) ) {
			return trim( wp_strip_all_tags( (string) wc_get_formatted_variation( $product, true, false ) ) );
		}
		return '';
	}

	/**
	 * Product permalink when WordPress can resolve it.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function product_url( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_permalink' ) ) {
			return (string) $product->get_permalink();
		}
		if ( function_exists( 'get_permalink' ) && is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$url = get_permalink( (int) $product->get_id() );
			return is_string( $url ) ? $url : '';
		}
		return '';
	}

	/**
	 * Product or variation name.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function item_name( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_name' ) ) {
			return (string) $product->get_name();
		}
		return '';
	}

	/**
	 * Term names for one taxonomy.
	 *
	 * @since 1.2.0
	 *
	 * @param object $product  Product that owns the terms.
	 * @param string $taxonomy Taxonomy name.
	 * @return string[]
	 */
	private static function term_names( $product, $taxonomy ) {
		if ( is_object( $product ) && method_exists( $product, 'get_hardal_terms' ) ) {
			return self::names_from_list( $product->get_hardal_terms( $taxonomy ) );
		}
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! function_exists( 'get_the_terms' ) ) {
			return array();
		}
		$terms = get_the_terms( (int) $product->get_id(), $taxonomy );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $terms ) ) {
			return array();
		}
		return self::names_from_list( $terms );
	}

	/**
	 * Names from term objects or strings.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $names Term list.
	 * @return string[]
	 */
	private static function names_from_list( $names ) {
		if ( ! is_array( $names ) ) {
			return array();
		}
		$clean = array();
		foreach ( $names as $name ) {
			if ( is_object( $name ) && isset( $name->name ) ) {
				$name = $name->name;
			}
			$name = trim( (string) $name );
			if ( '' !== $name ) {
				$clean[] = $name;
			}
		}
		return $clean;
	}

	/**
	 * First product_brand name, from the product or its parent.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product or variation.
	 * @return string
	 */
	private static function first_brand( $product ) {
		$names = self::term_names( $product, 'product_brand' );
		if ( ! empty( $names ) || ! self::is_variation( $product ) ) {
			return isset( $names[0] ) ? $names[0] : '';
		}
		$parent = self::parent_of( $product );
		if ( ! $parent ) {
			return '';
		}
		$parent_names = self::term_names( $parent, 'product_brand' );
		return isset( $parent_names[0] ) ? $parent_names[0] : '';
	}

	/**
	 * Parent product for a variation.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Variation.
	 * @return object|null
	 */
	private static function parent_of( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_hardal_parent' ) ) {
			$parent = $product->get_hardal_parent();
			if ( $parent ) {
				return $parent;
			}
		}
		if ( function_exists( 'wc_get_product' ) && is_object( $product ) && method_exists( $product, 'get_parent_id' ) ) {
			$parent_id = (int) $product->get_parent_id();
			if ( $parent_id > 0 ) {
				$parent = wc_get_product( $parent_id );
				if ( $parent ) {
					return $parent;
				}
			}
		}
		return null;
	}

	/**
	 * Whether the product is a variation.
	 *
	 * @since 1.1.0
	 *
	 * @param object $product Product.
	 * @return bool
	 */
	private static function is_variation( $product ) {
		return is_object( $product ) && method_exists( $product, 'is_type' ) && $product->is_type( 'variation' );
	}

	/**
	 * Quantity of at least 1.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $quantity Raw quantity.
	 * @return int
	 */
	private static function quantity( $quantity ) {
		$quantity = (int) $quantity;
		if ( $quantity < 1 ) {
			return 1;
		}
		return $quantity;
	}

	/**
	 * Shared currency, value, and items envelope.
	 *
	 * @since 1.1.0
	 *
	 * @param string           $currency Currency code.
	 * @param array<int,array> $items    Items.
	 * @param float            $value    Event value.
	 * @return array<string,mixed>
	 */
	private static function event_payload( $currency, array $items, $value ) {
		return array(
			'currency' => (string) $currency,
			'value'    => round( (float) $value, 2 ),
			'items'    => array_values( $items ),
		);
	}
}
