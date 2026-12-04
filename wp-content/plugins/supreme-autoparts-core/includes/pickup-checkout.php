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

add_filter('woocommerce_checkout_posted_data', static function (array $data): array {
    if (!sa_pk_is_pickup_request()) {
        return $data;
    }
    $filled = false;
    $set = static function (string $key, string $value) use (&$data, &$filled): void {
        if (trim((string) ($data[$key] ?? '')) === '') {
            $data[$key] = $value;
            $filled = true;
        }
    };
    $set('billing_country', SA_PK_STORE_ADDRESS['country']);
    $set('billing_address_1', SA_PK_STORE_ADDRESS['address_1']);
    $set('billing_city', SA_PK_STORE_ADDRESS['city']);
    $set('billing_postcode', SA_PK_STORE_ADDRESS['postcode']);
    if (trim((string) ($data['billing_state'] ?? '')) === '' && function_exists('WC')) {
        $states = WC()->countries->get_states('KE');
        if (is_array($states)) {
            foreach ($states as $code => $label) {
                if (stripos((string) $label, 'Nairobi') === 0) {
                    $data['billing_state'] = (string) $code;
                    $filled = true;
                    break;
                }
            }
        }
    }
    if ($filled) {
        $GLOBALS['sa_pk_address_filled'] = true;
    }
    return $data;
}, 9999);

add_action('woocommerce_checkout_create_order', static function ($order): void {
    if (!empty($GLOBALS['sa_pk_address_filled']) && $order instanceof WC_Order) {
        $order->update_meta_data('_sa_pickup_address_filled', '1');
    }
}, 20);
