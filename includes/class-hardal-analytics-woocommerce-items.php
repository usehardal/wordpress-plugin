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
 * Prices exclude tax and shipping. Order meta prevents repeat purchases on reload.
 *
 * @since 1.1.0
 */
class Hardal_Analytics_WooCommerce_Items {

	/**
	 * Order meta flag set when serving a purchase.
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
	 * @param float  $quantity Quantity added.
	 * @param string $currency Store currency code.
	 * @return array<string,mixed>
	 */
	public static function add_to_cart( $product, $quantity, $currency ) {
		$item  = self::item_from_product( $product, $quantity, null );
		$value = (float) $item['price'] * $item['quantity'];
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
		$items  = array();
		$value  = 0.0;
		$coupon = self::coupon_codes( $cart );
		foreach ( $cart->get_cart() as $line ) {
			$built = self::line_item( $line );
			if ( null === $built ) {
				continue;
			}
			$value  += $built['line_total'];
			$items[] = $built['item'];
		}

		return self::with_coupon( self::event_payload( $currency, $items, $value ), $coupon );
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
		$payload = self::begin_checkout( $cart, $currency );
		unset( $payload['coupon'] );
		return $payload;
	}

	/**
	 * Remove-from-cart payload for one cart line.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,mixed> $line     Cart line.
	 * @param string              $currency Currency code.
	 * @return array<string,mixed>|null
	 */
	public static function remove_from_cart( array $line, $currency ) {
		return self::cart_change( $line, $currency, $line['quantity'] ?? 1 );
	}

	/**
	 * Price only the changed quantity of an already discounted cart line.
	 *
	 * @param array  $line     Full WooCommerce line.
	 * @param string $currency Active currency.
	 * @param float  $quantity Changed quantity.
	 * @return array|null
	 */
	public static function cart_change( array $line, $currency, $quantity ) {
		$full = (float) ( $line['quantity'] ?? 1 );
		if ( $full > 0 && $full !== (float) $quantity && isset( $line['line_total'] ) ) {
			$line['line_total'] = $line['line_total'] / $full * $quantity;
		}
		$line['quantity'] = $quantity;
		$built            = self::line_item( $line );
		if ( null === $built ) {
			return null;
		}
		return self::event_payload( $currency, array( $built['item'] ), $built['line_total'] );
	}

	/**
	 * Product list payload in display order.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int,object> $products  Products in list order.
	 * @param string            $list_id   Stable list id.
	 * @param string            $list_name Visible list name.
	 * @return array<string,mixed>
	 */
	public static function view_item_list( array $products, $list_id, $list_name ) {
		$items = array();
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) ) {
				continue;
			}
			$items[] = self::item_from_product( $product, 1, null );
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
	 * @return array<string,mixed>
	 */
	public static function select_item( $product, $list_id, $list_name ) {
		return self::view_item_list( array( $product ), $list_id, $list_name );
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
			if ( ! isset( $traits[ $key ] ) || ! is_scalar( $traits[ $key ] ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $traits[ $key ] );
			if ( 'phone' === $key ) {
				$digits = preg_replace( '/[\s().+-]/', '', $value );
				if ( is_string( $digits ) && preg_match( '/^[0-9]{1,15}$/D', $digits ) ) {
					$clean[ $key ] = (float) $digits;
				}
			} elseif ( '' !== $value ) {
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
	 * Does not write order meta. The dedupe flag is set once the page reports the purchase handed to the tracker.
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
		$coupon = self::coupon_codes( $order );
		foreach ( $order->get_items( 'line_item' ) as $line ) {
			$product  = $line->get_product();
			$quantity = self::quantity( $line->get_quantity() );
			$total    = (float) $line->get_total();
			$unit     = $total / $quantity;
			if ( $product ) {
				$item = self::item_from_product( $product, $quantity, $unit );
			} else {
				// Keep a historical order line even after catalog deletion.
				$id   = $line->get_variation_id() ? $line->get_variation_id() : $line->get_product_id();
				$item = array(
					'item_id'       => (string) $id,
					'item_name'     => wp_strip_all_tags( $line->get_name() ),
					'item_brand'    => '',
					'item_category' => '',
					'price'         => $unit,
					'quantity'      => $quantity,
				);
			}
			$items[] = $item;
		}

		$number   = (string) $order->get_order_number();
		$currency = (string) $order->get_currency();
		if ( ! $items || '' === $number || ! self::valid_currency( $currency ) ) {
			return null;
		}
		$tax      = (float) $order->get_total_tax();
		$shipping = (float) $order->get_shipping_total();
		// The order total includes fees. Keep its currency precision.
		$value   = (float) $order->get_total() - $tax - $shipping;
		$payload = array(
			'transaction_id' => (string) $number,
			'value'          => round( $value, 8 ),
			'currency'       => $currency,
			'tax'            => $tax,
			'shipping'       => $shipping,
			'shipping_tier'  => wp_strip_all_tags( $order->get_shipping_method() ),
			'payment_type'   => wp_strip_all_tags( $order->get_payment_method_title() ),
			'items'          => $items,
		);
		return self::with_coupon( $payload, $coupon );
	}

	/**
	 * Whether this order should emit purchase.
	 *
	 * Only confirmed orders qualify. An existing dedupe flag suppresses repeats.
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
		if ( ! $order->has_status( 'processing' ) && ! $order->has_status( 'completed' ) && ! $order->has_status( 'on-hold' ) ) {
			return false;
		}
		return '1' !== (string) $order->get_meta( self::PURCHASE_META_KEY );
	}

	/**
	 * Mark an authorized purchase as served through WooCommerce CRUD.
	 *
	 * @param object $order Authorized order.
	 */
	public static function mark_purchase_served( $order ) {
		$order->update_meta_data( self::PURCHASE_META_KEY, '1' );
		$order->save_meta_data();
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
	 * @param object     $product    Product or variation.
	 * @param float      $quantity   Quantity.
	 * @param float|null $unit_price Discounted unit price, or null to use the catalog price.
	 * @return array<string,mixed>
	 */
	public static function item_from_product( $product, $quantity, $unit_price ) {
		$raw        = (float) $quantity;
		$quantity   = self::quantity( $quantity );
		$price      = null === $unit_price ? self::catalog_price( $product ) : (float) $unit_price;
		$sku        = trim( (string) $product->get_sku( 'edit' ) );
		$catalog_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( null === $unit_price && $raw > 0 && $raw !== (float) $quantity ) {
			$price *= $raw;
		}
		return array(
			'item_id'       => '' !== $sku ? $sku : (string) $product->get_id(),
			'item_name'     => wp_strip_all_tags( $product->get_name() ),
			'item_brand'    => self::first_term_name( $catalog_id, 'product_brand' ),
			'item_category' => self::first_term_name( $catalog_id, 'product_cat' ),
			'price'         => $price,
			'quantity'      => $quantity,
		);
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
		if ( ! $product->is_type( 'variable' ) ) {
			return self::money( wc_get_price_excluding_tax( $product ) );
		}

		// Variations can use different tax classes.
		$prices  = $product->get_variation_prices( false );
		$minimum = null;
		foreach ( $prices['price'] as $id => $price ) {
			$variation = wc_get_product( $id );
			if ( $variation && is_numeric( $price ) ) {
				$net     = (float) wc_get_price_excluding_tax( $variation, array( 'price' => $price ) );
				$minimum = null === $minimum ? $net : min( $minimum, $net );
			}
		}
		return self::money( $minimum ?? 0 );
	}

	/**
	 * Build one cart line into an item and its ex-tax line total.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $line Cart line.
	 * @return array{item:array<string,mixed>,line_total:float}|null
	 */
	private static function line_item( $line ) {
		if ( ! is_array( $line ) || empty( $line['data'] ) ) {
			return null;
		}
		$raw        = $line['quantity'] ?? 1;
		$quantity   = self::quantity( $raw );
		$line_total = isset( $line['line_total'] ) ? (float) $line['line_total'] : null;
		$unit       = null === $line_total ? null : $line_total / $quantity;
		$item       = self::item_from_product( $line['data'], $raw, $unit );
		if ( null === $line_total ) {
			$line_total = (float) $item['price'] * $quantity;
		}
		return array(
			'item'       => $item,
			'line_total' => (float) $line_total,
		);
	}

	/**
	 * Round totals only, retaining unit precision on indivisible lines.
	 *
	 * @param float $amount Store amount.
	 * @return float
	 */
	private static function money( $amount ) {
		return round( (float) $amount, wc_get_price_decimals() );
	}

	/**
	 * Reject missing and malformed currency codes before issuing events.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function valid_currency( $currency ) {
		return 1 === preg_match( '/^[A-Z]{3}$/D', $currency );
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
		$codes = method_exists( $source, 'get_coupon_codes' ) ? $source->get_coupon_codes() : $source->get_applied_coupons();
		return implode( ',', array_filter( array_map( 'trim', $codes ), 'strlen' ) );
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
	 * Variations use the parent product's taxonomy terms.
	 *
	 * @param int    $id       Catalog product ID.
	 * @param string $taxonomy Brand or category taxonomy.
	 * @return string
	 */
	private static function first_term_name( $id, $taxonomy ) {
		$terms = get_the_terms( $id, $taxonomy );
		return is_array( $terms ) && $terms ? wp_strip_all_tags( reset( $terms )->name ) : '';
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
		// Hardal requires an integer. Treat a measured line as one item
		// priced at its full total instead of inventing a unit of measure.
		$units = (int) $quantity;
		return $units > 0 && (float) $units === (float) $quantity ? $units : 1;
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
			'value'    => self::money( $value ),
			'items'    => array_values( $items ),
		);
	}
}
