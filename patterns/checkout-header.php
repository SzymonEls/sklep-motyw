<?php
/**
 * Title: Checkout header
 * Slug: witryna/checkout-header
 * Categories: header
 * Block Types: core/template-part/header
 * Inserter: no
 * Description: Distraction-free header for the checkout with the order steps and a link back to the cart.
 *
 * @package Witryna
 */

?>
<!-- wp:group {"className":"witryna-checkout-header","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|30"}},"border":{"bottom":{"color":"var:preset|color|line","width":"1px"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group witryna-checkout-header" style="border-bottom-color:var(--wp--preset--color--line);border-bottom-width:1px;padding-top:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30)"><!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} -->
<div class="wp-block-group alignwide"><!-- wp:group {"style":{"spacing":{"blockGap":"0.625rem"}},"layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group"><!-- wp:site-logo {"width":36,"shouldSyncIcon":false} /-->

<!-- wp:site-title {"level":0} /--></div>
<!-- /wp:group -->

<!-- wp:html -->
<nav class="witryna-checkout-steps" aria-label="<?php esc_attr_e( 'Checkout steps', 'witryna' ); ?>">
	<ol>
		<li class="is-done"><a href="<?php echo esc_url( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) ); ?>"><?php esc_html_e( 'Cart', 'witryna' ); ?></a></li>
		<li class="is-current" aria-current="step"><?php esc_html_e( 'Shipping & payment', 'witryna' ); ?></li>
		<li><?php esc_html_e( 'Confirmation', 'witryna' ); ?></li>
	</ol>
</nav>
<!-- /wp:html -->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group"><!-- wp:group {"style":{"spacing":{"blockGap":"0.4rem"}},"textColor":"muted","fontSize":"small","layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group has-muted-color has-text-color has-small-font-size"><!-- wp:icon {"icon":"witryna/lock","style":{"dimensions":{"width":"18px"}}} /-->

<!-- wp:paragraph -->
<p><?php esc_html_e( 'Secure checkout', 'witryna' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:woocommerce/cart-link {"cartIcon":"bag","content":""} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
