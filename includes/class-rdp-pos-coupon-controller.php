<?php
/**
 * POS coupon snapshot API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated, paginated reads of core WooCommerce coupon rules. */
final class RDP_POS_Coupon_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function register_routes() {
		register_rest_route( 'rdp-pos/v1', '/discounts/rules', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_advanced_discount_rules' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route(
			'rdp-pos/v1',
			'/coupons',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_coupons' ),
				'permission_callback' => array( $this, 'authorize_device' ),
				'args'                => array(
					'page'     => array( 'default' => 1, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_page' ) ),
					'per_page' => array( 'default' => 100, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_per_page' ) ),
				),
			)
		);
		register_rest_route(
			'rdp-pos/v1',
			'/coupons/validate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'validate_coupon' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			)
		);
	}

	/** Expose the active RDP Advanced Discounts rules for encrypted POS sync. */
	public function get_advanced_discount_rules() {
		return rest_ensure_response( RDP_POS_Settings_Controller::get_advanced_discount_rules() );
	}

	/** Calculate a coupon discount without saving an order or recording usage. */
	public function validate_coupon( $request ) {
		if ( ! class_exists( 'WC_Coupon' ) || ! class_exists( 'WC_Discounts' ) || ! class_exists( 'WC_Order_Item_Product' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'rdp_pos_invalid_coupon_request', __( 'Invalid coupon request.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$code  = isset( $body['code'] ) ? wc_format_coupon_code( sanitize_text_field( $body['code'] ) ) : '';
		$lines = isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array();
		if ( '' === $code || strlen( $code ) > 100 || empty( $lines ) || count( $lines ) > 100 ) {
			return new WP_Error( 'rdp_pos_invalid_coupon_request', __( 'Enter a coupon code and add products to the basket.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}

		$order = new WC_Order();
		$order->set_customer_id( isset( $body['customer_id'] ) ? absint( $body['customer_id'] ) : 0 );
		$order->set_billing_email( isset( $body['customer_email'] ) ? sanitize_email( $body['customer_email'] ) : '' );
		$order->set_prices_include_tax( wc_prices_include_tax() );
		$discount_items = array();
		foreach ( $lines as $index => $line ) {
			if ( ! is_array( $line ) ) {
				return new WP_Error( 'rdp_pos_invalid_coupon_items', __( 'The basket contains an invalid item.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$product_id   = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$quantity     = isset( $line['quantity'] ) ? absint( $line['quantity'] ) : 0;
			$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
			$client_key   = isset( $line['key'] ) ? sanitize_text_field( $line['key'] ) : (string) $index;
			if ( ! $product || $quantity < 1 || $quantity > 999 ) {
				return new WP_Error( 'rdp_pos_invalid_coupon_items', __( 'The basket contains an unavailable product or invalid quantity.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			if ( '' === $client_key || strlen( $client_key ) > 100 || isset( $discount_items[ $client_key ] ) ) {
				return new WP_Error( 'rdp_pos_invalid_coupon_items', __( 'The basket item keys are invalid.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( $quantity );
			$line_total = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $quantity ) );
			$manual_discount = isset( $line['manual_discount_amount'] ) && is_numeric( $line['manual_discount_amount'] ) ? min( $line_total, max( 0, (float) $line['manual_discount_amount'] ) ) : 0.0;
			$advanced_discount = isset( $line['advanced_discount_amount'] ) && is_numeric( $line['advanced_discount_amount'] ) ? min( $line_total - $manual_discount, max( 0, (float) $line['advanced_discount_amount'] ) ) : 0.0;
			$discounted_total = max( 0, $line_total - $manual_discount - $advanced_discount );
			$item->set_subtotal( $line_total );
			$item->set_total( $discounted_total );
			$order->add_item( $item );
			$discount_item           = new stdClass();
			$discount_item->key      = $client_key;
			$discount_item->object   = $item;
			$discount_item->product  = $product;
			$discount_item->quantity = $quantity;
			$discount_item->price    = wc_add_number_precision_deep( $discounted_total );
			$discount_items[ $client_key ] = $discount_item;
		}

		$coupon = new WC_Coupon( $code );
		if ( ! $coupon->get_id() ) {
			return new WP_Error( 'rdp_pos_coupon_not_found', __( 'Coupon code not found.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		try {
			$discounts = new WC_Discounts( $order );
			$discounts->set_items( $discount_items );
			$result    = $discounts->apply_coupon( $coupon );
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'rdp_pos_coupon_invalid', $result->get_error_message(), array( 'status' => 400 ) );
			}
			$allocations = array();
			$raw_totals  = $discounts->get_discounts_by_item();
			foreach ( $discounts->get_items() as $item_key => $item ) {
				$allocations[ $item_key ] = isset( $raw_totals[ $item_key ] ) ? (float) $raw_totals[ $item_key ] : 0;
			}
			return rest_ensure_response( array(
				'code' => $coupon->get_code(),
				'discount' => array_sum( $allocations ),
				'allocations' => $allocations,
				'currency' => get_woocommerce_currency(),
				'validated_at' => gmdate( 'c' ),
				'coupon_priority' => class_exists( 'RDP_Rules' ) ? RDP_Rules::global_coupon_policy() : 'rdp',
				'coupon_policy_schema' => 1,
			) );
		} catch ( Exception $exception ) {
			return new WP_Error( 'rdp_pos_coupon_invalid', $exception->getMessage(), array( 'status' => 400 ) );
		}
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	public function validate_page( $value ) {
		return is_numeric( $value ) && (int) $value >= 1;
	}

	public function validate_per_page( $value ) {
		return is_numeric( $value ) && (int) $value >= 1 && (int) $value <= 100;
	}

	/** Return a page of published WooCommerce coupons and their core rules. */
	public function get_coupons( $request ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$page       = max( 1, (int) $request->get_param( 'page' ) );
		$per_page   = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$coupon_query = new WP_Query(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => false,
			)
		);
		$items = array();
		foreach ( $coupon_query->posts as $coupon_id ) {
			$coupon = new WC_Coupon( $coupon_id );
			if ( ! $coupon->get_id() ) {
				continue;
			}
			$expires = $coupon->get_date_expires();
			$items[] = array(
				'id'                             => $coupon->get_id(),
				'code'                           => (string) $coupon->get_code(),
				'discount_type'                  => (string) $coupon->get_discount_type(),
				'amount'                         => (string) $coupon->get_amount(),
				'individual_use'                 => (bool) $coupon->get_individual_use(),
				'product_ids'                    => array_values( array_map( 'intval', $coupon->get_product_ids() ) ),
				'excluded_product_ids'           => array_values( array_map( 'intval', $coupon->get_excluded_product_ids() ) ),
				'usage_limit'                    => (int) $coupon->get_usage_limit(),
				'usage_limit_per_user'           => (int) $coupon->get_usage_limit_per_user(),
				'usage_count'                    => (int) $coupon->get_usage_count(),
				'limit_usage_to_x_items'         => $coupon->get_limit_usage_to_x_items(),
				'expires_at_utc'                 => $expires ? gmdate( 'c', $expires->getTimestamp() ) : null,
				'free_shipping'                  => (bool) $coupon->get_free_shipping(),
				'product_categories'             => array_values( array_map( 'intval', $coupon->get_product_categories() ) ),
				'excluded_product_categories'    => array_values( array_map( 'intval', $coupon->get_excluded_product_categories() ) ),
				'exclude_sale_items'             => (bool) $coupon->get_exclude_sale_items(),
				'minimum_amount'                 => (string) $coupon->get_minimum_amount(),
				'maximum_amount'                 => (string) $coupon->get_maximum_amount(),
				'email_restrictions'             => array_values( array_map( 'sanitize_email', $coupon->get_email_restrictions() ) ),
			);
		}
		wp_reset_postdata();

		return rest_ensure_response(
			array(
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => (int) $coupon_query->found_posts,
				'total_pages' => (int) $coupon_query->max_num_pages,
				'synced_at'   => gmdate( 'c' ),
			)
		);
	}
}
