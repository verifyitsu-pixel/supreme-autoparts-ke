<?php
/**
 * Single product template — gallery + summary PDP layout.
 *
 * @package Supreme_Autoparts
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

get_header('shop');

while (have_posts()) {
    the_post();
    do_action('woocommerce_before_main_content');
    echo '<div class="sa-single sa-single--pdp">';
    wc_get_template_part('content', 'single-product');
    echo '</div>';
    if (function_exists('sa_theme_pdp_more_row')) {
        sa_theme_pdp_more_row();
    }
    if (function_exists('sa_theme_pdp_lazy_rows')) {
        sa_theme_pdp_lazy_rows();
    }
    do_action('woocommerce_after_main_content');
}

get_footer('shop');
