<?php
/**
 * Main plugin controller.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-device-store.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-pairing-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-admin.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-rest-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-catalog-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-customer-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-settings-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-coupon-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-price-override.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-transaction-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-staff-store.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-staff-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-inventory-controller.php';
require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-orders-controller.php';

/**
 * Boots the plugin's WordPress integrations.
 */
final class RDP_POS_Connector {
	/**
	 * Plugin instance.
	 *
	 * @var RDP_POS_Connector|null
	 */
	private static $instance = null;

	/**
	 * Get the plugin instance.
	 *
	 * @return RDP_POS_Connector
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		RDP_POS_Device_Store::maybe_upgrade();
		$rest_controller = new RDP_POS_REST_Controller();
		add_action( 'rest_api_init', array( $rest_controller, 'register_routes' ) );
		$catalog_controller = new RDP_POS_Catalog_Controller();
		add_action( 'rest_api_init', array( $catalog_controller, 'register_routes' ) );
		$customer_controller = new RDP_POS_Customer_Controller();
		add_action( 'rest_api_init', array( $customer_controller, 'register_routes' ) );
		$settings_controller = new RDP_POS_Settings_Controller();
		add_action( 'rest_api_init', array( $settings_controller, 'register_routes' ) );
		$coupon_controller = new RDP_POS_Coupon_Controller();
		add_action( 'rest_api_init', array( $coupon_controller, 'register_routes' ) );
		$transaction_controller = new RDP_POS_Transaction_Controller();
		add_action( 'rest_api_init', array( $transaction_controller, 'register_routes' ) );
		$pairing_controller = new RDP_POS_Pairing_Controller();
		add_action( 'rest_api_init', array( $pairing_controller, 'register_routes' ) );
		$staff_controller = new RDP_POS_Staff_Controller();
		add_action( 'rest_api_init', array( $staff_controller, 'register_routes' ) );
		$inventory_controller = new RDP_POS_Inventory_Controller();
		add_action( 'rest_api_init', array( $inventory_controller, 'register_routes' ) );
		$orders_controller = new RDP_POS_Orders_Controller();
		add_action( 'rest_api_init', array( $orders_controller, 'register_routes' ) );
		$admin = new RDP_POS_Admin();
		$admin->register_hooks();
	}
}
