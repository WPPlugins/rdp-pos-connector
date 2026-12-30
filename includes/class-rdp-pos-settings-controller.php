<?php
/**
 * POS store settings API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated read-only settings required by registered POS devices. */
final class RDP_POS_Settings_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/settings',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_settings' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			)
		);
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	public function get_settings() {
		$tax_rates = array();
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && class_exists( 'WC_Tax' ) ) {
			$tax_classes = array_merge( array( '' ), WC_Tax::get_tax_classes() );
			foreach ( $tax_classes as $tax_class_name ) {
				$tax_class = sanitize_title( $tax_class_name );
				$rates      = WC_Tax::get_base_tax_rates( $tax_class );
				$tax_rates[ $tax_class ] = array();
				foreach ( $rates as $rate_id => $rate ) {
					$tax_rates[ $tax_class ][] = array(
						'id'       => (int) $rate_id,
						'rate'     => isset( $rate['rate'] ) ? (float) $rate['rate'] : 0.0,
						'priority' => isset( $rate['priority'] ) ? (int) $rate['priority'] : 1,
						'compound' => ! empty( $rate['compound'] ),
						'name'     => isset( $rate['label'] ) ? wp_strip_all_tags( $rate['label'] ) : '',
					);
				}
			}
		}
		$shipping_tax_class = sanitize_title( (string) get_option( 'woocommerce_shipping_tax_class', 'inherit' ) );
		if ( 'inherit' !== $shipping_tax_class && ! array_key_exists( $shipping_tax_class, $tax_rates ) ) {
			$shipping_tax_class = '';
		}
		$customer_data = null;
		$customer_id   = absint( get_option( 'rdp_pos_default_customer_id', 0 ) );
		if ( $customer_id && class_exists( 'WC_Customer' ) ) {
			$customer = new WC_Customer( $customer_id );
			if ( $customer->get_id() ) {
				$customer_user = get_user_by( 'id', $customer_id );
				$customer_data = array(
					'id'         => $customer->get_id(),
					'first_name' => wp_strip_all_tags( $customer->get_first_name() ),
					'last_name'  => wp_strip_all_tags( $customer->get_last_name() ),
					'email'      => sanitize_email( $customer->get_email() ),
					'phone'      => wp_strip_all_tags( $customer->get_billing_phone() ),
					'roles'      => $customer_user ? array_values( array_map( 'sanitize_key', (array) $customer_user->roles ) ) : array(),
				);
			}
		}
		$timezone   = wp_timezone();
		$now        = new DateTimeImmutable( 'now', $timezone );
		$close_time = (string) get_option( 'rdp_pos_business_day_close', '23:59' );
		if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $close_time ) ) {
			$close_time = '23:59';
		}
		list( $hour, $minute ) = array_map( 'intval', explode( ':', $close_time ) );
		$business_day_end = $now->setTime( $hour, $minute );
		if ( $business_day_end <= $now ) {
			$business_day_end = $business_day_end->modify( '+1 day' );
		}
		return rest_ensure_response(
			array(
				'default_customer'             => $customer_data,
				'business_day_close'           => $close_time,
				'business_day_expires_at_utc'  => $business_day_end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ),
				'tax_enabled'                  => function_exists( 'wc_tax_enabled' ) && wc_tax_enabled(),
				'prices_include_tax'            => function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax(),
				'display_prices_including_tax'   => 'incl' === get_option( 'woocommerce_tax_display_cart', 'excl' ),
				'price_decimals'                => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
				'payment_methods'               => self::get_payment_methods(),
				'require_staff_login'           => '1' === get_option( 'rdp_pos_require_staff_login', '0' ),
				'price_override_allow_advanced_discounts' => '1' === get_option( 'rdp_pos_price_override_allow_advanced_discounts', '0' ),
				'staff_login_mode'              => in_array( get_option( 'rdp_pos_staff_login_mode', 'staff_code' ), array( 'staff_code', 'dropdown' ), true ) ? get_option( 'rdp_pos_staff_login_mode', 'staff_code' ) : 'staff_code',
				'tax_rates'                     => $tax_rates,
				'shipping_tax_class'            => $shipping_tax_class,
				'tax_location'                  => 'store_base',
				'tax_round_at_subtotal'         => 'yes' === get_option( 'woocommerce_tax_round_at_subtotal', 'no' ),
				'document_settings'             => self::get_document_settings(),
				'advanced_discounts'            => self::get_advanced_discount_rules(),
				'role_control_pricing'           => self::get_role_control_pricing(),
			)
		);
	}

	/** Return the customer role-pricing rules exposed by Role Control, if active. */
	public static function get_role_control_pricing() {
		if ( ! class_exists( 'RDP_Role_Control' ) || ! is_callable( array( 'RDP_Role_Control', 'get_pos_pricing_snapshot' ) ) ) {
			return array( 'available' => false, 'enabled' => false, 'schema_version' => 1, 'fixed_prices_enabled' => false, 'category_rules' => array(), 'brand_rules' => array(), 'brand_taxonomy' => '', 'conflict_mode' => 'highest' );
		}
		$snapshot = RDP_Role_Control::get_pos_pricing_snapshot();
		return is_array( $snapshot ) ? $snapshot : array( 'available' => false, 'enabled' => false, 'schema_version' => 1, 'fixed_prices_enabled' => false, 'category_rules' => array(), 'brand_rules' => array(), 'brand_taxonomy' => '', 'conflict_mode' => 'highest' );
	}

	/** Return the mandatory and admin-configured tender labels. */
	public static function get_payment_methods() {
		$methods = array(
			array( 'id' => 'cash', 'label' => __( 'Cash', 'rdp-pos-connector' ) ),
			array( 'id' => 'card', 'label' => __( 'Card', 'rdp-pos-connector' ) ),
		);
		$custom = get_option( 'rdp_pos_payment_methods', array(
			'bank_transfer' => __( 'Bank transfer', 'rdp-pos-connector' ),
			'other' => __( 'Other', 'rdp-pos-connector' ),
		) );
		if ( ! is_array( $custom ) ) return $methods;
		foreach ( $custom as $id => $label ) {
			$id = sanitize_key( $id );
			$label = sanitize_text_field( $label );
			if ( '' === $id || in_array( $id, array( 'cash', 'card' ), true ) || '' === $label ) continue;
			$methods[] = array( 'id' => $id, 'label' => $label );
		}
		return $methods;
	}

	/** Return Advanced Discounts rules on the established settings route as a sync fallback. */
	public static function get_advanced_discount_rules() {
		if ( ! class_exists( 'RDP_POS_Integration' ) || ! is_callable( array( 'RDP_POS_Integration', 'get_rules_snapshot' ) ) ) {
			return array(
				'available' => false,
				'schema_version' => 1,
				'rules' => array(),
				'synced_at' => gmdate( 'c' ),
				'message' => __( 'Update RDP Advanced Discounts to enable POS rule sync.', 'rdp-pos-connector' ),
			);
		}
		$snapshot = RDP_POS_Integration::get_rules_snapshot();
		return is_array( $snapshot ) ? $snapshot : array(
			'available' => false,
			'schema_version' => 1,
			'rules' => array(),
			'synced_at' => gmdate( 'c' ),
			'message' => __( 'RDP Advanced Discounts returned an invalid POS rule snapshot.', 'rdp-pos-connector' ),
		);
	}

	/** Return the store-wide receipt and picking-note presentation options. */
	public static function get_document_settings() {
		return array(
			'company_name' => sanitize_text_field( get_option( 'rdp_pos_company_name', '' ) ),
			'barcode_source' => self::barcode_source(),
			'barcode_meta_key' => self::barcode_meta_key(),
			'receipt' => array(
				'show_customer' => (bool) get_option( 'rdp_pos_receipt_show_customer', '1' ),
				'show_cashier' => (bool) get_option( 'rdp_pos_receipt_show_cashier', '1' ),
				'show_sku' => (bool) get_option( 'rdp_pos_receipt_show_sku', '0' ),
				'show_vat' => (bool) get_option( 'rdp_pos_receipt_show_vat', '1' ),
				'paper_size' => self::paper_size( get_option( 'rdp_pos_receipt_paper_size', 'a4' ) ),
			),
			'picking_note' => array(
				'show_customer' => (bool) get_option( 'rdp_pos_picking_show_customer', '1' ),
				'show_address' => (bool) get_option( 'rdp_pos_picking_show_address', '1' ),
				'show_order_number' => (bool) get_option( 'rdp_pos_picking_show_order_number', '1' ),
				'show_shipping_method' => (bool) get_option( 'rdp_pos_picking_show_shipping_method', '1' ),
				'show_sku' => (bool) get_option( 'rdp_pos_picking_show_sku', '1' ),
				'show_rdp_discounts' => (bool) get_option( 'rdp_pos_picking_show_rdp_discounts', '0' ),
				'show_barcode' => (bool) get_option( 'rdp_pos_picking_show_barcode', '0' ),
				'barcode_source' => self::barcode_source(),
				'barcode_meta_key' => self::barcode_meta_key(),
				'paper_size' => self::paper_size( get_option( 'rdp_pos_picking_paper_size', 'a4' ) ),
			),
		);
	}

	/** Limit paper sizes to formats supported by the app's PDF renderer. */
	private static function paper_size( $value ) {
		return in_array( $value, array( 'a4', 'a5', 'roll80' ), true ) ? $value : 'a4';
	}

	public static function barcode_source() {
		$source = sanitize_key( get_option( 'rdp_pos_barcode_source', get_option( 'rdp_pos_picking_barcode_source', 'sku' ) ) );
		return in_array( $source, array( 'sku', 'meta' ), true ) ? $source : 'sku';
	}

	public static function barcode_meta_key() {
		$key = sanitize_key( get_option( 'rdp_pos_barcode_meta_key', get_option( 'rdp_pos_picking_barcode_meta_key', '_barcode' ) ) );
		return '' !== $key ? $key : '_barcode';
	}
}
