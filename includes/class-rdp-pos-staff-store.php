<?php
/**
 * Staff PIN credentials, sessions and role permissions.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Staff account storage and authorization helpers. */
final class RDP_POS_Staff_Store {
	/** Role defaults. Explicit per-account grants/denials are applied on top. */
	public static function permission_defaults( $role ) {
		$all = array(
			'checkout.sell' => true,
			'orders.view' => true,
			'orders.complete' => true,
			'customers.lookup' => true,
			'customers.create' => true,
			'stock.adjust' => true,
			'product.edit' => true,
			'staff.manage' => true,
			'orders.cancel' => true,
			'orders.refund' => true,
			'prices.adjust' => true,
		);
		if ( 'admin' === $role ) {
			return $all;
		}
		if ( 'manager' === $role ) {
			return array(
				'checkout.sell' => true,
				'orders.view' => true,
				'orders.complete' => true,
				'customers.lookup' => true,
				'customers.create' => true,
				'stock.adjust' => true,
				'product.edit' => true,
				'staff.manage' => true,
				'orders.cancel' => false,
				'orders.refund' => true,
				'prices.adjust' => true,
			);
		}
		return array(
			'checkout.sell' => true,
			'orders.view' => true,
			'orders.complete' => true,
			'customers.lookup' => true,
			'customers.create' => true,
			'stock.adjust' => true,
			'product.edit' => false,
			'staff.manage' => false,
			'orders.cancel' => false,
			'orders.refund' => false,
			'prices.adjust' => false,
		);
	}

	/** Return effective permissions for a stored staff row. */
	public static function effective_permissions( $staff ) {
		$permissions = self::permission_defaults( $staff->role );
		$overrides = json_decode( (string) $staff->permissions_json, true );
		if ( is_array( $overrides ) ) {
			foreach ( $permissions as $key => $default ) {
				if ( array_key_exists( $key, $overrides ) && is_bool( $overrides[ $key ] ) ) {
					$permissions[ $key ] = $overrides[ $key ];
				}
			}
		}
		if ( ! in_array( (string) $staff->role, array( 'admin', 'manager' ), true ) ) {
			$permissions['orders.refund'] = false;
		}
		return $permissions;
	}

	/** List staff management details without credential hashes. */
	public static function get_staff() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT staff_id, login_code, display_name, role, permissions_json, active, failed_attempts, locked_until, requires_pin_reset, pin_is_set FROM %i ORDER BY display_name ASC', self::table() ) );
	}

	/** Create or update a staff account. A new or reset PIN is set by its owner. */
	public static function save_staff( $staff_id, $name, $role, $overrides, $active, $reset_pin_setup = false, $requested_login_code = '', $allow_login_code_override = false ) {
		global $wpdb;
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || strlen( $name ) > 120 || ! in_array( $role, array( 'admin', 'manager', 'staff' ), true ) ) {
			return new WP_Error( 'rdp_pos_invalid_staff', __( 'Enter a staff name and choose a valid role.', 'rdp-pos-connector' ) );
		}
		$existing = $staff_id ? self::get_staff_record( $staff_id ) : null;
		if ( $staff_id && ! $existing ) {
			return new WP_Error( 'rdp_pos_staff_not_found', __( 'The staff account no longer exists.', 'rdp-pos-connector' ) );
		}
		$requested_login_code = trim( (string) $requested_login_code );
		if ( $allow_login_code_override && '' !== $requested_login_code ) {
			if ( ! preg_match( '/^[0-9]{4}$/', $requested_login_code ) ) {
				return new WP_Error( 'rdp_pos_invalid_login_code', __( 'Enter a four-digit staff login ID.', 'rdp-pos-connector' ) );
			}
			$duplicate = $wpdb->get_var( $wpdb->prepare( 'SELECT staff_id FROM %i WHERE login_code = %s AND staff_id != %d LIMIT 1', self::table(), $requested_login_code, absint( $staff_id ) ) );
			if ( $duplicate ) {
				return new WP_Error( 'rdp_pos_login_code_in_use', __( 'That four-digit login ID is already used by another staff member on this site.', 'rdp-pos-connector' ) );
			}
			$login_code = $requested_login_code;
		} else {
			$login_code = $existing ? (string) $existing->login_code : self::generate_login_code();
		}
		if ( '' === $login_code ) {
			return new WP_Error( 'rdp_pos_login_code_exhausted', __( 'A unique staff login ID could not be generated. The four-digit ID pool may be full.', 'rdp-pos-connector' ) );
		}
		$setup_code = '';
		$setup_fields = array();
		if ( ! $existing || $reset_pin_setup ) {
			$setup_code = self::generate_setup_code();
			$setup_fields = array(
				'pin_hash' => password_hash( wp_generate_password( 48, true, true ), PASSWORD_DEFAULT ),
				'pin_lookup' => self::pin_lookup( wp_generate_password( 48, true, true ) ),
				'pin_is_set' => 0,
				'enrollment_hash' => self::pin_lookup( $setup_code ),
				'enrollment_expires_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'failed_attempts' => 0,
				'locked_until' => null,
				'requires_pin_reset' => 0,
			);
		}
		$allowed = array_keys( self::permission_defaults( 'admin' ) );
		$clean_overrides = array();
		foreach ( $allowed as $permission ) {
			$value = isset( $overrides[ $permission ] ) ? $overrides[ $permission ] : 'default';
			if ( 'allow' === $value ) {
				$clean_overrides[ $permission ] = true;
			} elseif ( 'deny' === $value ) {
				$clean_overrides[ $permission ] = false;
			}
		}
		$data = array(
			'display_name' => $name,
			'login_code' => $login_code,
			'role' => $role,
			'permissions_json' => wp_json_encode( $clean_overrides ),
			'active' => $active ? 1 : 0,
			'updated_at' => current_time( 'mysql', true ),
		);
		$data = array_merge( $data, $setup_fields );
		if ( $existing ) {
			$permission_json = wp_json_encode( $clean_overrides );
			$policy_changed = $existing->role !== $role || $existing->permissions_json !== $permission_json;
			$result = $wpdb->update( self::table(), $data, array( 'staff_id' => absint( $staff_id ) ) );
			if ( false === $result ) {
				return new WP_Error( 'rdp_pos_staff_save_failed', __( 'The staff account could not be saved.', 'rdp-pos-connector' ) );
			}
			if ( $reset_pin_setup || ! $active || $policy_changed ) {
				self::revoke_staff_sessions( $staff_id );
			}
			return array( 'staff_id' => absint( $staff_id ), 'login_code' => $login_code, 'setup_code' => $setup_code );
		}
		$data['created_at'] = $data['updated_at'];
		$result = $wpdb->insert( self::table(), $data );
		return false === $result ? new WP_Error( 'rdp_pos_staff_save_failed', __( 'The staff account could not be created.', 'rdp-pos-connector' ) ) : array( 'staff_id' => (int) $wpdb->insert_id, 'login_code' => $login_code, 'setup_code' => $setup_code );
	}

	/** Find one active account by its four-digit staff login ID. */
	public static function find_active_by_login_code( $login_code ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE login_code = %s AND active = 1 LIMIT 1', self::table(), preg_replace( '/[^0-9]/', '', (string) $login_code ) ) );
	}

	/** Return the active staff choices without exposing credential data. */
	public static function get_login_options() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT login_code, display_name FROM %i WHERE active = 1 ORDER BY display_name ASC', self::table() ), ARRAY_A );
	}

	/** Set the initial PIN using a single-use setup code. */
	public static function set_pin_with_setup_code( $login_code, $setup_code, $pin ) {
		global $wpdb;
		$staff = self::find_active_by_login_code( $login_code );
		if ( ! $staff || ! empty( $staff->pin_is_set ) || ! empty( $staff->requires_pin_reset ) || empty( $staff->enrollment_hash ) || empty( $staff->enrollment_expires_at ) || strtotime( $staff->enrollment_expires_at . ' UTC' ) < time() || ! hash_equals( (string) $staff->enrollment_hash, self::pin_lookup( $setup_code ) ) ) {
			if ( $staff ) self::record_failure( $staff->staff_id );
			return false;
		}
		$hash = password_hash( $pin, PASSWORD_DEFAULT );
		if ( ! is_string( $hash ) || '' === $hash ) return false;
		$updated = $wpdb->update(
			self::table(),
			array( 'pin_hash' => $hash, 'pin_lookup' => self::pin_lookup( $pin ), 'pin_is_set' => 1, 'enrollment_hash' => '', 'enrollment_expires_at' => null, 'failed_attempts' => 0, 'locked_until' => null, 'requires_pin_reset' => 0, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'staff_id' => (int) $staff->staff_id )
		);
		if ( false === $updated ) return false;
		self::revoke_staff_sessions( $staff->staff_id );
		return true;
	}

	/** Generate an unused four-digit login identifier. */
	private static function generate_login_code() {
		global $wpdb;
		for ( $attempt = 0; $attempt < 100; $attempt++ ) {
			$code = sprintf( '%04d', random_int( 0, 9999 ) );
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT staff_id FROM %i WHERE login_code = %s LIMIT 1', self::table(), $code ) );
			if ( ! $exists ) return $code;
		}
		return '';
	}

	private static function generate_setup_code() {
		return strtoupper( wp_generate_password( 12, false, false ) );
	}

	/** Validate the password hash after lookup and rotate legacy hashes if needed. */
	public static function verify_pin( $staff, $pin ) {
		if ( ! password_verify( $pin, $staff->pin_hash ) ) {
			return false;
		}
		if ( password_needs_rehash( $staff->pin_hash, PASSWORD_DEFAULT ) ) {
			global $wpdb;
			$wpdb->update( self::table(), array( 'pin_hash' => password_hash( $pin, PASSWORD_DEFAULT ) ), array( 'staff_id' => (int) $staff->staff_id ), array( '%s' ), array( '%d' ) );
		}
		return true;
	}

	/** Record a failure and apply increasing lockout or mandatory PIN reset. */
	public static function record_failure( $staff_id ) {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET failed_attempts = failed_attempts + 1 WHERE staff_id = %d", $table, absint( $staff_id ) ) );
		$staff = self::get_staff_record( $staff_id );
		$count = (int) $staff->failed_attempts;
		if ( $count >= 10 ) {
			$wpdb->update( $table, array( 'requires_pin_reset' => 1, 'locked_until' => null ), array( 'staff_id' => absint( $staff_id ) ), array( '%d', '%s' ), array( '%d' ) );
		} elseif ( $count >= 5 ) {
			$delay = min( 900, 30 * ( 2 ** ( $count - 5 ) ) );
			$wpdb->update( $table, array( 'locked_until' => gmdate( 'Y-m-d H:i:s', time() + $delay ) ), array( 'staff_id' => absint( $staff_id ) ), array( '%s' ), array( '%d' ) );
		}
		return $staff;
	}

	/** Clear login failures after a successful PIN. */
	public static function record_success( $staff_id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'failed_attempts' => 0, 'locked_until' => null, 'requires_pin_reset' => 0 ), array( 'staff_id' => absint( $staff_id ) ), array( '%d', '%s', '%d' ), array( '%d' ) );
	}

	/** Create a device-bound staff session token; only its keyed hash is stored. */
	public static function create_session( $staff_id, $device_uuid, $token, $permissions ) {
		global $wpdb;
		return false !== $wpdb->insert(
			RDP_POS_Device_Store::table( 'staff_sessions' ),
			array(
				'staff_id' => absint( $staff_id ),
				'device_uuid' => sanitize_text_field( $device_uuid ),
				'token_hash' => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ),
				'permissions_json' => wp_json_encode( $permissions ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/** Validate the device-bound session and return its active staff row. */
	public static function get_session_staff( $token, $device_uuid, $staff_id ) {
		global $wpdb;
		$sessions = RDP_POS_Device_Store::table( 'staff_sessions' );
		$staff = self::table();
		$hash = hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
		$record = $wpdb->get_row( $wpdb->prepare( "SELECT s.*, ss.created_at AS session_created_at, ss.revoked_at AS session_revoked_at, ss.permissions_json AS session_permissions_json FROM %i s INNER JOIN %i ss ON ss.staff_id = s.staff_id WHERE ss.token_hash = %s AND ss.device_uuid = %s AND ss.staff_id = %d LIMIT 1", $staff, $sessions, $hash, sanitize_text_field( $device_uuid ), absint( $staff_id ) ) );
		if ( ! $record ) {
			return null;
		}
		// Client timestamps cannot restore a revoked session or an inactive account.
		return empty( $record->session_revoked_at ) && ! empty( $record->active ) ? $record : null;
	}

	/** Permissions recorded when the till session was opened. */
	public static function session_permissions( $staff ) {
		$permissions = json_decode( (string) $staff->session_permissions_json, true );
		$permissions = is_array( $permissions ) ? $permissions : array();
		// Treat existing staff sessions as order-view capable during the API
		// upgrade; this permission was added after the first staff release.
		if ( ! array_key_exists( 'orders.view', $permissions ) ) {
			$permissions['orders.view'] = true;
		}
		if ( ! array_key_exists( 'orders.complete', $permissions ) ) {
			$permissions['orders.complete'] = true;
		}
		if ( ! array_key_exists( 'orders.refund', $permissions ) ) {
			$permissions['orders.refund'] = false;
		}
		if ( ! array_key_exists( 'prices.adjust', $permissions ) ) {
			$effective = self::effective_permissions( $staff );
			$permissions['prices.adjust'] = $effective['prices.adjust'];
		}
		if ( ! array_key_exists( 'customers.lookup', $permissions ) ) {
			$permissions['customers.lookup'] = true;
		}
		return $permissions;
	}

	/** Revoke all live sessions after PIN reset or deactivation. */
	public static function revoke_staff_sessions( $staff_id ) {
		global $wpdb;
		return $wpdb->update( RDP_POS_Device_Store::table( 'staff_sessions' ), array( 'revoked_at' => current_time( 'mysql', true ) ), array( 'staff_id' => absint( $staff_id ), 'revoked_at' => null ), array( '%s' ), array( '%d', '%s' ) );
	}

	/** Resolve one account internally. */
	private static function get_staff_record( $staff_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE staff_id = %d LIMIT 1', self::table(), absint( $staff_id ) ) );
	}

	private static function pin_lookup( $pin ) {
		return hash_hmac( 'sha256', (string) $pin, wp_salt( 'auth' ) );
	}

	private static function table() {
		return RDP_POS_Device_Store::table( 'staff' );
	}
}
