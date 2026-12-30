<?php
/**
 * Storage for one-time pairing and device credentials.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database access for POS devices and token history.
 */
final class RDP_POS_Device_Store {
	/** Create Connector tables. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$pairings = self::table( 'pairings' );
		$devices = self::table( 'devices' );
		$tokens = self::table( 'tokens' );
		$transactions = self::table( 'transactions' );
		$staff = self::table( 'staff' );
		$staff_sessions = self::table( 'staff_sessions' );
		$stock_audit = self::table( 'stock_audit' );
		$sql = "CREATE TABLE {$pairings} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code_hash char(64) NOT NULL,
			device_name varchar(120) NOT NULL,
			device_uuid char(36) NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			used_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code_hash (code_hash),
			KEY expires_at (expires_at)
		) {$collate};
		CREATE TABLE {$devices} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			device_uuid char(36) NOT NULL,
			device_name varchar(120) NOT NULL,
			platform varchar(20) NOT NULL,
			app_version varchar(40) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL,
			last_seen_at datetime NULL,
			revoked_at datetime NULL,
			pin_failed_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			pin_locked_until datetime NULL,
			pin_requires_reset tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY device_uuid (device_uuid),
			KEY status (status)
		) {$collate};
		CREATE TABLE {$tokens} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL,
			token_type varchar(16) NOT NULL,
			device_uuid char(36) NOT NULL,
			family_uuid char(36) NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			replaced_at datetime NULL,
			refresh_request_id varchar(64) NULL,
			replacement_payload longtext NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY device_uuid (device_uuid),
			KEY family_uuid (family_uuid),
			KEY token_type (token_type)
		) {$collate};
		CREATE TABLE {$transactions} (
			transaction_id char(36) NOT NULL,
			payload_hash char(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'processing',
			order_id bigint(20) unsigned NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (transaction_id),
			KEY status (status),
			KEY order_id (order_id)
		) {$collate};
		CREATE TABLE {$staff} (
			staff_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			login_code char(4) NOT NULL DEFAULT '',
			display_name varchar(120) NOT NULL,
			pin_hash varchar(255) NOT NULL,
			pin_lookup char(64) NOT NULL,
			pin_is_set tinyint(1) NOT NULL DEFAULT 1,
			enrollment_hash char(64) NOT NULL DEFAULT '',
			enrollment_expires_at datetime NULL,
			role varchar(20) NOT NULL DEFAULT 'staff',
			permissions_json text NOT NULL,
			active tinyint(1) NOT NULL DEFAULT 1,
			failed_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			locked_until datetime NULL,
			requires_pin_reset tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (staff_id),
			KEY active (active)
		) {$collate};
		CREATE TABLE {$staff_sessions} (
			session_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			staff_id bigint(20) unsigned NOT NULL,
			device_uuid char(36) NOT NULL,
			token_hash char(64) NOT NULL,
			permissions_json text NOT NULL,
			created_at datetime NOT NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (session_id),
			UNIQUE KEY token_hash (token_hash),
			KEY staff_id (staff_id),
			KEY device_uuid (device_uuid)
		) {$collate};
		CREATE TABLE {$stock_audit} (
			adjustment_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NOT NULL,
			old_quantity bigint(20) NOT NULL,
			new_quantity bigint(20) NOT NULL,
			adjustment bigint(20) NOT NULL,
			reason varchar(240) NOT NULL,
			staff_id bigint(20) unsigned NOT NULL,
			staff_name varchar(120) NOT NULL,
			device_uuid char(36) NOT NULL,
			device_name varchar(120) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (adjustment_id),
			KEY product_id (product_id),
			KEY staff_id (staff_id),
			KEY created_at (created_at)
		) {$collate};";
		dbDelta( $sql );
		self::migrate_staff_login_indexes( $staff );
		update_option( 'rdp_pos_schema_version', 8, false );
	}

	/** Apply table migrations after plugin updates as well as activation. */
	public static function maybe_upgrade() {
		if ( (int) get_option( 'rdp_pos_schema_version', 0 ) < 8 ) {
			self::install();
		}
	}

	/** Backfill staff IDs and enforce uniqueness after dbDelta adds the columns. */
	private static function migrate_staff_login_indexes( $table ) {
		global $wpdb;
		$missing = $wpdb->get_col( $wpdb->prepare( "SELECT staff_id FROM %i WHERE login_code = '' OR login_code IS NULL ORDER BY staff_id ASC", $table ) );
		foreach ( (array) $missing as $staff_id ) {
			for ( $attempt = 0; $attempt < 100; $attempt++ ) {
				$code = sprintf( '%04d', random_int( 0, 9999 ) );
				$exists = $wpdb->get_var( $wpdb->prepare( "SELECT staff_id FROM %i WHERE login_code = %s LIMIT 1", $table, $code ) );
				if ( ! $exists ) {
					$wpdb->update( $table, array( 'login_code' => $code ), array( 'staff_id' => absint( $staff_id ) ), array( '%s' ), array( '%d' ) );
					break;
				}
			}
		}
		$indexes = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name IN (%s, %s)", $table, 'login_code', 'pin_lookup' ) );
		// Manage both indexes here so dbDelta never tries to recreate a legacy index by name.
		$non_unique = array();
		foreach ( (array) $indexes as $index ) {
			$non_unique[ $index->Key_name ] = (int) $index->Non_unique;
		}
		if ( ! isset( $non_unique['login_code'] ) ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD UNIQUE KEY login_code (login_code)", $table ) );
		} elseif ( 1 === $non_unique['login_code'] ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP INDEX login_code, ADD UNIQUE KEY login_code (login_code)", $table ) );
		}
		if ( ! isset( $non_unique['pin_lookup'] ) ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY pin_lookup (pin_lookup)", $table ) );
		} elseif ( 0 === $non_unique['pin_lookup'] ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP INDEX pin_lookup, ADD KEY pin_lookup (pin_lookup)", $table ) );
		}
	}

	/** Get a Connector table name. */
	public static function table( $suffix ) {
		global $wpdb;
		return $wpdb->prefix . 'rdp_pos_' . $suffix;
	}

	/** Store a one-time code hash. */
	public static function create_pairing( $hash, $name, $user_id, $expires, $device_uuid = null ) {
		global $wpdb;
		$result = $wpdb->insert( self::table( 'pairings' ), array(
			'code_hash' => $hash, 'device_name' => $name, 'device_uuid' => $device_uuid, 'created_by' => (int) $user_id,
			'created_at' => current_time( 'mysql', true ), 'expires_at' => $expires,
		), array( '%s', '%s', '%s', '%d', '%s', '%s' ) );
		return false === $result ? false : (int) $wpdb->insert_id;
	}

	/** Keep only the latest unused recovery code for a device. */
	public static function delete_pending_device_pairings( $device_uuid ) {
		global $wpdb;
		return false !== $wpdb->delete(
			self::table( 'pairings' ),
			array( 'device_uuid' => $device_uuid, 'used_at' => null ),
			array( '%s', '%s' )
		);
	}

	/** Consume an unexpired code once. */
	public static function consume_pairing( $hash ) {
		global $wpdb;
		$table = self::table( 'pairings' );
		$now = current_time( 'mysql', true );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE code_hash = %s AND used_at IS NULL AND expires_at > %s LIMIT 1", $table, $hash, $now ) );
		if ( ! $row ) {
			return null;
		}
		$updated = $wpdb->update( $table, array( 'used_at' => $now ), array( 'id' => (int) $row->id, 'used_at' => null ), array( '%s' ), array( '%d', '%s' ) );
		return 1 === $updated ? $row : null;
	}

	/** Insert a device record. */
	public static function create_device( $device ) {
		global $wpdb;
		return false !== $wpdb->insert( self::table( 'devices' ), $device, array( '%s', '%s', '%s', '%s', '%s', '%s' ) );
	}

	/** Store only a keyed hash of an opaque token. */
	public static function create_token( $token ) {
		global $wpdb;
		return false !== $wpdb->insert( self::table( 'tokens' ), $token, array( '%s', '%s', '%s', '%s', '%s', '%s' ) );
	}

	/** Find token history by hash. */
	public static function get_token( $hash ) {
		global $wpdb;
		$table = self::table( 'tokens' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE token_hash = %s LIMIT 1", $table, $hash ) );
	}

	/** Atomically mark a refresh token as replaced. */
	public static function replace_token( $id, $now, $request_id = null, $replacement_payload = null ) {
		global $wpdb;
		return $wpdb->update(
			self::table( 'tokens' ),
			array(
				'replaced_at'          => $now,
				'refresh_request_id'   => $request_id,
				'replacement_payload'  => $replacement_payload,
			),
			array( 'id' => (int) $id, 'replaced_at' => null, 'revoked_at' => null ),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);
	}

	/** Delete newly issued credentials if a concurrent refresh won the rotation. */
	public static function delete_tokens_by_hashes( $hashes ) {
		global $wpdb;
		foreach ( $hashes as $hash ) {
			$wpdb->delete( self::table( 'tokens' ), array( 'token_hash' => $hash ), array( '%s' ) );
		}
	}

	/** Revoke a device and its refresh family after token reuse. */
	public static function revoke_family( $device_uuid, $family_uuid, $now ) {
		global $wpdb;
		$wpdb->update( self::table( 'devices' ), array( 'status' => 'revoked', 'revoked_at' => $now ), array( 'device_uuid' => $device_uuid ), array( '%s', '%s' ), array( '%s' ) );
		$wpdb->update( self::table( 'tokens' ), array( 'revoked_at' => $now ), array( 'device_uuid' => $device_uuid, 'family_uuid' => $family_uuid, 'revoked_at' => null ), array( '%s' ), array( '%s', '%s', '%s' ) );
	}

	/** Get a live registered device. */
	public static function get_active_device( $device_uuid ) {
		global $wpdb;
		$table = self::table( 'devices' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE device_uuid = %s AND status = 'active' LIMIT 1", $table, $device_uuid ) );
	}

	/** Record a device PIN failure and apply progressive lockout. */
	public static function record_pin_failure( $device_uuid ) {
		global $wpdb;
		$table = self::table( 'devices' );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET pin_failed_attempts = pin_failed_attempts + 1 WHERE device_uuid = %s AND status = 'active'", $table, sanitize_text_field( $device_uuid ) ) );
		$device = self::get_active_device( $device_uuid );
		if ( ! $device ) return null;
		$count = (int) $device->pin_failed_attempts;
		if ( $count >= 10 ) {
			$wpdb->update( $table, array( 'pin_requires_reset' => 1, 'pin_locked_until' => null ), array( 'device_uuid' => sanitize_text_field( $device_uuid ) ), array( '%d', '%s' ), array( '%s' ) );
		} elseif ( $count >= 5 ) {
			$delay = min( 900, 30 * ( 2 ** ( $count - 5 ) ) );
			$wpdb->update( $table, array( 'pin_locked_until' => gmdate( 'Y-m-d H:i:s', time() + $delay ) ), array( 'device_uuid' => sanitize_text_field( $device_uuid ) ), array( '%s' ), array( '%s' ) );
		}
		return self::get_active_device( $device_uuid );
	}

	/** Clear a device's PIN lockout after successful login or Admin reset. */
	public static function clear_pin_lockout( $device_uuid ) {
		global $wpdb;
		return $wpdb->update( self::table( 'devices' ), array( 'pin_failed_attempts' => 0, 'pin_locked_until' => null, 'pin_requires_reset' => 0 ), array( 'device_uuid' => sanitize_text_field( $device_uuid ) ), array( '%d', '%s', '%d' ), array( '%s' ) );
	}

	/** Get a registered device by UUID, including revoked records. */
	public static function get_device( $device_uuid ) {
		global $wpdb;
		$table = self::table( 'devices' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE device_uuid = %s LIMIT 1", $table, $device_uuid ) );
	}

	/** Re-enable one Admin-approved device and invalidate all of its old tokens. */
	public static function prepare_device_repair( $device_uuid, $platform, $app_version ) {
		global $wpdb;
		$device = self::get_device( $device_uuid );
		if ( ! $device ) {
			return false;
		}
		$now = current_time( 'mysql', true );
		$wpdb->update(
			self::table( 'tokens' ),
			array( 'revoked_at' => $now ),
			array( 'device_uuid' => $device_uuid, 'revoked_at' => null ),
			array( '%s' ),
			array( '%s', '%s' )
		);
		return false !== $wpdb->update(
			self::table( 'devices' ),
			array( 'status' => 'active', 'revoked_at' => null, 'platform' => $platform, 'app_version' => $app_version ),
			array( 'device_uuid' => $device_uuid ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%s' )
		);
	}

	/** List devices for the admin page. */
	public static function get_devices( $include_revoked = false ) {
		global $wpdb;
		$table = self::table( 'devices' );
		if ( $include_revoked ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY created_at DESC", $table ) );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'active' ORDER BY created_at DESC", $table ) );
	}

	/** Permanently remove a revoked device and its token history. */
	public static function delete_revoked_device( $device_uuid ) {
		global $wpdb;
		$table  = self::table( 'devices' );
		$device = $wpdb->get_row( $wpdb->prepare( "SELECT status FROM %i WHERE device_uuid = %s LIMIT 1", $table, $device_uuid ) );
		if ( ! $device || 'revoked' !== $device->status ) {
			return false;
		}
		$wpdb->delete( self::table( 'tokens' ), array( 'device_uuid' => $device_uuid ), array( '%s' ) );
		return false !== $wpdb->delete( $table, array( 'device_uuid' => $device_uuid, 'status' => 'revoked' ), array( '%s', '%s' ) );
	}

	/** Revoke a device and all credential records. */
	public static function revoke_device( $device_uuid ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$updated = $wpdb->update( self::table( 'devices' ), array( 'status' => 'revoked', 'revoked_at' => $now ), array( 'device_uuid' => $device_uuid, 'status' => 'active' ), array( '%s', '%s' ), array( '%s', '%s' ) );
		$wpdb->update( self::table( 'tokens' ), array( 'revoked_at' => $now ), array( 'device_uuid' => $device_uuid, 'revoked_at' => null ), array( '%s' ), array( '%s', '%s' ) );
		return false !== $updated;
	}
}
