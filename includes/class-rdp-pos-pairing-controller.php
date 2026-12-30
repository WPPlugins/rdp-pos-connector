<?php
/**
 * Device pairing and refresh-token routes.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Device pairing API. */
final class RDP_POS_Pairing_Controller {
	private const DEVICE_CREDENTIAL_KEY_OPTION = 'rdp_pos_device_credential_key';
	private const ACCESS_TOKEN_TTL = 900;
	private const REFRESH_TOKEN_TTL = 315360000; // 10 years, renewed on each rotation.

	/** Register unauthenticated onboarding routes. */
	public function register_routes() {
		register_rest_route( 'rdp-pos/v1', '/pairing', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'pair_device' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'code' => array( 'required' => true, 'type' => 'string' ),
				'platform' => array( 'required' => true, 'type' => 'string', 'enum' => array( 'ios', 'android', 'windows' ) ),
				'app_version' => array( 'required' => true, 'type' => 'string' ),
			),
		) );
		register_rest_route( 'rdp-pos/v1', '/devices/refresh', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'refresh_device' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'refresh_token' => array( 'required' => true, 'type' => 'string' ),
				'refresh_id'    => array( 'required' => false, 'type' => 'string' ),
			),
		) );
		register_rest_route( 'rdp-pos/v1', '/devices/me/revoke', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'revoke_current_device' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/devices/me', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_device_me' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
	}

	/** Exchange a single-use pairing code for device credentials. */
	public function pair_device( $request ) {
		if ( ! $this->allow_attempt() ) {
			return new WP_Error( 'rdp_pos_pairing_rate_limited', __( 'Too many pairing attempts. Please wait and try again.', 'rdp-pos-connector' ), array( 'status' => 429 ) );
		}
		$code = strtoupper( preg_replace( '/[\s-]+/', '', trim( (string) $request->get_param( 'code' ) ) ) );
		$platform = $request->get_param( 'platform' );
		$app_version = trim( (string) $request->get_param( 'app_version' ) );
		if ( ! preg_match( '/^[A-HJ-NP-Z2-9]{8}$/', $code ) || ! in_array( $platform, array( 'ios', 'android', 'windows' ), true ) || ! preg_match( '/^[0-9A-Za-z.+-]{1,40}$/', $app_version ) ) {
			return new WP_Error( 'rdp_pos_invalid_pairing', __( 'Pairing details are invalid.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$hash = hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
		$pairing = RDP_POS_Device_Store::consume_pairing( $hash );
		if ( ! $pairing ) {
			return new WP_Error( 'rdp_pos_pairing_expired', __( 'The pairing code is invalid, expired, or already used.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}

		$repairing_existing_device = ! empty( $pairing->device_uuid );
		$device_uuid = $repairing_existing_device ? sanitize_text_field( $pairing->device_uuid ) : wp_generate_uuid4();
		$family_uuid = wp_generate_uuid4();
		$device_name = $pairing->device_name;
		if ( $repairing_existing_device ) {
			$existing_device = RDP_POS_Device_Store::get_device( $device_uuid );
			if ( ! $existing_device || ! RDP_POS_Device_Store::prepare_device_repair( $device_uuid, $platform, $app_version ) ) {
				return new WP_Error( 'rdp_pos_pairing_failed', __( 'The existing device could not be restored. Generate a new pairing code and try again.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
			}
			$device_name = $existing_device->device_name;
		} else {
			$device = array(
				'device_uuid' => $device_uuid,
				'device_name' => $device_name,
				'platform' => $platform,
				'app_version' => $app_version,
				'status' => 'active',
				'created_at' => current_time( 'mysql', true ),
			);
			if ( ! RDP_POS_Device_Store::create_device( $device ) ) {
				return new WP_Error( 'rdp_pos_pairing_failed', __( 'The device could not be registered. Create a new pairing code and try again.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
			}
		}
		$tokens = $this->issue_tokens( $device_uuid, $family_uuid );
		if ( is_wp_error( $tokens ) ) {
			RDP_POS_Device_Store::revoke_device( $device_uuid );
			return $tokens;
		}
		return rest_ensure_response( array(
			'device_id' => $device_uuid,
			'device_name' => $device_name,
			'access_token' => $tokens['access_token'],
			'access_expires_in' => self::ACCESS_TOKEN_TTL,
			'refresh_token' => $tokens['refresh_token'],
			'refresh_expires_in' => self::REFRESH_TOKEN_TTL,
			'token_type' => 'Bearer',
		) );
	}

	/** Rotate credentials idempotently without revoking a device on a stale retry. */
	public function refresh_device( $request ) {
		$raw = trim( (string) $request->get_param( 'refresh_token' ) );
		$request_id = trim( (string) $request->get_param( 'refresh_id' ) );
		if ( strlen( $raw ) < 40 || strlen( $raw ) > 100 ) {
			return new WP_Error( 'rdp_pos_invalid_refresh_token', __( 'The refresh token is invalid.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		if ( '' !== $request_id && ! preg_match( '/^[a-f0-9]{32}$/i', $request_id ) ) {
			return new WP_Error( 'rdp_pos_invalid_refresh_id', __( 'The refresh request identifier is invalid.', 'rdp-pos-connector' ), array( 'status' => 400 ) );
		}
		$raw_hash = $this->token_hash( $raw );
		if ( is_wp_error( $raw_hash ) ) {
			return $raw_hash;
		}
		$token = RDP_POS_Device_Store::get_token( $raw_hash );
		if ( ! $token || 'refresh' !== $token->token_type ) {
			return new WP_Error( 'rdp_pos_invalid_refresh_token', __( 'The refresh token is invalid.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		$now = current_time( 'mysql', true );
		if ( ! empty( $token->revoked_at ) || strtotime( $token->expires_at . ' UTC' ) <= time() || ! RDP_POS_Device_Store::get_active_device( $token->device_uuid ) ) {
			return new WP_Error( 'rdp_pos_refresh_expired', __( 'The device session expired. Pair the device again.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		if ( ! empty( $token->replaced_at ) ) {
			$replay = $this->get_idempotent_refresh_response( $token, $request_id );
			if ( is_array( $replay ) ) {
				return rest_ensure_response( $replay );
			}
			return new WP_Error( 'rdp_pos_refresh_conflict', __( 'This device has a newer session. Retry the connection.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
		}
		$tokens = $this->issue_tokens( $token->device_uuid, $token->family_uuid );
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		$response = array(
			'device_id' => $token->device_uuid,
			'access_token' => $tokens['access_token'],
			'access_expires_in' => self::ACCESS_TOKEN_TTL,
			'refresh_token' => $tokens['refresh_token'],
			'refresh_expires_in' => self::REFRESH_TOKEN_TTL,
			'token_type' => 'Bearer',
		);
		$payload = $this->encrypt_refresh_response( $response );
		if ( ! $payload ) {
			RDP_POS_Device_Store::delete_tokens_by_hashes( array( $this->token_hash( $tokens['access_token'] ), $this->token_hash( $tokens['refresh_token'] ) ) );
			return new WP_Error( 'rdp_pos_refresh_storage_failed', __( 'The device session could not be secured. Please retry.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
		}
		$stored_request_id = '' !== $request_id ? strtolower( $request_id ) : 'legacy';
		if ( 1 === RDP_POS_Device_Store::replace_token( $token->id, $now, $stored_request_id, $payload ) ) {
			return rest_ensure_response( $response );
		}

		RDP_POS_Device_Store::delete_tokens_by_hashes( array( $this->token_hash( $tokens['access_token'] ), $this->token_hash( $tokens['refresh_token'] ) ) );
		$latest = RDP_POS_Device_Store::get_token( $this->token_hash( $raw ) );
		if ( $latest && ! empty( $latest->replaced_at ) ) {
			$replay = $this->get_idempotent_refresh_response( $latest, $request_id );
			if ( is_array( $replay ) ) {
				return rest_ensure_response( $replay );
			}
			return new WP_Error( 'rdp_pos_refresh_conflict', __( 'This device has a newer session. Retry the connection.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
		}
		return new WP_Error( 'rdp_pos_refresh_conflict', __( 'The device session changed while refreshing. Retry the request.', 'rdp-pos-connector' ), array( 'status' => 409 ) );
	}

	/** Return the same rotated credentials after a retry of the same refresh request. */
	private function get_idempotent_refresh_response( $token, $request_id ) {
		$stored_id = isset( $token->refresh_request_id ) ? (string) $token->refresh_request_id : '';
		$matches   = '' !== $request_id && '' !== $stored_id && hash_equals( $stored_id, strtolower( $request_id ) );
		$legacy_grace = '' === $request_id && 'legacy' === $stored_id && ( time() - strtotime( $token->replaced_at . ' UTC' ) ) <= 900;
		if ( ! $matches && ! $legacy_grace ) {
			return null;
		}
		$response = $this->decrypt_refresh_response( isset( $token->replacement_payload ) ? $token->replacement_payload : '' );
		if ( ! $response ) return null;
		$refresh_hash = $this->token_hash( $response['refresh_token'] );
		$access_hash = $this->token_hash( $response['access_token'] );
		if ( is_wp_error( $refresh_hash ) || is_wp_error( $access_hash ) ) return null;
		$next_refresh = RDP_POS_Device_Store::get_token( $refresh_hash );
		$next_access = RDP_POS_Device_Store::get_token( $access_hash );
		if ( ! $next_refresh || ! $next_access || ! empty( $next_refresh->revoked_at ) || ! empty( $next_refresh->replaced_at ) || ! empty( $next_access->revoked_at ) || strtotime( $next_refresh->expires_at . ' UTC' ) <= time() ) return null;
		$response['access_expires_in'] = $next_access ? max( 0, strtotime( $next_access->expires_at . ' UTC' ) - time() ) : 0;
		$response['refresh_expires_in'] = max( 0, strtotime( $next_refresh->expires_at . ' UTC' ) - time() );
		return $response;
	}

	/** Encrypt the one-time refresh response so it can be replayed after a lost response. */
	private function encrypt_refresh_response( $response ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return false;
		}
		$cipher = 'aes-256-cbc';
		$iv_len = openssl_cipher_iv_length( $cipher );
		if ( false === $iv_len ) {
			return false;
		}
		$site_key = $this->device_credential_key();
		if ( is_wp_error( $site_key ) ) {
			return false;
		}
		$master_key = hash_hmac( 'sha256', 'rdp-pos-refresh-response-key', $site_key, true );
		$enc_key    = hash_hmac( 'sha256', 'rdp-pos-refresh-encryption', $master_key, true );
		$mac_key    = hash_hmac( 'sha256', 'rdp-pos-refresh-authentication', $master_key, true );
		$iv         = random_bytes( $iv_len );
		$ciphertext = openssl_encrypt( wp_json_encode( $response ), $cipher, $enc_key, OPENSSL_RAW_DATA, $iv );
		if ( false === $ciphertext ) {
			return false;
		}
		$mac = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );
		return base64_encode( $iv . $mac . $ciphertext );
	}

	/** Decrypt a cached rotated response after authenticating its integrity. */
	private function decrypt_refresh_response( $payload ) {
		if ( ! function_exists( 'openssl_decrypt' ) || ! is_string( $payload ) || '' === $payload ) {
			return null;
		}
		$decoded = base64_decode( $payload, true );
		$cipher  = 'aes-256-cbc';
		$iv_len  = openssl_cipher_iv_length( $cipher );
		if ( false === $decoded || false === $iv_len || strlen( $decoded ) <= $iv_len + 32 ) {
			return null;
		}
		$site_key = $this->device_credential_key();
		if ( is_wp_error( $site_key ) ) {
			return null;
		}
		$master_key = hash_hmac( 'sha256', 'rdp-pos-refresh-response-key', $site_key, true );
		$enc_key    = hash_hmac( 'sha256', 'rdp-pos-refresh-encryption', $master_key, true );
		$mac_key    = hash_hmac( 'sha256', 'rdp-pos-refresh-authentication', $master_key, true );
		$iv         = substr( $decoded, 0, $iv_len );
		$mac        = substr( $decoded, $iv_len, 32 );
		$ciphertext = substr( $decoded, $iv_len + 32 );
		if ( ! hash_equals( $mac, hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true ) ) ) {
			return null;
		}
		$plaintext = openssl_decrypt( $ciphertext, $cipher, $enc_key, OPENSSL_RAW_DATA, $iv );
		$response  = false !== $plaintext ? json_decode( $plaintext, true ) : null;
		return is_array( $response ) && isset( $response['access_token'], $response['refresh_token'] ) ? $response : null;
	}

	/** Issue random opaque tokens and persist only keyed hashes. */
	private function issue_tokens( $device_uuid, $family_uuid ) {
		$access = bin2hex( random_bytes( 32 ) );
		$refresh = bin2hex( random_bytes( 32 ) );
		$access_hash = $this->token_hash( $access );
		$refresh_hash = $this->token_hash( $refresh );
		if ( is_wp_error( $access_hash ) ) {
			return $access_hash;
		}
		if ( is_wp_error( $refresh_hash ) ) {
			return $refresh_hash;
		}
		$now = current_time( 'mysql', true );
		$access_ok = RDP_POS_Device_Store::create_token( array(
			'token_hash' => $access_hash, 'token_type' => 'access',
			'device_uuid' => $device_uuid, 'family_uuid' => $family_uuid,
			'created_at' => $now, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::ACCESS_TOKEN_TTL ),
		) );
		$refresh_ok = RDP_POS_Device_Store::create_token( array(
			'token_hash' => $refresh_hash, 'token_type' => 'refresh',
			'device_uuid' => $device_uuid, 'family_uuid' => $family_uuid,
			'created_at' => $now, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::REFRESH_TOKEN_TTL ),
		) );
		if ( ! $access_ok || ! $refresh_ok ) {
			return new WP_Error( 'rdp_pos_token_issue_failed', __( 'Secure device credentials could not be created.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
		}
		return array( 'access_token' => $access, 'refresh_token' => $refresh );
	}

	/** Stable per-site key so WordPress salt rotations do not break device sessions. */
	private function device_credential_key() {
		$option = self::DEVICE_CREDENTIAL_KEY_OPTION;
		$stored = get_option( $option, '' );
		if ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/i', $stored ) ) {
			return hex2bin( strtolower( $stored ) );
		}
		if ( false !== $stored && '' !== $stored ) {
			return new WP_Error( 'rdp_pos_credential_key_invalid', __( 'The device credential key is invalid. Pairing is unavailable until the Connector is repaired.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
		}
		try {
			$candidate = random_bytes( 32 );
		} catch ( Exception $error ) {
			return new WP_Error( 'rdp_pos_credential_key_unavailable', __( 'The device credential key could not be created.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
		}
		if ( add_option( $option, bin2hex( $candidate ), '', 'no' ) ) {
			return $candidate;
		}
		$stored = get_option( $option, '' );
		if ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/i', $stored ) ) {
			return hex2bin( strtolower( $stored ) );
		}
		return new WP_Error( 'rdp_pos_credential_key_unavailable', __( 'The device credential key could not be saved.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
	}

	/** Keyed hash for high-entropy opaque credentials. */
	private function token_hash( $token ) {
		$key = $this->device_credential_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		return hash_hmac( 'sha256', $token, $key );
	}

	/** Limit pairing attempts by a keyed hash of the client IP. */
	private function allow_attempt() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'rdp_pos_pair_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= 10 ) {
			return false;
		}
		set_transient( $key, $count + 1, 5 * MINUTE_IN_SECONDS );
		return true;
	}

	/** Require a live staff session on this specific paired device. Never accept tokens in URLs. */
	public function authorize_staff( $request, $required ) {
		$authorized = $this->authorize_device( $request );
		if ( true !== $authorized ) {
			return $authorized;
		}
		$body = $request->get_json_params();
		$id = $body['staff_id'] ?? $request->get_header( 'x-rdp-pos-staff-id' );
		$token = $body['staff_session_token'] ?? $request->get_header( 'x-rdp-pos-staff-session' );
		$staff = $this->require_staff_permissions( $request, $id, $token, $required );
		return is_wp_error( $staff ) ? $staff : true;
	}

	/** Resolve staff only on the authenticated till. Check both session and current grants. */
	public function require_staff_permissions( $request, $id, $token, $required ) {
		$staff = null;
		if ( ( is_int( $id ) || is_string( $id ) ) && preg_match( '/^[1-9][0-9]*$/D', (string) $id ) && is_string( $token ) && '' !== $token ) {
			$staff = RDP_POS_Staff_Store::get_session_staff( $token, $request->get_param( '_rdp_pos_authenticated_device' ), absint( $id ) );
		}
		if ( ! $staff ) {
			return new WP_Error( 'rdp_pos_staff_session_invalid', __( 'Sign in on this till to continue.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$session = json_decode( $staff->session_permissions_json, true );
		$current = RDP_POS_Staff_Store::effective_permissions( $staff );
		foreach ( $required as $permission ) {
			if ( true !== ( $session[ $permission ] ?? false ) || empty( $current[ $permission ] ) ) {
				return new WP_Error( 'rdp_pos_staff_forbidden', __( 'This staff account does not have permission for that action.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
			}
		}
		return $staff;
	}

	/** Validate a short-lived bearer access token and active device. */
	public function authorize_device( $request ) {
		$header = (string) $request->get_header( 'authorization' );
		// Some hosts strip Authorization while forwarding custom headers.
		if ( ! preg_match( '/^Bearer [a-f0-9]{64}$/i', $header ) ) {
			$device_token = (string) $request->get_header( 'x-rdp-pos-device-token' );
			if ( preg_match( '/^[a-f0-9]{64}$/i', $device_token ) ) $header = 'Bearer ' . $device_token;
		}
		if ( ! preg_match( '/^Bearer ([a-f0-9]{64})$/i', $header, $matches ) ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		$token_hash = $this->token_hash( strtolower( $matches[1] ) );
		if ( is_wp_error( $token_hash ) ) {
			return $token_hash;
		}
		$token = RDP_POS_Device_Store::get_token( $token_hash );
		if ( ! $token || 'access' !== $token->token_type || ! empty( $token->revoked_at ) || strtotime( $token->expires_at . ' UTC' ) <= time() ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		$device = RDP_POS_Device_Store::get_active_device( $token->device_uuid );
		if ( ! $device ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		$request->set_param( '_rdp_pos_authenticated_device', $device->device_uuid );
		global $wpdb;
		$changes = array( 'last_seen_at' => current_time( 'mysql', true ) );
		$version = (string) $request->get_header( 'x-rdp-pos-app-version' );
		if ( strlen( $version ) <= 40 && preg_match( '/^\d+\.\d+\.\d+(?:\+\d+)?$/D', $version ) && $version !== $device->app_version ) {
			$changes['app_version'] = $version;
		}
		$wpdb->update( RDP_POS_Device_Store::table( 'devices' ), $changes, array( 'device_uuid' => $device->device_uuid, 'status' => 'active' ), array_fill( 0, count( $changes ), '%s' ), array( '%s', '%s' ) );
		return true;
	}

	/** Revoke the currently authenticated device before its local store is cleared. */
	public function revoke_current_device( $request ) {
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		if ( '' === $device_uuid || ! RDP_POS_Device_Store::revoke_device( $device_uuid ) ) {
			return new WP_Error( 'rdp_pos_device_revoke_failed', __( 'This device could not be unpaired. Its local data was not cleared.', 'rdp-pos-connector' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'revoked' => true ) );
	}

	/** Return the authenticated device's non-secret registration details. */
	public function get_device_me( $request ) {
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$device = RDP_POS_Device_Store::get_active_device( $device_uuid );
		if ( ! $device ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		return rest_ensure_response( array(
			'device_id' => $device->device_uuid,
			'device_name' => $device->device_name,
			'platform' => $device->platform,
			'app_version' => $device->app_version,
			'status' => $device->status,
			'registered_at' => gmdate( 'c', strtotime( $device->created_at . ' UTC' ) ),
			'last_seen_at' => gmdate( 'c' ),
		) );
	}
}
