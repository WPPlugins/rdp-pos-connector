<?php
/**
 * Staff ID, PIN and enrollment API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

	/** Staff ID and PIN login, enrollment and device-bound sessions. */
final class RDP_POS_Staff_Controller {
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/staff/login',
			array(
				'methods' => WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'login' ),
				'permission_callback' => array( $this, 'authorize_device' ),
				'args' => array(
					'staff_code' => array( 'required' => true, 'type' => 'string' ),
					'pin' => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);
		register_rest_route( 'rdp-pos/v1', '/staff/login-options', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'login_options' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/staff/approve-price', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'approve_price' ),
			'permission_callback' => array( $this, 'authorize_device' ),
		) );
		register_rest_route( 'rdp-pos/v1', '/staff/preferences', array(
			array(
				'methods' => WP_REST_Server::READABLE,
				'callback' => array( $this, 'get_preferences' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			),
			array(
				'methods' => WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'save_preferences' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			),
		) );
		register_rest_route( 'rdp-pos/v1', '/staff/setup-pin', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'setup_pin' ),
			'permission_callback' => array( $this, 'authorize_device' ),
			'args' => array(
				'staff_code' => array( 'required' => true, 'type' => 'string' ),
				'setup_code' => array( 'required' => true, 'type' => 'string' ),
				'pin' => array( 'required' => true, 'type' => 'string' ),
			),
		) );
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	public function login( $request ) {
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = $this->verify_credentials( $request, $device_uuid );
		if ( is_wp_error( $staff ) ) return $staff;
		$session_token = bin2hex( random_bytes( 32 ) );
		$permissions = RDP_POS_Staff_Store::effective_permissions( $staff );
		if ( ! RDP_POS_Staff_Store::create_session( $staff->staff_id, $device_uuid, $session_token, $permissions ) ) {
			return new WP_Error( 'rdp_pos_staff_session_failed', __( 'The staff session could not be created. Try again.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		return rest_ensure_response( array(
			'staff_id' => (int) $staff->staff_id,
			'name' => $staff->display_name,
			'role' => $staff->role,
			'permissions' => $permissions,
			'session_token' => $session_token,
		) );
	}

	/** Verify a PIN with the same lockout rules used for sign-in. */
	private function verify_credentials( $request, $device_uuid ) {
		$staff_code = trim( (string) $request->get_param( 'staff_code' ) );
		$pin = trim( (string) $request->get_param( 'pin' ) );
		$device = RDP_POS_Device_Store::get_active_device( $device_uuid );
		if ( ! $device ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		if ( ! empty( $device->pin_requires_reset ) ) {
			return new WP_Error( 'rdp_pos_pin_reset_required', __( 'Too many incorrect PIN attempts. An Admin must reset the PIN lockout in RDP POS → Devices.', 'rdp-pos-connector' ), array( 'status' => 423 ) );
		}
		if ( ! empty( $device->pin_locked_until ) && strtotime( $device->pin_locked_until . ' UTC' ) > time() ) {
			$wait = max( 1, strtotime( $device->pin_locked_until . ' UTC' ) - time() );
			return new WP_Error( 'rdp_pos_pin_locked', sprintf(
				/* translators: %d: seconds until the next attempt. */
				__( 'Too many incorrect PIN attempts. Try again in %d seconds.', 'rdp-pos-connector' ), $wait ), array( 'status' => 429 ) );
		}
		if ( ! preg_match( '/^[0-9]{4}$/', $staff_code ) || ! preg_match( '/^[0-9]{6}$/', $pin ) ) {
			return $this->pin_failure( $device_uuid );
		}
		$staff = RDP_POS_Staff_Store::find_active_by_login_code( $staff_code );
		if ( ! $staff || ! RDP_POS_Staff_Store::verify_pin( $staff, $pin ) ) {
			if ( $staff ) {
				RDP_POS_Staff_Store::record_failure( $staff->staff_id );
			}
			return $this->pin_failure( $device_uuid );
		}
		if ( ! empty( $staff->requires_pin_reset ) ) {
			return new WP_Error( 'rdp_pos_pin_reset_required', __( 'This staff PIN is locked. An Admin must set a new PIN in RDP POS → Staff.', 'rdp-pos-connector' ), array( 'status' => 423 ) );
		}
		if ( ! empty( $staff->locked_until ) && strtotime( $staff->locked_until . ' UTC' ) > time() ) {
			$wait = max( 1, strtotime( $staff->locked_until . ' UTC' ) - time() );
			return new WP_Error( 'rdp_pos_pin_locked', sprintf(
				/* translators: %d: seconds until the next attempt. */
				__( 'Too many incorrect PIN attempts. Try again in %d seconds.', 'rdp-pos-connector' ), $wait ), array( 'status' => 429 ) );
		}
		RDP_POS_Staff_Store::record_success( $staff->staff_id );
		RDP_POS_Device_Store::clear_pin_lockout( $device_uuid );
		return $staff;
	}

	/** Approve one price change without replacing the cashier's session. */
	public function approve_price( $request ) {
		$requester = $this->get_preferences_staff( $request );
		if ( is_wp_error( $requester ) ) return $requester;
		$permissions = RDP_POS_Staff_Store::session_permissions( $requester );
		if ( empty( $permissions['checkout.sell'] ) ) {
			return new WP_Error( 'rdp_pos_staff_forbidden', __( 'This staff account cannot complete sales.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$approver = $this->verify_credentials( $request, (string) $request->get_param( '_rdp_pos_authenticated_device' ) );
		if ( is_wp_error( $approver ) ) return $approver;
		$permissions = RDP_POS_Staff_Store::effective_permissions( $approver );
		if ( empty( $permissions['prices.adjust'] ) ) {
			return new WP_Error( 'rdp_pos_price_approval_forbidden', __( 'This staff account cannot approve price changes.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		}
		$override = RDP_POS_Price_Override::issue( $request->get_param( 'override' ), $requester, $approver, (string) $request->get_param( '_rdp_pos_authenticated_device' ) );
		return is_wp_error( $override ) ? $override : rest_ensure_response( array( 'override' => $override ) );
	}

	private function pin_failure( $device_uuid ) {
		$device = RDP_POS_Device_Store::record_pin_failure( $device_uuid );
		if ( $device && ! empty( $device->pin_requires_reset ) ) {
			return new WP_Error( 'rdp_pos_pin_reset_required', __( 'Too many incorrect PIN attempts. An Admin must reset the PIN lockout in RDP POS → Devices.', 'rdp-pos-connector' ), array( 'status' => 423 ) );
		}
		if ( $device && ! empty( $device->pin_locked_until ) && strtotime( $device->pin_locked_until . ' UTC' ) > time() ) {
			$wait = max( 1, strtotime( $device->pin_locked_until . ' UTC' ) - time() );
			return new WP_Error( 'rdp_pos_pin_locked', sprintf(
				/* translators: %d: seconds until the next attempt. */
				__( 'Too many incorrect PIN attempts. Try again in %d seconds.', 'rdp-pos-connector' ), $wait ), array( 'status' => 429 ) );
		}
		return new WP_Error( 'rdp_pos_invalid_credentials', __( 'Staff ID or PIN was not recognised.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
	}

	/** List active staff names for stores configured to use a selector. */
	public function login_options() {
		return rest_ensure_response( array( 'items' => RDP_POS_Staff_Store::get_login_options() ) );
	}

	/** Read preferences belonging to the authenticated staff account. */
	public function get_preferences( $request ) {
		$staff = $this->get_preferences_staff( $request );
		if ( is_wp_error( $staff ) ) return $staff;
		$all = get_option( 'rdp_pos_staff_preferences', array() );
		$all = is_array( $all ) ? $all : array();
		return rest_ensure_response( array( 'preferences' => isset( $all[ (string) $staff->staff_id ] ) && is_array( $all[ (string) $staff->staff_id ] ) ? $all[ (string) $staff->staff_id ] : array() ) );
	}

	/** Save a small, validated set of presentation preferences for this staff account. */
	public function save_preferences( $request ) {
		$staff = $this->get_preferences_staff( $request );
		if ( is_wp_error( $staff ) ) return $staff;
		$body = $request->get_json_params();
		$input = isset( $body['preferences'] ) && is_array( $body['preferences'] ) ? $body['preferences'] : array();
		$preferences = array(
			'catalog_image_size' => isset( $input['catalog_image_size'] ) && 'compact' === $input['catalog_image_size'] ? 'compact' : 'large',
			'catalog_category_first' => ! empty( $input['catalog_category_first'] ),
			'catalog_compact_basket' => ! empty( $input['catalog_compact_basket'] ),
			'catalog_sort_order' => isset( $input['catalog_sort_order'] ) && in_array( $input['catalog_sort_order'], array( 'name_asc', 'name_desc', 'price_asc', 'price_desc' ), true ) ? $input['catalog_sort_order'] : 'name_asc',
			'favorite_product_ids' => array_values( array_unique( array_filter( array_map( 'absint', isset( $input['favorite_product_ids'] ) && is_array( $input['favorite_product_ids'] ) ? array_slice( $input['favorite_product_ids'], 0, 1000 ) : array() ) ) ) ),
			'visible_categories' => array_values( array_unique( array_filter( array_map( 'absint', isset( $input['visible_categories'] ) && is_array( $input['visible_categories'] ) ? array_slice( $input['visible_categories'], 0, 1000 ) : array() ), static function ( $id ) { return 0 === $id || $id > 0; } ) ) ),
			'visible_brands' => array_values( array_unique( array_filter( array_map( 'sanitize_text_field', isset( $input['visible_brands'] ) && is_array( $input['visible_brands'] ) ? array_slice( $input['visible_brands'], 0, 1000 ) : array() ), static function ( $key ) { return (bool) preg_match( '/^[a-z0-9_-]+:[0-9]+$/', $key ); } ) ) ),
		);
		$all = get_option( 'rdp_pos_staff_preferences', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $staff->staff_id ] = $preferences;
		update_option( 'rdp_pos_staff_preferences', $all, false );
		return rest_ensure_response( array( 'saved' => true, 'preferences' => $preferences ) );
	}

	/** Resolve the current staff session without granting access to another account. */
	private function get_preferences_staff( $request ) {
		$staff_id = absint( $request->get_param( 'staff_id' ) );
		if ( ! $staff_id ) $staff_id = absint( $request->get_header( 'x-rdp-pos-staff-id' ) );
		$token = (string) $request->get_param( 'staff_session_token' );
		if ( '' === $token ) $token = (string) $request->get_header( 'x-rdp-pos-staff-session' );
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$staff = RDP_POS_Staff_Store::get_session_staff( $token, $device_uuid, $staff_id );
		if ( ! $staff ) return new WP_Error( 'rdp_pos_staff_session_invalid', __( 'Sign in to sync staff preferences.', 'rdp-pos-connector' ), array( 'status' => 403 ) );
		return $staff;
	}

	/** Complete first-time or reset PIN enrollment using the one-time setup code. */
	public function setup_pin( $request ) {
		$device_uuid = (string) $request->get_param( '_rdp_pos_authenticated_device' );
		$device = RDP_POS_Device_Store::get_active_device( $device_uuid );
		if ( ! $device ) {
			return new WP_Error( 'rdp_pos_unauthorized', __( 'A valid device access token is required.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		if ( ! empty( $device->pin_requires_reset ) ) {
			return new WP_Error( 'rdp_pos_pin_reset_required', __( 'Too many incorrect setup attempts. An Admin must reset the device lockout in RDP POS → Devices.', 'rdp-pos-connector' ), array( 'status' => 423 ) );
		}
		if ( ! empty( $device->pin_locked_until ) && strtotime( $device->pin_locked_until . ' UTC' ) > time() ) {
			$wait = max( 1, strtotime( $device->pin_locked_until . ' UTC' ) - time() );
			return new WP_Error( 'rdp_pos_pin_locked', sprintf(
				/* translators: %d: seconds until the next attempt. */
				__( 'Too many incorrect setup attempts. Try again in %d seconds.', 'rdp-pos-connector' ), $wait ), array( 'status' => 429 ) );
		}
		$staff_code = trim( (string) $request->get_param( 'staff_code' ) );
		$setup_code = strtoupper( trim( (string) $request->get_param( 'setup_code' ) ) );
		$pin = trim( (string) $request->get_param( 'pin' ) );
		if ( ! preg_match( '/^[0-9]{4}$/', $staff_code ) || ! preg_match( '/^[A-Z0-9]{8,24}$/', $setup_code ) || ! preg_match( '/^[0-9]{6}$/', $pin ) ) {
			$this->pin_failure( $device_uuid );
			return new WP_Error( 'rdp_pos_invalid_setup', __( 'Staff ID or setup details were not recognised.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		if ( ! RDP_POS_Staff_Store::set_pin_with_setup_code( $staff_code, $setup_code, $pin ) ) {
			$this->pin_failure( $device_uuid );
			return new WP_Error( 'rdp_pos_invalid_setup', __( 'Staff ID or setup details were not recognised.', 'rdp-pos-connector' ), array( 'status' => 401 ) );
		}
		return rest_ensure_response( array( 'configured' => true ) );
	}
}
