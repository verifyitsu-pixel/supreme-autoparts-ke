<?php
/**
 * Checkout terms and conditions checkbox — required before place order.
 *
 * @package Supreme_Autoparts
 * @version 1.3.0
 */

defined('ABSPATH') || exit;

if (apply_filters('woocommerce_checkout_show_terms', true) && function_exists('wc_terms_and_conditions_checkbox_enabled') && wc_terms_and_conditions_checkbox_enabled()) :
    do_action('woocommerce_checkout_before_terms_and_conditions');
    ?>
  <div class="woocommerce-terms-and-conditions-wrapper sa-checkout-terms">
    <?php
    /**
     * Hook for terms page content (collapsed by Woo when configured).
     */
    do_action('woocommerce_checkout_terms_and_conditions');
    ?>

    <input type="checkbox" hidden checked name="terms" id="terms" data-sa-terms-checkbox class="input-checkbox" />
    <input type="hidden" name="terms-field" value="1" />
  </div>
    <?php
    do_action('woocommerce_checkout_after_terms_and_conditions');
endif;
