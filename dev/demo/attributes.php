<?php
/**
 * Global product attributes for the demo store, the same as on the live shop.
 *
 * dev/tools/wc-import.py creates a global attribute (pa_…) for each name in
 * the catalog, so the shop can filter by it. The demo does the same, so the
 * filters of each category can be checked in the preview.
 *
 * @package Witryna
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns a product attribute with one value of a global attribute, created on first use.
 *
 * @param string $name  Attribute name, e.g. "Waga".
 * @param string $value Value, e.g. "4,5 kg".
 * @return WC_Product_Attribute|null Null when the attribute cannot be created.
 */
function witryna_demo_attribute( $name, $value ) {
	static $ids = null;

	if ( null === $ids ) {
		$ids = array();
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$ids[ $attribute->attribute_label ] = (int) $attribute->attribute_id;
		}
	}

	if ( ! isset( $ids[ $name ] ) ) {
		// The same address as dev/tools/wc-import.py gives (at most 27 characters).
		$slug = substr( trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $name ) ) ), '-' ), 0, 27 );
		$id   = wc_create_attribute(
			array(
				'name'         => $name,
				'slug'         => $slug,
				'type'         => 'select',
				'has_archives' => false,
			)
		);
		if ( is_wp_error( $id ) ) {
			error_log( 'Witryna demo: ' . $name . ': ' . $id->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}
		$ids[ $name ] = (int) $id;
	}

	$taxonomy = wc_attribute_taxonomy_name_by_id( $ids[ $name ] );
	if ( ! taxonomy_exists( $taxonomy ) ) {
		// WooCommerce registers attribute taxonomies on init; one made now needs registering here.
		register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
	}

	$term = get_term_by( 'name', $value, $taxonomy );
	if ( ! $term ) {
		$inserted = wp_insert_term( $value, $taxonomy );
		if ( is_wp_error( $inserted ) ) {
			error_log( 'Witryna demo: ' . $name . ' ' . $value . ': ' . $inserted->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}
		$term = get_term( $inserted['term_id'], $taxonomy );
	}

	$attribute = new WC_Product_Attribute();
	$attribute->set_id( $ids[ $name ] );
	$attribute->set_name( $taxonomy );
	$attribute->set_options( array( (int) $term->term_id ) );
	$attribute->set_visible( true );
	$attribute->set_variation( false );

	return $attribute;
}
