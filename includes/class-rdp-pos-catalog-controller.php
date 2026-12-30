<?php
/**
 * POS catalog API.
 *
 * @package RDP_POS_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated, paginated WooCommerce catalog reads. */
final class RDP_POS_Catalog_Controller {
	/** @var array|null */
	private $discount_taxonomies = null;
	/** @var RDP_POS_Pairing_Controller */
	private $device_auth;

	public function __construct() {
		$this->device_auth = new RDP_POS_Pairing_Controller();
	}

	public function register_routes() {
		register_rest_route(
			'rdp-pos/v1',
			'/catalog/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_products' ),
				'permission_callback' => array( $this, 'authorize_device' ),
				'args'                => array(
					'page'     => array( 'default' => 1, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_page' ) ),
					'per_page' => array( 'default' => 50, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_per_page' ) ),
				),
			)
		);
		register_rest_route(
			'rdp-pos/v1',
			'/catalog/stock-snapshot',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_stock_snapshot' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			)
		);
		register_rest_route(
			'rdp-pos/v1',
			'/catalog/brands',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_brands' ),
				'permission_callback' => array( $this, 'authorize_device' ),
			)
		);
		register_rest_route(
			'rdp-pos/v1',
			'/catalog/products/(?P<product_id>\d+)/variations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_variations' ),
				'permission_callback' => array( $this, 'authorize_device' ),
				'args'                => array(
					'product_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'page'       => array( 'default' => 1, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_page' ) ),
					'per_page'   => array( 'default' => 50, 'sanitize_callback' => 'absint', 'validate_callback' => array( $this, 'validate_per_page' ) ),
				),
			)
		);
	}

	public function authorize_device( $request ) {
		return $this->device_auth->authorize_device( $request );
	}

	public function validate_page( $value ) {
		return is_numeric( $value ) && (int) $value >= 1;
	}

	public function validate_per_page( $value ) {
		return is_numeric( $value ) && (int) $value >= 1 && (int) $value <= 100;
	}

	/** Return product brand terms used by the app's optional brand tiles. */
	public function get_brands() {
		$taxonomies = $this->discount_taxonomies();
		foreach ( (array) get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			$label = isset( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : '';
			if ( false !== stripos( $taxonomy->name, 'brand' ) || false !== stripos( $label, 'brand' ) ) {
				$taxonomies[] = $taxonomy->name;
			}
		}
		$taxonomies = array_values( array_unique( array_filter( $taxonomies, 'taxonomy_exists' ) ) );
		$native_brands = array();
		$attribute_brands = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( 0 === strpos( $taxonomy, 'pa_' ) ) $attribute_brands[] = $taxonomy;
			else $native_brands[] = $taxonomy;
		}
		$brand_source = sanitize_key( get_option( 'rdp_pos_brand_source', 'auto' ) );
		if ( 'native' === $brand_source ) $taxonomies = $native_brands;
		elseif ( 'attribute' === $brand_source ) $taxonomies = $attribute_brands;
		elseif ( 'both' === $brand_source ) $taxonomies = array_merge( $native_brands, $attribute_brands );
		else {
			$native_with_terms = array_filter( $native_brands, static function ( $taxonomy ) { $terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 1 ) ); return ! is_wp_error( $terms ) && ! empty( $terms ); } );
			$taxonomies = $native_with_terms ? $native_brands : $attribute_brands;
		}
		$items = array();
		foreach ( $taxonomies as $taxonomy ) {
			$taxonomy_object = get_taxonomy( $taxonomy );
			$label = $taxonomy_object && isset( $taxonomy_object->labels->name ) ? $taxonomy_object->labels->name : $taxonomy;
			$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true ) );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$items[] = array(
					'taxonomy' => sanitize_key( $taxonomy ),
					'taxonomy_label' => wp_strip_all_tags( (string) $label ),
					'id' => (int) $term->term_id,
					'name' => wp_strip_all_tags( (string) $term->name ),
					'image_url' => $this->term_image_url( $term ),
				);
			}
		}
		return rest_ensure_response( array( 'items' => $items, 'synced_at' => gmdate( 'c' ) ) );
	}

	/** Resolve common term-image metadata used by WooCommerce brand plugins. */
	private function term_image_url( $term ) {
		$keys = array( 'thumbnail_id', 'image_id', 'brand_image_id', 'brand_image', 'image', 'thumbnail' );
		foreach ( $keys as $key ) {
			$value = get_term_meta( (int) $term->term_id, $key, true );
			if ( is_array( $value ) ) $value = isset( $value['url'] ) ? $value['url'] : ( isset( $value['src'] ) ? $value['src'] : ( isset( $value['id'] ) ? $value['id'] : '' ) );
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$url = wp_get_attachment_image_url( (int) $value, 'woocommerce_thumbnail' );
				if ( $url ) return esc_url_raw( $url );
			} elseif ( is_string( $value ) && preg_match( '#^https?://#i', $value ) ) {
				return esc_url_raw( $value );
			}
		}
		return null;
	}

	/** Return one page of purchasable variations for a published parent product. */
	public function get_variations( $request ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$parent = wc_get_product( (int) $request->get_param( 'product_id' ) );
		if ( ! $parent || 'variable' !== $parent->get_type() || 'publish' !== $parent->get_status() ) {
			return new WP_Error( 'rdp_pos_product_not_found', __( 'This variable product is unavailable.', 'rdp-pos-connector' ), array( 'status' => 404 ) );
		}
		$page       = max( 1, (int) $request->get_param( 'page' ) );
		$per_page   = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$ids        = array_values( array_map( 'intval', $parent->get_children() ) );
		$total      = count( $ids );
		$page_ids   = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
		$variations = array();
		foreach ( $page_ids as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_purchasable() || 'publish' !== $variation->get_status() ) {
				continue;
			}
			$attributes = array();
			foreach ( $variation->get_attributes() as $attribute => $value ) {
				$label = wc_attribute_label( $attribute, $parent );
				if ( taxonomy_exists( $attribute ) ) {
					$term = get_term_by( 'slug', $value, $attribute );
					if ( $term && ! is_wp_error( $term ) ) {
						$value = $term->name;
					}
				}
				$attributes[ wp_strip_all_tags( $label ) ] = wp_strip_all_tags( (string) $value );
			}
			$image_id = $variation->get_image_id() ? $variation->get_image_id() : $parent->get_image_id();
			$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
			$variations[] = array(
				'id'             => $variation->get_id(),
				'parent_id'      => $parent->get_id(),
				'name'           => wp_strip_all_tags( $variation->get_name() ),
				'attributes'     => $attributes,
				'sku'            => (string) $variation->get_sku(),
				'barcode'        => $this->barcode_for_product( $variation ),
				'tax_class'      => (string) $variation->get_tax_class(),
				'tax_status'     => (string) $variation->get_tax_status(),
				'price'          => $this->stored_price( $variation, '_price' ),
				'regular_price'  => $this->stored_price( $variation, '_regular_price' ),
				'role_prices'    => $this->role_prices_for_product( $variation ),
				'stock_status'   => (string) $variation->get_stock_status(),
				'stock_quantity' => $variation->get_stock_quantity(),
				'image_url'      => $image ? esc_url_raw( $image ) : null,
				'currency'       => get_woocommerce_currency(),
			);
		}
		return rest_ensure_response( array(
			'items'       => $variations,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
		) );
	}

	public function get_products( $request ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$result   = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => $per_page,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'return'  => 'objects',
				'paginate'=> true,
				'type'    => array( 'simple', 'variable' ),
			)
		);
		$items = array();
		foreach ( $result->products as $product ) {
			$image_id = $product->get_image_id();
			$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
			$items[]  = array(
				'id'            => $product->get_id(),
				'type'          => $product->get_type(),
				'name'          => wp_strip_all_tags( $product->get_name() ),
				'sku'           => (string) $product->get_sku(),
				'barcode'       => $this->barcode_for_product( $product ),
				'tax_class'     => (string) $product->get_tax_class(),
				'tax_status'    => (string) $product->get_tax_status(),
				'price'         => $this->stored_price( $product, '_price' ),
				'regular_price' => $this->stored_price( $product, '_regular_price' ),
				'role_prices'   => $this->role_prices_for_product( $product ),
				'sale_price'    => $this->stored_price( $product, '_sale_price' ),
				'stock_status'  => (string) $product->get_stock_status(),
				'stock_quantity'=> $product->get_stock_quantity(),
				'image_url'     => $image ? esc_url_raw( $image ) : null,
				'categories'    => $this->discount_categories( $product ),
				'role_control_categories' => array_values( array_map( 'absint', (array) $product->get_category_ids() ) ),
				'taxonomy_terms' => $this->discount_taxonomy_terms( $product ),
				'currency'      => get_woocommerce_currency(),
			);
		}
		$response = rest_ensure_response(
			array(
				'items'      => $items,
				'page'       => $page,
				'per_page'   => $per_page,
				'total'      => (int) $result->total,
				'total_pages'=> (int) $result->max_num_pages,
			)
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/** Return a compact stock-only snapshot so tills do not page through the full catalog. */
	public function get_stock_snapshot() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'rdp_pos_woocommerce_unavailable', __( 'WooCommerce is unavailable.', 'rdp-pos-connector' ), array( 'status' => 503 ) );
		}
		$products = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => -1,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'return'   => 'objects',
				'paginate' => false,
				'type'     => array( 'simple', 'variable' ),
			)
		);
		$items = array();
		foreach ( (array) $products as $product ) {
			$items[] = array(
				'id'             => (int) $product->get_id(),
				'stock_status'   => (string) $product->get_stock_status(),
				'stock_quantity' => $product->get_stock_quantity(),
			);
		}
		$response = rest_ensure_response( array( 'items' => $items, 'synced_at' => gmdate( 'c' ) ) );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/** Include category ancestors so offline POS rule matching follows WooCommerce inheritance. */
	private function discount_categories( $product ) {
		$categories = array_map( 'absint', (array) $product->get_category_ids() );
		foreach ( $categories as $category_id ) $categories = array_merge( $categories, array_map( 'absint', get_ancestors( $category_id, 'product_cat', 'taxonomy' ) ) );
		return array_values( array_unique( array_filter( $categories ) ) );
	}

	/** Include terms for brand taxonomies referenced by active Advanced Discount rules. */
	private function discount_taxonomy_terms( $product ) {
		$taxonomies = $this->discount_taxonomies();
		$terms = array();
		foreach ( $taxonomies as $taxonomy ) {
			$ids = wp_get_post_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) );
			$terms[ $taxonomy ] = is_wp_error( $ids ) ? array() : array_values( array_map( 'absint', $ids ) );
		}
		return $terms;
	}

	private function discount_taxonomies() {
		if ( null !== $this->discount_taxonomies ) return $this->discount_taxonomies;
		$this->discount_taxonomies = array();
		foreach ( (array) get_object_taxonomies( 'product', 'objects' ) as $taxonomy_object ) {
			$label = isset( $taxonomy_object->labels->name ) ? (string) $taxonomy_object->labels->name : '';
			if ( false !== stripos( $taxonomy_object->name, 'brand' ) || false !== stripos( $label, 'brand' ) ) {
				$this->discount_taxonomies[] = $taxonomy_object->name;
			}
		}
		if ( class_exists( 'RDP_POS_Integration' ) ) {
			$snapshot = RDP_POS_Integration::get_rules_snapshot();
			foreach ( (array) ( $snapshot['rules'] ?? array() ) as $rule ) {
				$taxonomy = isset( $rule['brand_taxonomy'] ) ? sanitize_key( $rule['brand_taxonomy'] ) : '';
				if ( $taxonomy && taxonomy_exists( $taxonomy ) && ( ! empty( $rule['include_brands'] ) || ! empty( $rule['exclude_brands'] ) ) ) $this->discount_taxonomies[] = $taxonomy;
			}
		}
		$role_pricing = RDP_POS_Settings_Controller::get_role_control_pricing();
		$role_taxonomy = isset( $role_pricing['brand_taxonomy'] ) ? sanitize_key( $role_pricing['brand_taxonomy'] ) : '';
		if ( $role_taxonomy && taxonomy_exists( $role_taxonomy ) && ! empty( $role_pricing['brand_rules'] ) ) {
			$this->discount_taxonomies[] = $role_taxonomy;
		}
		$this->discount_taxonomies = array_values( array_unique( $this->discount_taxonomies ) );
		return $this->discount_taxonomies;
	}

	/** Return sparse fixed prices keyed by Access Group/WP role slug. */
	private function role_prices_for_product( $product ) {
		$pricing = RDP_POS_Settings_Controller::get_role_control_pricing();
		if ( empty( $pricing['available'] ) || empty( $pricing['enabled'] ) || empty( $pricing['fixed_prices_enabled'] ) ) {
			return array();
		}
		$prices = get_post_meta( $product->get_id(), '_wc_role_prices', true );
		if ( ! is_array( $prices ) ) {
			return array();
		}
		$clean = array();
		foreach ( $prices as $role => $price ) {
			$role = sanitize_key( $role );
			if ( '' !== $role && is_numeric( $price ) && (float) $price >= 0 ) {
				$clean[ $role ] = (string) $price;
			}
		}
		return $clean;
	}

	/** Read persisted WooCommerce prices so the Connector cashier's roles never leak into catalog pricing. */
	private function stored_price( $product, $meta_key ) {
		$value = $product->get_meta( $meta_key, true );
		return is_scalar( $value ) ? (string) $value : '';
	}

	private function barcode_for_product( $product ) {
		if ( ! $product || ! is_callable( array( $product, 'get_meta' ) ) ) {
			return '';
		}
		if ( 'meta' === RDP_POS_Settings_Controller::barcode_source() ) {
			return (string) $product->get_meta( RDP_POS_Settings_Controller::barcode_meta_key(), true );
		}
		return (string) $product->get_sku();
	}
}
