<?php
/**
 * Registers the versioned POS REST API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POS REST API routes.
 */
final class RDP_POS_REST_Controller {
	/**
	 * Register routes for this API version.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/compatibility',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_compatibility' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Return public, non-sensitive API compatibility information.
	 *
	 * @return WP_REST_Response
	 */
	public function get_compatibility() {
		$capabilities = array( 'compatibility.handshake', 'device.pairing', 'device.pairing.short_code', 'device.token_refresh', 'device.refresh_idempotency', 'device.durable_refresh', 'device.authentication', 'staff.pin_authentication', 'staff.id_pin_login', 'staff.pin_setup', 'staff.login_options', 'staff.permissions', 'catalog.read', 'catalog.stock_snapshot', 'catalog.brands.read', 'device.unpair', 'catalog.stock_adjust', 'catalog.product_edit', 'customers.search', 'customers.create', 'customers.history', 'settings.read', 'settings.payment_methods', 'settings.startup_staff_login', 'documents.read', 'coupons.read', 'coupons.validate', 'transactions.create', 'transactions.read', 'orders.read', 'orders.actions', 'catalog.barcode_generation', 'discounts.rules' );
		if ( class_exists( 'RDP_POS_Integration' ) && is_callable( array( 'RDP_POS_Integration', 'get_rules_snapshot' ) ) ) $capabilities[] = 'discounts.advanced';
		return rest_ensure_response(
			array(
				'api'          => array(
					'major'   => 1,
					'minor'   => 38,
					'version' => RDP_POS_CONNECTOR_API_VERSION,
				),
				'connector'    => array(
					'version' => RDP_POS_CONNECTOR_VERSION,
				),
				'capabilities' => $capabilities,
			)
		);
	}
}
