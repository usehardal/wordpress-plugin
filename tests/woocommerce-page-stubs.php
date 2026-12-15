<?php
/**
 * Storefront page rendering for the standalone test suite.
 *
 * @package Hardal_Analytics
 */

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function is_product() {
	return ! empty( $GLOBALS['hardal_test']['product_page'] );
}

function get_queried_object_id() {
	return $GLOBALS['hardal_test']['product_page'];
}

function is_cart() {
	return ! empty( $GLOBALS['hardal_test']['cart_page'] );
}

function is_checkout() {
	return ! empty( $GLOBALS['hardal_test']['checkout_page'] );
}

function is_wc_endpoint_url( $name ) {
	return ! empty( $GLOBALS['hardal_test'][ $name ] );
}

function is_order_received_page() {
	return isset( $_REQUEST['order_id'] );
}

function get_query_var( $name ) {
	hardal_assert_same( 'order-received', $name );
	return $_REQUEST['order_id'];
}

function hardal_test_page( $module ) {
	if ( empty( $GLOBALS['hardal_test']['enqueued_scripts'] ) ) {
		$module->enqueue_script();
	}
	$attrs = apply_filters( 'wp_script_attributes', array( 'id' => $module::SCRIPT_HANDLE . '-js' ) );
	return json_decode( $attrs['data-hardal-page'], true );
}

function hardal_test_purchase_page( $module ) {
	$page = hardal_test_page( $module );
	$GLOBALS['hardal_test']['json'] = $page['events'][0] ?? array( 'event' => null, 'payload' => null );
}
