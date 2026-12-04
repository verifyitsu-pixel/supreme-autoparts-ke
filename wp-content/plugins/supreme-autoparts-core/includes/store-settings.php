<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Canonical customer-service / transactional email.
 */
function sa_core_store_email(): string
{
    $env = getenv('WORDPRESS_ADMIN_EMAIL') ?: getenv('SUPREME_STORE_EMAIL');
    if (is_string($env) && is_email($env)) {
        return $env;
    }
    return 'calvin@supremeautoparts.co.ke';
}


/**
 * Enable WooCommerce emails and route admin order alerts to store email.
 */
function sa_core_enable_admin_store_emails(): void
{
    $email = sa_core_store_email();
    update_option('woocommerce_stock_email_recipient', $email);

    $admin_mail_ids = ['new_order', 'cancelled_order', 'failed_order'];
    foreach ($admin_mail_ids as $id) {
        $key = 'woocommerce_' . $id . '_settings';
        $settings = get_option($key, []);
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings['enabled'] = 'yes';
        $settings['recipient'] = $email;
        update_option($key, $settings);
    }

    // Customer-facing transactional emails stay enabled too.
    $customer_ids = [
        'customer_processing_order',
        'customer_completed_order',
        'customer_on_hold_order',
        'customer_refunded_order',
        'customer_invoice',
        'customer_note',
        'customer_reset_password',
        'customer_new_account',
        'customer_failed_order',
        'customer_cancelled_order',
    ];
    foreach ($customer_ids as $id) {
        $key = 'woocommerce_' . $id . '_settings';
        $settings = get_option($key, []);
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings['enabled'] = 'yes';
        update_option($key, $settings);
    }

    update_option('sa_store_admin_notify_email', $email);
}

/**
 * Email routing (strict):
 * - Customer transactional mail (order confirm, invoice, password, note) → customer only.
 * - Admin/shop notices (new_order, cancelled_order, failed_order, low stock) → store owner only.
 * No BCC of customer mail to admin (was causing "admins get customer emails").
 * No customer billing address on admin recipient lists.
 */
add_filter('woocommerce_email_headers', static function ($headers, $email_id, $order) {
    unset($order);
    // Strip any Bcc that would leak customer mail into the store inbox (or vice versa).
    $headers = is_string($headers) ? $headers : (is_array($headers) ? implode("\r\n", $headers) . "\r\n" : '');
    $admin = sa_core_store_email();
    $customer_ids = [
        'customer_processing_order',
        'customer_completed_order',
        'customer_on_hold_order',
        'customer_refunded_order',
        'customer_invoice',
        'customer_note',
        'customer_reset_password',
        'customer_new_account',
        'customer_failed_order',
        'customer_cancelled_order',
    ];
    if (in_array((string) $email_id, $customer_ids, true)) {
        // Drop Bcc/Cc entirely on customer mail.
        $lines = preg_split('/\r\n|\n|\r/', $headers) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trim = ltrim($line);
            if ($trim === '') {
                continue;
            }
            if (stripos($trim, 'Bcc:') === 0 || stripos($trim, 'Cc:') === 0) {
                continue;
            }
            $kept[] = $line;
        }
        return $kept === [] ? '' : (implode("\r\n", $kept) . "\r\n");
    }
    // Admin emails: ensure no stray customer Bcc; leave To to Woo recipient setting.
    if ($admin !== '' && is_email($admin)) {
        $lines = preg_split('/\r\n|\n|\r/', $headers) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trim = ltrim($line);
            if ($trim === '') {
                continue;
            }
            if (stripos($trim, 'Bcc:') === 0) {
                // Keep only Bcc that is the store email (rare); drop others.
                if (stripos($trim, $admin) === false) {
                    continue;
                }
            }
            $kept[] = $line;
        }
        return $kept === [] ? '' : (implode("\r\n", $kept) . "\r\n");
    }
    return $headers;
}, 20, 3);

/** Force admin order emails To: store owner only (never customer billing). */
add_filter('woocommerce_email_recipient_new_order', 'sa_core_admin_email_recipient_only', 50, 2);
/** Owner request 2026-12-04: new-order, cancelled and failed-order notices also go to the Standard Driveworks Gmail, in addition to the store mailbox. Customer mail is untouched. */
foreach (['new_order', 'cancelled_order', 'failed_order'] as $sa_admin_notice) {
    add_filter('woocommerce_email_recipient_' . $sa_admin_notice, static function ($recipient) {
        $extra = 'standarddriveworks@gmail.com';
        $list = array_filter(array_map('trim', explode(',', (string) $recipient)));
        foreach ($list as $r) { if (strcasecmp($r, $extra) === 0) { return implode(', ', $list); } }
        $list[] = $extra;
        return implode(', ', $list);
    }, 60, 1);
}
unset($sa_admin_notice);
add_filter('woocommerce_email_recipient_cancelled_order', 'sa_core_admin_email_recipient_only', 50, 2);
add_filter('woocommerce_email_recipient_failed_order', 'sa_core_admin_email_recipient_only', 50, 2);

function sa_core_admin_email_recipient_only($recipient = '', $order = null): string
{
    unset($order);
    $admin = sa_core_store_email();
    return is_email($admin) ? $admin : (string) ($recipient ?? '');
}

/**
 * Customer order emails must go to the order billing email only — never admin.
 *
 * @param string $recipient
 * @param WC_Order|false|null $order
 */
function sa_core_customer_order_email_recipient($recipient = '', $order = null): string
{
    $admin = strtolower(sa_core_store_email());
    if ($order instanceof WC_Order) {
        $billing = strtolower((string) $order->get_billing_email());
        if ($billing !== '' && is_email($billing)) {
            return $billing;
        }
    }
    // Woo may pass null when listing emails in admin (no order context).
    $recipient = strtolower(trim((string) ($recipient ?? '')));
    if ($recipient !== '' && is_email($recipient) && $recipient !== $admin) {
        return $recipient;
    }
    return '';
}

foreach ([
    'customer_processing_order',
    'customer_completed_order',
    'customer_on_hold_order',
    'customer_refunded_order',
    'customer_invoice',
    'customer_note',
    'customer_failed_order',
    'customer_cancelled_order',
] as $sa_eid) {
    add_filter('woocommerce_email_recipient_' . $sa_eid, 'sa_core_customer_order_email_recipient', 50, 2);
}


/**
 * Apply WooCommerce + WordPress store identity for Kenya checkout flows.
 * Safe to run on every boot (idempotent).
 */
function sa_core_apply_store_settings(): void
{
    $email = sa_core_store_email();

    // WordPress admin / site identity email
    update_option('admin_email', $email);
    update_option('new_admin_email', $email);

    // Prefer www — apex may not be bound on Railway.
    $home = getenv('WP_HOME') ?: 'https://www.supremeautoparts.co.ke';
    $site = getenv('WP_SITEURL') ?: $home;
    if (is_string($home) && $home !== '') {
        // Force www if bare apex is configured (avoids Railway "Application not found" on unbound apex).
        $home = preg_replace('#^https?://supremeautoparts\.co\.ke(?=/|$)#i', 'https://www.supremeautoparts.co.ke', $home) ?: $home;
        $site = preg_replace('#^https?://supremeautoparts\.co\.ke(?=/|$)#i', 'https://www.supremeautoparts.co.ke', $site) ?: $site;
        update_option('home', $home);
        update_option('siteurl', $site);
    }

    // WooCommerce email sender
    update_option('woocommerce_email_from_name', 'Supreme Autoparts');
    update_option('woocommerce_email_from_address', $email);
    // No WooCommerce email footer copy — logo header only.
    update_option('woocommerce_email_footer_text', '');
    update_option('sa_brevo_sender_name', 'Supreme Autoparts');
    // Prefer optimized light JPEG for email header when theme asset exists.
    $email_logo = '';
    if (defined('SA_THEME_DIR') && defined('SA_THEME_URI')) {
        foreach (['logo-light.jpg', 'logo-light.png'] as $f) {
            if (is_readable(SA_THEME_DIR . '/assets/' . $f)) {
                $email_logo = SA_THEME_URI . '/assets/' . $f . '?v=emblem2';
                break;
            }
        }
    }
    if ($email_logo !== '') {
        $email_logo = set_url_scheme($email_logo, 'https');
        update_option('woocommerce_email_header_image', $email_logo);
        update_option('sa_email_logo_url', $email_logo);
    }
    // Flag used by theme/core: order emails should show product images.
    update_option('sa_email_order_item_images', 'yes');
    update_option('woocommerce_stock_email_recipient', $email);

    sa_core_enable_admin_store_emails();

    // Store address / customer service
    // Operational address may remain KE; default customer country is US for ads/geo fallback.
    update_option('woocommerce_store_address', get_option('woocommerce_store_address') ?: 'United States');
    update_option('woocommerce_store_city', get_option('woocommerce_store_city') ?: '');
    update_option('woocommerce_default_country', 'US');
    update_option('woocommerce_currency', getenv('SA_CHECKOUT_CURRENCY') ?: getenv('WOO_CURRENCY') ?: 'USD');

    // Customer registration + account flows
    update_option('woocommerce_enable_myaccount_registration', 'yes');
    update_option('woocommerce_enable_signup_and_login_from_checkout', 'yes');
    update_option('woocommerce_enable_guest_checkout', 'yes');
    update_option('woocommerce_registration_generate_username', 'yes');
    update_option('woocommerce_registration_generate_password', 'yes');
    update_option('users_can_register', 1);
    update_option('woocommerce_enable_checkout_login_reminder', 'yes');
    update_option('woocommerce_enable_persistent_cart', 'yes');
    update_option('woocommerce_myaccount_lost_password_endpoint', 'lost-password');
    update_option('woocommerce_myaccount_orders_endpoint', 'orders');
    update_option('woocommerce_myaccount_downloads_endpoint', 'downloads');
    update_option('woocommerce_myaccount_edit_address_endpoint', 'edit-address');
    update_option('woocommerce_myaccount_payment_methods_endpoint', 'payment-methods');
    update_option('woocommerce_myaccount_edit_account_endpoint', 'edit-account');

    // Checkout must accept terms
    update_option('woocommerce_checkout_show_terms', 'yes');
    update_option('woocommerce_checkout_privacy_policy_text',
        sprintf(
            'Your personal data will be used to process your order, support your experience, and for other purposes described in our %s.',
            '[privacy_policy]'
        )
    );
    update_option('woocommerce_checkout_terms_and_conditions_checkbox_text',
        'I have read and agree to the website [terms] and the Privacy, Chargeback, Cookie, and Refund policies linked above.'
    );

    // Assign Woo terms + privacy pages when seeded
    $terms = get_page_by_path('terms');
    if ($terms) {
        update_option('woocommerce_terms_page_id', (int) $terms->ID);
    }
    $privacy = get_page_by_path('privacy-policy');
    if ($privacy) {
        update_option('wp_page_for_privacy_policy', (int) $privacy->ID);
        update_option('woocommerce_privacy_policy_page_id', (int) $privacy->ID);
    }

    // Mail from filters (wp_mail)
    update_option('sa_store_email', $email);
    update_option('sa_store_settings_applied', time());
    update_option('sa_smtp_note', 'Set BREVO_API_KEY (or BREVO_SMTP_*) on Railway. From=calvin@supremeautoparts.co.ke via sa-brevo-mail.');
}

add_filter('wp_mail_from', static function ($from) {
    $email = sa_core_store_email();
    return is_email($email) ? $email : $from;
});

add_filter('wp_mail_from_name', static function ($name) {
    return 'Supreme Autoparts';
}, 100);

add_filter('woocommerce_email_from_name', static function ($name) {
    return 'Supreme Autoparts';
}, 100);

// Apply lightly on admin/init once per version bump.
add_action('init', static function (): void {
    if (get_option('sa_store_settings_ver') === '13') {
        return;
    }
    if (!function_exists('WC') && !class_exists('WooCommerce')) {
        // Still set WP admin email.
        update_option('admin_email', sa_core_store_email());
    }
    sa_core_apply_store_settings();
    update_option('sa_store_settings_ver', '13');
}, 20);
