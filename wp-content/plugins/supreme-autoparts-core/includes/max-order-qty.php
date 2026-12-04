<?php
/**
 * Per-product order quantity cap. Set meta _sa_max_qty on a product (owner request 2026-12-04: brake pad sets, 25 per order).
 * Applies to the quantity box, add to cart, cart updates and checkout. No price, stock or shipping change.
 */
if (!defined('ABSPATH')) { exit; }

function sa_max_qty_for($product): int
{
    if (!$product instanceof WC_Product) { return 0; }
    $id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    return max(0, (int) get_post_meta($id, '_sa_max_qty', true));
}

add_filter('woocommerce_quantity_input_max', static function ($max, $product) {
    $cap = sa_max_qty_for($product);
    if ($cap < 1) { return $max; }
    return ((int) $max > 0 && (int) $max < $cap) ? $max : $cap;
}, 20, 2);

add_filter('woocommerce_add_to_cart_validation', static function ($ok, $product_id, $qty, $variation_id = 0) {
    $product = wc_get_product($variation_id ?: $product_id);
    $cap = sa_max_qty_for($product);
    if ($cap < 1) { return $ok; }
    $in_cart = 0;
    if (function_exists('WC') && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            if ((int) $item['product_id'] === (int) $product_id) { $in_cart += (int) $item['quantity']; }
        }
    }
    if ($in_cart + (int) $qty > $cap) {
        wc_add_notice(sprintf(__('You can order up to %d of this item at a time.', 'supreme-autoparts'), $cap), 'error');
        return false;
    }
    return $ok;
}, 20, 4);

add_action('woocommerce_check_cart_items', static function () {
    if (!function_exists('WC') || !WC()->cart) { return; }
    foreach (WC()->cart->get_cart() as $key => $item) {
        $cap = sa_max_qty_for($item['data'] ?? null);
        if ($cap > 0 && (int) $item['quantity'] > $cap) {
            WC()->cart->set_quantity($key, $cap, true);
            wc_add_notice(sprintf(__('%1$s is limited to %2$d per order. Your quantity was set to %2$d.', 'supreme-autoparts'), $item['data']->get_name(), $cap), 'notice');
        }
    }
}, 5);
