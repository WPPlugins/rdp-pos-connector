<?php
/**
 * Admin device registration and revocation screen.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Admin screen for POS devices. */
final class RDP_POS_Admin {
	/** Register the RDP POS menu and device screen. */
	public function register_menu() {
		add_menu_page( __( 'RDP POS', 'rdp-pos-connector' ), __( 'RDP POS', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos', array( $this, 'render_dashboard' ), 'dashicons-store', 56 );
		add_submenu_page( 'rdp-pos', __( 'Overview', 'rdp-pos-connector' ), __( 'Overview', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos', array( $this, 'render_dashboard' ) );
		add_submenu_page( 'rdp-pos', __( 'Devices', 'rdp-pos-connector' ), __( 'Devices', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos-devices', array( $this, 'render_page' ) );
		add_submenu_page( 'rdp-pos', __( 'Staff', 'rdp-pos-connector' ), __( 'Staff', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos-staff', array( $this, 'render_staff' ) );
		add_submenu_page( 'rdp-pos', __( 'Stock adjustments', 'rdp-pos-connector' ), __( 'Stock adjustments', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos-stock-audit', array( $this, 'render_stock_audit' ) );
		add_submenu_page( 'rdp-pos', __( 'Settings', 'rdp-pos-connector' ), __( 'Settings', 'rdp-pos-connector' ), 'manage_options', 'rdp-pos-settings', array( $this, 'render_settings' ) );
	}

	/** Show a read-only audit of stock changes made from paired tills. */
	public function render_stock_audit() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$table = RDP_POS_Device_Store::table( 'stock_audit' );
		$devices_table = RDP_POS_Device_Store::table( 'devices' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT audit.*, devices.device_name AS current_device_name FROM %i AS audit LEFT JOIN %i AS devices ON devices.device_uuid = audit.device_uuid ORDER BY audit.adjustment_id DESC LIMIT 200", $table, $devices_table ) );
		?>
		<div class="wrap rdp-pos-audit-page">
			<div class="rdp-pos-screen-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'INVENTORY HISTORY', 'rdp-pos-connector' ); ?></p><h1><?php esc_html_e( 'Stock adjustment audit', 'rdp-pos-connector' ); ?></h1><p><?php esc_html_e( 'A record of stock changes made from paired POS devices.', 'rdp-pos-connector' ); ?></p></div><span class="rdp-pos-heading-count"><?php echo esc_html( sprintf(
				/* translators: %d: number of recent stock adjustments. */
				_n( 'Latest %d record', 'Latest %d records', count( $rows ), 'rdp-pos-connector' ), count( $rows ) ) ); ?></span></div>
			<div class="rdp-pos-audit-card"><div class="rdp-pos-table-scroll"><table class="widefat striped"><thead><tr>
				<th><?php esc_html_e( 'Date (UTC)', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Product', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Before', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Change', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'After', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Reason', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Staff', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Device', 'rdp-pos-connector' ); ?></th>
			</tr></thead><tbody>
			<?php if ( empty( $rows ) ) : ?><tr><td colspan="8"><?php esc_html_e( 'No POS stock adjustments have been recorded.', 'rdp-pos-connector' ); ?></td></tr><?php else : foreach ( $rows as $row ) : $product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $row->product_id ) : false; ?>
				<tr><td><?php echo esc_html( $row->created_at ); ?></td><td><?php echo esc_html( $product ? $product->get_name() : sprintf(
					/* translators: %d: product ID. */
					__( 'Deleted product #%d', 'rdp-pos-connector' ), (int) $row->product_id ) ); ?></td><td><?php echo esc_html( (string) $row->old_quantity ); ?></td><td><?php echo esc_html( sprintf( '%+d', (int) $row->adjustment ) ); ?></td><td><?php echo esc_html( (string) $row->new_quantity ); ?></td><td><?php echo esc_html( $row->reason ); ?></td><td><?php echo esc_html( $row->staff_name ); ?></td><td><strong><?php echo esc_html( ! empty( $row->device_name ) ? $row->device_name : ( ! empty( $row->current_device_name ) ? $row->current_device_name : __( 'Unknown or removed device', 'rdp-pos-connector' ) ) ); ?></strong><details><summary><?php esc_html_e( 'Device ID', 'rdp-pos-connector' ); ?></summary><code><?php echo esc_html( $row->device_uuid ); ?></code></details></td></tr>
			<?php endforeach; endif; ?>
			</tbody></table></div></div>
		</div>
		<?php
	}

	/** Find active installed plugins whose display name contains a phrase. */
	private function active_plugin_matches( $needle ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$matches = array();
		foreach ( (array) get_plugins() as $file => $plugin ) {
			$name = isset( $plugin['Name'] ) ? $plugin['Name'] : '';
			if ( false === stripos( $name, $needle ) ) continue;
			$active = is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) );
			if ( $active ) $matches[] = sanitize_text_field( $name );
		}
		return $matches;
	}

	/** Fetch only a version label, and only following an administrator's explicit request. */
	public function check_app_version() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot check POS versions.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_check_version' );
		$response = wp_safe_remote_get( 'https://rawdogplugins.com/plugin-updates/rdp-pos-connector.json', array(
			'timeout'             => 6,
			'redirection'         => 0,
			'limit_response_size' => 32768,
			'user-agent'          => 'RDP POS Connector',
		) );
		$data = 200 === wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		$version = $data['app']['version'] ?? '';
		$valid = is_string( $version ) && preg_match( '/^[0-9]+[.][0-9]+[.][0-9]+(?:[+][0-9]+)?$/D', $version ) && strlen( $version ) <= 40;
		update_option( 'rdp_pos_app_check', array( 'version' => $valid ? $version : '', 'time' => time() ), false );
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos' ) );
		exit;
	}

	/** Read WordPress's cached directory information without triggering an update. */
	private function latest_connector_version() {
		$updates = get_site_transient( 'update_plugins' );
		$file = plugin_basename( RDP_POS_CONNECTOR_FILE );
		$entry = $updates->response[ $file ] ?? $updates->no_update[ $file ] ?? null;
		if ( ! empty( $entry->new_version ) && 'rdp-pos-connector' === ( $entry->slug ?? '' ) && 'w.org/plugins/rdp-pos-connector' === ( $entry->id ?? '' ) ) {
			return $entry->new_version;
		}
		return __( 'Unavailable from WordPress.org', 'rdp-pos-connector' );
	}

	/** Render the Connector overview with live store, device and integration status. */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		$devices = (array) RDP_POS_Device_Store::get_devices();
		$staff = (array) RDP_POS_Staff_Store::get_staff();
		$staff_count = 0;
		$admin_count = 0;
		foreach ( $staff as $member ) {
			if ( 1 !== (int) $member->active ) continue;
			if ( 'admin' === $member->role ) $admin_count++;
			else $staff_count++;
		}
		$versions = array();
		foreach ( $devices as $device ) {
			$version = '' !== trim( (string) $device->app_version ) ? trim( (string) $device->app_version ) : __( 'Unknown', 'rdp-pos-connector' );
			$versions[ $version ] = isset( $versions[ $version ] ) ? $versions[ $version ] + 1 : 1;
		}
		$discounts = RDP_POS_Settings_Controller::get_advanced_discount_rules();
		$role_pricing = RDP_POS_Settings_Controller::get_role_control_pricing();
		$role_names = $this->active_plugin_matches( 'RDP Role Control' );
		$role_is_pro = false;
		$role_is_lite = false;
		foreach ( $role_names as $name ) {
			if ( false !== stripos( $name, 'Pro' ) ) $role_is_pro = true;
			if ( false !== stripos( $name, 'Lite' ) ) $role_is_lite = true;
		}
		$discount_ready = ! empty( $discounts['available'] );
		$role_ready = ! empty( $role_pricing['available'] );
		$current_version = defined( 'RDP_POS_CONNECTOR_VERSION' ) ? RDP_POS_CONNECTOR_VERSION : '—';
		?>
		<div class="wrap rdp-pos-dashboard">
			<div class="rdp-pos-page-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'STORE MANAGEMENT', 'rdp-pos-connector' ); ?></p><h1><?php esc_html_e( 'RDP POS Overview', 'rdp-pos-connector' ); ?></h1><p><?php esc_html_e( 'A live summary of your tills, staff and POS integrations.', 'rdp-pos-connector' ); ?></p></div><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=rdp-pos-devices' ) ); ?>"><?php esc_html_e( 'Manage devices', 'rdp-pos-connector' ); ?></a></div>
			<div class="rdp-pos-metric-grid">
				<a class="rdp-pos-metric-card" href="<?php echo esc_url( admin_url( 'admin.php?page=rdp-pos-staff' ) ); ?>"><span class="rdp-pos-metric-icon dashicons dashicons-groups"></span><span class="rdp-pos-metric-label"><?php esc_html_e( 'Staff', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( number_format_i18n( $staff_count ) ); ?></strong><span class="rdp-pos-metric-note"><?php esc_html_e( 'Active staff and managers', 'rdp-pos-connector' ); ?></span></a>
				<a class="rdp-pos-metric-card" href="<?php echo esc_url( admin_url( 'admin.php?page=rdp-pos-staff' ) ); ?>"><span class="rdp-pos-metric-icon dashicons dashicons-shield"></span><span class="rdp-pos-metric-label"><?php esc_html_e( 'Admins', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( number_format_i18n( $admin_count ) ); ?></strong><span class="rdp-pos-metric-note"><?php esc_html_e( 'Active POS administrators', 'rdp-pos-connector' ); ?></span></a>
				<a class="rdp-pos-metric-card" href="<?php echo esc_url( admin_url( 'admin.php?page=rdp-pos-devices' ) ); ?>"><span class="rdp-pos-metric-icon dashicons dashicons-tablet"></span><span class="rdp-pos-metric-label"><?php esc_html_e( 'Tills', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( number_format_i18n( count( $devices ) ) ); ?></strong><span class="rdp-pos-metric-note"><?php esc_html_e( 'Active paired devices', 'rdp-pos-connector' ); ?></span></a>
			</div>
			<div class="rdp-pos-dashboard-grid">
				<section class="rdp-pos-admin-card">
					<div class="rdp-pos-card-heading"><h2><?php esc_html_e( 'Versions', 'rdp-pos-connector' ); ?></h2></div>
					<div class="rdp-pos-version-list"><div><span><?php esc_html_e( 'Installed Connector', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( $current_version ); ?></strong></div>
						<div><span><?php esc_html_e( 'Latest on WordPress.org', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( $this->latest_connector_version() ); ?></strong></div>
						<?php $check = get_option( 'rdp_pos_app_check', array() ); ?>
						<div><span><?php esc_html_e( 'Latest RDP POS app', 'rdp-pos-connector' ); ?></span><strong><?php echo esc_html( empty( $check ) ? __( 'Not checked', 'rdp-pos-connector' ) : ( $check['version'] ?: __( 'Unavailable', 'rdp-pos-connector' ) ) ); ?></strong></div>
					</div>
					<?php if ( ! empty( $check['time'] ) ) : ?>
						<p><?php esc_html_e( 'App version checked', 'rdp-pos-connector' ); ?> <?php echo esc_html( wp_date( 'Y-m-d H:i T', $check['time'] ) ); ?></p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="rdp_pos_check_version">
						<?php wp_nonce_field( 'rdp_pos_check_version' ); ?>
						<p class="description"><?php esc_html_e( 'Checking contacts rawdogplugins.com once and shares your server IP. No shop or till data is sent.', 'rdp-pos-connector' ); ?></p>
						<?php submit_button( __( 'Check POS app version', 'rdp-pos-connector' ), 'secondary', 'submit', false ); ?>
					</form>
					<?php if ( $versions ) : ?><div class="rdp-pos-device-version-chips"><?php foreach ( $versions as $version => $count ) : ?><span><?php echo esc_html( sprintf(
						/* translators: 1: app version, 2: number of tills. */
						_n( '%1$s · %2$d till', '%1$s · %2$d tills', $count, 'rdp-pos-connector' ), $version, $count ) ); ?></span><?php endforeach; ?></div><?php endif; ?>
					<p class="description"><?php esc_html_e( 'Till versions refresh when devices running POS 1.1.18 or later connect.', 'rdp-pos-connector' ); ?></p>
				</section>
				<section class="rdp-pos-admin-card"><div class="rdp-pos-card-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'CONNECTED SERVICES', 'rdp-pos-connector' ); ?></p><h2><?php esc_html_e( 'Integrations', 'rdp-pos-connector' ); ?></h2></div></div>
					<div class="rdp-pos-integration-row"><span class="rdp-pos-integration-mark <?php echo $discount_ready ? 'is-connected' : 'is-off'; ?>"><?php echo $discount_ready ? '✓' : '–'; ?></span><div><strong><?php esc_html_e( 'RDP Advanced Discounts', 'rdp-pos-connector' ); ?></strong><p><?php echo $discount_ready ? esc_html( sprintf(
						/* translators: %d: number of discount rules. */
						_n( '%d discount rule available to POS devices.', '%d discount rules available to POS devices.', count( isset( $discounts['rules'] ) && is_array( $discounts['rules'] ) ? $discounts['rules'] : array() ), 'rdp-pos-connector' ), count( isset( $discounts['rules'] ) && is_array( $discounts['rules'] ) ? $discounts['rules'] : array() ) ) ) : esc_html( isset( $discounts['message'] ) ? $discounts['message'] : __( 'Not connected.', 'rdp-pos-connector' ) ); ?></p></div><span class="rdp-pos-status-pill <?php echo $discount_ready ? 'is-good' : 'is-warning'; ?>"><?php echo $discount_ready ? esc_html__( 'Connected', 'rdp-pos-connector' ) : esc_html__( 'Unavailable', 'rdp-pos-connector' ); ?></span></div>
					<div class="rdp-pos-integration-row"><span class="rdp-pos-integration-mark <?php echo $role_ready ? 'is-connected' : 'is-off'; ?>"><?php echo $role_ready ? '✓' : '–'; ?></span><div><strong><?php esc_html_e( 'RDP Role Control', 'rdp-pos-connector' ); ?></strong><p><?php echo $role_ready ? esc_html__( 'Customer group and role pricing data is available to the POS.', 'rdp-pos-connector' ) : esc_html__( 'Role pricing integration is not available.', 'rdp-pos-connector' ); ?></p></div><span class="rdp-pos-status-pill <?php echo $role_ready ? 'is-good' : 'is-warning'; ?>"><?php echo $role_ready ? esc_html__( 'Connected', 'rdp-pos-connector' ) : esc_html__( 'Unavailable', 'rdp-pos-connector' ); ?></span></div>
					<?php if ( $role_is_lite && ! $role_is_pro ) : ?><div class="rdp-pos-pro-promo"><strong><?php esc_html_e( 'More role-based pricing with Role Control Pro', 'rdp-pos-connector' ); ?></strong><p><?php esc_html_e( 'Explore expanded access-group pricing controls, including fixed prices for selected products.', 'rdp-pos-connector' ); ?></p></div><?php endif; ?>
				</section>
			</div>
			<section class="rdp-pos-admin-card"><div class="rdp-pos-card-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'HARDWARE', 'rdp-pos-connector' ); ?></p><h2><?php esc_html_e( 'Paired tills', 'rdp-pos-connector' ); ?></h2><p class="description"><?php esc_html_e( 'Recent connection and app version details reported by each active till.', 'rdp-pos-connector' ); ?></p></div><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rdp-pos-devices' ) ); ?>"><?php esc_html_e( 'View all devices', 'rdp-pos-connector' ); ?></a></div>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Device', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Platform', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'App version', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Last connection (UTC)', 'rdp-pos-connector' ); ?></th></tr></thead><tbody><?php if ( empty( $devices ) ) : ?><tr><td colspan="4"><?php esc_html_e( 'No active tills are paired.', 'rdp-pos-connector' ); ?></td></tr><?php else : foreach ( array_slice( $devices, 0, 5 ) as $device ) : ?><tr><td><strong><?php echo esc_html( $device->device_name ); ?></strong></td><td><?php echo esc_html( ucfirst( $device->platform ) ); ?></td><td><?php echo esc_html( $device->app_version ); ?></td><td><?php echo esc_html( $device->last_seen_at ? $device->last_seen_at : '—' ); ?></td></tr><?php endforeach; endif; ?></tbody></table>
			</section>
		</div>
		<?php
	}

	/** Register handlers early enough for admin-post.php requests. */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'admin_post_rdp_pos_check_version', array( $this, 'check_app_version' ) );
		$legacy_active = function_exists( 'rdpauskg_get_default_options' ) || in_array( 'rdp-auto-sku-generator/rdp-auto-sku-generator.php', (array) get_option( 'active_plugins', array() ), true );
		if ( ! $legacy_active ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_product_code_suggestion' ), 20 );
			add_action( 'woocommerce_admin_process_product_object', array( $this, 'generate_product_barcode' ), 20 );
			add_action( 'woocommerce_product_options_sku', array( $this, 'render_product_barcode_field' ), 10 );
			add_action( 'woocommerce_product_options_sku', array( $this, 'render_sku_code_suggestion' ), 9 );
			add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_barcode_field' ), 10, 3 );
			add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_barcode_field' ), 20, 2 );
		}
		add_action( 'admin_notices', array( $this, 'render_barcode_notice' ) );
		add_action( 'admin_post_rdp_pos_create_pairing', array( $this, 'create_pairing' ) );
		add_action( 'admin_post_rdp_pos_repair_device', array( $this, 'repair_device' ) );
		add_action( 'admin_post_rdp_pos_revoke_device', array( $this, 'revoke_device' ) );
		add_action( 'admin_post_rdp_pos_delete_device', array( $this, 'delete_device' ) );
		add_action( 'admin_post_rdp_pos_reset_pin_lockout', array( $this, 'reset_pin_lockout' ) );
		add_action( 'admin_post_rdp_pos_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_rdp_pos_save_staff', array( $this, 'save_staff' ) );
		add_action( 'admin_post_rdp_pos_save_staff_id_mode', array( $this, 'save_staff_id_mode' ) );
		add_action( 'wp_ajax_rdp_pos_search_customers', array( $this, 'search_customers_ajax' ) );
		if ( ! $legacy_active ) {
			add_action( 'woocommerce_new_product', array( $this, 'generate_saved_product_barcode' ), 20, 2 );
		}
	}

	/** Enqueue the live SKU or barcode preview using WooCommerce's product-editor script lifecycle. */
	public function enqueue_product_code_suggestion( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		global $post;
		$product = $post && ! empty( $post->ID ) ? wc_get_product( $post->ID ) : false;
		$target = 'meta' === get_option( 'rdp_pos_barcode_generation_target', 'sku' ) ? 'meta' : 'sku';
		wp_localize_script( 'jquery', 'rdpPosCodeSuggestionData', array(
			'target' => $target,
			'fieldId' => 'meta' === $target ? 'rdp_pos_barcode' : '_sku',
			'prefixMode' => (string) get_option( 'rdp_pos_barcode_prefix_mode', 'category_id' ),
			'prefixes' => (object) (array) get_option( 'rdp_pos_barcode_prefixes', array() ),
			'codeLength' => min( 20, max( 8, absint( get_option( 'rdp_pos_barcode_length', 13 ) ) ) ),
			'productId' => $product && $product->get_id() ? absint( $product->get_id() ) : 1,
			'serverSuggestion' => $product && $product->get_id() ? $this->generated_code( $product ) : '',
		) );
		$script = <<<'JS'
jQuery(function($) {
	var config = window.rdpPosCodeSuggestionData;
	if (!config) return;
	var $field = $('#' + config.fieldId);
	var $helper = $('#rdp-pos-' + (config.target === 'meta' ? 'meta' : 'sku') + '-code-suggestion');
	var $link = $helper.find('a').first();
	if (!$field.length || !$helper.length || !$link.length) return;
	var prefixes = config.prefixes || {};
	function selectedCategoryIds() {
		var ids = [];
		$('#product_catchecklist input[type=checkbox]:checked, .categorychecklist input[type=checkbox]:checked, #taxonomy-product_cat input[type=checkbox]:checked').each(function() {
			var value = String($(this).val());
			if (ids.indexOf(value) === -1) ids.push(value);
		});
		return ids;
	}
	function updateSuggestion() {
		if (String($field.val() || '').trim() !== '') { $helper.hide(); return; }
		var categories = selectedCategoryIds();
		var prefix = null;
		if (config.prefixMode === 'user_defined') {
			for (var i = 0; i < categories.length; i++) {
				if (prefixes[categories[i]]) { prefix = String(prefixes[categories[i]]); break; }
			}
		} else if (categories.length) {
			var categoryIds = categories.map(function(id) { return parseInt(id, 10) || 0; });
			prefix = String(Math.min.apply(null, categoryIds)).padStart(3, '0');
		}
		if (prefix === null && config.serverSuggestion) {
			$link.text(config.serverSuggestion);
		} else {
			var selectedPrefix = prefix || '000';
			var idLength = Math.max(4, parseInt(config.codeLength, 10) - selectedPrefix.length - 1);
			$link.text(selectedPrefix + String(parseInt(config.productId, 10) || 1).padStart(idLength, '0') + '0');
		}
		$helper.show();
	}
	$link.on('click.rdpPosCodeSuggestion', function(event) {
		e.preventDefault();
		$field.val(String($link.text()).trim()).trigger('input').trigger('change');
		$helper.hide();
	});
	$field.on('input.rdpPosCodeSuggestion change.rdpPosCodeSuggestion', updateSuggestion);
	$(document).on('change.rdpPosCodeSuggestion', '#product_catchecklist input, .categorychecklist input, #taxonomy-product_cat input', updateSuggestion);
	updateSuggestion();
	function observeCategoryPanel() {
		var panel = document.querySelector('#product_catchecklist, .categorychecklist, #taxonomy-product_cat');
		if (!panel || !window.MutationObserver) return false;
		new MutationObserver(updateSuggestion).observe(panel, {childList: true, subtree: true});
		return true;
	}
	if (!observeCategoryPanel() && window.MutationObserver && document.body) {
		var panelObserver = new MutationObserver(function() {
			if (observeCategoryPanel()) { panelObserver.disconnect(); updateSuggestion(); }
		});
		panelObserver.observe(document.body, {childList: true, subtree: true});
	}
	$(document).on('click.rdpPosCodeSuggestion', '.split-button, .toggle-postbox, .handlediv', function() {
		window.setTimeout(updateSuggestion, 150);
	});
});
JS;
		wp_add_inline_script( 'jquery', $script, 'after' );
	}

	/** Add a consistent, compact visual treatment to the Connector admin screens. */
	public function enqueue_admin_styles( $hook ) {
		if ( ! preg_match( '/_page_rdp-pos(?:-|$)/', $hook ) ) {
			return;
		}
		if ( preg_match( '/_page_rdp-pos-settings$/', $hook ) ) {
			wp_enqueue_script( 'rdp-pos-settings', plugins_url( 'assets/settings.js', RDP_POS_CONNECTOR_FILE ), array(), RDP_POS_CONNECTOR_VERSION, true );
			wp_localize_script( 'rdp-pos-settings', 'rdpPosSettings', array(
				'nonce' => wp_create_nonce( 'rdp_pos_customer_search' ),
				'url'   => admin_url( 'admin-ajax.php' ),
			) );
		}
		$css = 'body.toplevel_page_rdp-pos .wrap,body.rdp-pos_page_rdp-pos-devices .wrap,body.rdp-pos_page_rdp-pos-staff .wrap,body.rdp-pos_page_rdp-pos-stock-audit .wrap,body.rdp-pos_page_rdp-pos-settings .wrap{max-width:1440px}body.toplevel_page_rdp-pos .wrap h1,body.rdp-pos_page_rdp-pos-devices .wrap h1,body.rdp-pos_page_rdp-pos-staff .wrap h1,body.rdp-pos_page_rdp-pos-stock-audit .wrap h1,body.rdp-pos_page_rdp-pos-settings .wrap h1{font-size:28px;font-weight:600;margin:24px 0 12px}body.toplevel_page_rdp-pos .wrap>p,body.rdp-pos_page_rdp-pos-devices .wrap>p,body.rdp-pos_page_rdp-pos-staff .wrap>p,body.rdp-pos_page_rdp-pos-stock-audit .wrap>p,body.rdp-pos_page_rdp-pos-settings .wrap>p{font-size:14px;color:#50575e;max-width:1000px}body.toplevel_page_rdp-pos .widefat,body.rdp-pos_page_rdp-pos-devices .widefat,body.rdp-pos_page_rdp-pos-staff .widefat,body.rdp-pos_page_rdp-pos-stock-audit .widefat{border:1px solid #dcdcde;border-radius:9px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.035)}body.toplevel_page_rdp-pos .button-primary,body.rdp-pos_page_rdp-pos-devices .button-primary,body.rdp-pos_page_rdp-pos-staff .button-primary,body.rdp-pos_page_rdp-pos-settings .button-primary{background:#007c78;border-color:#007c78}.rdp-pos-settings-card,.rdp-pos-admin-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px 24px;margin:16px 0;box-shadow:0 2px 8px rgba(0,0,0,.035)}.rdp-pos-settings-card h2{margin:0 0 8px;font-size:20px}.rdp-pos-settings-card .form-table{margin-top:8px}.rdp-pos-settings-card .form-table th{width:250px}.rdp-pos-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:20px 0 0;border-bottom:1px solid #c3c4c7}.rdp-pos-tabs button{border:1px solid #c3c4c7;border-bottom:0;border-radius:7px 7px 0 0;background:#f6f7f7;padding:11px 18px;font-weight:600;cursor:pointer}.rdp-pos-tabs button[aria-selected=true]{background:#fff;color:#007c78;border-color:#007c78;box-shadow:inset 0 3px #007c78}.rdp-pos-tab-panel{background:#fff;border:1px solid #dcdcde;border-top:0;border-radius:0 0 10px 10px;padding:22px 26px;margin:0 0 20px}.rdp-pos-tab-panel[hidden]{display:none}.rdp-pos-tab-panel .submit{padding-top:16px;border-top:1px solid #eee}.rdp-pos-tab-panel .button-primary{min-height:36px;padding:4px 18px}.rdp-pos-admin-card .widefat{border-radius:7px;overflow:hidden}body.rdp-pos_page_rdp-pos-settings .notice{margin:16px 0}';
		$css .= '.rdp-pos-dashboard .rdp-pos-page-heading{display:flex;align-items:flex-end;justify-content:space-between;gap:24px;margin:26px 0 22px}.rdp-pos-page-heading h1{margin:0!important;font-size:30px!important}.rdp-pos-page-heading p:last-child{margin:8px 0 0!important}.rdp-pos-eyebrow{margin:0 0 5px;color:#66716f;font-size:11px;font-weight:700;letter-spacing:.12em}.rdp-pos-metric-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:18px 0}.rdp-pos-metric-card{position:relative;display:grid;grid-template-columns:42px 1fr;align-items:center;gap:2px 14px;min-height:106px;padding:18px 22px;background:#fff;border:1px solid #d8e0de;border-radius:12px;box-shadow:0 3px 12px rgba(26,48,43,.05);text-decoration:none;color:#1d2327}.rdp-pos-metric-card:hover{border-color:#007c78;color:#1d2327;box-shadow:0 5px 18px rgba(26,48,43,.1)}.rdp-pos-metric-icon{grid-row:1/4;width:42px;height:42px;border-radius:12px;background:#e8f4f2;color:#007c78;display:flex;align-items:center;justify-content:center;font-size:22px}.rdp-pos-metric-label{font-size:13px;color:#646e6c}.rdp-pos-metric-card strong{font-size:28px;line-height:1.1}.rdp-pos-metric-note{font-size:12px;color:#707a78}.rdp-pos-dashboard-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px}.rdp-pos-dashboard .rdp-pos-admin-card{padding:22px 24px;margin:16px 0}.rdp-pos-card-heading{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:16px}.rdp-pos-card-heading h2{margin:0;font-size:20px}.rdp-pos-card-heading .description{margin:6px 0 0}.rdp-pos-status-pill{display:inline-flex;align-items:center;border-radius:999px;padding:5px 10px;font-size:11px;font-weight:600;white-space:nowrap}.rdp-pos-status-pill.is-good{color:#00695f;background:#e3f4f0}.rdp-pos-status-pill.is-warning{color:#8a5a00;background:#fff2d8}.rdp-pos-status-pill.is-neutral{color:#52615e;background:#edf2f1}.rdp-pos-version-list{border-top:1px solid #e7eceb}.rdp-pos-version-list>div{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px 0;border-bottom:1px solid #e7eceb}.rdp-pos-version-list span{color:#5d6865}.rdp-pos-version-list strong{font-size:15px}.rdp-pos-device-version-chips{display:flex;flex-wrap:wrap;gap:7px;margin:12px 0}.rdp-pos-device-version-chips span{padding:5px 9px;border-radius:6px;background:#f2f6f5;font-size:12px}.rdp-pos-integration-row{display:grid;grid-template-columns:30px minmax(0,1fr) auto;align-items:center;gap:12px;padding:14px 0;border-top:1px solid #e7eceb}.rdp-pos-integration-row:first-of-type{border-top:0}.rdp-pos-integration-row p{margin:4px 0 0;color:#687270;font-size:12px}.rdp-pos-integration-mark{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700}.rdp-pos-integration-mark.is-connected{background:#e3f4f0;color:#007c78}.rdp-pos-integration-mark.is-off{background:#f0f1f1;color:#717a78}.rdp-pos-pro-promo{margin-top:10px;padding:14px 16px;border-radius:9px;background:#f0f7f6;border-left:3px solid #38a69a}.rdp-pos-pro-promo p{margin:5px 0 0;color:#52615e;font-size:12px}.rdp-pos-dashboard .widefat{border:0;border-collapse:collapse}.rdp-pos-dashboard .widefat thead th{background:#f5f8f7;color:#586360;font-size:12px}.rdp-pos-dashboard .widefat td,.rdp-pos-dashboard .widefat th{padding:12px 14px}.rdp-pos-dashboard .widefat tbody tr:last-child td{border-bottom:0}body.rdp-pos_page_rdp-pos-settings .rdp-pos-tabs{gap:4px;margin-top:22px}body.rdp-pos_page_rdp-pos-settings .rdp-pos-tabs button{padding:12px 20px;color:#50575e}body.rdp-pos_page_rdp-pos-settings .rdp-pos-tab-panel{padding:24px 28px;box-shadow:0 4px 14px rgba(26,48,43,.04)}body.rdp-pos_page_rdp-pos-settings .rdp-pos-tab-panel h2{margin:0 0 12px}body.rdp-pos_page_rdp-pos-settings .form-table th{font-weight:600;color:#303a38}body.rdp-pos_page_rdp-pos-settings .form-table td .description{max-width:720px}body.rdp-pos_page_rdp-pos-settings input.regular-text,body.rdp-pos_page_rdp-pos-settings select{min-height:36px;border-color:#c8d2d0;border-radius:5px}body.rdp-pos_page_rdp-pos-devices .wrap>form:first-of-type{display:flex;align-items:center;gap:10px;max-width:760px;padding:18px 20px;background:#fff;border:1px solid #d8e0de;border-radius:10px}body.rdp-pos_page_rdp-pos-devices .wrap>form:first-of-type p.submit{margin:0;padding:0}body.rdp-pos_page_rdp-pos-devices .wrap>form:first-of-type input[type=text]{min-height:36px;border-radius:5px}.rdp-pos-dashboard .button{border-radius:6px}.rdp-pos-dashboard .button-primary{min-height:38px;padding:4px 16px}@media(max-width:1100px){.rdp-pos-dashboard-grid{grid-template-columns:1fr}.rdp-pos-metric-grid{gap:10px}.rdp-pos-metric-card{padding:15px}}@media(max-width:700px){.rdp-pos-dashboard .rdp-pos-page-heading{align-items:flex-start;flex-direction:column}.rdp-pos-metric-grid{grid-template-columns:1fr}.rdp-pos-metric-card{min-height:88px}.rdp-pos-integration-row{grid-template-columns:30px minmax(0,1fr)}.rdp-pos-integration-row>.rdp-pos-status-pill{grid-column:2;justify-self:start}}';
		$css .= 'body.rdp-pos_page_rdp-pos-devices .wrap>h2,body.rdp-pos_page_rdp-pos-staff .wrap>h2,body.rdp-pos_page_rdp-pos-stock-audit .wrap>h2{margin:26px 0 12px;font-size:20px}body.rdp-pos_page_rdp-pos-devices .widefat,body.rdp-pos_page_rdp-pos-staff .widefat,body.rdp-pos_page_rdp-pos-stock-audit .widefat{border:0;border-collapse:collapse}body.rdp-pos_page_rdp-pos-devices .widefat thead th,body.rdp-pos_page_rdp-pos-staff .widefat thead th,body.rdp-pos_page_rdp-pos-stock-audit .widefat thead th{background:#f2f7f6;color:#52615e;font-size:12px}body.rdp-pos_page_rdp-pos-devices .widefat td,body.rdp-pos_page_rdp-pos-devices .widefat th,body.rdp-pos_page_rdp-pos-staff .widefat td,body.rdp-pos_page_rdp-pos-staff .widefat th,body.rdp-pos_page_rdp-pos-stock-audit .widefat td,body.rdp-pos_page_rdp-pos-stock-audit .widefat th{padding:12px 14px}body.rdp-pos_page_rdp-pos-devices .wrap>form:not(:first-of-type),body.rdp-pos_page_rdp-pos-staff .wrap form[style],body.rdp-pos_page_rdp-pos-staff .wrap form{background:#fff;border:1px solid #d8e0de;border-radius:10px;box-shadow:0 2px 8px rgba(26,48,43,.04)}body.rdp-pos_page_rdp-pos-staff .wrap form[style]{max-width:100%!important;padding:20px 22px!important;margin:14px 0!important}body.rdp-pos_page_rdp-pos-staff .wrap details{padding:12px 14px;background:#f7f9f8;border:1px solid #e2e9e7;border-radius:7px}body.rdp-pos_page_rdp-pos-stock-audit .widefat details{margin-top:4px}body.rdp-pos_page_rdp-pos-stock-audit .widefat details summary{cursor:pointer;color:#66716f;font-size:11px}body.rdp-pos_page_rdp-pos-stock-audit .widefat code{font-size:10px;word-break:break-all}.rdp-pos-inline-warning{padding:9px 12px;background:#fff2d8;border-left:3px solid #dba617;color:#765000}';
		$css .= '.rdp-pos-screen-heading{display:flex;align-items:center;justify-content:space-between;gap:20px;margin:26px 0 8px}.rdp-pos-screen-heading h1{margin:0!important;font-size:30px!important}.rdp-pos-screen-heading p:last-child{margin:6px 0 0;color:#66716f}.rdp-pos-heading-count{padding:8px 13px;border-radius:999px;background:#e8f4f2;color:#006f69;font-size:12px;font-weight:600;white-space:nowrap}.rdp-pos-page-help{margin:12px 0 20px!important;padding:13px 16px;border-left:3px solid #38a69a;border-radius:0 7px 7px 0;background:#f3f8f7;color:#586360!important}.rdp-pos-section-heading{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin:24px 0 12px}.rdp-pos-section-heading h2{margin:0;font-size:21px}.rdp-pos-section-heading p{margin:4px 0 0;color:#687270}.rdp-pos-staff-form{max-width:none!important;margin:12px 0 18px!important;padding:22px 24px!important;background:#fff;border:1px solid #d8e0de;border-radius:12px;box-shadow:0 3px 12px rgba(26,48,43,.05)}.rdp-pos-staff-form.is-new{border-left:4px solid #16877d}.rdp-pos-staff-fields{display:grid;grid-template-columns:minmax(260px,1.3fr) minmax(160px,.55fr) minmax(180px,.7fr) auto;align-items:end;gap:14px;margin:0 0 18px}.rdp-pos-staff-fields>label{display:grid;gap:7px;color:#45514f;font-size:13px;font-weight:600}.rdp-pos-staff-form input.regular-text,.rdp-pos-staff-form input.small-text,.rdp-pos-staff-form select{width:100%;max-width:none;min-height:40px;padding:6px 10px;border:1px solid #c8d2d0;border-radius:6px;background:#fff}.rdp-pos-staff-form input[readonly]{background:#f3f6f5;color:#35413f;font-weight:600;letter-spacing:.05em}.rdp-pos-pin-status{align-self:end;margin-bottom:10px;padding:6px 9px;border-radius:999px;font-size:11px;font-weight:600;white-space:nowrap}.rdp-pos-pin-status.is-set{background:#e4f4ed;color:#28734f}.rdp-pos-pin-status.is-pending{background:#fff2d8;color:#805900}.rdp-pos-staff-description{margin:0 0 14px!important;color:#687270}.rdp-pos-staff-active{margin:0 0 14px!important}.rdp-pos-permission-details{margin:12px 0 16px!important;padding:14px 16px!important;background:#f7f9f8;border:1px solid #e2e9e7;border-radius:8px}.rdp-pos-permission-details summary{font-weight:600;color:#3d4d49;cursor:pointer}.rdp-pos-permission-details>p{color:#687270}.rdp-pos-permission-details .widefat{background:#fff}.rdp-pos-staff-actions{padding-top:16px;border-top:1px solid #edf0ef}.rdp-pos-staff-actions .button-primary{min-height:40px;padding:4px 18px;border-radius:6px;font-weight:600}.rdp-pos-staff-list-heading{margin-top:30px}.rdp-pos-register-device{display:grid;grid-template-columns:minmax(240px,420px) auto;align-items:end;gap:10px 14px;max-width:780px!important;margin:18px 0 24px!important;padding:20px 22px!important;background:#fff;border:1px solid #d8e0de;border-radius:12px;box-shadow:0 3px 12px rgba(26,48,43,.05)}.rdp-pos-register-device label{grid-column:1/-1;color:#45514f;font-size:13px;font-weight:600}.rdp-pos-register-device input[type=text]{display:block;width:100%;min-height:40px;margin-top:7px;padding:6px 10px;border:1px solid #c8d2d0;border-radius:6px}.rdp-pos-register-device .submit{margin:0;padding:0}.rdp-pos-register-device .button-primary{min-height:40px;padding:4px 16px;border-radius:6px}.rdp-pos-device-table-card,.rdp-pos-audit-card{overflow:hidden;background:#fff;border:1px solid #d8e0de;border-radius:12px;box-shadow:0 3px 12px rgba(26,48,43,.05)}.rdp-pos-table-scroll{overflow-x:auto}.rdp-pos-device-table-card .widefat,.rdp-pos-audit-card .widefat{min-width:900px;box-shadow:none}.rdp-pos-audit-card .widefat{min-width:1060px}.rdp-pos-device-table-card .widefat tbody tr:hover,.rdp-pos-audit-card .widefat tbody tr:hover{background:#f5faf9}.rdp-pos-device-table-card .widefat td:first-child,.rdp-pos-audit-card .widefat td:nth-child(2){font-weight:600;color:#263b37}.rdp-pos-device-table-card .widefat td:last-child form{margin:2px 5px 2px 0!important;vertical-align:middle}.rdp-pos-device-table-card .widefat td:last-child .button{border-radius:5px}.rdp-pos-audit-card .widefat td:nth-child(4){font-weight:700;color:#007c78}.rdp-pos-audit-card .widefat td:nth-child(8) strong{display:block}.rdp-pos-secondary-link{display:inline-flex;align-items:center;padding:8px 12px;border:1px solid #b7c9c5;border-radius:6px;background:#fff;color:#006f69;text-decoration:none;font-weight:600}.rdp-pos-secondary-link:hover{background:#f0f7f6;color:#005c57}@media(max-width:900px){.rdp-pos-staff-fields{grid-template-columns:repeat(2,minmax(0,1fr))}.rdp-pos-register-device{grid-template-columns:1fr}.rdp-pos-register-device label{grid-column:auto}}@media(max-width:600px){.rdp-pos-screen-heading,.rdp-pos-section-heading{align-items:flex-start;flex-direction:column}.rdp-pos-heading-count{white-space:normal}.rdp-pos-staff-fields{grid-template-columns:1fr}.rdp-pos-staff-form{padding:16px!important}.rdp-pos-register-device{padding:16px!important}}';
		$css .= '.rdp-pos-staff-id-settings{display:flex;align-items:center;justify-content:space-between;gap:18px;max-width:980px;margin:14px 0 22px;padding:16px 20px;background:#fff;border:1px solid #d8e0de;border-radius:10px;box-shadow:0 3px 12px rgba(26,48,43,.04)}.rdp-pos-staff-id-settings>div{max-width:620px}.rdp-pos-staff-id-settings p{margin:4px 0 0;color:#687270}.rdp-pos-staff-id-settings>label{display:flex;align-items:center;gap:7px;white-space:nowrap;font-weight:600}.rdp-pos-staff-id-settings>.button{border-radius:6px;white-space:nowrap}@media(max-width:800px){.rdp-pos-staff-id-settings{align-items:flex-start;flex-direction:column}.rdp-pos-staff-id-settings>label{white-space:normal}}';
		wp_register_style( 'rdp-pos-admin', false, array(), RDP_POS_CONNECTOR_VERSION );
		wp_enqueue_style( 'rdp-pos-admin' );
		wp_add_inline_style( 'rdp-pos-admin', $css );
	}

	/** Generate a product code only when enabled by the store administrator. */
	public function generate_product_barcode( $product ) {
		if ( ! is_object( $product ) || ! is_callable( array( $product, 'get_id' ) ) || ! $product->get_id() ) {
			return;
		}
		$this->save_product_barcode_field( $product );
		if ( '1' !== get_option( 'rdp_pos_auto_barcode_enabled', '0' ) ) return;
		$this->assign_generated_barcode( $product );
	}

	/** Save the independent manual barcode field while the legacy SKU plugin handles its selected target. */
	public function save_manual_barcode_field( $product ) {
		if ( ! is_object( $product ) || ! is_callable( array( $product, 'get_id' ) ) || ! $product->get_id() ) {
			return;
		}
		$this->save_product_barcode_field( $product );
	}

	/** Add the editable barcode metadata field directly beneath WooCommerce's SKU field. */
	public function render_product_barcode_field() {
		if ( 'meta' !== get_option( 'rdp_pos_barcode_generation_target', 'sku' ) ) {
			return;
		}
		global $post;
		$product = $post && ! empty( $post->ID ) ? wc_get_product( $post->ID ) : false;
		$key = RDP_POS_Settings_Controller::barcode_meta_key();
		woocommerce_wp_text_input( array(
			'id' => 'rdp_pos_barcode',
			'label' => sprintf(
				/* translators: %s: barcode metadata key. */
				__( 'Barcode (metadata: %s)', 'rdp-pos-connector' ), $key ),
			'value' => $product ? (string) $product->get_meta( $key, true ) : '',
			'desc_tip' => true,
			'description' => sprintf(
				/* translators: %s: barcode metadata key. */
				__( 'Stored in product metadata under “%s”. To use another barcode plugin field, set its metadata key under RDP POS → Settings.', 'rdp-pos-connector' ), $key ),
		) );
		$barcode_is_blank = ! $product || '' === trim( (string) $product->get_meta( $key, true ) );
		$this->render_code_suggestion( $product, 'meta', $barcode_is_blank );
	}

	/** Show the generated-code suggestion beside WooCommerce's native SKU input in SKU mode. */
	public function render_sku_code_suggestion() {
		global $post;
		$product = $post && ! empty( $post->ID ) ? wc_get_product( $post->ID ) : false;
		if ( 'sku' !== get_option( 'rdp_pos_barcode_generation_target', 'sku' ) ) return;
		$sku_is_blank = ! $product || '' === trim( (string) $product->get_sku() );
		$this->render_code_suggestion( $product, 'sku', $sku_is_blank );
	}

	/** Render and insert a generated value into the selected destination only. */
	private function render_code_suggestion( $product, $destination, $visible = true ) {
		$suggestion = $product && $product->get_id() ? $this->generated_code( $product ) : '';
		$label = 'meta' === $destination ? __( 'Suggested Barcode:', 'rdp-pos-connector' ) : __( 'Suggested SKU:', 'rdp-pos-connector' );
		$helper = 'meta' === $destination ? __( 'Click the Barcode to insert it. It will be auto-assigned if left blank on save.', 'rdp-pos-connector' ) : __( 'Click the SKU to insert it. It will be auto-assigned if left blank on save.', 'rdp-pos-connector' );
		$container_id = 'meta' === $destination ? 'rdp-pos-meta-code-suggestion' : 'rdp-pos-sku-code-suggestion';
		$style = $visible ? '' : 'display:none';
		?>
		<p class="form-field" id="<?php echo esc_attr( $container_id ); ?>" style="<?php echo esc_attr( $style ); ?>"><strong><?php echo esc_html( $label ); ?></strong> <a href="#" id="<?php echo esc_attr( $container_id ); ?>-link"><?php echo esc_html( $suggestion ? $suggestion : __( 'Loading suggestion…', 'rdp-pos-connector' ) ); ?></a><br /><span class="description"><?php echo esc_html( $helper ); ?></span></p>
		<?php
	}

	/** Add the configured barcode field to each WooCommerce variation editor. */
	public function render_variation_barcode_field( $loop, $variation_data, $variation ) {
		if ( 'meta' !== get_option( 'rdp_pos_barcode_generation_target', 'sku' ) ) {
			return;
		}
		$variation_id = is_object( $variation ) && is_callable( array( $variation, 'get_id' ) ) ? absint( $variation->get_id() ) : 0;
		$product = $variation_id ? wc_get_product( $variation_id ) : false;
		$key = RDP_POS_Settings_Controller::barcode_meta_key();
		$value = $product ? (string) $product->get_meta( $key, true ) : '';
		woocommerce_wp_text_input( array(
			'id' => 'rdp_pos_barcode_' . absint( $loop ),
			'name' => 'rdp_pos_barcode[' . absint( $loop ) . ']',
			'value' => $value,
			'label' => __( 'Barcode', 'rdp-pos-connector' ),
			'wrapper_class' => 'form-row form-row-full',
			'desc_tip' => true,
			'description' => sprintf(
				/* translators: %s: barcode metadata key. */
				__( 'Stored under product metadata key “%s”.', 'rdp-pos-connector' ), $key ),
		) );
	}

	/** Save a variation barcode and run generation after WooCommerce assigns its ID. */
	public function save_variation_barcode_field( $variation_id, $loop ) {
		$product = wc_get_product( absint( $variation_id ) );
		if ( ! $product ) return;
		$changed = false;
		$valid_request = wp_doing_ajax()
			? isset( $_POST['security'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['security'] ) ), 'save-variations' )
			: isset( $_POST['woocommerce_meta_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' );
		if ( ! $valid_request || ! current_user_can( 'edit_post', $variation_id ) ) {
			return;
		}
		if ( isset( $_POST['rdp_pos_barcode'][ $loop ] ) && is_array( $_POST['rdp_pos_barcode'] ) && is_string( $_POST['rdp_pos_barcode'][ $loop ] ) ) {
			$key = RDP_POS_Settings_Controller::barcode_meta_key();
			$value = sanitize_text_field( wp_unslash( $_POST['rdp_pos_barcode'][ $loop ] ) );
			if ( '' === $value || $this->barcode_meta_is_unique( $key, $value, $variation_id ) ) {
				$product->update_meta_data( $key, $value );
				$changed = true;
			} else {
				set_transient( 'rdp_pos_barcode_notice_' . get_current_user_id(), __( 'Barcode was not saved because that value is already assigned to another product or variation.', 'rdp-pos-connector' ), MINUTE_IN_SECONDS );
			}
		}
		if ( '1' === get_option( 'rdp_pos_auto_barcode_enabled', '0' ) && $this->assign_generated_barcode( $product ) ) $changed = true;
		if ( $changed ) $product->save();
	}

	/** Save a manually entered barcode and reject duplicate values. */
	private function save_product_barcode_field( $product ) {
		if ( ! ( isset( $_POST['woocommerce_meta_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return false;
		}
		$field_name = isset( $_POST['rdp_pos_barcode'] ) ? 'rdp_pos_barcode' : ( isset( $_POST['rdpauskg_barcode_value'] ) ? 'rdpauskg_barcode_value' : '' );
		if ( ! isset( $_POST[ $field_name ] ) || '' === $field_name || ! is_string( $_POST[ $field_name ] ) ) return false;
		$key = RDP_POS_Settings_Controller::barcode_meta_key();
		$value = sanitize_text_field( wp_unslash( $_POST[ $field_name ] ) );
		if ( '' !== $value && ! $this->barcode_meta_is_unique( $key, $value, $product->get_id() ) ) {
			set_transient( 'rdp_pos_barcode_notice_' . get_current_user_id(), __( 'Barcode was not saved because that value is already assigned to another product or variation.', 'rdp-pos-connector' ), MINUTE_IN_SECONDS );
			return false;
		}
		$product->update_meta_data( $key, $value );
		return true;
	}

	/** Show a duplicate-barcode message on the returned product editor screen. */
	public function render_barcode_notice() {
		$key = 'rdp_pos_barcode_notice_' . get_current_user_id();
		$message = get_transient( $key );
		if ( $message ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/** Handle new products after WooCommerce has assigned their ID. */
	public function generate_saved_product_barcode( $product_id, $product = null ) {
		$product = $product && is_object( $product ) ? $product : wc_get_product( absint( $product_id ) );
		if ( ! $product || ! is_callable( array( $product, 'get_id' ) ) ) {
			return;
		}
		$changed = $this->save_product_barcode_field( $product );
		if ( '1' === get_option( 'rdp_pos_auto_barcode_enabled', '0' ) && $this->assign_generated_barcode( $product ) ) {
			$changed = true;
		}
		if ( $changed ) {
			$product->save();
		}
	}

	private function assign_generated_barcode( $product ) {
		$meta_target = 'meta' === get_option( 'rdp_pos_barcode_generation_target', 'sku' );
		$key = RDP_POS_Settings_Controller::barcode_meta_key();
		$current = $meta_target ? (string) $product->get_meta( $key, true ) : (string) $product->get_sku();
		if ( '' !== trim( $current ) ) {
			return false;
		}
		$code = $this->generated_code( $product );
		if ( '' === $code ) return false;
		if ( $meta_target ) {
			$product->update_meta_data( $key, $code );
		} else {
			$product->set_sku( $code );
		}
		return true;
	}

	private function generated_code( $product ) {
		$key = RDP_POS_Settings_Controller::barcode_meta_key();
		$meta_target = 'meta' === get_option( 'rdp_pos_barcode_generation_target', 'sku' );
		$categories = $product->get_category_ids();
		if ( empty( $categories ) && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) $categories = $parent->get_category_ids();
		}
		$prefix = '000';
		if ( ! empty( $categories ) ) {
			if ( 'user_defined' === get_option( 'rdp_pos_barcode_prefix_mode', 'category_id' ) ) {
				$prefixes = get_option( 'rdp_pos_barcode_prefixes', array() );
				foreach ( $categories as $category_id ) {
					if ( ! empty( $prefixes[ $category_id ] ) ) {
						$prefix = (string) $prefixes[ $category_id ];
						break;
					}
				}
			} else {
				$prefix = str_pad( (string) min( array_map( 'absint', $categories ) ), 3, '0', STR_PAD_LEFT );
			}
		}
		$length = min( 20, max( 8, absint( get_option( 'rdp_pos_barcode_length', 13 ) ) ) );
		$id_length = max( 4, $length - strlen( $prefix ) - 1 );
		$base = $prefix . str_pad( (string) $product->get_id(), $id_length, '0', STR_PAD_LEFT );
		for ( $attempt = 0; $attempt <= 9; $attempt++ ) {
			$code = $base . $attempt;
			if ( $meta_target ? $this->barcode_meta_is_unique( $key, $code, $product->get_id() ) : $this->sku_is_unique( $code, $product->get_id() ) ) {
				return $code;
			}
		}
		return '';
	}

	private function sku_is_unique( $code, $product_id ) {
		$found = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( $code ) ) : 0;
		return ! $found || $found === absint( $product_id );
	}

	private function barcode_meta_is_unique( $key, $code, $product_id ) {
		// Two matches are sufficient because one can be the product being edited.
		$matches = get_posts( array(
			'numberposts' => 2,
			'fields' => 'ids',
			'post_type' => array( 'product', 'product_variation' ),
			'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'orderby' => 'none',
'meta_query' => array( array( 'key' => $key, 'value' => $code, 'compare' => '=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		) );
		return ! array_diff( $matches, array( absint( $product_id ) ) );
	}

	/** Save an Admin-managed staff account. */
	public function save_staff() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS staff.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_save_staff' );
		$staff_id = isset( $_POST['staff_id'] ) ? absint( wp_unslash( $_POST['staff_id'] ) ) : 0;
		$name = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
		$role = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : 'staff';
		$active = isset( $_POST['active'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['active'] ) );
		$reset_pin_setup = isset( $_POST['reset_pin_setup'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['reset_pin_setup'] ) );
		$manual_login_ids = '1' === get_option( 'rdp_pos_manual_staff_login_ids', '0' );
		$requested_login_code = $manual_login_ids && isset( $_POST['login_code'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['login_code'] ) ) ) : '';
		$raw_overrides = isset( $_POST['permissions'] ) && is_array( $_POST['permissions'] ) ? map_deep( wp_unslash( $_POST['permissions'] ), 'sanitize_text_field' ) : array();
		$overrides = array();
		foreach ( array( 'checkout.sell', 'orders.view', 'orders.complete', 'customers.lookup', 'customers.create', 'stock.adjust', 'product.edit', 'staff.manage', 'orders.cancel', 'orders.refund', 'prices.adjust' ) as $permission ) {
			$key = str_replace( '.', '_', $permission );
			$overrides[ $permission ] = isset( $raw_overrides[ $key ] ) ? sanitize_key( $raw_overrides[ $key ] ) : 'default';
		}
		$result = RDP_POS_Staff_Store::save_staff( $staff_id, $name, $role, $overrides, $active, $reset_pin_setup, $requested_login_code, $manual_login_ids );
		if ( is_wp_error( $result ) ) {
			$notice = $result->get_error_message();
		} elseif ( ! empty( $result['setup_code'] ) ) {
			$notice = sprintf(
				/* translators: 1: staff name, 2: login ID, 3: one-time setup code. */
				__( 'Staff account saved. Give %1$s the login ID %2$s and this one-time PIN setup code: %3$s. The code expires in 24 hours and is shown only once.', 'rdp-pos-connector' ), $name, $result['login_code'], $result['setup_code'] );
		} else {
			$notice = sprintf(
				/* translators: %s: staff login ID. */
				__( 'Staff account saved. Their four-digit login ID is %s.', 'rdp-pos-connector' ), $result['login_code'] );
		}
		set_transient( 'rdp_pos_staff_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-staff' ) );
		exit;
	}

	/** Save whether Admins may assign staff login IDs instead of using generated IDs. */
	public function save_staff_id_mode() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS staff.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_save_staff_id_mode' );
		$enabled = isset( $_POST['manual_login_ids'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['manual_login_ids'] ) );
		update_option( 'rdp_pos_manual_staff_login_ids', $enabled ? '1' : '0', false );
		set_transient( 'rdp_pos_staff_notice_' . get_current_user_id(), __( 'Staff login ID settings saved.', 'rdp-pos-connector' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-staff' ) );
		exit;
	}

	/** Render Admin-only staff accounts and per-account permission overrides. */
	public function render_staff() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice_key = 'rdp_pos_staff_notice_' . get_current_user_id();
		$notice = get_transient( $notice_key );
		if ( $notice ) delete_transient( $notice_key );
		$staff = RDP_POS_Staff_Store::get_staff();
		$manual_login_ids = '1' === get_option( 'rdp_pos_manual_staff_login_ids', '0' );
		$permissions = array(
			'checkout.sell' => __( 'Complete sales', 'rdp-pos-connector' ),
			'orders.view' => __( 'View online orders', 'rdp-pos-connector' ),
			'orders.complete' => __( 'Complete WooCommerce orders', 'rdp-pos-connector' ),
			'customers.lookup' => __( 'Look up customers', 'rdp-pos-connector' ),
			'customers.create' => __( 'Create WooCommerce customers', 'rdp-pos-connector' ),
			'stock.adjust' => __( 'Adjust stock', 'rdp-pos-connector' ),
			'product.edit' => __( 'Edit products', 'rdp-pos-connector' ),
			'staff.manage' => __( 'Manage staff operations', 'rdp-pos-connector' ),
			'orders.cancel' => __( 'Cancel orders', 'rdp-pos-connector' ),
			'orders.refund' => __( 'Record POS and WooCommerce order refunds; optionally restock selected items', 'rdp-pos-connector' ),
			'prices.adjust' => __( 'Adjust selling prices in the POS basket and approve price changes', 'rdp-pos-connector' ),
		);
		?>
		<div class="wrap">
			<div class="rdp-pos-screen-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'TEAM ACCESS', 'rdp-pos-connector' ); ?></p><h1><?php esc_html_e( 'Staff', 'rdp-pos-connector' ); ?></h1><p><?php esc_html_e( 'Manage POS accounts, roles and access to operational tools.', 'rdp-pos-connector' ); ?></p></div><span class="rdp-pos-heading-count"><?php echo esc_html( sprintf(
				/* translators: %d: number of active staff accounts. */
				_n( '%d active account', '%d active accounts', count( array_filter( $staff, static function ( $row ) { return 1 === (int) $row->active; } ) ), 'rdp-pos-connector' ), count( array_filter( $staff, static function ( $row ) { return 1 === (int) $row->active; } ) ) ) ); ?></span></div>
			<p class="rdp-pos-page-help"><?php esc_html_e( 'Each staff member signs in with a four-digit login ID and their own six-digit PIN. Five failed attempts trigger increasing delays; ten require an Admin reset.', 'rdp-pos-connector' ); ?></p>
			<?php if ( $notice ) : ?><div class="notice <?php echo false !== strpos( $notice, 'saved' ) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
			<form class="rdp-pos-staff-id-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rdp_pos_save_staff_id_mode" />
				<?php wp_nonce_field( 'rdp_pos_save_staff_id_mode' ); ?>
				<div><strong><?php esc_html_e( 'Login ID assignment', 'rdp-pos-connector' ); ?></strong><p><?php esc_html_e( 'Automatic IDs remain the default. Enable this to let Admins enter or change a four-digit ID. IDs must be unique on this site; a separate site can use the same ID.', 'rdp-pos-connector' ); ?></p></div>
				<label><input type="checkbox" name="manual_login_ids" value="1" <?php checked( $manual_login_ids ); ?> /> <?php esc_html_e( 'Allow Admins to assign login IDs', 'rdp-pos-connector' ); ?></label>
				<?php submit_button( __( 'Save ID setting', 'rdp-pos-connector' ), 'secondary', 'submit', false ); ?>
			</form>
			<div class="rdp-pos-section-heading"><div><h2><?php esc_html_e( 'Add staff member', 'rdp-pos-connector' ); ?></h2><p><?php esc_html_e( 'Create a POS login and choose its starting role.', 'rdp-pos-connector' ); ?></p></div></div>
			<?php $this->staff_form( null, $permissions, $manual_login_ids ); ?>
			<div class="rdp-pos-section-heading rdp-pos-staff-list-heading"><div><h2><?php esc_html_e( 'Staff accounts', 'rdp-pos-connector' ); ?></h2><p><?php esc_html_e( 'Edit role, access and account status for each team member.', 'rdp-pos-connector' ); ?></p></div></div>
			<?php if ( empty( $staff ) ) : ?><p><?php esc_html_e( 'No staff accounts yet. Add at least one account before signing in on the POS.', 'rdp-pos-connector' ); ?></p><?php else : ?>
				<?php foreach ( $staff as $member ) : $this->staff_form( $member, $permissions, $manual_login_ids ); endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Render one create/edit form. */
	private function staff_form( $member, $permission_labels, $manual_login_ids = false ) {
		$overrides = $member ? json_decode( (string) $member->permissions_json, true ) : array();
		$overrides = is_array( $overrides ) ? $overrides : array();
		?>
		<form class="rdp-pos-staff-form <?php echo $member ? 'is-existing' : 'is-new'; ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rdp_pos_save_staff" />
			<input type="hidden" name="staff_id" value="<?php echo $member ? absint( $member->staff_id ) : 0; ?>" />
			<?php wp_nonce_field( 'rdp_pos_save_staff' ); ?>
			<div class="rdp-pos-staff-fields">
				<label><?php esc_html_e( 'Name', 'rdp-pos-connector' ); ?><input class="regular-text" name="display_name" maxlength="120" required value="<?php echo $member ? esc_attr( $member->display_name ) : ''; ?>" /></label>
				<?php if ( $manual_login_ids ) : ?><label><?php esc_html_e( 'Four-digit login ID', 'rdp-pos-connector' ); ?><input class="small-text" name="login_code" type="text" inputmode="numeric" autocomplete="off" maxlength="4" pattern="[0-9]{4}" value="<?php echo $member ? esc_attr( $member->login_code ) : ''; ?>" placeholder="<?php esc_attr_e( 'Auto-generate', 'rdp-pos-connector' ); ?>" aria-describedby="rdp-pos-login-id-help-<?php echo $member ? absint( $member->staff_id ) : 'new'; ?>" /></label><?php elseif ( $member ) : ?><label><?php esc_html_e( 'Four-digit login ID', 'rdp-pos-connector' ); ?><input class="small-text" value="<?php echo esc_attr( $member->login_code ); ?>" readonly /></label><?php endif; ?>
				<?php if ( $member ) : ?><span class="rdp-pos-pin-status <?php echo ! empty( $member->pin_is_set ) ? 'is-set' : 'is-pending'; ?>"><?php echo ! empty( $member->pin_is_set ) ? esc_html__( 'PIN set', 'rdp-pos-connector' ) : esc_html__( 'PIN setup pending', 'rdp-pos-connector' ); ?></span><?php endif; ?>
				<label><?php esc_html_e( 'Role', 'rdp-pos-connector' ); ?><select name="role"><option value="staff" <?php selected( $member ? $member->role : 'staff', 'staff' ); ?>><?php esc_html_e( 'Staff', 'rdp-pos-connector' ); ?></option><option value="manager" <?php selected( $member ? $member->role : 'staff', 'manager' ); ?>><?php esc_html_e( 'Manager', 'rdp-pos-connector' ); ?></option><option value="admin" <?php selected( $member ? $member->role : 'staff', 'admin' ); ?>><?php esc_html_e( 'Admin', 'rdp-pos-connector' ); ?></option></select></label>
			</div>
			<?php if ( $manual_login_ids ) : ?><p class="rdp-pos-staff-description" id="rdp-pos-login-id-help-<?php echo $member ? absint( $member->staff_id ) : 'new'; ?>"><?php echo esc_html( $member ? __( 'Existing staff keep their current ID unless you enter a replacement. IDs must be unique on this site and may be reused on another site.', 'rdp-pos-connector' ) : __( 'Leave blank to generate an ID automatically. IDs must be unique on this site and may be reused on another site.', 'rdp-pos-connector' ) ); ?></p><?php endif; ?>
			<?php if ( $member ) : ?><p class="rdp-pos-staff-description"><label><input type="checkbox" name="reset_pin_setup" value="1" /> <?php esc_html_e( 'Generate a new one-time PIN setup code (revokes this staff member’s active app sessions)', 'rdp-pos-connector' ); ?></label></p><?php else : ?><p class="rdp-pos-staff-description"><?php echo esc_html( $manual_login_ids ? __( 'A one-time setup code will be generated after saving. Give the code to this staff member so they can choose their own PIN in the app.', 'rdp-pos-connector' ) : __( 'A four-digit login ID and one-time setup code will be generated after saving. Give the code to this staff member so they can choose their own PIN in the app.', 'rdp-pos-connector' ) ); ?></p><?php endif; ?>
			<?php if ( $member ) : ?><p class="rdp-pos-staff-active"><label><input type="checkbox" name="active" value="1" <?php checked( (int) $member->active, 1 ); ?> /> <?php esc_html_e( 'Active', 'rdp-pos-connector' ); ?></label></p><?php else : ?><input type="hidden" name="active" value="1" /><?php endif; ?>
			<details class="rdp-pos-permission-details"><summary><?php esc_html_e( 'Individual permission overrides', 'rdp-pos-connector' ); ?></summary><p><?php esc_html_e( 'Use role defaults unless you choose an explicit grant or denial. Refund and cancellation default to denied for every role.', 'rdp-pos-connector' ); ?></p><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Permission', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Override', 'rdp-pos-connector' ); ?></th></tr></thead><tbody>
			<?php foreach ( $permission_labels as $permission => $label ) : $key = str_replace( '.', '_', $permission ); $value = array_key_exists( $permission, $overrides ) ? ( $overrides[ $permission ] ? 'allow' : 'deny' ) : 'default'; ?>
				<tr><td><?php echo esc_html( $label ); ?></td><td><select name="permissions[<?php echo esc_attr( $key ); ?>]"><option value="default" <?php selected( $value, 'default' ); ?>><?php esc_html_e( 'Use role default', 'rdp-pos-connector' ); ?></option><option value="allow" <?php selected( $value, 'allow' ); ?>><?php esc_html_e( 'Grant', 'rdp-pos-connector' ); ?></option><option value="deny" <?php selected( $value, 'deny' ); ?>><?php esc_html_e( 'Revoke', 'rdp-pos-connector' ); ?></option></select></td></tr>
			<?php endforeach; ?>
			</tbody></table></details>
			<div class="rdp-pos-staff-actions"><?php submit_button( $member ? __( 'Save staff member', 'rdp-pos-connector' ) : __( 'Add staff member', 'rdp-pos-connector' ), 'primary', 'submit', false ); ?></div>
		</form>
		<?php
	}

	/** Search WooCommerce customers for the settings picker. */
	public function search_customers_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to search customers.', 'rdp-pos-connector' ) ), 403 );
		}
		check_ajax_referer( 'rdp_pos_customer_search', 'nonce' );
		if ( ! class_exists( 'WC_Customer' ) || ! class_exists( 'WC_Data_Store' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ) ), 503 );
		}
		$term = isset( $_POST['term'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['term'] ) ) ) : '';
		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( array( 'items' => array() ) );
		}
		$customer_store = WC_Data_Store::load( 'customer' );
		$ids            = $customer_store->search_customers( $term, 20 );
		$ids            = is_array( $ids ) ? $ids : array();
		$name_terms     = preg_split( '/\s+/', $term );
		foreach ( array_slice( array_filter( $name_terms ), 0, 4 ) as $name_term ) {
			$term_ids = $customer_store->search_customers( $name_term, 20 );
			if ( is_array( $term_ids ) ) {
				$ids = array_merge( $ids, $term_ids );
			}
		}
		$phone_matches = new WP_User_Query(
			array(
				'fields'       => 'ID',
				'number'       => 20,
				'role__in'     => array( 'customer', 'subscriber' ),
				'meta_key'     => 'billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $term, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'LIKE',
			)
		);
		$ids   = array_slice( array_values( array_unique( array_filter( array_map( 'absint', array_merge( $ids, $phone_matches->get_results() ) ) ) ) ), 0, 25 );
		$items = array();
		foreach ( $ids as $id ) {
			$customer = new WC_Customer( $id );
			if ( ! $customer->get_id() ) {
				continue;
			}
			$name = trim( $customer->get_first_name() . ' ' . $customer->get_last_name() );
			$user = get_user_by( 'id', $id );
			$name = '' !== $name ? $name : ( $user ? $user->display_name : $customer->get_email() );
			$items[] = array(
				'id'    => $customer->get_id(),
				'label' => $customer->get_email() ? $name . ' (' . $customer->get_email() . ')' : $name,
			);
		}
		wp_send_json_success( array( 'items' => $items ) );
	}

	/** Save the store's default WooCommerce customer. */
	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS settings.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_save_settings' );
		$customer_id = isset( $_POST['default_customer_id'] ) ? absint( wp_unslash( $_POST['default_customer_id'] ) ) : 0;
		if ( $customer_id && class_exists( 'WC_Customer' ) ) {
			$customer = new WC_Customer( $customer_id );
			if ( $customer_id !== $customer->get_id() ) {
				set_transient( 'rdp_pos_settings_notice_' . get_current_user_id(), 'invalid_customer', MINUTE_IN_SECONDS );
				wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-settings' ) );
				exit;
			}
		} elseif ( $customer_id ) {
			set_transient( 'rdp_pos_settings_notice_' . get_current_user_id(), 'woocommerce_unavailable', MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-settings' ) );
			exit;
		}
		$business_day_close = isset( $_POST['business_day_close'] ) ? sanitize_text_field( wp_unslash( $_POST['business_day_close'] ) ) : '23:59';
		if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $business_day_close ) ) {
			set_transient( 'rdp_pos_settings_notice_' . get_current_user_id(), 'invalid_close_time', MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-settings' ) );
			exit;
		}
		update_option( 'rdp_pos_default_customer_id', $customer_id, false );
		update_option( 'rdp_pos_business_day_close', $business_day_close, false );
		update_option( 'rdp_pos_require_staff_login', isset( $_POST['require_staff_login'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['require_staff_login'] ) ) ? '1' : '0', false );
		update_option( 'rdp_pos_price_override_allow_advanced_discounts', empty( $_POST['price_override_allow_advanced_discounts'] ) ? '0' : '1', false );
		$staff_login_mode = isset( $_POST['staff_login_mode'] ) ? sanitize_key( wp_unslash( $_POST['staff_login_mode'] ) ) : 'staff_code';
		update_option( 'rdp_pos_staff_login_mode', in_array( $staff_login_mode, array( 'staff_code', 'dropdown' ), true ) ? $staff_login_mode : 'staff_code', false );
		$payment_methods = array();
		$raw_methods = isset( $_POST['payment_methods'] ) && is_array( $_POST['payment_methods'] ) ? map_deep( wp_unslash( $_POST['payment_methods'] ), 'sanitize_text_field' ) : array();
		foreach ( $raw_methods as $id => $method ) {
			$id = sanitize_key( $id );
			$label = isset( $method['label'] ) ? sanitize_text_field( $method['label'] ) : '';
			if ( '' !== $id && ! in_array( $id, array( 'cash', 'card' ), true ) && ! empty( $method['enabled'] ) && '' !== $label ) $payment_methods[ $id ] = $label;
		}
		$new_payment_label = isset( $_POST['new_payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['new_payment_method'] ) ) : '';
		if ( '' !== $new_payment_label ) {
			$id = 'custom_' . sanitize_key( remove_accents( strtolower( $new_payment_label ) ) );
			$id = substr( $id, 0, 40 );
			$suffix = 2;
			$base_id = $id;
			while ( isset( $payment_methods[ $id ] ) ) $id = $base_id . '_' . $suffix++;
			$payment_methods[ $id ] = $new_payment_label;
		}
		update_option( 'rdp_pos_payment_methods', $payment_methods, false );
		$brand_source = isset( $_POST['brand_source'] ) ? sanitize_key( wp_unslash( $_POST['brand_source'] ) ) : 'auto';
		update_option( 'rdp_pos_brand_source', in_array( $brand_source, array( 'auto', 'native', 'attribute', 'both' ), true ) ? $brand_source : 'auto', false );
		$documents = isset( $_POST['documents'] ) && is_array( $_POST['documents'] ) ? map_deep( wp_unslash( $_POST['documents'] ), 'sanitize_text_field' ) : array();
		$company_name = isset( $documents['company_name'] ) ? sanitize_text_field( $documents['company_name'] ) : '';
		update_option( 'rdp_pos_company_name', $company_name, false );
		$document_checkboxes = array(
			'receipt_show_customer' => 'rdp_pos_receipt_show_customer',
			'receipt_show_cashier' => 'rdp_pos_receipt_show_cashier',
			'receipt_show_sku' => 'rdp_pos_receipt_show_sku',
			'receipt_show_vat' => 'rdp_pos_receipt_show_vat',
			'picking_show_customer' => 'rdp_pos_picking_show_customer',
			'picking_show_address' => 'rdp_pos_picking_show_address',
			'picking_show_order_number' => 'rdp_pos_picking_show_order_number',
			'picking_show_shipping_method' => 'rdp_pos_picking_show_shipping_method',
			'picking_show_sku' => 'rdp_pos_picking_show_sku',
			'picking_show_rdp_discounts' => 'rdp_pos_picking_show_rdp_discounts',
			'picking_show_barcode' => 'rdp_pos_picking_show_barcode',
		);
		foreach ( $document_checkboxes as $field => $option ) {
			update_option( $option, isset( $documents[ $field ] ) && '1' === sanitize_text_field( $documents[ $field ] ) ? '1' : '0', false );
		}
		$receipt_paper_size = isset( $documents['receipt_paper_size'] ) ? sanitize_key( $documents['receipt_paper_size'] ) : 'a4';
		$picking_paper_size = isset( $documents['picking_paper_size'] ) ? sanitize_key( $documents['picking_paper_size'] ) : 'a4';
		$barcode_source = isset( $documents['barcode_source'] ) ? sanitize_key( $documents['barcode_source'] ) : 'sku';
		$barcode_meta_key = isset( $documents['barcode_meta_key'] ) ? sanitize_key( $documents['barcode_meta_key'] ) : '_barcode';
		update_option( 'rdp_pos_receipt_paper_size', in_array( $receipt_paper_size, array( 'a4', 'a5', 'roll80' ), true ) ? $receipt_paper_size : 'a4', false );
		update_option( 'rdp_pos_picking_paper_size', in_array( $picking_paper_size, array( 'a4', 'a5', 'roll80' ), true ) ? $picking_paper_size : 'a4', false );
		update_option( 'rdp_pos_barcode_source', 'meta' === $barcode_source ? 'meta' : 'sku', false );
		update_option( 'rdp_pos_barcode_meta_key', '' !== $barcode_meta_key ? $barcode_meta_key : '_barcode', false );
		update_option( 'rdp_pos_picking_barcode_source', 'meta' === $barcode_source ? 'meta' : 'sku', false );
		update_option( 'rdp_pos_picking_barcode_meta_key', '' !== $barcode_meta_key ? $barcode_meta_key : '_barcode', false );
		update_option( 'rdp_pos_auto_barcode_enabled', isset( $documents['auto_barcode_enabled'] ) && '1' === sanitize_text_field( $documents['auto_barcode_enabled'] ) ? '1' : '0', false );
		$generation_target = isset( $documents['barcode_generation_target'] ) && 'meta' === sanitize_key( $documents['barcode_generation_target'] ) ? 'meta' : 'sku';
		update_option( 'rdp_pos_barcode_generation_target', $generation_target, false );
		$prefix_mode = isset( $documents['barcode_prefix_mode'] ) && 'user_defined' === sanitize_key( $documents['barcode_prefix_mode'] ) ? 'user_defined' : 'category_id';
		$sku_length = isset( $documents['barcode_length'] ) ? absint( $documents['barcode_length'] ) : 13;
		$sku_length = min( 20, max( 8, $sku_length ) );
		$prefixes = array();
		$raw_prefixes = isset( $documents['barcode_prefixes'] ) && is_array( $documents['barcode_prefixes'] ) ? $documents['barcode_prefixes'] : array();
		foreach ( $raw_prefixes as $category_id => $prefix ) {
			$category_id = absint( $category_id );
			$prefix = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( $prefix ) );
			if ( $category_id && '' !== $prefix ) $prefixes[ $category_id ] = $prefix;
		}
		update_option( 'rdp_pos_barcode_prefix_mode', $prefix_mode, false );
		update_option( 'rdp_pos_barcode_length', $sku_length, false );
		update_option( 'rdp_pos_barcode_prefixes', $prefixes, false );
		set_transient( 'rdp_pos_settings_notice_' . get_current_user_id(), 'saved', MINUTE_IN_SECONDS );
		$settings_tab = isset( $_POST['settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['settings_tab'] ) ) : 'identity';
		if ( ! in_array( $settings_tab, array( 'identity', 'operation', 'receipts', 'picking', 'barcodes' ), true ) ) $settings_tab = 'identity';
		wp_safe_redirect( add_query_arg( 'tab', $settings_tab, admin_url( 'admin.php?page=rdp-pos-settings' ) ) );
		exit;
	}

	/** Render POS store settings. */
	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key    = 'rdp_pos_settings_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
		}
		$customer_id = absint( get_option( 'rdp_pos_default_customer_id', 0 ) );
		$customer    = $customer_id && class_exists( 'WC_Customer' ) ? new WC_Customer( $customer_id ) : null;
		$business_day_close = get_option( 'rdp_pos_business_day_close', '23:59' );
		$payment_methods = get_option( 'rdp_pos_payment_methods', array(
			'bank_transfer' => __( 'Bank transfer', 'rdp-pos-connector' ),
			'other' => __( 'Other', 'rdp-pos-connector' ),
		) );
		$payment_methods = is_array( $payment_methods ) ? $payment_methods : array();
		$document_settings = RDP_POS_Settings_Controller::get_document_settings();
		$company_name = (string) get_option( 'rdp_pos_company_name', '' );
		$barcode_mode = (string) get_option( 'rdp_pos_barcode_prefix_mode', 'category_id' );
		$generation_target = (string) get_option( 'rdp_pos_barcode_generation_target', 'sku' );
		$barcode_length = absint( get_option( 'rdp_pos_barcode_length', 13 ) );
		$barcode_prefixes = get_option( 'rdp_pos_barcode_prefixes', array() );
		$barcode_prefixes = is_array( $barcode_prefixes ) ? $barcode_prefixes : array();
		$current_customer_label = '';
		if ( $customer ) {
			$name = trim( $customer->get_first_name() . ' ' . $customer->get_last_name() );
			$user = get_user_by( 'id', $customer_id );
			$name = '' !== $name ? $name : ( $user ? $user->display_name : $customer->get_email() );
			$current_customer_label = $customer->get_email() ? $name . ' (' . $customer->get_email() . ')' : $name;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RDP POS Settings', 'rdp-pos-connector' ); ?></h1>
			<?php if ( 'saved' === $notice ) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'POS settings saved.', 'rdp-pos-connector' ); ?></p></div><?php elseif ( 'invalid_customer' === $notice ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'That customer ID could not be found. No settings were changed.', 'rdp-pos-connector' ); ?></p></div><?php elseif ( 'woocommerce_unavailable' === $notice ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'WooCommerce must be active to validate a default customer.', 'rdp-pos-connector' ); ?></p></div><?php elseif ( 'invalid_close_time' === $notice ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'Enter a valid business-day closing time.', 'rdp-pos-connector' ); ?></p></div><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rdp_pos_save_settings" />
				<input type="hidden" name="settings_tab" id="rdp-pos-settings-tab-value" value="identity" />
				<?php wp_nonce_field( 'rdp_pos_save_settings' ); ?>
				<nav class="rdp-pos-tabs" role="tablist" aria-label="<?php esc_attr_e( 'POS settings sections', 'rdp-pos-connector' ); ?>">
					<?php foreach ( array( 'identity' => __( 'Store Identity', 'rdp-pos-connector' ), 'operation' => __( 'POS Operation', 'rdp-pos-connector' ), 'receipts' => __( 'Receipts', 'rdp-pos-connector' ), 'picking' => __( 'Picking Notes', 'rdp-pos-connector' ), 'barcodes' => __( 'Barcodes', 'rdp-pos-connector' ) ) as $tab_id => $tab_label ) : ?>
					<button type="button" role="tab" aria-selected="<?php echo 'identity' === $tab_id ? 'true' : 'false'; ?>" aria-controls="rdp-pos-panel-<?php echo esc_attr( $tab_id ); ?>" id="rdp-pos-tab-<?php echo esc_attr( $tab_id ); ?>"><?php echo esc_html( $tab_label ); ?></button>
					<?php endforeach; ?>
				</nav>
				<section class="rdp-pos-tab-panel" role="tabpanel" id="rdp-pos-panel-identity" aria-labelledby="rdp-pos-tab-identity">
				<h2><?php esc_html_e( 'Store identity', 'rdp-pos-connector' ); ?></h2>
				<table class="form-table"><tbody><tr><th scope="row"><label for="rdp-pos-company-name"><?php esc_html_e( 'Company name', 'rdp-pos-connector' ); ?></label></th><td><input id="rdp-pos-company-name" name="documents[company_name]" type="text" class="regular-text" maxlength="120" value="<?php echo esc_attr( $company_name ); ?>" /><p class="description"><?php esc_html_e( 'Printed at the top of POS receipts and picking notes.', 'rdp-pos-connector' ); ?></p></td></tr></tbody></table>
				<table class="form-table"><tbody><tr>
					<th scope="row"><label for="rdp-pos-customer-search"><?php esc_html_e( 'Default customer', 'rdp-pos-connector' ); ?></label></th>
					<td>
					<input type="hidden" id="rdp-pos-default-customer" name="default_customer_id" value="<?php echo esc_attr( $customer_id ); ?>" />
					<label class="screen-reader-text" for="rdp-pos-customer-search"><?php esc_html_e( 'Search customers', 'rdp-pos-connector' ); ?></label>
					<input id="rdp-pos-customer-search" type="search" class="regular-text" placeholder="<?php esc_attr_e( 'Type a customer name or email', 'rdp-pos-connector' ); ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="rdp-pos-customer-results" />
					<button type="button" class="button" id="rdp-pos-use-walk-in"><?php esc_html_e( 'Use store walk-in', 'rdp-pos-connector' ); ?></button>
					<div id="rdp-pos-customer-results" role="listbox" aria-label="<?php esc_attr_e( 'Matching customers', 'rdp-pos-connector' ); ?>" hidden style="max-height: 280px; max-width: 600px; overflow-y: auto; margin-top: 6px; border: 1px solid #c3c4c7; background: #fff;">
						<p id="rdp-pos-customer-status" class="description" style="padding: 0 12px;"></p>
					</div>
					<p class="description"><?php esc_html_e( 'Type to find a registered WooCommerce customer. The selected customer is shown below.', 'rdp-pos-connector' ); ?></p>
					<p id="rdp-pos-current-customer"><?php echo esc_html( 0 === $customer_id ? __( 'Current customer: Store walk-in / no registered customer', 'rdp-pos-connector' ) : sprintf(
						/* translators: %s: customer name. */
						__( 'Current customer: %s', 'rdp-pos-connector' ), $current_customer_label ) ); ?></p></td>
				</tr></tbody></table>
				<?php submit_button( __( 'Save Store Identity', 'rdp-pos-connector' ) ); ?>
				</section>
				<section class="rdp-pos-tab-panel" role="tabpanel" id="rdp-pos-panel-operation" aria-labelledby="rdp-pos-tab-operation" hidden>
				<table class="form-table"><tbody><tr>
					<th scope="row"><label for="rdp-pos-business-day-close"><?php esc_html_e( 'Business-day closing time', 'rdp-pos-connector' ); ?></label></th>
					<td><input id="rdp-pos-business-day-close" name="business_day_close" type="time" value="<?php echo esc_attr( $business_day_close ); ?>" required />
					<p class="description"><?php esc_html_e( 'Parked baskets are deleted at this time, using the WordPress site timezone.', 'rdp-pos-connector' ); ?></p></td>
				</tr></tbody></table>
				<h2><?php esc_html_e( 'POS operation', 'rdp-pos-connector' ); ?></h2>
				<table class="form-table"><tbody>
				<tr><th scope="row"><?php esc_html_e( 'Adjusted prices', 'rdp-pos-connector' ); ?></th><td><label><input type="checkbox" name="price_override_allow_advanced_discounts" value="1" <?php checked( get_option( 'rdp_pos_price_override_allow_advanced_discounts', '0' ), '1' ); ?> /> <?php esc_html_e( 'Allow RDP Advanced Discounts on manually adjusted items', 'rdp-pos-connector' ); ?></label><p class="description"><?php esc_html_e( 'By default, adjusted items do not qualify for automatic RDP offers. Explicit coupons and manual discounts still follow their normal rules.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Staff sign-in at app startup', 'rdp-pos-connector' ); ?></th><td><label><input type="checkbox" name="require_staff_login" value="1" <?php checked( get_option( 'rdp_pos_require_staff_login', '0' ), '1' ); ?> /> <?php esc_html_e( 'Require staff sign-in whenever the POS app opens', 'rdp-pos-connector' ); ?></label><p class="description"><?php esc_html_e( 'When enabled, each sign-in is recorded with the staff member, device and time. This does not track working hours.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><label for="rdp-pos-brand-source">Brand source for POS tiles</label></th><td><select id="rdp-pos-brand-source" name="brand_source"><option value="auto" <?php selected( get_option( 'rdp_pos_brand_source', 'auto' ), 'auto' ); ?>>Use WooCommerce Brands when available; otherwise use the Brand product attribute</option><option value="native" <?php selected( get_option( 'rdp_pos_brand_source', 'auto' ), 'native' ); ?>>WooCommerce Brand taxonomies only</option><option value="attribute" <?php selected( get_option( 'rdp_pos_brand_source', 'auto' ), 'attribute' ); ?>>Brand product attribute only</option><option value="both" <?php selected( get_option( 'rdp_pos_brand_source', 'auto' ), 'both' ); ?>>Show both sources</option></select><p class="description">Automatic mode avoids duplicate-looking brand tiles by preferring WooCommerce Brands and falling back to the product attribute when no WooCommerce Brand taxonomy exists.</p></td></tr>
				<tr><th scope="row"><label for="rdp-pos-staff-login-mode"><?php esc_html_e( 'Staff selection on the POS', 'rdp-pos-connector' ); ?></label></th><td><select id="rdp-pos-staff-login-mode" name="staff_login_mode"><option value="staff_code" <?php selected( get_option( 'rdp_pos_staff_login_mode', 'staff_code' ), 'staff_code' ); ?>><?php esc_html_e( 'Enter four-digit staff ID', 'rdp-pos-connector' ); ?></option><option value="dropdown" <?php selected( get_option( 'rdp_pos_staff_login_mode', 'staff_code' ), 'dropdown' ); ?>><?php esc_html_e( 'Choose staff member from a list', 'rdp-pos-connector' ); ?></option></select><p class="description"><?php esc_html_e( 'Both options require the staff member’s six-digit PIN. IDs are generated automatically unless manual assignment is enabled on the Staff page.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Payment methods', 'rdp-pos-connector' ); ?></th><td><p><?php esc_html_e( 'Cash and Card are always available. Add other tender labels here; the selected label is saved on the POS order.', 'rdp-pos-connector' ); ?></p>
				<?php foreach ( $payment_methods as $method_id => $method_label ) : ?><label style="display:block;margin:6px 0"><input type="checkbox" name="payment_methods[<?php echo esc_attr( $method_id ); ?>][enabled]" value="1" checked="checked" /> <input type="hidden" name="payment_methods[<?php echo esc_attr( $method_id ); ?>][label]" value="<?php echo esc_attr( $method_label ); ?>" /> <?php echo esc_html( $method_label ); ?></label><?php endforeach; ?>
				<label><?php esc_html_e( 'Add payment method', 'rdp-pos-connector' ); ?> <input type="text" name="new_payment_method" maxlength="40" placeholder="<?php esc_attr_e( 'e.g. Big Smiles', 'rdp-pos-connector' ); ?>" /></label></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Save POS Operation', 'rdp-pos-connector' ) ); ?>
				</section>
				<section class="rdp-pos-tab-panel" role="tabpanel" id="rdp-pos-panel-receipts" aria-labelledby="rdp-pos-tab-receipts" hidden>
				<h2><?php esc_html_e( 'Receipt contents', 'rdp-pos-connector' ); ?></h2>
				<p><?php esc_html_e( 'These settings apply to receipts shared from all paired tills.', 'rdp-pos-connector' ); ?></p>
				<table class="form-table"><tbody>
				<?php foreach ( array( 'show_customer' => __( 'Customer name and contact details', 'rdp-pos-connector' ), 'show_cashier' => __( 'Staff member who completed the sale', 'rdp-pos-connector' ), 'show_sku' => __( 'Product SKU', 'rdp-pos-connector' ), 'show_vat' => __( 'VAT included breakdown', 'rdp-pos-connector' ) ) as $field => $label ) : ?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><label><input type="checkbox" name="documents[receipt_<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( $document_settings['receipt'][ $field ] ); ?> /> <?php esc_html_e( 'Show on receipt', 'rdp-pos-connector' ); ?></label></td></tr>
				<?php endforeach; ?>
				<tr><th scope="row"><label for="rdp-pos-receipt-paper-size"><?php esc_html_e( 'Paper size', 'rdp-pos-connector' ); ?></label></th><td><?php $this->paper_size_select( 'documents[receipt_paper_size]', 'rdp-pos-receipt-paper-size', $document_settings['receipt']['paper_size'] ); ?></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Save Receipts', 'rdp-pos-connector' ) ); ?>
				</section>
				<section class="rdp-pos-tab-panel" role="tabpanel" id="rdp-pos-panel-picking" aria-labelledby="rdp-pos-tab-picking" hidden>
				<h2><?php esc_html_e( 'Picking note contents', 'rdp-pos-connector' ); ?></h2>
				<p><?php esc_html_e( 'Product name and quantity are always included. These settings apply to all paired tills.', 'rdp-pos-connector' ); ?></p>
				<table class="form-table"><tbody>
				<?php foreach ( array( 'show_customer' => __( 'Customer name', 'rdp-pos-connector' ), 'show_address' => __( 'Customer address', 'rdp-pos-connector' ), 'show_order_number' => __( 'WooCommerce order number', 'rdp-pos-connector' ), 'show_shipping_method' => __( 'Shipping method', 'rdp-pos-connector' ), 'show_sku' => __( 'Product SKU', 'rdp-pos-connector' ), 'show_rdp_discounts' => __( 'RDP Advanced Discounts', 'rdp-pos-connector' ) ) as $field => $label ) : ?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><label><input type="checkbox" name="documents[picking_<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( $document_settings['picking_note'][ $field ] ); ?> /> <?php esc_html_e( 'Show on picking note', 'rdp-pos-connector' ); ?></label></td></tr>
				<?php endforeach; ?>
				<tr><th scope="row"><?php esc_html_e( 'Barcode graphic', 'rdp-pos-connector' ); ?></th><td><label><input type="checkbox" name="documents[picking_show_barcode]" value="1" <?php checked( $document_settings['picking_note']['show_barcode'] ); ?> /> <?php esc_html_e( 'Print the scannable barcode on picking notes', 'rdp-pos-connector' ); ?></label><p class="description"><?php esc_html_e( 'Applies to every picking note size. The product SKU remains controlled by its separate option above.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><label for="rdp-pos-picking-paper-size"><?php esc_html_e( 'Paper size', 'rdp-pos-connector' ); ?></label></th><td><?php $this->paper_size_select( 'documents[picking_paper_size]', 'rdp-pos-picking-paper-size', $document_settings['picking_note']['paper_size'] ); ?></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Save Picking Notes', 'rdp-pos-connector' ) ); ?>
				</section>
				<section class="rdp-pos-tab-panel" role="tabpanel" id="rdp-pos-panel-barcodes" aria-labelledby="rdp-pos-tab-barcodes" hidden>
				<h2><?php esc_html_e( 'Barcode configuration', 'rdp-pos-connector' ); ?></h2>
				<table class="form-table"><tbody>
				<tr><th scope="row"><label for="rdp-pos-barcode-source"><?php esc_html_e( 'Barcode source for scanning and documents', 'rdp-pos-connector' ); ?></label></th><td><select id="rdp-pos-barcode-source" name="documents[barcode_source]"><option value="sku" <?php selected( $document_settings['picking_note']['barcode_source'], 'sku' ); ?>><?php esc_html_e( 'WooCommerce SKU', 'rdp-pos-connector' ); ?></option><option value="meta" <?php selected( $document_settings['picking_note']['barcode_source'], 'meta' ); ?>><?php esc_html_e( 'Product metadata', 'rdp-pos-connector' ); ?></option></select><p class="description"><?php esc_html_e( 'The same selected source is sent to the app catalog for barcode scanning.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><label for="rdp-pos-barcode-meta-key"><?php esc_html_e( 'Barcode metadata key', 'rdp-pos-connector' ); ?></label></th><td><input id="rdp-pos-barcode-meta-key" name="documents[barcode_meta_key]" type="text" class="regular-text" value="<?php echo esc_attr( $document_settings['picking_note']['barcode_meta_key'] ); ?>" /><p class="description"><?php esc_html_e( 'Use the metadata key your barcode extension stores on WooCommerce products.', 'rdp-pos-connector' ); ?></p></td></tr>
				</tbody></table>
				<h2><?php esc_html_e( 'Automatic barcode generation', 'rdp-pos-connector' ); ?></h2>
				<p><?php esc_html_e( 'Creates a unique code when a product is saved without a value in the selected destination. Existing codes are never overwritten.', 'rdp-pos-connector' ); ?></p>
				<table class="form-table"><tbody>
				<tr><th scope="row"><?php esc_html_e( 'Generate automatically', 'rdp-pos-connector' ); ?></th><td><label><input type="checkbox" name="documents[auto_barcode_enabled]" value="1" <?php checked( get_option( 'rdp_pos_auto_barcode_enabled', '0' ), '1' ); ?> /> <?php esc_html_e( 'Generate on WooCommerce product save', 'rdp-pos-connector' ); ?></label></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Generated code destination', 'rdp-pos-connector' ); ?></th><td><label><input type="radio" name="documents[barcode_generation_target]" value="sku" <?php checked( $generation_target, 'sku' ); ?> /> <?php esc_html_e( 'WooCommerce SKU field', 'rdp-pos-connector' ); ?></label><br /><label><input type="radio" name="documents[barcode_generation_target]" value="meta" <?php checked( $generation_target, 'meta' ); ?> /> <?php echo esc_html( sprintf(
					/* translators: %s: barcode metadata key. */
					__( 'Product metadata field (%s)', 'rdp-pos-connector' ), $document_settings['picking_note']['barcode_meta_key'] ) ); ?></label><p class="description"><?php esc_html_e( 'Set the metadata key above to the field used by your barcode plugin. The generated code destination is separate from the source the POS reads when scanning.', 'rdp-pos-connector' ); ?></p></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Prefix mode', 'rdp-pos-connector' ); ?></th><td><label><input type="radio" name="documents[barcode_prefix_mode]" value="category_id" <?php checked( $barcode_mode, 'category_id' ); ?> /> <?php esc_html_e( 'Use category ID as prefix', 'rdp-pos-connector' ); ?></label><br /><label><input type="radio" name="documents[barcode_prefix_mode]" value="user_defined" <?php checked( $barcode_mode, 'user_defined' ); ?> /> <?php esc_html_e( 'Use user-defined prefixes', 'rdp-pos-connector' ); ?></label></td></tr>
				<tr><th scope="row"><label for="rdp-pos-barcode-length"><?php esc_html_e( 'Code length', 'rdp-pos-connector' ); ?></label></th><td><input id="rdp-pos-barcode-length" name="documents[barcode_length]" type="number" min="8" max="20" value="<?php echo esc_attr( $barcode_length ); ?>" /></td></tr>
				<tr id="rdp-pos-user-prefixes-row" <?php echo 'user_defined' === $barcode_mode ? '' : 'style="display:none"'; ?>><th scope="row"><?php esc_html_e( 'User-defined prefixes', 'rdp-pos-connector' ); ?></th><td><p class="description"><?php esc_html_e( 'Enter alphanumeric prefixes for categories. Leave blank to skip. These fields appear only when user-defined prefixes are selected.', 'rdp-pos-connector' ); ?></p><table class="widefat striped" style="max-width:600px"><thead><tr><th><?php esc_html_e( 'Category', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Prefix', 'rdp-pos-connector' ); ?></th></tr></thead><tbody>
				<?php $categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ); if ( ! is_wp_error( $categories ) ) : foreach ( $categories as $category ) : ?><tr><td><?php echo esc_html( $category->name . ' (ID: ' . $category->term_id . ')' ); ?></td><td><input name="documents[barcode_prefixes][<?php echo absint( $category->term_id ); ?>]" value="<?php echo esc_attr( isset( $barcode_prefixes[ $category->term_id ] ) ? $barcode_prefixes[ $category->term_id ] : '' ); ?>" maxlength="12" /></td></tr><?php endforeach; endif; ?>
				</tbody></table></td></tr></tbody></table>
				<?php submit_button( __( 'Save Barcodes', 'rdp-pos-connector' ) ); ?>
				</section>
			</form>
		</div>
		<?php
	}

	/** Render the shared document paper-size choice. */
	private function paper_size_select( $name, $id, $selected_size ) {
		?>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
			<option value="a4" <?php selected( $selected_size, 'a4' ); ?>><?php esc_html_e( 'A4', 'rdp-pos-connector' ); ?></option>
			<option value="a5" <?php selected( $selected_size, 'a5' ); ?>><?php esc_html_e( 'A5', 'rdp-pos-connector' ); ?></option>
			<option value="roll80" <?php selected( $selected_size, 'roll80' ); ?>><?php esc_html_e( '80 mm receipt roll', 'rdp-pos-connector' ); ?></option>
		</select>
		<?php
	}

	/** Create a one-time pairing code and display it once. */
	public function create_pairing() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS devices.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_create_pairing' );
		$name = isset( $_POST['device_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['device_name'] ) ) ) : '';
		$name = '' === $name ? __( 'POS device', 'rdp-pos-connector' ) : substr( $name, 0, 120 );
		if ( ! $this->issue_pairing_code( $name ) ) {
			wp_die( esc_html__( 'The pairing code could not be created. Please try again.', 'rdp-pos-connector' ), 500 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-devices&pairing=created' ) );
		exit;
	}

	/** Issue a fresh code that restores an existing device record. */
	public function repair_device() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS devices.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_repair_device' );
		$uuid = isset( $_POST['device_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['device_uuid'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) ) {
			wp_die( esc_html__( 'The selected device is invalid.', 'rdp-pos-connector' ), 400 );
		}
		$device = RDP_POS_Device_Store::get_device( $uuid );
		if ( ! $device || ! $this->issue_pairing_code( $device->device_name, $device->device_uuid ) ) {
			wp_die( esc_html__( 'A re-pairing code could not be created for that device.', 'rdp-pos-connector' ), 500 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-devices&pairing=recovery' ) );
		exit;
	}

	/** Store a one-time code hash and retain the code briefly for one-time display. */
	private function issue_pairing_code( $name, $device_uuid = null ) {
		if ( $device_uuid ) {
			RDP_POS_Device_Store::delete_pending_device_pairings( $device_uuid );
		}
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$code = '';
		for ( $index = 0; $index < 8; $index++ ) {
			$code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
		}
		$expiry = gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS );
		$hash = hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
		if ( ! RDP_POS_Device_Store::create_pairing( $hash, $name, get_current_user_id(), $expiry, $device_uuid ) ) {
			return false;
		}
		set_transient( 'rdp_pos_pairing_notice_' . get_current_user_id(), array( 'name' => $name, 'code' => $code, 'expires' => $expiry ), 5 * MINUTE_IN_SECONDS );
		return true;
	}

	/** Revoke a device from a CSRF-protected Admin action. */
	public function revoke_device() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS devices.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_revoke_device' );
		$uuid = isset( $_POST['device_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['device_uuid'] ) ) : '';
		if ( preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) ) {
			RDP_POS_Device_Store::revoke_device( $uuid );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-devices' ) );
		exit;
	}

	/** Permanently remove a revoked device and its token history. */
	public function delete_device() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage POS devices.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_delete_device' );
		$uuid = isset( $_POST['device_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['device_uuid'] ) ) : '';
		if ( preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) ) {
			RDP_POS_Device_Store::delete_revoked_device( $uuid );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-devices&show_revoked=1' ) );
		exit;
	}

	/** Reset the PIN-attempt lockout for one paired till. */
	public function reset_pin_lockout() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to reset POS PIN lockouts.', 'rdp-pos-connector' ), 403 );
		}
		check_admin_referer( 'rdp_pos_reset_pin_lockout' );
		$uuid = isset( $_POST['device_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['device_uuid'] ) ) : '';
		if ( preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) ) {
			RDP_POS_Device_Store::clear_pin_lockout( $uuid );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rdp-pos-devices' ) );
		exit;
	}

	/** Render one-time code and registered-device list. */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = 'rdp_pos_pairing_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
		}
		$show_revoked = isset( $_GET['show_revoked'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['show_revoked'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display preference only.
		$pairing_type = isset( $_GET['pairing'] ) ? sanitize_key( wp_unslash( $_GET['pairing'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display preference only.
		$devices      = RDP_POS_Device_Store::get_devices( $show_revoked );
		$toggle_url   = add_query_arg( 'show_revoked', $show_revoked ? '0' : '1', admin_url( 'admin.php?page=rdp-pos-devices' ) );
		?>
		<div class="wrap rdp-pos-device-page">
			<div class="rdp-pos-screen-heading"><div><p class="rdp-pos-eyebrow"><?php esc_html_e( 'HARDWARE', 'rdp-pos-connector' ); ?></p><h1><?php esc_html_e( 'Devices', 'rdp-pos-connector' ); ?></h1><p><?php esc_html_e( 'Register tills, restore a pairing or manage access to the store.', 'rdp-pos-connector' ); ?></p></div><span class="rdp-pos-heading-count"><?php echo esc_html( sprintf(
				/* translators: %d: number of paired devices. */
				_n( '%d paired device', '%d paired devices', count( array_filter( $devices, static function ( $row ) { return 'active' === $row->status; } ) ), 'rdp-pos-connector' ), count( array_filter( $devices, static function ( $row ) { return 'active' === $row->status; } ) ) ) ); ?></span></div>
			<p class="rdp-pos-page-help"><?php esc_html_e( 'Pairing codes are shown once and expire after 10 minutes. Re-pairing replaces the old device tokens while keeping the device record.', 'rdp-pos-connector' ); ?></p>
			<form class="rdp-pos-register-device" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rdp_pos_create_pairing" />
				<?php wp_nonce_field( 'rdp_pos_create_pairing' ); ?>
				<label for="rdp-pos-device-name"><?php esc_html_e( 'Device name', 'rdp-pos-connector' ); ?></label>
				<input id="rdp-pos-device-name" name="device_name" type="text" maxlength="120" required />
				<?php submit_button( __( 'Register new device', 'rdp-pos-connector' ) ); ?>
			</form>
			<?php if ( $notice ) : ?>
			<div class="notice notice-success"><p><?php echo esc_html( sprintf( 'recovery' === $pairing_type ?
				/* translators: 1: device name, 2: UTC expiry time. */
				__( 'Re-pair code for %1$s (expires at %2$s UTC):', 'rdp-pos-connector' ) :
				/* translators: 1: device name, 2: UTC expiry time. */
				__( 'Pairing code for %1$s (expires at %2$s UTC):', 'rdp-pos-connector' ), $notice['name'], $notice['expires'] ) ); ?> <code style="font-size:20px;letter-spacing:.12em"><?php echo esc_html( substr( $notice['code'], 0, 4 ) . '-' . substr( $notice['code'], 4 ) ); ?></code></p></div>
			<?php endif; ?>
			<div class="rdp-pos-section-heading"><div><h2><?php esc_html_e( 'Registered devices', 'rdp-pos-connector' ); ?></h2><p><?php esc_html_e( 'View connection status, app version and pairing controls.', 'rdp-pos-connector' ); ?></p></div><a class="rdp-pos-secondary-link" href="<?php echo esc_url( $toggle_url ); ?>"><?php echo $show_revoked ? esc_html__( 'Hide revoked devices', 'rdp-pos-connector' ) : esc_html__( 'Show revoked devices', 'rdp-pos-connector' ); ?></a></div>
			<div class="rdp-pos-device-table-card"><div class="rdp-pos-table-scroll"><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Name', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Platform', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'App version', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Status', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Registered', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Last connection', 'rdp-pos-connector' ); ?></th><th><?php esc_html_e( 'Action', 'rdp-pos-connector' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $devices ) ) : ?><tr><td colspan="7"><?php echo $show_revoked ? esc_html__( 'No devices found.', 'rdp-pos-connector' ) : esc_html__( 'No active devices registered.', 'rdp-pos-connector' ); ?></td></tr><?php else : foreach ( $devices as $device ) : ?>
				<tr><td><?php echo esc_html( $device->device_name ); ?></td><td><?php echo esc_html( $device->platform ); ?></td><td><?php echo esc_html( $device->app_version ); ?></td><td><?php echo esc_html( $device->status ); ?></td><td><?php echo esc_html( $device->created_at ); ?></td><td><?php echo esc_html( $device->last_seen_at ? $device->last_seen_at : '—' ); ?></td><td>
				<form style="display:inline-block;margin-right:6px" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="rdp_pos_repair_device" /><input type="hidden" name="device_uuid" value="<?php echo esc_attr( $device->device_uuid ); ?>" /><?php wp_nonce_field( 'rdp_pos_repair_device' ); ?><button class="button" type="submit"><?php esc_html_e( 'Generate re-pair code', 'rdp-pos-connector' ); ?></button></form>
				<?php if ( ! empty( $device->pin_failed_attempts ) || ! empty( $device->pin_requires_reset ) ) : ?><form style="display:inline-block;margin-right:6px" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="rdp_pos_reset_pin_lockout" /><input type="hidden" name="device_uuid" value="<?php echo esc_attr( $device->device_uuid ); ?>" /><?php wp_nonce_field( 'rdp_pos_reset_pin_lockout' ); ?><button class="button" type="submit"><?php esc_html_e( 'Reset PIN lockout', 'rdp-pos-connector' ); ?></button></form><?php endif; ?>
				<?php if ( 'active' === $device->status ) : ?><form style="display:inline-block" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="rdp_pos_revoke_device" /><input type="hidden" name="device_uuid" value="<?php echo esc_attr( $device->device_uuid ); ?>" /><?php wp_nonce_field( 'rdp_pos_revoke_device' ); ?><button class="button" type="submit"><?php esc_html_e( 'Revoke', 'rdp-pos-connector' ); ?></button></form><?php else : ?><form style="display:inline-block" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="rdp_pos_delete_device" /><input type="hidden" name="device_uuid" value="<?php echo esc_attr( $device->device_uuid ); ?>" /><?php wp_nonce_field( 'rdp_pos_delete_device' ); ?><button class="button button-link-delete" type="submit"><?php esc_html_e( 'Delete record', 'rdp-pos-connector' ); ?></button></form><?php endif; ?>
				</td></tr>
			<?php endforeach; endif; ?>
			</tbody></table></div></div>
		</div>
		<?php
	}
}
