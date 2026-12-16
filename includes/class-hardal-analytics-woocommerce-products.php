<?php
/**
 * Product data for WooCommerce storefront events.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collect product IDs during rendering and expose only public catalog data.
 */
class Hardal_Analytics_WooCommerce_Products {

	/**
	 * Public product candidates encountered while rendering grids.
	 *
	 * @var array
	 */
	private $products = array();

	/**
	 * Watch classic and block product loops before templates render.
	 */
	public function collect() {
		add_action(
			'the_post',
			function ( $post ) {
				if ( 'product' === $post->post_type ) {
					$this->products[ $post->ID ] = true;
				}
			}
		);
		add_filter(
			'woocommerce_post_class',
			function ( $classes, $product ) {
				$this->products[ $product->get_id() ] = true;
				return $classes;
			},
			10,
			2
		);
	}

	/**
	 * Build the item data needed for initial impressions and clicks.
	 *
	 * @param string $currency Store currency.
	 * @return array
	 */
	public function payloads( $currency ) {
		$payloads = array();
		if ( is_product() ) {
			$id                    = get_queried_object_id();
			$this->products[ $id ] = true;
			$product               = $this->public_product( $id );
			if ( $product && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_visible_children() as $child ) {
					$this->products[ $child ] = true;
				}
			}
		}
		foreach ( array_keys( $this->products ) as $id ) {
			$product = $this->public_product( $id );
			if ( $product ) {
				$payloads[ $id ] = Hardal_Analytics_WooCommerce_Items::view_item( $product, $currency );
			}
		}
		return $payloads;
	}

	/**
	 * Load a publicly readable product for a visitor-supplied ID.
	 *
	 * @since 1.2.0
	 *
	 * @param int $id Product or variation ID.
	 * @return WC_Product|null
	 */
	public function public_product( $id ) {
		$product = $this->published_product( $id );
		if ( $product && $product->is_type( 'variation' ) && ! $this->published_product( $product->get_parent_id() ) ) {
			return null;
		}
		return $product;
	}

	/**
	 * Apply the same visibility rules to a variation and its parent.
	 *
	 * @param int $id Product ID.
	 * @return WC_Product|null
	 */
	private function published_product( $id ) {
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product || 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility() ) {
			return null;
		}
		return '' === get_post_field( 'post_password', $id, 'raw' ) ? $product : null;
	}
}
