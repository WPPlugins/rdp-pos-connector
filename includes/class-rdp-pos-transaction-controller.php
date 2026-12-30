<?php
/**
 * Paid POS transaction upload endpoint.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Creates completed WooCommerce orders from immutable, already-paid POS sales. */
final class RDP_POS_Transaction_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'display_staff_attribution' ) );
		add_filter( 'woocommerce_email_enabled_new_order', array( $this, 'suppress_pos_new_order_email' ), 10, 3 );
		foreach ( array( 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order' ) as $email_id ) {
			add_filter( 'woocommerce_email_enabled_' . $email_id, array( $this, 'suppress_default_pos_customer_email' ), 9999, 3 );
			add_filter( 'woocommerce_email_recipient_' . $email_id, array( $this, 'suppress_default_pos_recipient' ), 9999, 3 );
		}
		add_filter( 'woocommerce_email_classes', array( $this, 'register_customer_email_suppression' ), 9999 );
	}

	/** Cover additional customer emails registered by WooCommerce extensions. */
	public function register_customer_email_suppression( $emails ) {
		foreach ( $emails as $email ) {
			if ( ! is_object( $email ) || empty( $email->id ) ) continue;
			if ( 0 === strpos( (string) $email->id, 'customer_' ) || ! empty( $email->customer_email ) ) {
				add_filter( 'woocommerce_email_enabled_' . sanitize_key( $email->id ), array( $this, 'suppress_default_pos_customer_email' ), 9999, 3 );
				add_filter( 'woocommerce_email_recipient_' . sanitize_key( $email->id ), array( $this, 'suppress_default_pos_recipient' ), 9999, 3 );
			}
		}
		return $emails;
	}

	/** Suppress automated customer emails for the store's default POS account. */
	public function suppress_default_pos_customer_email( $enabled, $order, $email = null ) {
		if ( is_numeric( $order ) ) $order = wc_get_order( absint( $order ) );
		if ( ! $order instanceof WC_Order || 'rdp-pos' !== $order->get_created_via() ) {
			return $enabled;
		}
		$customer_assignment = (string) $order->get_meta( '_rdp_pos_customer_assignment', true );
		$default_customer_id = absint( $order->get_meta( '_rdp_pos_default_customer_id', true ) );
		$current_default_id = absint( get_option( 'rdp_pos_default_customer_id', 0 ) );
		$customer_id = absint( $order->get_customer_id() );
		if ( 'default' === $customer_assignment ||
			( $customer_id && ( $customer_id === $default_customer_id || $customer_id === $current_default_id ) ) ) {
			return false;
		}
		return $enabled;
	}

	/** Also prevent customer recipients if an extension skips the enabled check. */
	public function suppress_default_pos_recipient( $recipient, $order, $email = null ) {
		return false === $this->suppress_default_pos_customer_email( true, $order, $email ) ? '' : $recipient;
	}

	/** Keep the store manager's New Order notice for website orders only. */
	public function suppress_pos_new_order_email( $enabled, $order, $email = null ) {
		if ( $order instanceof WC_Order && 'rdp-pos' === $order->get_created_via() ) {
			return false;
		}
		return $enabled;
	}

	/** Show POS cashier identity in the WooCommerce order editor. */
	public function display_staff_attribution( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$name = $order->get_meta( '_rdp_pos_staff_name', true );
		if ( '' === $name ) {
			return;
		}
		echo '<p class="form-field form-field-wide"><strong>' . esc_html__( 'POS completed by', 'rdp-pos-connector' ) . ':</strong> ' . esc_html( $name ) . '</p>';
	}

	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/transactions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_order' ),
				'permission_callback' => array( $this, 'authorize_sale' ),
			)
		);
		register_rest_route(
			'rdp-pos/v1',
			'/transactions/(?P<transaction_id>[a-fA-F0-9-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_transaction_result' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			)
		);
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	/** A paired device alone cannot create or replay a paid order. */
	public function authorize_sale( $request ) {
		$device = $this->authorize_device( $request );
		if ( true !== $device ) {
			return $device;
		}
		$staff = $this->sale_staff( $request );
		return is_wp_error( $staff ) ? $staff : true;
	}

	private function sale_staff( $request ) {
		$body = $request->get_json_params();
		$required = array( 'checkout.sell' );
		// Check the actual account ID, never the client-supplied assignment label.
		if ( ! empty( $body['customer']['id'] ) ) {
			$required[] = 'customers.lookup';
		}
		return $this->device_auth->require_staff_permissions(
			$request,
			$body['staff']['id'] ?? null,
			$body['staff_session_token'] ?? null,
			$required
		);
	}

	/** Return the saved result for a transaction after an ambiguous POST response. */
	public function get_transaction_result( $request ) {
		$id = isset( $request['transaction_id'] ) ? sanitize_text_field( $request['transaction_id'] ) : '';
		if ( ! wp_is_uuid( $id ) ) {
			return new WP_Error( 'rdp_pos_invalid_transaction_id', __( 'Invalid transaction ID.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		$table  = RDP_POS_Device_Store::table( 'transactions' );
		$record = $wpdb->get_row( $wpdb->prepare( "SELECT transaction_id, status, order_id FROM %i WHERE transaction_id = %s LIMIT 1", $table, $id ) );
		if ( ! $record ) {
			return new WP_Error( 'rdp_pos_transaction_not_found', __( 'No uploaded transaction record exists for this sale.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$status = 'complete' === $record->status && absint( $record->order_id ) > 0 ? 'completed' : sanitize_key( $record->status );
		return rest_ensure_response(
			array(
				'transaction_id' => $record->transaction_id,
				'order_id'       => absint( $record->order_id ),
				'status'         => $status,
			)
		);
	}

	/** Store a paid POS sale once and create its matching Completed order. */
	public function create_order( $request ) {
		if ( ! function_exists( 'wc_get_product' ) || ! class_exists( 'WC_Order' ) || ! class_exists( 'WC_Order_Item_Product' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'rdp_pos_invalid_transaction', __( 'Invalid transaction payload.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$id = isset( $body['transaction_id'] ) ? sanitize_text_field( $body['transaction_id'] ) : '';
		if ( ! wp_is_uuid( $id ) || empty( $body['items'] ) || ! is_array( $body['items'] ) || count( $body['items'] ) > 100 || empty( $body['payments'] ) || ! is_array( $body['payments'] ) || ! isset( $body['total'] ) || ! is_numeric( $body['total'] ) || (float) $body['total'] <= 0 ) {
			return new WP_Error( 'rdp_pos_invalid_transaction', __( 'The paid transaction is incomplete.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$receipt_email_input = isset( $body['receipt_email'] ) ? trim( sanitize_text_field( $body['receipt_email'] ) ) : '';
		$receipt_email = '' !== $receipt_email_input ? sanitize_email( $receipt_email_input ) : '';
		if ( '' !== $receipt_email_input && ! is_email( $receipt_email ) ) {
			return new WP_Error( 'rdp_pos_invalid_receipt_email', __( 'Enter a valid email address for the receipt.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$paid_total = 0.0;
		$allowed_methods = array_map( 'sanitize_key', array_column( RDP_POS_Settings_Controller::get_payment_methods(), 'id' ) );
		foreach ( $body['payments'] as $payment ) {
			if ( ! is_array( $payment ) || ! isset( $payment['amount'], $payment['method'] ) || ! is_numeric( $payment['amount'] ) || (float) $payment['amount'] <= 0 || ! in_array( sanitize_key( $payment['method'] ), $allowed_methods, true ) ) {
				return new WP_Error( 'rdp_pos_invalid_transaction_payment', __( 'The paid transaction contains an invalid payment entry.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$paid_total += (float) $payment['amount'];
		}
		if ( abs( $paid_total - (float) $body['total'] ) > 0.02 ) {
			return new WP_Error( 'rdp_pos_unpaid_transaction', __( 'Recorded payments do not cover the sale total.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		// Resolve the cashier again before reserving the sale, including on retries.
		$authenticated_staff = $this->sale_staff( $request );
		if ( is_wp_error( $authenticated_staff ) ) {
			return $authenticated_staff;
		}
		$customer_id = $body['customer']['id'] ?? 0;
		if ( ! is_int( $customer_id ) || $customer_id < 0 ) {
			return new WP_Error( 'rdp_pos_invalid_customer', __( 'Invalid customer ID.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$price_overrides = array();
		foreach ( $body['items'] as $index => $line ) {
			if ( ! is_array( $line ) || empty( $line['price_override'] ) ) continue;
			if ( ! isset( $line['product_id'], $line['quantity'], $line['line_subtotal'] ) || ! is_numeric( $line['line_subtotal'] ) ) {
				return new WP_Error( 'rdp_pos_price_override_invalid', __( 'The adjusted sale line is invalid.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
			}
			$audit = RDP_POS_Price_Override::validate( $line['price_override'], $line, $body, $authenticated_staff, (string) $request->get_param( '_rdp_pos_authenticated_device' ) );
			if ( is_wp_error( $audit ) ) return $audit;
			$price_overrides[ $index ] = $audit;
		}
		$body_json = wp_json_encode( $body );
		$hash      = hash( 'sha256', $body_json );
		$table     = RDP_POS_Device_Store::table( 'transactions' );
		global $wpdb;
		// The unique key arbitrates simultaneous uploads. A retry can legitimately
		// hit that key. Keep database output out of the REST response and check
		// the reservation below before treating a failure as a replay.
		$previous_suppression = $wpdb->suppress_errors();
		try {
			$inserted = $wpdb->insert(
				$table,
				array(
					'transaction_id' => $id,
					'payload_hash'   => $hash,
					'status'         => 'processing',
					'updated_at'     => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%s' )
			);
		} finally {
			$wpdb->suppress_errors( $previous_suppression );
		}
		if ( false === $inserted ) {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE transaction_id = %s LIMIT 1", $table, $id ) );
			if ( ! $existing ) {
				return new WP_Error( 'rdp_pos_transaction_storage_failed', __( 'The transaction could not be reserved for upload.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
			}
			$payload_matches = hash_equals( $existing->payload_hash, $hash );
			// A paid sale that failed before an order was created may be corrected by an Admin
			// on the device. Permit its updated payload only while the server record is failed.
			if ( ! $payload_matches && ( 'failed' !== $existing->status || (int) $existing->order_id > 0 ) ) {
				return new WP_Error( 'rdp_pos_transaction_conflict', __( 'This transaction ID was already used for different sale data.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
			}
			if ( (int) $existing->order_id > 0 && 'complete' === $existing->status ) {
				return rest_ensure_response( array( 'transaction_id' => $id, 'order_id' => absint( $existing->order_id ), 'status' => 'completed', 'idempotent_replay' => true ) );
			}
			$recovered = $this->find_order( $id );
			if ( $recovered ) {
				$recovered->update_status( 'completed', __( 'POS transaction recovery.', 'rdp-pos-connector' ), true );
				$this->finish_record( $id, $recovered->get_id() );
				return rest_ensure_response( array( 'transaction_id' => $id, 'order_id' => absint( $recovered->get_id() ), 'status' => 'completed', 'idempotent_replay' => true ) );
			}
			if ( 'failed' !== $existing->status || 1 !== $wpdb->update( $table, array( 'status' => 'processing', 'payload_hash' => $hash, 'updated_at' => current_time( 'mysql', true ) ), array( 'transaction_id' => $id, 'status' => 'failed' ), array( '%s', '%s', '%s' ), array( '%s', '%s' ) ) ) {
				return new WP_Error( 'rdp_pos_transaction_in_progress', __( 'This sale is already being processed. Retry shortly.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
			}
		}

		try {
			$order = new WC_Order();
			$order->set_currency( isset( $body['currency'] ) ? sanitize_text_field( $body['currency'] ) : get_woocommerce_currency() );
			if ( $customer_id ) {
				$order->set_customer_id( $customer_id );
				$customer = new WC_Customer( $customer_id );
				foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' ) as $field ) {
					$billing_getter = 'get_billing_' . $field;
					$shipping_getter = 'get_shipping_' . $field;
					$billing_setter = 'set_billing_' . $field;
					$shipping_setter = 'set_shipping_' . $field;
					if ( is_callable( array( $customer, $billing_getter ) ) ) {
						$order->{$billing_setter}( $customer->{$billing_getter}() );
					}
					if ( is_callable( array( $customer, $shipping_getter ) ) ) {
						$order->{$shipping_setter}( $customer->{$shipping_getter}() );
					}
				}
			}
			$order->update_meta_data( '_rdp_pos_transaction_id', $id );
			$order->update_meta_data( '_rdp_pos_transaction_payload_hash', $hash );
			$order->update_meta_data( '_rdp_pos_paid_at', isset( $body['created_at'] ) ? sanitize_text_field( $body['created_at'] ) : gmdate( 'c' ) );
			$customer_assignment = isset( $body['customer_assignment'] ) ? sanitize_key( $body['customer_assignment'] ) : '';
			if ( ! in_array( $customer_assignment, array( 'default', 'selected', 'none' ), true ) ) {
				$customer_assignment = '';
			}
			$default_customer_id = absint( get_option( 'rdp_pos_default_customer_id', 0 ) );
			if ( $customer_id && $default_customer_id && $customer_id === $default_customer_id ) {
				$customer_assignment = 'default';
			}
			$order->update_meta_data( '_rdp_pos_customer_assignment', $customer_assignment );
			$order->update_meta_data( '_rdp_pos_default_customer_id', $default_customer_id );
			if ( '' !== $receipt_email ) {
				$order->update_meta_data( '_rdp_pos_receipt_email', $receipt_email );
			}
			if ( $authenticated_staff ) {
				$order->update_meta_data( '_rdp_pos_staff_id', (int) $authenticated_staff->staff_id );
				$order->update_meta_data( '_rdp_pos_staff_name', sanitize_text_field( $authenticated_staff->display_name ) );
				$order->update_meta_data( '_rdp_pos_staff_role', sanitize_key( $authenticated_staff->role ) );
			}
			$order->update_meta_data( '_rdp_pos_payments', wp_json_encode( $body['payments'] ) );
			$order->set_created_via( 'rdp-pos' );
			$order->set_payment_method( 'rdp_pos' );
			$order->set_payment_method_title( $this->payment_title( $body['payments'] ) );

			$tax_totals_by_rate = array();
			foreach ( $body['items'] as $line_index => $line ) {
				if ( ! is_array( $line ) || ! isset( $line['product_id'], $line['quantity'], $line['line_subtotal'], $line['line_total'] ) || ! is_numeric( $line['line_subtotal'] ) || ! is_numeric( $line['line_total'] ) ) {
					throw new InvalidArgumentException( 'A transaction line is missing its recorded price totals.' );
				}
				$product_id   = absint( $line['product_id'] );
				$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
				$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
				$quantity     = absint( $line['quantity'] );
				$line_subtotal = (float) $line['line_subtotal'];
				$line_total = (float) $line['line_total'];
				if ( $quantity < 1 || $quantity > 999 || ( $line_total >= 0 && $line_subtotal < $line_total ) || ( ! $product && empty( $line['name'] ) ) ) {
					throw new InvalidArgumentException( 'A transaction line is invalid.' );
				}
				if ( $line_total < 0 ) {
					if ( ! $product ) {
						throw new InvalidArgumentException( 'A negative-price line must reference a WooCommerce discount product.' );
					}
					$item = new WC_Order_Item_Fee();
					$item->set_name( isset( $line['name'] ) ? sanitize_text_field( $line['name'] ) : $product->get_name() );
					$item->set_amount( wc_format_decimal( $line_total ) );
					$item->set_total( wc_format_decimal( $line_total ) );
					$item->set_tax_status( $product->get_tax_status() );
					$item->set_tax_class( $product->get_tax_class() );
					if ( isset( $line['taxes'] ) && is_array( $line['taxes'] ) ) {
						$item->set_taxes( $line['taxes'] );
						foreach ( (array) ( $line['taxes']['total'] ?? array() ) as $rate_id => $tax_amount ) {
							$rate_id = absint( $rate_id );
							if ( $rate_id && is_numeric( $tax_amount ) ) $tax_totals_by_rate[ $rate_id ] = ( $tax_totals_by_rate[ $rate_id ] ?? 0 ) + (float) $tax_amount;
						}
					} elseif ( isset( $line['total_tax'] ) && abs( (float) $line['total_tax'] ) > 0.000001 ) {
						throw new InvalidArgumentException( 'A taxed discount line is missing its tax-rate allocation.' );
					}
					$item->add_meta_data( '_rdp_pos_transaction_id', $id, true );
					$item->add_meta_data( '_rdp_pos_legacy_discount_product_id', $product_id, true );
					$order->add_item( $item );
					continue;
				}
				$item = new WC_Order_Item_Product();
				if ( $product ) {
					$item->set_product( $product );
				} else {
					$item->set_product_id( 0 );
				}
				$item->set_name( isset( $line['name'] ) ? sanitize_text_field( $line['name'] ) : $product->get_name() );
				$item->set_quantity( $quantity );
				$item->set_subtotal( wc_format_decimal( $line['line_subtotal'] ) );
				$item->set_total( wc_format_decimal( $line['line_total'] ) );
				if ( isset( $price_overrides[ $line_index ] ) ) {
					$audit = $price_overrides[ $line_index ];
					$item->add_meta_data( '_rdp_pos_price_override', $audit, true );
					$item->add_meta_data( __( 'Price adjusted', 'rdp-pos-connector' ), sprintf(
						/* translators: 1: original price, 2: new price, 3: approver, 4: reason */
						__( '%1$s → %2$s · %3$s · %4$s', 'rdp-pos-connector' ),
						wp_strip_all_tags( wc_price( $audit['original_price'] ) ),
						wp_strip_all_tags( wc_price( $audit['price'] ) ),
						$audit['approved_by_name'],
						$audit['reason']
					), true );
				}
				if ( ! empty( $line['advanced_discounts'] ) && is_array( $line['advanced_discounts'] ) ) {
					$savings = array();
					foreach ( $line['advanced_discounts'] as $rule_id => $saving ) {
						if ( is_array( $saving ) && absint( $rule_id ) && isset( $saving['amount'] ) && is_numeric( $saving['amount'] ) ) {
							$savings[ absint( $rule_id ) ] = array( 'name' => sanitize_text_field( $saving['name'] ?? '' ), 'amount' => absint( $saving['amount'] ) );
						}
					}
					if ( $savings ) {
						$item->add_meta_data( '_rdp_savings', $savings, true );
						$item->add_meta_data( 'RDP discounts', implode( ', ', array_column( $savings, 'name' ) ), true );
					}
				}
				if ( isset( $line['taxes'] ) && is_array( $line['taxes'] ) ) {
					$item->set_taxes( $line['taxes'] );
					foreach ( (array) ( $line['taxes']['total'] ?? array() ) as $rate_id => $tax_amount ) {
						$rate_id = absint( $rate_id );
						if ( $rate_id && is_numeric( $tax_amount ) ) {
							$tax_totals_by_rate[ $rate_id ] = ( $tax_totals_by_rate[ $rate_id ] ?? 0 ) + (float) $tax_amount;
						}
					}
				} elseif ( isset( $line['total_tax'] ) && (float) $line['total_tax'] > 0 ) {
					throw new InvalidArgumentException( 'A taxed transaction line is missing its tax-rate allocation.' );
				}
				$item->add_meta_data( '_rdp_pos_transaction_id', $id, true );
				if ( ! empty( $line['sku'] ) ) {
					$item->add_meta_data( '_sku', sanitize_text_field( $line['sku'] ), true );
				}
				$order->add_item( $item );
			}
			$shipping_tax_totals_by_rate = array();
			$shipping_tax_total           = 0.0;
			$shipping_total               = isset( $body['shipping_total'] ) && is_numeric( $body['shipping_total'] ) ? (float) $body['shipping_total'] : 0.0;
			$shipping_line                = isset( $body['shipping_line'] ) && is_array( $body['shipping_line'] ) ? $body['shipping_line'] : null;
			if ( $shipping_line ) {
				$shipping_total = isset( $shipping_line['total'] ) && is_numeric( $shipping_line['total'] ) ? (float) $shipping_line['total'] : -1;
				$shipping_name  = isset( $shipping_line['method_title'] ) ? sanitize_text_field( $shipping_line['method_title'] ) : '';
				$shipping_taxes = isset( $shipping_line['taxes']['total'] ) && is_array( $shipping_line['taxes']['total'] ) ? $shipping_line['taxes']['total'] : array();
				if ( $shipping_total < 0 || $shipping_total > 1000000 || '' === $shipping_name || strlen( $shipping_name ) > 80 ) {
					throw new InvalidArgumentException( 'The transaction contains an invalid fee line.' );
				}
				$shipping_item = new WC_Order_Item_Shipping();
				$shipping_item->set_method_title( $shipping_name );
				$shipping_item->set_method_id( 'rdp_pos_manual_fee' );
				$shipping_item->set_total( wc_format_decimal( $shipping_total ) );
				$shipping_item->set_taxes( array( 'total' => $shipping_taxes ) );
				foreach ( $shipping_taxes as $rate_id => $tax_amount ) {
					$rate_id = absint( $rate_id );
					if ( ! $rate_id || ! is_numeric( $tax_amount ) || (float) $tax_amount < 0 ) {
						throw new InvalidArgumentException( 'The fee line contains an invalid tax allocation.' );
					}
					$shipping_tax_totals_by_rate[ $rate_id ] = (float) $tax_amount;
					$shipping_tax_total += (float) $tax_amount;
				}
				$expected_shipping_tax = isset( $shipping_line['total_tax'] ) && is_numeric( $shipping_line['total_tax'] ) ? (float) $shipping_line['total_tax'] : 0.0;
				if ( abs( $shipping_tax_total - $expected_shipping_tax ) > 0.02 ) {
					throw new InvalidArgumentException( 'The fee line tax total does not match its tax allocations.' );
				}
				$shipping_item->add_meta_data( '_rdp_pos_transaction_id', $id, true );
				$shipping_item->add_meta_data( '_rdp_pos_amount_includes_tax', ! empty( $shipping_line['amount_includes_tax'] ) ? 'yes' : 'no', true );
				$order->add_item( $shipping_item );
			}
			// calculate_totals( false ) preserves the supplied line tax allocations,
			// but does not populate the order-level tax rows. Include separately
			// allocated shipping tax so WooCommerce displays and totals the fee.
			$cart_tax = 0;
			$shipping_tax_total = 0.0;
			$tax_rate_ids = array_unique( array_merge( array_keys( $tax_totals_by_rate ), array_keys( $shipping_tax_totals_by_rate ) ) );
			foreach ( $tax_rate_ids as $rate_id ) {
				$tax_amount          = (float) ( $tax_totals_by_rate[ $rate_id ] ?? 0 );
				$shipping_tax_amount = (float) ( $shipping_tax_totals_by_rate[ $rate_id ] ?? 0 );
				$tax_item = new WC_Order_Item_Tax();
				$tax_item->set_rate_id( $rate_id );
				$tax_item->set_rate_code( WC_Tax::get_rate_code( $rate_id ) );
				$tax_item->set_label( WC_Tax::get_rate_label( $rate_id ) );
				$tax_item->set_compound( WC_Tax::is_compound( $rate_id ) );
				$tax_item->set_rate_percent( WC_Tax::get_rate_percent_value( $rate_id ) );
				$tax_item->set_tax_total( wc_format_decimal( $tax_amount ) );
				$tax_item->set_shipping_tax_total( wc_format_decimal( $shipping_tax_amount ) );
				$order->add_item( $tax_item );
				$cart_tax += (float) $tax_amount;
				$shipping_tax_total += $shipping_tax_amount;
			}
			$order->set_cart_tax( wc_format_decimal( $cart_tax ) );
			$order->set_shipping_total( wc_format_decimal( $shipping_total ) );
			$order->set_shipping_tax( wc_format_decimal( $shipping_tax_total ) );

			$coupon = isset( $body['coupon'] ) && is_array( $body['coupon'] ) ? $body['coupon'] : null;
			if ( $coupon && ! empty( $coupon['code'] ) && (float) ( $coupon['discount_amount'] ?? 0 ) > 0 ) {
				$discount_item = new WC_Order_Item_Coupon();
				$discount_item->set_code( wc_format_coupon_code( $coupon['code'] ) );
				$discount_item->set_discount( wc_format_decimal( $coupon['discount_amount'] ) );
				$discount_item->set_discount_tax( 0 );
				$order->add_item( $discount_item );
			}
			$discount_total = 0.0;
			foreach ( array( 'manual_discount_total', 'coupon_discount_total', 'basket_discount_total', 'advanced_discount_total' ) as $discount_key ) {
				$discount_total += isset( $body[ $discount_key ] ) && is_numeric( $body[ $discount_key ] ) ? (float) $body[ $discount_key ] : 0;
			}
			$order->set_discount_total( wc_format_decimal( $discount_total ) );
			$order->calculate_totals( false );
			$expected_total = (float) $body['total'];
			if ( abs( (float) $order->get_total() - $expected_total ) > 0.02 ) {
				throw new InvalidArgumentException( 'The uploaded line and tax totals do not match the paid transaction total.' );
			}
			$order->update_meta_data( '_rdp_pos_expected_total', wc_format_decimal( $expected_total ) );
			$order->save();
			if ( class_exists( 'RDP_POS_Integration' ) ) {
				try {
					// Reserve scarce discount capacity before recording payment. WooCommerce releases it if payment completion fails.
					RDP_POS_Integration::reserve_pos_order( $order );
				} catch ( Throwable $discount_error ) {
					$order->delete( true );
					throw new RuntimeException( __( 'An RDP Advanced Discounts limit changed during checkout. Refresh the sale and retry payment.', 'rdp-pos-connector' ) );
				}
			}
			$order->payment_complete( $id );
			if ( $authenticated_staff ) {
				$order->add_order_note( sprintf(
					/* translators: 1: staff name, 2: staff role. */
					__( 'Paid at POS by %1$s (%2$s).', 'rdp-pos-connector' ), sanitize_text_field( $authenticated_staff->display_name ), sanitize_key( $authenticated_staff->role ) ) );
			}
			if ( 'completed' !== $order->get_status() ) {
				$order->update_status( 'completed', __( 'Paid in RDP POS.', 'rdp-pos-connector' ), true );
			}
			if ( '' !== $receipt_email ) {
				$this->send_one_off_receipt_email( $order, $receipt_email );
			}
			$this->finish_record( $id, $order->get_id() );
			return new WP_REST_Response( array( 'transaction_id' => $id, 'order_id' => absint( $order->get_id() ), 'status' => 'completed', 'idempotent_replay' => false ), 201 );
		} catch ( Throwable $error ) {
			$wpdb->update( $table, array( 'status' => 'failed', 'updated_at' => current_time( 'mysql', true ) ), array( 'transaction_id' => $id ), array( '%s', '%s' ), array( '%s' ) );
			return new WP_Error( 'rdp_pos_transaction_rejected', $error->getMessage(), array( 'status' => 422 ) );
		}
	}

	/** Send a compact, order-only receipt without replacing the Woo customer identity. */
	private function send_one_off_receipt_email( $order, $recipient ) {
		if ( $order->get_meta( '_rdp_pos_receipt_email_attempted', true ) ) {
			return;
		}
		$order->update_meta_data( '_rdp_pos_receipt_email_attempted', 'yes' );
		$order->save_meta_data();
		$company = trim( (string) get_option( 'rdp_pos_company_name', '' ) );
		$subject = sprintf(
			/* translators: %s: order number. */
			__( 'Your receipt for sale %s', 'rdp-pos-connector' ), $order->get_order_number() );
		$rows = '';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$qty = max( 1, (float) $item->get_quantity() );
			$line_total = (float) $item->get_total() + (float) $item->get_total_tax();
			$rows .= '<tr><td style="padding:10px 0;border-bottom:1px solid #e5e7eb">' . esc_html( $item->get_name() ) . '<br><span style="color:#667085">' . esc_html( wc_format_decimal( $qty, 0 ) . ' × ' . wp_strip_all_tags( wc_price( $line_total / $qty, array( 'currency' => $order->get_currency() ) ) ) ) . '</span></td><td style="padding:10px 0;border-bottom:1px solid #e5e7eb;text-align:right">' . wp_kses_post( wc_price( $line_total, array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>';
		}
		$paid_at = $order->get_meta( '_rdp_pos_paid_at', true );
		$paid_timestamp = $paid_at ? strtotime( $paid_at ) : false;
		$date = $paid_timestamp ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $paid_timestamp ) : wc_format_datetime( $order->get_date_created() );
		$show_vat = ! empty( RDP_POS_Settings_Controller::get_document_settings()['receipt']['show_vat'] );
		$vat_row = $show_vat && (float) $order->get_total_tax() > 0 ? '<tr><td style="padding:8px 0;color:#667085">' . esc_html__( 'VAT included', 'rdp-pos-connector' ) . '</td><td style="padding:8px 0;text-align:right">' . wp_kses_post( wc_price( $order->get_total_tax(), array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>' : '';
		$payments = json_decode( (string) $order->get_meta( '_rdp_pos_payments', true ), true );
		$payment_rows = '';
		foreach ( is_array( $payments ) ? $payments : array() as $payment ) {
			if ( ! is_array( $payment ) || ! is_numeric( $payment['amount'] ?? null ) ) continue;
			$method = sanitize_text_field( $payment['method_label'] ?? $payment['method'] ?? '' );
			$payment_rows .= '<tr><td style="padding:8px 0">' . esc_html( $method ) . '</td><td style="padding:8px 0;text-align:right">' . wp_kses_post( wc_price( (float) $payment['amount'], array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>';
		}
		$body = '<div style="font-family:Arial,sans-serif;color:#202b2a;max-width:640px;margin:0 auto;padding:24px"><h2 style="margin:0 0 6px">' . esc_html( $company ?: get_bloginfo( 'name' ) ) . '</h2><h1 style="font-size:24px;margin:0 0 8px">' . esc_html__( 'Sales receipt', 'rdp-pos-connector' ) . '</h1><p style="color:#667085;margin:0 0 24px">' . esc_html( sprintf(
			/* translators: 1: order number, 2: date. */
			__( 'Sale %1$s · %2$s', 'rdp-pos-connector' ), $order->get_order_number(), $date ) ) . '</p><table style="width:100%;border-collapse:collapse">' . $rows . '<tr><td style="padding:12px 0;font-weight:bold">' . esc_html__( 'Total', 'rdp-pos-connector' ) . '</td><td style="padding:12px 0;text-align:right;font-weight:bold">' . wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>' . $vat_row . $payment_rows . '</table><p style="color:#667085;margin-top:24px">' . esc_html( get_bloginfo( 'name' ) ) . '</p></div>';
		$sent = wp_mail( $recipient, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		$order->add_order_note( $sent ? sprintf(
			/* translators: %s: recipient email address. */
			__( 'POS receipt emailed to %s.', 'rdp-pos-connector' ), $recipient ) : __( 'The POS sale was completed, but its one-off receipt email could not be sent.', 'rdp-pos-connector' ) );
	}

	private function find_order( $transaction_id ) {
		$orders = wc_get_orders( array( 'limit' => 1, 'return' => 'objects', 'meta_key' => '_rdp_pos_transaction_id', 'meta_value' => $transaction_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return ! empty( $orders ) ? $orders[0] : null;
	}

	private function finish_record( $transaction_id, $order_id ) {
		global $wpdb;
		$wpdb->update(
			RDP_POS_Device_Store::table( 'transactions' ),
			array( 'status' => 'complete', 'order_id' => absint( $order_id ), 'updated_at' => current_time( 'mysql', true ) ),
			array( 'transaction_id' => $transaction_id ),
			array( '%s', '%d', '%s' ),
			array( '%s' )
		);
	}

	private function payment_title( $payments ) {
		$labels = array();
		foreach ( $payments as $payment ) {
			if ( ! is_array( $payment ) ) {
				continue;
			}
			$method = isset( $payment['method'] ) ? sanitize_key( $payment['method'] ) : 'other';
			$label = isset( $payment['method_label'] ) ? sanitize_text_field( $payment['method_label'] ) : '';
			$labels[] = '' !== $label ? $label : ucwords( str_replace( '_', ' ', $method ) );
		}
		$labels = array_values( array_unique( $labels ) );
		return sprintf(
			/* translators: %s: payment method names. */
			__( 'RDP POS (%s)', 'rdp-pos-connector' ), implode( ' + ', $labels ) );
	}
}
