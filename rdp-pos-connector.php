<?php
/**
 * Plugin Name: RDP POS Connector
 * Description: Integration layer between WooCommerce and the RDP POS application.
 * Author: Raw Dog Plugins
 * Author URI: https://rawdogplugins.com/
 * Version: 0.29.21
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rdp-pos-connector
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RDP_POS_CONNECTOR_VERSION', '0.29.21' );
define( 'RDP_POS_CONNECTOR_FILE', __FILE__ );
define( 'RDP_POS_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'RDP_POS_CONNECTOR_API_VERSION', '1.38.0' );

require_once RDP_POS_CONNECTOR_DIR . 'includes/class-rdp-pos-connector.php';

register_activation_hook( RDP_POS_CONNECTOR_FILE, array( 'RDP_POS_Device_Store', 'install' ) );

// Retire the old Overview schedule on upgrades.
add_action( 'admin_init', static function () {
	if ( wp_next_scheduled( 'rdp_pos_release_check' ) ) wp_clear_scheduled_hook( 'rdp_pos_release_check' );
} );

add_action(
	'plugins_loaded',
	static function () {
		RDP_POS_Connector::instance()->register_hooks();
	}
);
