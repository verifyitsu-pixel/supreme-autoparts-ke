<?php
/** Local block list (email, IP, phone). Checkout and contact/parts forms. Admin: WooCommerce > Block list. */
declare(strict_types=1);
if (!defined('ABSPATH')) exit;

function sa_bl_get(): array {
    $o = get_option('sa_block_list', []);
    $o = is_array($o) ? $o : [];
    foreach (['email', 'ip', 'phone'] as $k) { $o[$k] = isset($o[$k]) && is_array($o[$k]) ? array_values($o[$k]) : []; }
    return $o;
}
function sa_bl_norm(string $kind, string $v): string {
    $v = trim($v);
    if ($kind === 'email') return strtolower(sanitize_email($v));
    if ($kind === 'phone') { $d = preg_replace('/\D+/', '', $v); return strlen($d) >= 7 ? substr($d, -9) : ''; }
    return filter_var($v, FILTER_VALIDATE_IP) ? $v : '';
}
function sa_bl_ip(): string {
    $r = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    // Behind our own proxy REMOTE_ADDR is a private address; only then trust the forwarded visitor IP.
    if (!filter_var($r, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        $f = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if (filter_var($f, FILTER_VALIDATE_IP)) return $f;
    }
    return $r;
}
/** Returns the kind that matched, or ''. */
function sa_bl_match(string $email, string $phone, string $ip): string {
    $l = sa_bl_get();
    $e = sa_bl_norm('email', $email);
    if ($e !== '' && in_array($e, $l['email'], true)) return 'email';
    $p = sa_bl_norm('phone', $phone);
    if ($p !== '' && in_array($p, $l['phone'], true)) return 'phone';
    if ($ip !== '' && in_array($ip, $l['ip'], true)) return 'ip';
    return '';
}
function sa_bl_log(string $where, string $kind): void {
    $log = get_option('sa_block_log', []);
    $log = is_array($log) ? $log : [];
    array_unshift($log, ['t' => time(), 'where' => $where, 'kind' => $kind]);
    update_option('sa_block_log', array_slice($log, 0, 50), false);
}

// Checkout (classic and shortcode). Generic message, no reason given.
add_action('woocommerce_after_checkout_validation', static function ($data, $errors): void {
    $kind = sa_bl_match((string) ($data['billing_email'] ?? ''), (string) ($data['billing_phone'] ?? ''), sa_bl_ip());
    if ($kind !== '') {
        sa_bl_log('checkout', $kind);
        $errors->add('sa_bl', 'We could not process this order online. Please contact us if you think this is a mistake.');
    }
}, 20, 2);

// Site forms (contact, parts, fitment, return): pretend success like the honeypot, nothing is sent.
add_filter('sa_sf_blocked', static function ($blocked, string $email, string $phone): bool {
    $kind = sa_bl_match($email, $phone, sa_bl_ip());
    if ($kind !== '') { sa_bl_log('form', $kind); return true; }
    return (bool) $blocked;
}, 10, 3);

// Forminator contact form: use the existing spam path.
add_filter('forminator_spam_protection', static function ($spam, $data, $form_id, $type) {
    if ($spam || $type !== 'form') return $spam;
    $f = [];
    foreach ((array) $data as $row) { if (is_array($row) && isset($row['name']) && is_scalar($row['value'] ?? null)) $f[(string) $row['name']] = (string) $row['value']; }
    $kind = sa_bl_match((string) ($f['email-1'] ?? ''), (string) ($f['phone-1'] ?? ''), sa_bl_ip());
    if ($kind !== '') { sa_bl_log('forminator', $kind); return true; }
    return $spam;
}, 40, 4);

add_action('admin_menu', static function (): void {
    add_submenu_page('woocommerce', 'Block list', 'Block list', 'manage_woocommerce', 'sa-block-list', 'sa_bl_page');
});
function sa_bl_page(): void {
    if (!current_user_can('manage_woocommerce')) return;
    $l = sa_bl_get();
    if (isset($_POST['sa_bl_nonce']) && wp_verify_nonce((string) $_POST['sa_bl_nonce'], 'sa_bl')) {
        foreach (['email', 'ip', 'phone'] as $k) {
            $raw = preg_split('/[\s,;]+/', (string) wp_unslash($_POST['sa_bl_' . $k] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $l[$k] = array_values(array_unique(array_filter(array_map(static fn($v) => sa_bl_norm($k, (string) $v), $raw))));
        }
        update_option('sa_block_list', $l, false);
        echo '<div class="notice notice-success"><p>Saved.</p></div>';
    }
    echo '<div class="wrap"><h1>Block list</h1><p>Matches at checkout and on the contact, parts, fitment and return forms. Customers see a neutral message at checkout; forms look like they sent but nothing is delivered. One entry per line. Phones match on the last 9 digits.</p><form method="post">';
    wp_nonce_field('sa_bl', 'sa_bl_nonce');
    $lab = ['email' => 'Emails', 'ip' => 'IP addresses', 'phone' => 'Phone numbers'];
    foreach ($lab as $k => $t) {
        echo '<h2>' . esc_html($t) . '</h2><textarea name="sa_bl_' . esc_attr($k) . '" rows="5" class="large-text code">' . esc_textarea(implode("\n", $l[$k])) . '</textarea>';
    }
    echo '<p><button class="button button-primary">Save block list</button></p></form><h2>Recent blocks</h2>';
    $log = get_option('sa_block_log', []);
    if (!$log) echo '<p>None yet.</p>';
    else { echo '<table class="widefat striped" style="max-width:520px"><tr><th>Time</th><th>Where</th><th>Matched</th></tr>';
        foreach ((array) $log as $r) echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i', (int) $r['t'])) . '</td><td>' . esc_html((string) $r['where']) . '</td><td>' . esc_html((string) $r['kind']) . '</td></tr>';
        echo '</table>'; }
    echo '</div>';
}
