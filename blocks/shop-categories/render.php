<?php
/**
 * Shop category list: links that open category pages, as on Allegro.
 *
 * What is listed is decided by witryna_shop_category_nav() (inc/shop-categories.php).
 *
 * @package Witryna
 *
 * @var array $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'witryna_shop_category_nav' ) ) {
	return;
}

$witryna_nav = witryna_shop_category_nav();
if ( ! $witryna_nav['items'] && ! $witryna_nav['current'] ) {
	return;
}

$witryna_current_id = $witryna_nav['current'] ? (int) $witryna_nav['current']->term_id : 0;
$witryna_heading_id = wp_unique_id( 'witryna-catnav-' );
$witryna_wrapper    = get_block_wrapper_attributes(
	array(
		'class'           => 'witryna-catnav',
		'aria-labelledby' => $witryna_heading_id,
	)
);
?>
<nav <?php echo $witryna_wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<h3 id="<?php echo esc_attr( $witryna_heading_id ); ?>" class="wp-block-heading witryna-filter-title has-small-font-size"><?php esc_html_e( 'Kategorie', 'witryna' ); ?></h3>
	<?php if ( $witryna_nav['current'] ) : ?>
		<ul class="witryna-catnav__up">
			<li><a class="witryna-catnav__up-link" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>"><?php esc_html_e( 'Wszystkie kategorie', 'witryna' ); ?></a></li>
			<?php foreach ( $witryna_nav['trail'] as $witryna_term ) : ?>
				<li><a class="witryna-catnav__up-link" href="<?php echo esc_url( get_term_link( $witryna_term ) ); ?>"><?php echo esc_html( $witryna_term->name ); ?></a></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( $witryna_nav['parent'] ) : ?>
		<?php $witryna_is_current = (int) $witryna_nav['parent']->term_id === $witryna_current_id; ?>
		<p class="witryna-catnav__parent">
			<a class="witryna-catnav__link<?php echo $witryna_is_current ? ' is-current' : ''; ?>" href="<?php echo esc_url( get_term_link( $witryna_nav['parent'] ) ); ?>"<?php echo $witryna_is_current ? ' aria-current="page"' : ''; ?>>
				<span class="witryna-catnav__name"><?php echo esc_html( $witryna_nav['parent']->name ); ?></span>
				<span class="witryna-catnav__count">(<?php echo esc_html( number_format_i18n( witryna_shop_category_count( $witryna_nav['parent']->term_id ) ) ); ?>)</span>
			</a>
		</p>
	<?php endif; ?>
	<?php if ( $witryna_nav['items'] ) : ?>
		<ul class="witryna-catnav__list<?php echo $witryna_nav['parent'] ? ' is-nested' : ''; ?>">
			<?php foreach ( $witryna_nav['items'] as $witryna_term ) : ?>
				<?php $witryna_is_current = (int) $witryna_term->term_id === $witryna_current_id; ?>
				<li>
					<a class="witryna-catnav__link<?php echo $witryna_is_current ? ' is-current' : ''; ?>" href="<?php echo esc_url( get_term_link( $witryna_term ) ); ?>"<?php echo $witryna_is_current ? ' aria-current="page"' : ''; ?>>
						<span class="witryna-catnav__name"><?php echo esc_html( $witryna_term->name ); ?></span>
						<span class="witryna-catnav__count">(<?php echo esc_html( number_format_i18n( witryna_shop_category_count( $witryna_term->term_id ) ) ); ?>)</span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</nav>
