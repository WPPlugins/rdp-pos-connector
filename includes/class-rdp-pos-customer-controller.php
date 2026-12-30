<?php
/**
 * POS customer lookup API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated, bounded customer lookup. */
final class RDP_POS_Customer_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function authorize_customer_lookup( $request ) {
		return $this->device_auth->authorize_staff( $request, array( 'customers.lookup' ) );
	}

	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/customers',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_customers' ),
				'permission_callback' => array( $this, 'authorize_customer_lookup' ),
				'args'                => array(
					'search' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_search' ),
					),
				),
			)
		);
		register_rest_route( 'rdp-pos/v1', '/customers', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'create_customer' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/customers/(?P<customer_id>\d+)/orders', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'customer_order_history' ),
			'permission_callback' => array( $this, 'authorize_device' ),
			'args' => array( 'customer_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	/** Create a WooCommerce Customer account from the POS. */
	public function create_customer( $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = RDP_POS_Staff_Store::get_session_staff( isset( $body['staff_session_token'] ) ? (string) $body['staff_session_token'] : '', $device_uuid, isset( $body['staff_id'] ) ? absint( $body['staff_id'] ) : 0 );
		if ( ! $staff || empty( RDP_POS_Staff_Store::session_permissions( $staff )['customers.create'] ) ) {
			return new WP_Error( 'rdp_pos_customer_create_forbidden', __( 'Sign in with an account that can create customers.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$first_name = isset( $body['first_name'] ) ? sanitize_text_field( $body['first_name'] ) : '';
		$last_name = isset( $body['last_name'] ) ? sanitize_text_field( $body['last_name'] ) : '';
		$email = isset( $body['email'] ) ? sanitize_email( $body['email'] ) : '';
		if ( '' === $first_name || '' === $last_name || ! is_email( $email ) ) {
			return new WP_Error( 'rdp_pos_customer_invalid', __( 'Enter a first name, last name and valid email address.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		if ( email_exists( $email ) ) return new WP_Error( 'rdp_pos_customer_exists', __( 'A WordPress user already uses that email address.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
		$base = sanitize_user( current( explode( '@', $email ) ), true );
		$base = '' !== $base ? $base : 'customer';
		$username = $base;
		while ( username_exists( $username ) ) $username = $base . wp_rand( 10, 99 );
		$user_id = wp_insert_user( array(
			'user_login' => $username,
			'user_pass' => wp_generate_password( 32, true, true ),
			'user_email' => $email,
			'first_name' => $first_name,
			'last_name' => $last_name,
			'display_name' => trim( $first_name . ' ' . $last_name ),
			'role' => 'customer',
		) );
		if ( is_wp_error( $user_id ) ) return new WP_Error( 'rdp_pos_customer_create_failed', $user_id->get_error_message(), array( 'status' => 422 ) );
		$customer = new WC_Customer( $user_id );
		$fields = array( 'address_1', 'address_2', 'city', 'postcode', 'country' );
		foreach ( $fields as $field ) {
			$value = isset( $body[ 'billing_' . $field ] ) ? sanitize_text_field( $body[ 'billing_' . $field ] ) : '';
			$customer->{'set_billing_' . $field}( $value );
			$shipping = ! empty( $body['shipping_same_as_billing'] ) ? $value : ( isset( $body[ 'shipping_' . $field ] ) ? sanitize_text_field( $body[ 'shipping_' . $field ] ) : '' );
			$customer->{'set_shipping_' . $field}( $shipping );
		}
		$customer->set_billing_first_name( $first_name );
		$customer->set_billing_last_name( $last_name );
		$customer->set_billing_email( $email );
		$customer->set_billing_phone( isset( $body['phone'] ) ? sanitize_text_field( $body['phone'] ) : '' );
		$customer->set_shipping_first_name( $first_name );
		$customer->set_shipping_last_name( $last_name );
		$customer->save();
		if ( ! empty( $body['customer_note'] ) ) update_user_meta( $user_id, 'rdp_pos_customer_note', sanitize_textarea_field( $body['customer_note'] ) );
		return new WP_REST_Response( array( 'customer' => array( 'id' => (int) $user_id, 'first_name' => $first_name, 'last_name' => $last_name, 'email' => $email, 'phone' => $customer->get_billing_phone(), 'roles' => array( 'customer' ) ) ), 201 );
	}

	public function validate_search( $value ) {
		return is_string( $value ) && strlen( trim( $value ) ) >= 2 && strlen( $value ) <= 100;
	}

	/** Search registered WooCommerce customers by name, email or billing phone. */
	public function search_customers( $request ) {
		if ( ! class_exists( 'WC_Customer' ) || ! class_exists( 'WC_Data_Store' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$term           = trim( (string) $request->get_param( 'search' ) );
		$customer_store = WC_Data_Store::load( 'customer' );
		$customer_ids   = $customer_store->search_customers( $term, 20 );
		$customer_ids   = is_array( $customer_ids ) ? array_map( 'absint', $customer_ids ) : array();
		$meta_results = new WP_User_Query(
			array(
				'fields'       => 'ID',
				'number'       => 20,
				'meta_key'     => 'billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $term, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'LIKE',
			)
		);
		$customer_ids = array_merge( $customer_ids, array_map( 'absint', $meta_results->get_results() ) );
		// Split multi-part names; WooCommerce's own lookup matches each name field separately.
		$name_terms = preg_split( '/\s+/', $term );
		foreach ( array_slice( array_filter( $name_terms ), 0, 4 ) as $name_term ) {
			$customer_ids = array_merge( $customer_ids, $customer_store->search_customers( $name_term, 20 ) );
		}
		$customer_ids = array_slice( array_unique( array_filter( array_map( 'absint', $customer_ids ) ) ), 0, 25 );
		$items = array();
		foreach ( $customer_ids as $customer_id ) {
			$customer = new WC_Customer( $customer_id );
			if ( ! $customer->get_id() ) {
				continue;
			}
			$customer_user = get_user_by( 'id', $customer_id );
			$items[] = array(
				'id'         => $customer->get_id(),
				'first_name' => wp_strip_all_tags( $customer->get_first_name() ),
				'last_name'  => wp_strip_all_tags( $customer->get_last_name() ),
				'email'      => sanitize_email( $customer->get_email() ),
				'phone'      => wp_strip_all_tags( $customer->get_billing_phone() ),
				'roles'      => $customer_user ? array_values( array_map( 'sanitize_key', (array) $customer_user->roles ) ) : array(),
			);
		}
		return rest_ensure_response( array( 'items' => $items, 'limit' => 25 ) );
	}

	/** Return the five latest orders only when staff requests a customer's history. */
	public function customer_order_history( $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$staff_id = isset( $body['staff_id'] ) ? absint( $body['staff_id'] ) : 0;
		$session_token = isset( $body['staff_session_token'] ) ? (string) $body['staff_session_token'] : '';
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = RDP_POS_Staff_Store::get_session_staff( $session_token, $device_uuid, $staff_id );
		if ( ! $staff ) {
			return new WP_Error( 'rdp_pos_staff_session_invalid', __( 'Sign in to view customer purchase history.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$permissions = RDP_POS_Staff_Store::session_permissions( $staff );
		if ( empty( $permissions['customers.lookup'] ) ) {
			return new WP_Error( 'rdp_pos_customer_history_forbidden', __( 'This staff account cannot view customer purchase history.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		if ( ! function_exists( 'wc_get_orders' ) || ! class_exists( 'WC_Customer' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce customer order access is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$customer_id = absint( $request['customer_id'] );
		$customer = new WC_Customer( $customer_id );
		if ( ! $customer->get_id() ) {
			return new WP_Error( 'rdp_pos_customer_not_found', __( 'The WooCommerce customer could not be found.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$orders = wc_get_orders( array(
			'customer_id' => $customer_id,
			'limit' => 5,
			'orderby' => 'date',
			'order' => 'DESC',
			'status' => 'all',
			'type' => 'shop_order',
			'return' => 'objects',
		) );
		if ( is_wp_error( $orders ) || ! is_array( $orders ) ) {
			return new WP_Error( 'rdp_pos_customer_history_failed', __( 'WooCommerce could not load this customer’s order history.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
		}
		$items = array();
		$display_including_tax = 'incl' === get_option( 'woocommerce_tax_display_cart', 'excl' );
		$price_decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_id' ) ) ) continue;
			$created = $order->get_date_created();
			$order_lines = array();
			foreach ( $order->get_items( 'line_item' ) as $line ) {
				$order_lines[] = array(
					'product_id' => (int) $line->get_product_id(),
					'variation_id' => (int) $line->get_variation_id(),
					'name' => wp_strip_all_tags( $line->get_name() ),
					'variation' => implode( ' · ', array_map( 'wp_strip_all_tags', array_map( function( $meta ) { return $meta->display_key . ': ' . $meta->display_value; }, $line->get_formatted_meta_data( '_' ) ) ) ),
					'quantity' => (float) $line->get_quantity(),
					'total' => (string) $line->get_total(),
					'total_tax' => (string) $line->get_total_tax(),
					'total_including_tax' => (string) ( (float) $line->get_total() + (float) $line->get_total_tax() ),
					'display_total' => wc_format_decimal( (float) $line->get_total() + ( $display_including_tax ? (float) $line->get_total_tax() : 0 ), $price_decimals ),
				);
			}
			$items[] = array(
				'id' => (int) $order->get_id(),
				'number' => (string) $order->get_order_number(),
				'date_created' => $created ? $created->date( DATE_ATOM ) : '',
				'status' => (string) $order->get_status(),
				'total' => (string) $order->get_total(),
				'display_total' => wc_format_decimal( $order->get_total(), $price_decimals ),
				'price_decimals' => $price_decimals,
				'currency' => (string) $order->get_currency(),
				'item_count' => count( $order->get_items( 'line_item' ) ),
				'items' => $order_lines,
			);
		}
		return rest_ensure_response( array( 'items' => $items, 'limit' => 5, 'customer_id' => $customer_id ) );
	}
}
