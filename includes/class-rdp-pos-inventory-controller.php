<?php
/**
 * POS stock adjustment and restricted product editing API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Inventory operations are applied immediately through WooCommerce. */
final class RDP_POS_Inventory_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function authorize_product_edit( $request ) {
		$fields = $this->product_fields( (array) $request->get_json_params() );
		$required = array( 'product.edit' );
		if ( array_key_exists( 'stock_quantity', $fields ) ) {
			$required[] = 'stock.adjust';
		}
		return $this->device_auth->authorize_staff( $request, $required );
	}

	public function register_routes() {
		register_rest_route( 'rdp-pos/v1', '/stock/adjustments', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'adjust_stock' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/products/(?P<product_id>\d+)', array(
			'methods' => WP_REST_Server::EDITABLE,
			'callback' => array( $this, 'edit_product' ),
			'permission_callback' => array( $this, 'authorize_product_edit' ),
		) );
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	/** Apply a signed stock delta and write its immutable audit row. */
	public function adjust_stock( $request ) {
		$body = $request->get_json_params();
		$staff = $this->authorize_staff_action( $request, is_array( $body ) ? $body : array(), 'stock.adjust' );
		if ( is_wp_error( $staff ) ) {
			return $staff;
		}
		$product_id = isset( $body['product_id'] ) ? absint( $body['product_id'] ) : 0;
		$adjustment = isset( $body['adjustment'] ) && is_numeric( $body['adjustment'] ) ? (int) $body['adjustment'] : 0;
		$reason = isset( $body['reason'] ) ? sanitize_text_field( $body['reason'] ) : '';
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product_id || 0 === $adjustment || abs( $adjustment ) > 100000 || '' === $reason || strlen( $reason ) > 240 ) {
			return new WP_Error( 'rdp_pos_invalid_stock_adjustment', __( 'Choose a product, enter a non-zero adjustment and provide a reason.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$old_quantity = $product->get_stock_quantity();
		if ( null === $old_quantity ) {
			$old_quantity = 0;
		}
		$new_quantity = (int) $old_quantity + $adjustment;
		if ( $new_quantity < 0 ) {
			return new WP_Error( 'rdp_pos_stock_below_zero', __( 'The adjustment would make stock negative. No change was made.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $new_quantity );
		$product->save();
		$device_uuid = sanitize_text_field( (string) $request->get_param( '_rdp_pos_authenticated_device' ) );
		if ( ! self::write_audit( $product_id, $old_quantity, $new_quantity, $adjustment, $reason, $staff, $device_uuid ) ) {
			$product->set_stock_quantity( (int) $old_quantity );
			$product->save();
			return new WP_Error( 'rdp_pos_stock_audit_failed', __( 'The stock change could not be audited, so the original quantity was restored.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		return rest_ensure_response( array(
			'product_id' => $product_id,
			'name' => wp_strip_all_tags( $product->get_name() ),
			'old_quantity' => (int) $old_quantity,
			'new_quantity' => $new_quantity,
			'adjustment' => $adjustment,
			'stock_status' => (string) $product->get_stock_status(),
		) );
	}

	/** Authorize and save exactly the same normalized fields, including older app payloads. */
	private function product_fields( $body ) {
		$allowed = array( 'name', 'sku', 'price', 'sale_price', 'stock_quantity' );
		foreach ( array( 'changes', 'fields', 'product', 'updates', 'data' ) as $wrapper ) {
			if ( isset( $body[ $wrapper ] ) && is_array( $body[ $wrapper ] ) ) {
				$body = array_merge( $body, $body[ $wrapper ] );
			}
		}
		$aliases = array(
			'product_name' => 'name',
			'productName' => 'name',
			'regular_price' => 'price',
			'regularPrice' => 'price',
			'stock' => 'stock_quantity',
			'stockQuantity' => 'stock_quantity',
			'sku_barcode' => 'sku',
			'skuBarcode' => 'sku',
		);
		foreach ( $aliases as $alias => $field ) {
			if ( ! array_key_exists( $field, $body ) && array_key_exists( $alias, $body ) ) {
				$body[ $field ] = $body[ $alias ];
			}
		}
		// Project accepted fields and ignore unrelated client metadata. This keeps
		// older app payloads compatible without allowing extra product mutations.
		return array_intersect_key( $body, array_flip( $allowed ) );
	}

	/** Edit only the agreed core fields on an existing product or variation. */
	public function edit_product( $request ) {
		$request_body = $request->get_json_params();
		$staff = $this->authorize_staff_action( $request, is_array( $request_body ) ? $request_body : array(), 'product.edit' );
		if ( is_wp_error( $staff ) ) {
			return $staff;
		}
		$product_id = absint( $request['product_id'] );
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! is_array( $request_body ) ) {
			return new WP_Error( 'rdp_pos_product_not_found', __( 'The product or variation could not be found.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$body = $this->product_fields( $request_body );
		if ( empty( $body ) ) {
			return new WP_Error( 'rdp_pos_invalid_product_edit', __( 'Only name, SKU/barcode, price and stock can be edited here.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['name'] ) ) {
			$name = sanitize_text_field( $body['name'] );
			if ( '' === $name || strlen( $name ) > 200 ) {
				return new WP_Error( 'rdp_pos_invalid_product_name', __( 'Enter a product name up to 200 characters.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$product->set_name( $name );
		}
		if ( isset( $body['sku'] ) ) {
			$sku = wc_clean( (string) $body['sku'] );
			$duplicate_id = '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( $sku ) : 0;
			if ( $duplicate_id && (int) $duplicate_id !== $product_id ) {
				return new WP_Error( 'rdp_pos_duplicate_sku', sprintf(
					/* translators: %d: product ID. */
					__( 'That SKU/barcode is already assigned to product #%d.', 'rdp-pos-connector' ), (int) $duplicate_id ), array( 'status' => 409 ) );
			}
			$product->set_sku( $sku );
		}
		if ( isset( $body['price'] ) || isset( $body['sale_price'] ) ) {
			$regular = isset( $body['price'] ) ? wc_format_decimal( $body['price'] ) : $product->get_regular_price();
			$sale = isset( $body['sale_price'] ) ? wc_format_decimal( $body['sale_price'] ) : ( isset( $body['price'] ) ? '' : $product->get_sale_price() );
			if ( '' === $regular || (float) $regular < 0 || ( '' !== $sale && ( (float) $sale < 0 || (float) $sale > (float) $regular ) ) ) {
				return new WP_Error( 'rdp_pos_invalid_product_price', __( 'Enter a valid regular price and a sale price no higher than the regular price.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$product->set_regular_price( $regular );
			$product->set_sale_price( $sale );
			$product->set_price( '' !== $sale ? $sale : $regular );
		}
		$old_quantity = $product->get_stock_quantity();
		if ( null === $old_quantity ) {
			$old_quantity = 0;
		}
		if ( isset( $body['stock_quantity'] ) ) {
			if ( ! is_numeric( $body['stock_quantity'] ) || (int) $body['stock_quantity'] < 0 ) {
				return new WP_Error( 'rdp_pos_invalid_stock_quantity', __( 'Stock quantity must be zero or greater.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$product->set_manage_stock( true );
			$product->set_stock_quantity( (int) $body['stock_quantity'] );
		}
		$product->save();
		if ( isset( $body['stock_quantity'] ) && (int) $old_quantity !== (int) $body['stock_quantity'] ) {
			$device_uuid = sanitize_text_field( (string) $request->get_param( '_rdp_pos_authenticated_device' ) );
			$new_quantity = (int) $product->get_stock_quantity();
			if ( ! self::write_audit( $product_id, $old_quantity, $new_quantity, $new_quantity - (int) $old_quantity, __( 'Quantity set in product editor', 'rdp-pos-connector' ), $staff, $device_uuid ) ) {
				$product->set_stock_quantity( (int) $old_quantity );
				$product->save();
				return new WP_Error( 'rdp_pos_stock_audit_failed', __( 'The stock change could not be audited, so the original quantity was restored.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
			}
		}
		return rest_ensure_response( array(
			'id' => $product->get_id(),
			'type' => $product->get_type(),
			'name' => wp_strip_all_tags( $product->get_name() ),
			'sku' => (string) $product->get_sku(),
			'price' => (string) $product->get_price(),
			'regular_price' => (string) $product->get_regular_price(),
			'sale_price' => (string) $product->get_sale_price(),
			'stock_quantity' => $product->get_stock_quantity(),
			'stock_status' => (string) $product->get_stock_status(),
		) );
	}

	private function authorize_staff_action( $request, $body, $permission ) {
		$staff_id = isset( $body['staff_id'] ) ? absint( $body['staff_id'] ) : 0;
		$token = isset( $body['staff_session_token'] ) ? (string) $body['staff_session_token'] : '';
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = RDP_POS_Staff_Store::get_session_staff( $token, $device_uuid, $staff_id );
		if ( ! $staff ) {
			return new WP_Error( 'rdp_pos_staff_session_invalid', __( 'Sign in again before managing stock or products.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$permissions = RDP_POS_Staff_Store::session_permissions( $staff );
		if ( empty( $permissions[ $permission ] ) ) {
			return new WP_Error( 'rdp_pos_staff_forbidden', __( 'This staff account does not have permission for that action.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		return $staff;
	}

	private static function write_audit( $product_id, $old_quantity, $new_quantity, $adjustment, $reason, $staff, $device_uuid ) {
		global $wpdb;
		return false !== $wpdb->insert(
			RDP_POS_Device_Store::table( 'stock_audit' ),
			array(
				'product_id' => absint( $product_id ),
				'old_quantity' => (int) $old_quantity,
				'new_quantity' => (int) $new_quantity,
				'adjustment' => (int) $adjustment,
				'reason' => $reason,
				'staff_id' => (int) $staff->staff_id,
				'staff_name' => sanitize_text_field( $staff->display_name ),
				'device_uuid' => sanitize_text_field( $device_uuid ),
				'device_name' => ( $device = RDP_POS_Device_Store::get_active_device( $device_uuid ) ) ? sanitize_text_field( $device->device_name ) : '',
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}
}
