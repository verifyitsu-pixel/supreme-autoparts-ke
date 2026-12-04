<?php
/**
 * Product card in loops — real images, geo display price, clear Add to cart.
 *
 * @package Supreme_Autoparts
 */

defined('ABSPATH') || exit;

global $product;

if (empty($product) || !$product->is_visible()) {
    return;
}

$permalink = $product->get_permalink();
$name      = $product->get_name();

$index  = function_exists('sa_loop_product_bump') ? sa_loop_product_bump() : 0;
$is_lcp = $index > 0 && $index <= 4; // first row in 4-col grid
$attrs  = [
    'class'    => 'sa-product-card__img',
    'decoding' => 'async',
    'sizes'    => '(max-width: 600px) 50vw, (max-width: 1024px) 25vw, 280px',
];
if ($is_lcp) {
    $attrs['loading'] = 'eager';
    if ($index === 1) {
        $attrs['fetchpriority'] = 'high';
    }
} else {
    $attrs['loading'] = 'lazy';
}
if (function_exists('sa_product_image_attrs')) {
    $attrs = sa_product_image_attrs($attrs, $index === 1);
}
?>
<li <?php wc_product_class('sa-product-card', $product); ?>>
  <div class="sa-product-card__media">
    <a href="<?php echo esc_url($permalink); ?>" class="sa-product-card__thumb" aria-label="<?php echo esc_attr($name); ?>">
      <?php echo $product->get_image('woocommerce_thumbnail', $attrs); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </a>
    <?php if ($product->is_on_sale()) : ?>
      <?php
      $sa_reg = (float) $product->get_regular_price();
      $sa_now = (float) $product->get_price();
      $sa_pct = ($sa_reg > 0 && $sa_now > 0 && $sa_now < $sa_reg) ? (int) round((1 - $sa_now / $sa_reg) * 100) : 0;
      ?>
      <span class="sa-badge sa-badge--sale"><?php echo $sa_pct >= 5 ? esc_html(sprintf(/* translators: %d: percent */ __('%d%% off', 'supreme-autoparts'), $sa_pct)) : esc_html__('Sale', 'supreme-autoparts'); ?></span>
    <?php endif; ?>
    <?php if (!$product->is_in_stock()) : ?>
      <span class="sa-badge sa-badge--neutral sa-badge--stock"><?php esc_html_e('Out of stock', 'supreme-autoparts'); ?></span>
    <?php endif; ?>
  </div>
  <div class="sa-product-card__body">
    <h2 class="woocommerce-loop-product__title sa-product-card__title">
      <a href="<?php echo esc_url($permalink); ?>"><?php echo esc_html($name); ?></a>
    </h2>
    <div class="sa-product-card__price price" aria-label="<?php esc_attr_e('Product price', 'supreme-autoparts'); ?>">
      <?php echo $product->get_price_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </div>
  </div>
</li>
