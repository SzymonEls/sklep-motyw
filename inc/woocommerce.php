<?php
/**
 * WooCommerce integration.
 *
 * @package Witryna
 */

defined( 'ABSPATH' ) || exit;

/**
 * Declares WooCommerce support.
 *
 * The product gallery features are used by the classic gallery block and by
 * pages that still rely on WooCommerce shortcodes.
 */
function witryna_woocommerce_setup() {
	add_theme_support(
		'woocommerce',
		array(
			'thumbnail_image_width' => 600,
			'single_image_width'    => 1200,
			'product_grid'          => array(
				'default_rows'    => 4,
				'min_rows'        => 1,
				'default_columns' => 3,
				'min_columns'     => 1,
				'max_columns'     => 6,
			),
		)
	);
	add_theme_support( 'wc-product-gallery-zoom' );
	add_theme_support( 'wc-product-gallery-lightbox' );
	add_theme_support( 'wc-product-gallery-slider' );
}
add_action( 'after_setup_theme', 'witryna_woocommerce_setup' );

/**
 * Loads the store stylesheet after WooCommerce's own block styles.
 */
function witryna_woocommerce_assets() {
	wp_enqueue_style(
		'witryna-woocommerce',
		get_theme_file_uri( 'assets/css/woocommerce.css' ),
		array( 'witryna' ),
		WITRYNA_VERSION
	);
}
add_action( 'wp_enqueue_scripts', 'witryna_woocommerce_assets', 20 );

/**
 * Returns the highest discount of a product in whole percent.
 *
 * Variable and grouped products report the largest discount of their
 * children, so the badge never understates a promotion.
 *
 * @param WC_Product $product Product.
 * @return int Discount percentage, 0 when it cannot be calculated.
 */
function witryna_get_discount_percentage( $product ) {
	$pairs = array();

	if ( $product->is_type( 'variable' ) ) {
		$prices = $product->get_variation_prices( true );
		foreach ( $prices['regular_price'] as $variation_id => $regular ) {
			$pairs[] = array( (float) $regular, (float) ( $prices['sale_price'][ $variation_id ] ?? $regular ) );
		}
	} elseif ( $product->is_type( 'grouped' ) ) {
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child && $child->is_on_sale() ) {
				$pairs[] = array( (float) $child->get_regular_price(), (float) $child->get_sale_price() );
			}
		}
	} else {
		$pairs[] = array( (float) $product->get_regular_price(), (float) $product->get_sale_price() );
	}

	$max = 0;
	foreach ( $pairs as list( $regular, $sale ) ) {
		if ( $regular > 0 && $sale > 0 && $sale < $regular ) {
			$max = max( $max, (int) round( ( 1 - $sale / $regular ) * 100 ) );
		}
	}

	return $max;
}

/**
 * Shows the discount percentage on sale badges, e.g. "−20%".
 *
 * @param string     $text    Badge text.
 * @param WC_Product $product Product.
 * @return string
 */
function witryna_sale_badge_text( $text, $product ) {
	/**
	 * Filters whether sale badges should show the discount percentage.
	 *
	 * @param bool       $enabled Whether to show the percentage. Default true.
	 * @param WC_Product $product Product.
	 */
	if ( ! $product instanceof WC_Product || ! apply_filters( 'witryna_sale_badge_percentage', true, $product ) ) {
		return $text;
	}

	$discount = witryna_get_discount_percentage( $product );

	/* translators: %d: discount percentage. */
	return $discount > 0 ? sprintf( __( '−%d%%', 'witryna' ), $discount ) : $text;
}
add_filter( 'woocommerce_sale_badge_text', 'witryna_sale_badge_text', 10, 2 );

/**
 * Applies the same badge text to classic (shortcode based) templates.
 *
 * @param string     $html    Badge HTML.
 * @param WP_Post    $post    Post object.
 * @param WC_Product $product Product.
 * @return string
 */
function witryna_classic_sale_flash( $html, $post, $product ) {
	$text = witryna_sale_badge_text( '', $product );

	return '' === $text ? $html : '<span class="onsale">' . esc_html( $text ) . '</span>';
}
add_filter( 'woocommerce_sale_flash', 'witryna_classic_sale_flash', 10, 3 );

/**
 * Enhances product images inside product collections.
 *
 * - Adds the second gallery image, which fades in on hover.
 * - Adds "New" and "Sold out" badges next to the sale badge.
 *
 * The single product gallery is left untouched.
 *
 * @param string   $content  Rendered block.
 * @param array    $block    Parsed block.
 * @param WP_Block $instance Block instance.
 * @return string
 */
function witryna_product_card_image( $content, $block, $instance ) {
	if ( empty( $block['attrs']['isDescendentOfQueryLoop'] ) || ! $instance instanceof WP_Block ) {
		return $content;
	}

	$product = wc_get_product( $instance->context['postId'] ?? 0 );
	if ( ! $product ) {
		return $content;
	}

	$content = witryna_product_card_image_priority( $content, ! empty( $instance->context['query']['inherit'] ) );

	$badges = '';
	if ( ! $product->is_in_stock() ) {
		$badges .= '<span class="witryna-badge witryna-badge--soldout">' . esc_html__( 'Sold out', 'witryna' ) . '</span>';
	} else {
		/**
		 * Filters for how many days a product is marked as new. Return 0 to hide the badge.
		 *
		 * @param int        $days    Number of days. Default 30.
		 * @param WC_Product $product Product.
		 */
		$days    = (int) apply_filters( 'witryna_new_badge_days', 30, $product );
		$created = $product->get_date_created();
		if ( $days > 0 && $created && $created->getTimestamp() > time() - $days * DAY_IN_SECONDS ) {
			$badges .= '<span class="witryna-badge witryna-badge--new">' . esc_html__( 'New', 'witryna' ) . '</span>';
		}
	}

	if ( $badges ) {
		$content = str_replace(
			'<div class="wc-block-components-product-image__inner-container">',
			'<div class="wc-block-components-product-image__inner-container">' . $badges,
			$content
		);
	}

	/**
	 * Filters whether product cards reveal the second gallery image on hover.
	 *
	 * @param bool       $enabled Whether the hover image is added. Default true.
	 * @param WC_Product $product Product.
	 */
	$gallery = apply_filters( 'witryna_product_image_hover', true, $product ) ? $product->get_gallery_image_ids() : array();
	if ( empty( $gallery ) ) {
		return $content;
	}

	$hover = wp_get_attachment_image(
		(int) $gallery[0],
		'large',
		false,
		array(
			'class'         => 'witryna-hover-image',
			'alt'           => '',
			'aria-hidden'   => 'true',
			'loading'       => 'lazy',
			'decoding'      => 'async',
			// Only shown on hover: never compete with the visible product photos.
			'fetchpriority' => 'low',
		)
	);

	if ( ! $hover ) {
		return $content;
	}

	$updated = preg_replace( '/(<img\b[^>]*>)/i', '$1' . $hover, $content, 1, $count );

	return $count ? $updated : $content;
}
add_filter( 'render_block_woocommerce/product-image', 'witryna_product_card_image', 10, 3 );

/**
 * Loads the photos of the first row of the shop grid right away.
 *
 * WooCommerce marks every card photo as lazy, so the browser waits for the
 * layout before it even asks for the photos in view, and the products appear
 * late. In the main shop, category and search grid the first cards load
 * eagerly (the first one with high priority) and get real sizes, because the
 * "auto" size only works for lazy images. Other product lists, e.g. on the
 * home page, stay lazy.
 *
 * @param string $content Rendered product image block.
 * @param bool   $main    Whether the card belongs to the main (inherited) query.
 * @return string
 */
function witryna_product_card_image_priority( $content, $main ) {
	static $seen = 0;

	/**
	 * Filters how many cards of the main shop grid load their photo eagerly.
	 *
	 * @param int $count Number of cards. Default 3, one row on a computer.
	 */
	$eager = (int) apply_filters( 'witryna_eager_product_images', 3 );

	if ( ! $main || $seen >= $eager ) {
		return $content;
	}

	$priority = 0 === $seen ? ' fetchpriority="high"' : '';
	++$seen;

	return (string) preg_replace_callback(
		'/<img\b[^>]*>/i',
		static function ( $match ) use ( $priority ) {
			$img = preg_replace( '/\s(?:loading|fetchpriority)="[^"]*"/i', '', $match[0] );
			$img = preg_replace( '/\ssizes="[^"]*"/i', ' sizes="(max-width: 599px) 50vw, 360px"', $img );

			return preg_replace( '/^<img\b/i', '<img loading="eager"' . $priority, $img );
		},
		$content,
		1
	);
}

/**
 * Uses a lighter separator in breadcrumbs.
 *
 * @param array $defaults Breadcrumb arguments.
 * @return array
 */
function witryna_breadcrumb_defaults( $defaults ) {
	$defaults['delimiter'] = '<span class="witryna-breadcrumb-sep" aria-hidden="true">/</span>';
	return $defaults;
}
add_filter( 'woocommerce_breadcrumb_defaults', 'witryna_breadcrumb_defaults' );

/**
 * Stops WooCommerce from inserting a second account icon and mini cart.
 *
 * On new stores WooCommerce hooks these blocks after the navigation block of
 * every header. The header part of this theme loads a pattern that already
 * contains both, which WooCommerce cannot detect, so the hook is removed.
 *
 * @param string[]                        $hooked_blocks Hooked block names.
 * @param string                          $position      Relative position.
 * @param string                          $anchor_block  Anchor block name.
 * @param WP_Block_Template|WP_Post|array $context       Block context.
 * @return string[]
 */
function witryna_unhook_header_blocks( $hooked_blocks, $position, $anchor_block, $context ) {
	if ( 'after' !== $position || 'core/navigation' !== $anchor_block ) {
		return $hooked_blocks;
	}

	return array_values( array_diff( $hooked_blocks, array( 'woocommerce/customer-account', 'woocommerce/mini-cart' ) ) );
}
add_filter( 'hooked_block_types', 'witryna_unhook_header_blocks', 20, 4 );

/**
 * Shows the order status in the account orders table as a coloured badge.
 *
 * The modifier class carries the status slug, so custom statuses added by
 * plugins get the neutral colour until they are styled.
 *
 * @param WC_Order $order Order.
 */
function witryna_account_order_status( $order ) {
	printf(
		'<span class="witryna-order-status witryna-order-status--%1$s">%2$s</span>',
		esc_attr( sanitize_html_class( $order->get_status() ) ),
		esc_html( wc_get_order_status_name( $order->get_status() ) )
	);
}
add_action( 'woocommerce_my_account_my_orders_column_order-status', 'witryna_account_order_status' );

/**
 * Offers "Płatność przy odbiorze" (cash on delivery) only for items in stock.
 *
 * The store takes payment on collection only for equipment it has on the
 * shelf. When the cart, or the order being paid again, holds a product that is
 * out of stock or on backorder (also when the quantity exceeds the managed
 * stock), the cod gateway is hidden and the customer pays through PayU. The
 * Store API checks the same list, so the block checkout follows it.
 *
 * @param WC_Payment_Gateway[] $gateways Available gateways, keyed by id.
 * @return WC_Payment_Gateway[]
 */
function witryna_cod_only_in_stock( $gateways ) {
	if ( ! isset( $gateways['cod'] ) || ! function_exists( 'WC' ) ) {
		return $gateways;
	}

	$items = array();

	if ( is_wc_endpoint_url( 'order-pay' ) ) {
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		if ( $order ) {
			foreach ( $order->get_items() as $item ) {
				$items[] = array( $item->get_product(), 0 );
			}
		}
	} elseif ( WC()->cart ) {
		foreach ( WC()->cart->get_cart() as $item ) {
			$items[] = array( $item['data'], (int) $item['quantity'] );
		}
	}

	foreach ( $items as list( $product, $quantity ) ) {
		if ( ! $product instanceof WC_Product ) {
			continue;
		}
		if ( ! $product->is_in_stock() || $product->is_on_backorder( $quantity ) ) {
			unset( $gateways['cod'] );
			break;
		}
	}

	return $gateways;
}
add_filter( 'woocommerce_available_payment_gateways', 'witryna_cod_only_in_stock' );
