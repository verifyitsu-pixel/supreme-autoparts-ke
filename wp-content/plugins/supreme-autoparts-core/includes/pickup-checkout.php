<?php
/**
 * Store pickup checkout: no delivery address needed.
 * - When the chosen shipping method is local pickup, address fields are not required.
 * - If they were left empty, the order is filled with the store address so payment
 *   gateways (Pesapal needs a billing address) and records stay valid.
 * Rates, tax and courier logic are untouched. Courier choice keeps every field required.
 */
if (!defined('ABSPATH')) {
    exit;
}

const SA_PK_STORE_ADDRESS = ['address_1' => 'Midax Plaza, Kangundo Rd', 'city' => 'Nairobi', 'postcode' => '00100', 'country' => 'KE'];

/** True when the shipping method posted with this request (or chosen in session) is local pickup. */
function sa_pk_is_pickup_request(): bool
{
    $posted = null;
    // phpcs:disable WordPress.Security.NonceVerification
    if (isset($_POST['shipping_method'])) {
        $posted = wp_unslash($_POST['shipping_method']);
    } elseif (isset($_POST['post_data']) && is_string($_POST['post_data'])) {
        parse_str(wp_unslash($_POST['post_data']), $pd);
        $posted = $pd['shipping_method'] ?? null;
    }
    // phpcs:enable
    if (is_array($posted)) {
        $posted = reset($posted);
    }
    if (is_string($posted) && $posted !== '') {
        return str_starts_with($posted, 'local_pickup');
    }
    return false;
}

add_filter('woocommerce_checkout_fields', static function (array $fields): array {
    if (!sa_pk_is_pickup_request()) {
        return $fields;
    }
    foreach (['billing', 'shipping'] as $group) {
        foreach (['address_1', 'address_2', 'city', 'state', 'postcode'] as $key) {
            if (isset($fields[$group][$group . '_' . $key])) {
                $fields[$group][$group . '_' . $key]['required'] = false;
                if (isset($fields[$group][$group . '_' . $key]['class'])) {
                    $fields[$group][$group . '_' . $key]['class'] = array_values(array_diff((array) $fields[$group][$group . '_' . $key]['class'], ['validate-required']));
                }
            }
        }
    }
    return $fields;
}, 9999);

/* Fill empty billing address on the ORDER only (not the customer profile), so payment gateways stay valid. */
add_action('woocommerce_checkout_create_order', static function ($order): void {
    if (!$order instanceof WC_Order || !sa_pk_is_pickup_request()) {
        return;
    }
    $filled = false;
    if (trim((string) $order->get_billing_country()) === '') {
        $order->set_billing_country(SA_PK_STORE_ADDRESS['country']);
        $filled = true;
    }
    if (trim((string) $order->get_billing_address_1()) === '') {
        $order->set_billing_address_1(SA_PK_STORE_ADDRESS['address_1']);
        $filled = true;
    }
    if (trim((string) $order->get_billing_city()) === '') {
        $order->set_billing_city(SA_PK_STORE_ADDRESS['city']);
        $filled = true;
    }
    if (trim((string) $order->get_billing_postcode()) === '') {
        $order->set_billing_postcode(SA_PK_STORE_ADDRESS['postcode']);
        $filled = true;
    }
    if (trim((string) $order->get_billing_state()) === '' && function_exists('WC')) {
        foreach ((array) WC()->countries->get_states('KE') as $code => $label) {
            if (stripos((string) $label, 'Nairobi') === 0) {
                $order->set_billing_state((string) $code);
                $filled = true;
                break;
            }
        }
    }
    if ($filled) {
        $order->update_meta_data('_sa_pickup_address_filled', '1');
    }
}, 20);
