<?php
/**
 * Device and sale-bound approval for a POS selling-price change.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RDP_POS_Price_Override {
	private static function error( $message ) {
		return new WP_Error( 'rdp_pos_price_override_invalid', $message, array( 'status' => 400 ) );
	}

	/** Normalize the fields shared by approval and transaction upload. */
	private static function context( $input, $requester_id, $device_uuid, $product_id, $variation_id, $quantity, $transaction_id ) {
		if ( ! is_array( $input ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', (string) $transaction_id ) ||
			! $requester_id || ! $product_id || $quantity < 1 || $quantity > 999 ) {
			return self::error( __( 'The price change has an invalid sale or item.', 'rdp-pos-connector' ) );
		}
		$prices = array();
		foreach ( array( 'original_price', 'price' ) as $key ) {
			$value = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
			if ( ! preg_match( '/^\d{1,8}(?:\.\d{1,6})?$/', $value ) ) {
				return self::error( __( 'Enter a valid, non-negative unit price.', 'rdp-pos-connector' ) );
			}
			$prices[ $key ] = wc_format_decimal( $value, wc_get_price_decimals() );
		}
		$reason = isset( $input['reason'] ) ? sanitize_text_field( $input['reason'] ) : '';
		if ( '' === $reason || strlen( $reason ) > 240 || $prices['original_price'] === $prices['price'] ) {
			return self::error( __( 'A different price and a reason are required.', 'rdp-pos-connector' ) );
		}
		return array(
			'transaction_id' => strtolower( $transaction_id ),
			'device_uuid' => (string) $device_uuid,
			'requester_id' => (int) $requester_id,
			'product_id' => (int) $product_id,
			'variation_id' => (int) $variation_id,
			'quantity' => (int) $quantity,
			'original_price' => $prices['original_price'],
			'price' => $prices['price'],
			'reason' => $reason,
		);
	}

	/** Issue a short-lived, signed approval for this particular basket line. */
	public static function issue( $input, $requester, $approver, $device_uuid ) {
		$input = is_array( $input ) ? $input : array();
		$context = self::context( $input, $requester->staff_id, $device_uuid, absint( $input['product_id'] ?? 0 ), absint( $input['variation_id'] ?? 0 ), absint( $input['quantity'] ?? 0 ), $input['transaction_id'] ?? '' );
		if ( is_wp_error( $context ) ) return $context;
		$now = time();
		$claims = array_merge( $context, array(
			'approved_by_id' => (int) $approver->staff_id,
			'approved_by_name' => sanitize_text_field( $approver->display_name ),
			'approved_at' => $now,
			'expires_at' => $now + 12 * HOUR_IN_SECONDS,
		) );
		$encoded = base64_encode( wp_json_encode( $claims ) );
		$signature = hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		return array_merge( $claims, array( 'token' => $encoded . '.' . $signature ) );
	}

	/** Verify approval before creating the order and return trusted audit details. */
	public static function validate( $input, $line, $body, $staff, $device_uuid ) {
		if ( ! $staff || ! is_array( $input ) ) return self::error( __( 'Price changes require a staff session.', 'rdp-pos-connector' ) );
		$context = self::context( $input, $staff->staff_id, $device_uuid, absint( $line['product_id'] ), absint( $line['variation_id'] ?? 0 ), absint( $line['quantity'] ), $body['transaction_id'] ?? '' );
		if ( is_wp_error( $context ) ) return $context;
		if ( (string) ( $input['transaction_id'] ?? '' ) !== $context['transaction_id'] || (int) ( $input['requester_id'] ?? 0 ) !== $context['requester_id'] ) {
			return self::error( __( 'The price approval belongs to another sale or staff member.', 'rdp-pos-connector' ) );
		}
		$base = (float) $line['line_subtotal'];
		if ( wc_prices_include_tax() && isset( $line['taxes']['subtotal'] ) && is_array( $line['taxes']['subtotal'] ) ) {
			foreach ( $line['taxes']['subtotal'] as $tax ) $base += (float) $tax;
		}
		if ( abs( $base - (float) $context['price'] * $context['quantity'] ) > 0.03 ) {
			return self::error( __( 'The approved price does not match the sale line.', 'rdp-pos-connector' ) );
		}
		$token = isset( $input['token'] ) ? (string) $input['token'] : '';
		if ( '' === $token ) {
			$permissions = RDP_POS_Staff_Store::session_permissions( $staff );
			if ( empty( $permissions['prices.adjust'] ) ) return self::error( __( 'This staff account cannot adjust prices.', 'rdp-pos-connector' ) );
			$approved_by = $staff;
			$approved_at = strtotime( (string) $body['created_at'] );
			return array_merge( $context, array(
				'approved_by_id' => (int) $approved_by->staff_id,
				'approved_by_name' => sanitize_text_field( $approved_by->display_name ),
				'approved_at' => $approved_at ?: time(),
			) );
		}
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return self::error( __( 'The price approval is invalid. Approve the change again.', 'rdp-pos-connector' ) );
		}
		$claims = json_decode( base64_decode( $parts[0], true ), true );
		if ( ! is_array( $claims ) ) return self::error( __( 'The price approval is invalid.', 'rdp-pos-connector' ) );
		foreach ( $context as $key => $value ) {
			if ( ! array_key_exists( $key, $claims ) || $claims[ $key ] !== $value ) {
				return self::error( __( 'The price approval does not match this sale line.', 'rdp-pos-connector' ) );
			}
		}
		$created = strtotime( (string) ( $body['created_at'] ?? '' ) );
		if ( ! $created || $created < (int) $claims['approved_at'] - 300 || $created > (int) $claims['expires_at'] ) {
			return self::error( __( 'The price approval expired before the sale was recorded.', 'rdp-pos-connector' ) );
		}
		return $claims;
	}
}
