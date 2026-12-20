<?php
/**
 * Shop categories and the filters of each category, as on Allegro.
 *
 * The sidebar of the shop lists categories as links: on the shop page the
 * main categories, on a category page its subcategories (a category without
 * subcategories shows its siblings) with links back up. Clicking a category
 * opens its page. Below, the attribute filters are the ones that make sense
 * for the products of that category (e.g. "Długość prowadnicy" for chainsaws).
 *
 * @package Witryna
 */

defined( 'ABSPATH' ) || exit;

/**
 * Name of the transient that keeps the catalog index.
 */
const WITRYNA_CATALOG_INDEX = 'witryna_shop_catalog_index';

/**
 * Returns product counts per category and the attributes used in each category.
 *
 * Only products shown in the catalog count: published, not hidden from the
 * catalog and, when the shop hides products out of stock, in stock. A product
 * counts in its categories and in all their parent categories. Key 0 stands
 * for the whole shop.
 *
 * The result is kept in a transient until a product or a category changes
 * (see witryna_shop_flush_catalog_index()) or WooCommerce bumps its product
 * transient version.
 *
 * @return array{version: string, counts: array<int, int>, attributes: array<int, array<string, array{products: int, values: int}>>}
 */
function witryna_shop_catalog_index() {
	$version = class_exists( 'WC_Cache_Helper' ) ? (string) WC_Cache_Helper::get_transient_version( 'product' ) : '';
	$cached  = get_transient( WITRYNA_CATALOG_INDEX );
	if ( is_array( $cached ) && isset( $cached['version'], $cached['counts'], $cached['attributes'] ) && $cached['version'] === $version ) {
		return $cached;
	}

	$hidden = array();
	if ( function_exists( 'wc_get_product_visibility_term_ids' ) ) {
		$visibility = wc_get_product_visibility_term_ids();
		$hidden[]   = $visibility['exclude-from-catalog'] ?? 0;
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$hidden[] = $visibility['outofstock'] ?? 0;
		}
		$hidden = array_values( array_filter( array_map( 'absint', $hidden ) ) );
	}

	$args = array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => -1,
		'no_found_rows'  => true,
		'orderby'        => 'ID',
	);
	if ( $hidden ) {
		$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy' => 'product_visibility',
				'field'    => 'term_taxonomy_id',
				'terms'    => $hidden,
				'operator' => 'NOT IN',
			),
		);
	}
	$ids = array_map( 'intval', get_posts( $args ) );

	// Categories of each product, with their parents.
	$product_cats = array();
	$ancestors    = array();
	if ( $ids ) {
		$terms = wp_get_object_terms(
			$ids,
			'product_cat',
			array(
				'fields'                 => 'all_with_object_id',
				'update_term_meta_cache' => false,
			)
		);
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$term_id = (int) $term->term_id;
			if ( ! isset( $ancestors[ $term_id ] ) ) {
				$ancestors[ $term_id ] = array_map( 'intval', get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
			}
			$product_cats[ (int) $term->object_id ][ $term_id ] = true;
			foreach ( $ancestors[ $term_id ] as $ancestor ) {
				$product_cats[ (int) $term->object_id ][ $ancestor ] = true;
			}
		}
	}

	$counts = array( 0 => count( $ids ) );
	foreach ( $product_cats as $cats ) {
		foreach ( array_keys( $cats ) as $cat ) {
			$counts[ $cat ] = ( $counts[ $cat ] ?? 0 ) + 1;
		}
	}

	// Attribute values per category: which products have the attribute, and which values occur.
	$products   = array();
	$values     = array();
	$taxonomies = function_exists( 'wc_get_attribute_taxonomy_names' ) ? wc_get_attribute_taxonomy_names() : array();
	$taxonomies = array_values( array_filter( $taxonomies, 'taxonomy_exists' ) );
	if ( $ids && $taxonomies ) {
		$terms = wp_get_object_terms(
			$ids,
			$taxonomies,
			array(
				'fields'                 => 'all_with_object_id',
				'update_term_meta_cache' => false,
			)
		);
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$product = (int) $term->object_id;
			$cats    = isset( $product_cats[ $product ] ) ? array_keys( $product_cats[ $product ] ) : array();
			$cats[]  = 0;
			foreach ( $cats as $cat ) {
				$products[ $cat ][ $term->taxonomy ][ $product ]         = true;
				$values[ $cat ][ $term->taxonomy ][ (int) $term->term_id ] = true;
			}
		}
	}

	$attributes = array();
	foreach ( $products as $cat => $by_taxonomy ) {
		foreach ( $by_taxonomy as $taxonomy => $with_attribute ) {
			$attributes[ $cat ][ $taxonomy ] = array(
				'products' => count( $with_attribute ),
				'values'   => count( $values[ $cat ][ $taxonomy ] ),
			);
		}
	}

	$index = array(
		'version'    => $version,
		'counts'     => $counts,
		'attributes' => $attributes,
	);
	set_transient( WITRYNA_CATALOG_INDEX, $index, DAY_IN_SECONDS );

	return $index;
}

/**
 * Forgets the catalog index after a product or a category changed.
 *
 * WooCommerce fires woocommerce_delete_product_transients when a product is
 * saved, trashed or deleted, also by the REST API used by the importer.
 */
function witryna_shop_flush_catalog_index() {
	delete_transient( WITRYNA_CATALOG_INDEX );
}
add_action( 'woocommerce_delete_product_transients', 'witryna_shop_flush_catalog_index' );
add_action( 'created_product_cat', 'witryna_shop_flush_catalog_index' );
add_action( 'edited_product_cat', 'witryna_shop_flush_catalog_index' );
add_action( 'delete_product_cat', 'witryna_shop_flush_catalog_index' );
add_action( 'update_option_woocommerce_hide_out_of_stock_items', 'witryna_shop_flush_catalog_index' );

/**
 * Returns the number of products shown in a category, its subcategories included.
 *
 * @param int $term_id Category ID, 0 for the whole shop.
 * @return int
 */
function witryna_shop_category_count( $term_id ) {
	$index = witryna_shop_catalog_index();

	return (int) ( $index['counts'][ (int) $term_id ] ?? 0 );
}

/**
 * Returns the product category whose page is open.
 *
 * @return WP_Term|null Null on the shop page, search results and other pages.
 */
function witryna_shop_current_category() {
	if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
		return null;
	}

	$term = get_queried_object();

	return $term instanceof WP_Term && 'product_cat' === $term->taxonomy ? $term : null;
}

/**
 * Returns the subcategories of a category that have products, in the shop's order.
 *
 * The order is the one set by dragging categories in Produkty → Kategorie,
 * then by name. "Bez kategorii" is left out.
 *
 * @param int $parent_id Category ID, 0 for the main categories.
 * @return WP_Term[]
 */
function witryna_shop_subcategories( $parent_id ) {
	$terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'parent'     => (int) $parent_id,
			'hide_empty' => false,
			'orderby'    => 'menu_order',
			'exclude'    => array( (int) get_option( 'default_product_cat', 0 ) ),
		)
	);

	if ( is_wp_error( $terms ) ) {
		return array();
	}

	return array_values(
		array_filter(
			$terms,
			static function ( $term ) {
				return ! in_array( $term->slug, array( 'uncategorized', 'bez-kategorii' ), true ) && witryna_shop_category_count( $term->term_id ) > 0;
			}
		)
	);
}

/**
 * Returns what the category list in the shop sidebar shows.
 *
 * - On the shop page: the main categories.
 * - On a category with subcategories: the category, then its subcategories.
 * - On a category without subcategories: its parent, then the parent's
 *   subcategories, with the open one marked.
 *
 * Above them are links back up: "Wszystkie kategorie" and the categories
 * above the listed one.
 *
 * @return array{current: WP_Term|null, parent: WP_Term|null, trail: WP_Term[], items: WP_Term[]}
 *               The open category, the category whose subcategories are
 *               listed, the links back up (top first) and the listed categories.
 */
function witryna_shop_category_nav() {
	$current = witryna_shop_current_category();
	$parent  = null;

	if ( $current ) {
		if ( witryna_shop_subcategories( $current->term_id ) ) {
			$parent = $current;
		} elseif ( $current->parent ) {
			$term   = get_term( $current->parent, 'product_cat' );
			$parent = $term instanceof WP_Term ? $term : null;
		}
	}

	$trail = array();
	if ( $parent ) {
		foreach ( array_reverse( get_ancestors( $parent->term_id, 'product_cat', 'taxonomy' ) ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'product_cat' );
			if ( $ancestor instanceof WP_Term ) {
				$trail[] = $ancestor;
			}
		}
	}

	return array(
		'current' => $current,
		'parent'  => $parent,
		'trail'   => $trail,
		'items'   => witryna_shop_subcategories( $parent ? $parent->term_id : 0 ),
	);
}

/**
 * Returns the attributes worth filtering by in the open category.
 *
 * An attribute is shown when the products of the category (subcategories
 * included) have at least two different values of it, most used first.
 * The shop page and search results show none: as on Allegro, the filters
 * of a kind of product appear once its category is chosen.
 *
 * @return object[] Attribute taxonomies as returned by wc_get_attribute_taxonomies().
 */
function witryna_shop_filter_attributes() {
	$current = witryna_shop_current_category();
	if ( ! $current || ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
		return array();
	}

	$index = witryna_shop_catalog_index();
	$used  = $index['attributes'][ (int) $current->term_id ] ?? array();

	$found = array();
	foreach ( wc_get_attribute_taxonomies() as $attribute ) {
		$taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );
		if ( isset( $used[ $taxonomy ] ) && $used[ $taxonomy ]['values'] >= 2 ) {
			$found[] = array(
				'attribute' => $attribute,
				'products'  => $used[ $taxonomy ]['products'],
			);
		}
	}

	usort(
		$found,
		static function ( $a, $b ) {
			return $b['products'] <=> $a['products'] ?: strnatcasecmp( $a['attribute']->attribute_label, $b['attribute']->attribute_label );
		}
	);

	return array_column( $found, 'attribute' );
}

/**
 * Returns the number at the start of a value such as "4,5 kg", or null.
 *
 * @param string $name Value.
 * @return float|null
 */
function witryna_leading_number( $name ) {
	if ( ! preg_match( '/^\s*(\d+(?:[.,]\d+)?)/', html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ), $match ) ) {
		return null;
	}

	return (float) str_replace( ',', '.', $match[1] );
}

/**
 * Sorts attribute values that are numbers by their value in the shop filters.
 *
 * The filters ask for the values by name, and the database sorts names as
 * text ("10 kg" before "4,5 kg"). When every value starts with a number,
 * they are sorted by that number instead. Other values keep their order.
 *
 * @param array         $terms      Found terms.
 * @param array|null    $taxonomies Taxonomies.
 * @param array         $args       Query arguments.
 * @return array
 */
function witryna_sort_numeric_attribute_terms( $terms, $taxonomies, $args ) {
	if ( is_admin() || ! is_array( $terms ) || count( $terms ) < 2 || ! is_array( $taxonomies ) || 1 !== count( $taxonomies ) ) {
		return $terms;
	}
	if ( ! function_exists( 'taxonomy_is_product_attribute' ) || ! taxonomy_is_product_attribute( reset( $taxonomies ) ) ) {
		return $terms;
	}
	if ( ! isset( $args['orderby'], $args['fields'] ) || 'name' !== $args['orderby'] || 'all' !== $args['fields'] ) {
		return $terms;
	}

	foreach ( $terms as $term ) {
		if ( ! $term instanceof WP_Term || null === witryna_leading_number( $term->name ) ) {
			return $terms;
		}
	}

	$descending = isset( $args['order'] ) && 'DESC' === strtoupper( $args['order'] );
	usort(
		$terms,
		static function ( $a, $b ) use ( $descending ) {
			$order = witryna_leading_number( $a->name ) <=> witryna_leading_number( $b->name ) ?: strnatcasecmp( $a->name, $b->name );
			return $descending ? -$order : $order;
		}
	);

	return $terms;
}
add_filter( 'get_terms', 'witryna_sort_numeric_attribute_terms', 10, 3 );

/**
 * Registers the category list block of the shop sidebar.
 */
function witryna_register_shop_categories_block() {
	register_block_type( get_theme_file_path( 'blocks/shop-categories' ) );
}
add_action( 'init', 'witryna_register_shop_categories_block' );
