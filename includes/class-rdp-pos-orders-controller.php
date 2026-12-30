<?php
/**
 * Paginated WooCommerce order discovery and detail API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only online order access for signed-in POS staff. */
final class RDP_POS_Orders_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function register_routes() {
		register_rest_route( 'rdp-pos/v1', '/orders', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'list_orders' ),
			'permission_callback' => array( $this, 'authorize_device' ),
			'args' => array(
				'page' => array( 'default' => 1, 'sanitize_callback' => 'absint' ),
				'per_page' => array( 'default' => 50, 'sanitize_callback' => 'absint' ),
				'search' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
				'status' => array( 'default' => 'all', 'sanitize_callback' => 'sanitize_key' ),
				'from' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
				'to' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );
		register_rest_route( 'rdp-pos/v1', '/orders/query', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'list_orders' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/analytics/pos', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'pos_analytics' ),
			'permission_callback' => array( $this, 'authorize_device' ),
			'args' => array( 'period' => array( 'default' => 'today', 'sanitize_callback' => 'sanitize_key' ) ),
		) );
		register_rest_route( 'rdp-pos/v1', '/orders/(?P<order_id>\d+)', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_order' ),
			'permission_callback' => array( $this, 'authorize_device' ),
			'args' => array( 'order_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );
		register_rest_route( 'rdp-pos/v1', '/orders/(?P<order_id>\d+)/detail', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'get_order' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/orders/(?P<order_id>\d+)/actions', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'perform_order_action' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	/** Summarize POS-created sales only for the requested store-local date range. */
	public function pos_analytics( $request ) {
		$staff = $this->get_staff_for_request( $request );
		if ( is_wp_error( $staff ) ) return $staff;
		if ( ! in_array( (string) $staff->role, array( 'admin', 'manager' ), true ) ) {
			return new WP_Error( 'rdp_pos_analytics_forbidden', __( 'POS analytics are available to Admins and Managers only.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce order access is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$period = sanitize_key( (string) $request->get_param( 'period' ) );
		$now = current_datetime();
		$from = clone $now;
		if ( '7days' === $period ) {
			$from = $from->modify( '-6 days' );
		} elseif ( 'month' === $period ) {
			$from = $from->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 1 );
		} elseif ( 'today' !== $period ) {
			return new WP_Error( 'rdp_pos_analytics_period_invalid', __( 'Choose today, last 7 days or this month.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$args = array(
			'limit' => -1,
			'type' => 'shop_order',
			'status' => array( 'completed', 'processing', 'on-hold', 'refunded' ),
			'created_via' => 'rdp-pos',
			'date_created' => $from->format( 'Y-m-d 00:00:00' ) . '...' . $now->format( 'Y-m-d 23:59:59' ),
			'return' => 'objects',
		);
		try {
			$orders = wc_get_orders( $args );
			if ( is_wp_error( $orders ) || ! is_array( $orders ) ) {
				return new WP_Error( 'rdp_pos_analytics_query_failed', __( 'WooCommerce could not load POS sales for analytics.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
			}
			$sales = 0.0;
			$gross_sales = 0.0;
			$refunds = 0.0;
			$discounts = 0.0;
			$top = array();
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || 'rdp-pos' !== (string) $order->get_created_via() ) continue;
				$sales += (float) $order->get_total();
				$refunds += (float) $order->get_total_refunded();
				$discounts += (float) $order->get_discount_total() + (float) $order->get_discount_tax();
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					$gross_sales += (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
					$product_id = absint( $item->get_product_id() );
					$key = $product_id ? (string) $product_id : 'item-' . sanitize_key( $item->get_name() );
					if ( ! isset( $top[ $key ] ) ) $top[ $key ] = array( 'name' => wp_strip_all_tags( $item->get_name() ), 'quantity' => 0, 'sales' => 0.0 );
					$top[ $key ]['quantity'] += (float) $item->get_quantity();
					$top[ $key ]['sales'] += (float) $item->get_total() + (float) $item->get_total_tax();
				}
			}
			usort( $top, static function ( $a, $b ) { return $b['sales'] <=> $a['sales']; } );
			$net = max( 0, $sales - $refunds );
			$precision = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
			return rest_ensure_response( array(
				'period' => $period,
				'currency' => get_woocommerce_currency(),
				'sales_count' => count( $orders ),
				'gross_sales' => wc_format_decimal( $gross_sales, $precision ),
				'discounts' => wc_format_decimal( $discounts, $precision ),
				'refunds' => wc_format_decimal( $refunds, $precision ),
				'net_sales' => wc_format_decimal( $net, $precision ),
				'average_sale' => wc_format_decimal( count( $orders ) ? $net / count( $orders ) : 0, $precision ),
				'top_products' => array_slice( $top, 0, 5 ),
			) );
		} catch ( Throwable $exception ) {
			wc_get_logger()->error( '[RDP POS] POS analytics query failed (' . get_class( $exception ) . ')', array( 'source' => 'rdp-pos-connector' ) );
			return new WP_Error( 'rdp_pos_analytics_query_failed', __( 'WooCommerce could not complete the POS analytics request.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
		}
	}

	public function list_orders( $request ) {
		$staff = $this->get_staff_for_request( $request );
		if ( is_wp_error( $staff ) ) {
			return $staff;
		}
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce order access is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$page = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 50, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$search = trim( (string) $request->get_param( 'search' ) );
		$args = array(
			'limit' => $per_page,
			'paged' => $page,
			'paginate' => true,
			'type' => 'shop_order',
			'orderby' => 'date',
			'order' => 'DESC',
			'return' => 'objects',
			'status' => 'all' === $status || '' === $status ? 'all' : array( $status ),
		);
		if ( '' !== $search ) {
			$args['search'] = '*' . wc_clean( $search ) . '*';
		}
		$from = $this->valid_date( $request->get_param( 'from' ) );
		$to = $this->valid_date( $request->get_param( 'to' ) );
		if ( $from && $to && $from <= $to ) {
			$args['date_created'] = $from . '...' . $to;
		} elseif ( $from ) {
			$args['date_created'] = '>=' . $from;
		} elseif ( $to ) {
			$args['date_created'] = '<=' . $to;
		}
		$phase = 'wc_get_orders';
		try {
			$result = wc_get_orders( $args );
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'rdp_pos_order_query_failed', __( 'WooCommerce could not complete the order query.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
			}
			if ( ! is_object( $result ) || ! isset( $result->orders ) || ! is_array( $result->orders ) ) {
				return new WP_Error( 'rdp_pos_order_query_invalid_result', __( 'WooCommerce returned an unexpected order query result.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
			}
			$phase = 'order_summary';
			$items = array();
			foreach ( $result->orders as $order ) {
				if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_id' ) ) ) {
					return new WP_Error( 'rdp_pos_order_query_invalid_order', __( 'WooCommerce returned an invalid order record.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
				}
				try {
					// POS-origin orders are represented in the dedicated Saved POS sales tab.
					if ( 'rdp-pos' === (string) $order->get_created_via() ) {
						continue;
					}
					$items[] = $this->order_summary( $order );
				} catch ( Throwable $exception ) {
					wc_get_logger()->error( '[RDP POS] Could not summarize WooCommerce order #' . absint( $order->get_id() ) . ' (' . get_class( $exception ) . ')', array( 'source' => 'rdp-pos-connector' ) );
					$details = substr( sanitize_text_field( $exception->getMessage() ), 0, 180 );
					return new WP_Error( 'rdp_pos_order_summary_failed', sprintf(
						/* translators: 1: order ID, 2: error details. */
						__( 'WooCommerce order #%1$d could not be displayed: %2$s', 'rdp-pos-connector' ), absint( $order->get_id() ), $details ), array( 'status' => 500 ) );
				}
			}
			$phase = 'status_options';
			return rest_ensure_response( array(
				'items' => $items,
				'page' => $page,
				'per_page' => $per_page,
				'total' => isset( $result->total ) ? (int) $result->total : count( $items ),
				'total_pages' => isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1,
				'statuses' => $this->status_options(),
			) );
		} catch ( Throwable $exception ) {
			wc_get_logger()->error( '[RDP POS] WooCommerce order request failed during ' . $phase . ' (' . get_class( $exception ) . ')', array( 'source' => 'rdp-pos-connector' ) );
			$message = sprintf(
				/* translators: 1: failed order request stage, 2: PHP exception class. */
				__( 'WooCommerce order request failed during %1$s (%2$s).', 'rdp-pos-connector' ),
				sanitize_key( $phase ),
				sanitize_text_field( get_class( $exception ) )
			);
			return new WP_Error( 'rdp_pos_order_query_exception', $message, array( 'status' => 500 ) );
		}
	}


	public function get_order( $request ) {
		$staff = $this->get_staff_for_request( $request );
		if ( is_wp_error( $staff ) ) {
			return $staff;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $request['order_id'] ) ) : false;
		if ( ! $order || $order->get_type() !== 'shop_order' ) {
			return new WP_Error( 'rdp_pos_order_not_found', __( 'The WooCommerce order could not be found.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$data = $this->order_summary( $order );
		$data['billing'] = $this->address_data( $order, 'billing' );
		$data['shipping'] = $this->address_data( $order, 'shipping' );
		$data['payment_method'] = (string) $order->get_payment_method_title();
		$data['receipt_email'] = (string) $order->get_meta( '_rdp_pos_receipt_email', true );
		$data['document_settings'] = RDP_POS_Settings_Controller::get_document_settings();
		$data['customer_note'] = (string) $order->get_customer_note();
		$data['items'] = array();
		$display_including_tax = 'incl' === get_option( 'woocommerce_tax_display_cart', 'excl' );
		$price_decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			$barcode = '';
			if ( $product && is_callable( array( $product, 'get_meta' ) ) ) {
				$barcode = 'meta' === RDP_POS_Settings_Controller::barcode_source() ? (string) $product->get_meta( RDP_POS_Settings_Controller::barcode_meta_key(), true ) : (string) $product->get_sku();
			}
			$data['items'][] = array(
				'order_item_id' => (int) $item->get_id(),
				'product_id' => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name' => wp_strip_all_tags( $item->get_name() ),
				'sku' => $product ? (string) $product->get_sku() : '',
				'barcode' => $barcode,
				'quantity' => (float) $item->get_quantity(),
				'refunded_quantity' => (float) abs( $order->get_qty_refunded_for_item( $item->get_id() ) ),
				'refundable_quantity' => (float) max( 0, (float) $item->get_quantity() - abs( (float) $order->get_qty_refunded_for_item( $item->get_id() ) ) ),
				'total' => (string) $item->get_total(),
				'total_tax' => (string) $item->get_total_tax(),
				'display_total' => wc_format_decimal( (float) $item->get_total() + ( $display_including_tax ? (float) $item->get_total_tax() : 0 ), $price_decimals ),
				'variation' => $this->variation_label( $item ),
			);
		}
		$data['shipping_lines'] = array();
		foreach ( $order->get_items( 'shipping' ) as $shipping ) {
			$data['shipping_lines'][] = array(
				'method_title' => (string) $shipping->get_method_title(),
				'total' => (string) $shipping->get_total(),
			);
		}
		$data['taxes'] = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$data['taxes'][] = array(
				'label' => (string) $tax->get_label(),
				'total' => (string) $tax->get_tax_total(),
			);
		}
		return rest_ensure_response( $data );
	}

	/** Apply WooCommerce-native completion, cancellation or line-item refund. */
	public function perform_order_action( $request ) {
		$staff = $this->get_staff_for_request( $request );
		if ( is_wp_error( $staff ) ) return $staff;
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$action = isset( $body['action'] ) ? sanitize_key( $body['action'] ) : '';
		$permission = array( 'complete' => 'orders.complete', 'cancel' => 'orders.cancel', 'refund' => 'orders.refund' );
		if ( ! isset( $permission[ $action ] ) ) {
			return new WP_Error( 'rdp_pos_invalid_order_action', __( 'Choose a supported order action.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		if ( 'refund' === $action && ! in_array( (string) $staff->role, array( 'admin', 'manager' ), true ) ) {
			return new WP_Error( 'rdp_pos_refund_forbidden', __( 'Only Admins and Managers can refund POS orders.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$permissions = RDP_POS_Staff_Store::session_permissions( $staff );
		if ( empty( $permissions[ $permission[ $action ] ] ) ) {
			return new WP_Error( 'rdp_pos_order_action_forbidden', __( 'This staff account cannot perform that order action.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$order_id = absint( $request['order_id'] );
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return new WP_Error( 'rdp_pos_order_not_found', __( 'The WooCommerce order could not be found.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$actor = sanitize_text_field( $staff->display_name );
		$note = sprintf(
			/* translators: 1: order action, 2: staff name. */
			__( 'Order %1$s by %2$s through RDP POS.', 'rdp-pos-connector' ), $action, $actor );
		if ( 'refund' === $action ) {
			return $this->refund_order( $order, $body, $actor );
		}
		if ( 'complete' === $action || 'cancel' === $action ) {
			$status = (string) $order->get_status();
			if ( 'complete' === $action && 'completed' === $status ) {
				return $this->order_action_response( $order, $action );
			}
			if ( 'cancel' === $action && 'cancelled' === $status ) {
				return $this->order_action_response( $order, $action );
			}
			if ( in_array( $status, array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
				return new WP_Error( 'rdp_pos_order_action_invalid_status', __( 'This order can no longer be completed or cancelled from the POS.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
			}
			$target = 'complete' === $action ? 'completed' : 'cancelled';
			if ( ! $order->update_status( $target, $note, true ) ) {
				return new WP_Error( 'rdp_pos_order_action_failed', __( 'WooCommerce could not update this order.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
			}
			return $this->order_action_response( $order, $action );
		}
		return new WP_Error( 'rdp_pos_invalid_order_action', __( 'Choose a supported order action.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
	}

	/** Create a native WooCommerce refund from explicitly selected remaining line quantities. */
	private function refund_order( $order, $body, $actor ) {
		if ( ! function_exists( 'wc_create_refund' ) ) {
			return new WP_Error( 'rdp_pos_refund_unavailable', __( 'WooCommerce refund support is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$requested = isset( $body['line_items'] ) && is_array( $body['line_items'] ) ? $body['line_items'] : array();
		if ( empty( $requested ) ) {
			return new WP_Error( 'rdp_pos_refund_lines_required', __( 'Select at least one item quantity to refund.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$precision = wc_get_price_decimals();
		$line_items = array();
		$amount = 0.0;
		foreach ( $requested as $entry ) {
			if ( ! is_array( $entry ) ) continue;
			$item_id = isset( $entry['order_item_id'] ) ? absint( $entry['order_item_id'] ) : 0;
			$qty = isset( $entry['quantity'] ) && is_numeric( $entry['quantity'] ) ? max( 0, (float) $entry['quantity'] ) : 0;
			$item = $item_id ? $order->get_item( $item_id ) : false;
			if ( ! $item || ! is_a( $item, 'WC_Order_Item_Product' ) || $qty < 1 ) continue;
			$remaining = max( 0, (float) $item->get_quantity() - abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) );
			if ( $qty > $remaining ) {
				return new WP_Error( 'rdp_pos_refund_quantity_invalid', __( 'A selected quantity exceeds the quantity still available to refund. Reload the order and try again.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
			}
			$ratio = $qty / max( 1, (float) $item->get_quantity() );
			$refund_total = round( (float) $item->get_total() * $ratio, $precision );
			$refund_tax = array();
			$tax_data = $item->get_taxes();
			foreach ( (array) ( $tax_data['total'] ?? array() ) as $rate_id => $tax_amount ) {
				$refund_tax[ $rate_id ] = wc_format_decimal( (float) $tax_amount * $ratio, $precision );
			}
			$line_items[ $item_id ] = array( 'qty' => $qty, 'refund_total' => wc_format_decimal( $refund_total, $precision ), 'refund_tax' => $refund_tax );
			$amount += $refund_total + array_sum( array_map( 'floatval', $refund_tax ) );
		}
		if ( empty( $line_items ) || ( $amount <= 0 && empty( $body['restock_items'] ) ) ) {
			return new WP_Error( 'rdp_pos_refund_lines_invalid', __( 'The selected items do not have a refundable balance.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$reason = isset( $body['reason'] ) ? sanitize_text_field( $body['reason'] ) : '';
		$reason = trim( $reason . ( $reason ? ' · ' : '' ) . sprintf(
			/* translators: %s: staff name. */
			__( 'Processed by %s through RDP POS.', 'rdp-pos-connector' ), $actor ) );
		$refund = wc_create_refund( array(
			'amount' => wc_format_decimal( $amount, $precision ),
			'reason' => $reason,
			'order_id' => $order->get_id(),
			'line_items' => $line_items,
			'refund_payment' => false,
			'restock_items' => ! empty( $body['restock_items'] ),
			'api_refund' => true,
		) );
		if ( is_wp_error( $refund ) ) {
			return new WP_Error( 'rdp_pos_refund_failed', $refund->get_error_message(), array( 'status' => 502 ) );
		}
		if ( ! $refund || ! is_callable( array( $refund, 'get_id' ) ) ) {
			return new WP_Error( 'rdp_pos_refund_failed', __( 'WooCommerce did not create the refund.', 'rdp-pos-connector' ), array( 'status' => 502 ) );
		}
		return rest_ensure_response( array( 'action' => 'refund', 'order_id' => (int) $order->get_id(), 'refund_id' => (int) $refund->get_id(), 'amount' => (string) $refund->get_amount(), 'status' => (string) $order->get_status() ) );
	}

	private function order_action_response( $order, $action ) {
		$refreshed_order = function_exists( 'wc_get_order' ) ? wc_get_order( $order->get_id() ) : false;
		if ( $refreshed_order ) $order = $refreshed_order;
		$data = array(
			'action' => $action,
			'order_id' => (int) $order->get_id(),
			'status' => (string) $order->get_status(),
		);
		return rest_ensure_response( $data );
	}

	private function order_summary( $order ) {
		$date = $order->get_date_created();
		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $name ) {
			$name = $order->get_billing_email();
		}
		$shipping_methods = array();
		foreach ( $order->get_shipping_methods() as $shipping ) {
			$shipping_methods[] = (string) $shipping->get_method_title();
		}
		$status = (string) $order->get_status();
		$status_labels = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$price_decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$status_label = isset( $status_labels[ 'wc-' . $status ] ) ? wp_strip_all_tags( $status_labels[ 'wc-' . $status ] ) : ucfirst( str_replace( '-', ' ', $status ) );
		return array(
			'id' => (int) $order->get_id(),
			'number' => (string) $order->get_order_number(),
			'date_created' => $date ? $date->date( DATE_ATOM ) : '',
			'status' => $status,
			'status_label' => $status_label,
			'customer_name' => $name,
			'customer_email' => (string) $order->get_billing_email(),
			'total' => (string) $order->get_total(),
			'display_total' => wc_format_decimal( $order->get_total(), $price_decimals ),
			'price_decimals' => $price_decimals,
			'total_refunded' => (string) $order->get_total_refunded(),
			'remaining_refund_amount' => (string) max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() ),
			'currency' => (string) $order->get_currency(),
			'shipping_method' => implode( ', ', array_filter( $shipping_methods ) ),
			'created_via' => (string) $order->get_created_via(),
		);
	}

	private function address_data( $order, $type ) {
		$prefix = 'billing' === $type ? 'get_billing_' : 'get_shipping_';
		$address = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$address[ $field ] = (string) $order->{$prefix . $field}();
		}
		if ( 'billing' === $type ) {
			$address['email'] = (string) $order->get_billing_email();
			$address['phone'] = (string) $order->get_billing_phone();
		}
		return $address;
	}

	private function variation_label( $item ) {
		$parts = array();
		foreach ( $item->get_formatted_meta_data( '_' ) as $meta ) {
			$parts[] = wp_strip_all_tags( $meta->display_key . ': ' . $meta->display_value );
		}
		return implode( ' · ', $parts );
	}

	private function status_options() {
		$options = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$options[] = array( 'value' => preg_replace( '/^wc-/', '', $key ), 'label' => wp_strip_all_tags( $label ) );
		}
		return $options;
	}

	private function valid_date( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) && strtotime( $value ) ? $value : '';
	}

	private function get_staff_for_request( $request ) {
		$staff_id = absint( $request->get_param( 'staff_id' ) );
		$token = (string) $request->get_param( 'staff_session_token' );
		if ( ! $staff_id ) {
			$staff_id = absint( $request->get_header( 'x-rdp-pos-staff-id' ) );
		}
		if ( '' === $token ) {
			$token = (string) $request->get_header( 'x-rdp-pos-staff-session' );
		}
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = RDP_POS_Staff_Store::get_session_staff( $token, $device_uuid, $staff_id );
		if ( ! $staff ) {
			return new WP_Error( 'rdp_pos_staff_session_invalid', __( 'Sign in to view online orders.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$permissions = RDP_POS_Staff_Store::session_permissions( $staff );
		if ( empty( $permissions['orders.view'] ) ) {
			return new WP_Error( 'rdp_pos_staff_forbidden', __( 'This staff account cannot view online orders.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		return $staff;
	}
}
