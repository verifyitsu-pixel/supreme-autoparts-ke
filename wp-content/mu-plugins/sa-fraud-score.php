<?php
/**
 * Plugin Name: Supreme private fraud score
 * Description: One private Low / Review / High score per new checkout order, merged from local checks and free IP and email-domain lookups. Admin note only. Never blocks, holds, cancels or contacts the customer.
 * License: GPL-2.0-or-later
 *
 * Data sent out, nothing else:
 *   proxycheck.io     the saved checkout IP (cached 12h per IP, capped at 90 calls a day)
 *   StopForumSpam     the saved checkout IP, only when the network score is 50 or more or proxycheck is down
 *   mailcheck.ai      the email DOMAIN only (cached 7 days)
 * No name, address, full email, order number, amount or payment detail leaves the site.
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

function sa_fs_public_ip(string $ip): string {
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? $ip : '';
}
/** Atomic daily slot so a burst of orders can never pass the free limit. */
function sa_fs_slot(string $name, int $limit): bool {
    global $wpdb;
    $opt = 'sa_fs_budget_' . $name . '_' . gmdate('Ymd');
    add_option($opt, '0', '', 'no');
    $n = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=CAST(option_value AS UNSIGNED)+1 WHERE option_name=%s AND CAST(option_value AS UNSIGNED)<%d", $opt, $limit));
    wp_cache_delete($opt, 'options');
    return $n === 1;
}
function sa_fs_get(string $url): ?array {
    $r = wp_remote_get($url, ['timeout' => 5, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65536, 'user-agent' => 'SupremeSecuritySetup/1.0', 'headers' => ['Accept' => 'application/json']]);
    if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) { return null; }
    $d = json_decode((string) wp_remote_retrieve_body($r), true);
    return is_array($d) ? $d : null;
}
/** @return array{risk:int,proxy:bool,type:string,country:string}|null */
function sa_fs_proxycheck(string $ip): ?array {
    $cache = 'sa_fs_pc_' . hash_hmac('sha256', $ip, wp_salt('auth'));
    $hit = get_transient($cache);
    if (is_array($hit)) { return $hit; }
    if (get_transient('sa_fs_pc_paused') || !sa_fs_slot('pc', 90)) { return null; }
    $d = sa_fs_get('https://proxycheck.io/v2/' . rawurlencode($ip) . '?vpn=1&risk=1&asn=1');
    if (!$d || ($d['status'] ?? '') !== 'ok' || !isset($d[$ip]) || !is_array($d[$ip])) {
        if (is_array($d) && in_array($d['status'] ?? '', ['denied', 'error'], true)) { set_transient('sa_fs_pc_paused', 1, HOUR_IN_SECONDS); }
        return null;
    }
    $row = $d[$ip];
    $cc = strtoupper((string) ($row['isocode'] ?? ''));
    $out = [
        'risk'    => max(0, min(100, (int) ($row['risk'] ?? 0))),
        'proxy'   => strtolower((string) ($row['proxy'] ?? 'no')) === 'yes',
        'type'    => substr(preg_replace('/[^A-Za-z0-9 \-]/', '', (string) ($row['type'] ?? '')), 0, 24),
        'country' => preg_match('/^[A-Z]{2}$/D', $cc) ? $cc : '',
    ];
    set_transient($cache, $out, 12 * HOUR_IN_SECONDS);
    return $out;
}
function sa_fs_sfs(string $ip): ?bool {
    $cache = 'sa_fs_sfs_' . hash_hmac('sha256', $ip, wp_salt('auth'));
    $hit = get_transient($cache);
    if ($hit === '1' || $hit === '0') { return $hit === '1'; }
    if (get_transient('sa_fs_sfs_paused') || !sa_fs_slot('sfs', 200)) { return null; }
    $d = sa_fs_get('https://api.stopforumspam.org/api?json&ip=' . rawurlencode($ip));
    if (!$d || (int) ($d['success'] ?? 0) !== 1 || !isset($d['ip']['appears'])) { set_transient('sa_fs_sfs_paused', 1, HOUR_IN_SECONDS); return null; }
    $bad = (int) $d['ip']['appears'] === 1 && (int) ($d['ip']['confidence'] ?? 0) >= 50;
    set_transient($cache, $bad ? '1' : '0', 12 * HOUR_IN_SECONDS);
    return $bad;
}
function sa_fs_domain_disposable(string $domain): ?bool {
    if ($domain === '' || !preg_match('/^[a-z0-9.-]{3,100}$/D', $domain)) { return null; }
    $cache = 'sa_fs_mc_' . md5($domain);
    $hit = get_transient($cache);
    if ($hit === '1' || $hit === '0') { return $hit === '1'; }
    if (get_transient('sa_fs_mc_paused') || !sa_fs_slot('mc', 100)) { return null; }
    $d = sa_fs_get('https://api.mailcheck.ai/domain/' . rawurlencode($domain));
    if (!$d || !isset($d['disposable'])) { set_transient('sa_fs_mc_paused', 1, HOUR_IN_SECONDS); return null; }
    $bad = $d['disposable'] === true;
    set_transient($cache, $bad ? '1' : '0', 7 * DAY_IN_SECONDS);
    return $bad;
}

function sa_fs_run(int $id): void {
    $order = wc_get_order($id);
    if (!$order || !in_array($order->get_created_via(), ['checkout', 'store-api', 'sa_open_pay'], true) || $order->get_meta('_sa_fraud_score_v1') !== '') { return; }
    $lock = 'sa_fs_lock_' . $id;
    if (!add_option($lock, time(), '', 'no')) { return; }
    try {
        $points = 0; $notes = []; $down = [];
        $ip = sa_fs_public_ip((string) $order->get_customer_ip_address());

        // Network signal: proxycheck risk, or Predax if it already cached a score for this IP (read only, no extra call).
        $net = 0; $ipcc = '';
        if ($ip === '') {
            $down[] = 'no public checkout IP';
        } else {
            $pc = sa_fs_proxycheck($ip);
            $px = get_transient('sa_predax_ip_' . hash_hmac('sha256', $ip, wp_salt('auth')));
            if ($pc) {
                $net = $pc['risk'] + ($pc['proxy'] ? 15 : 0);
                $ipcc = $pc['country'];
                if ($pc['proxy'] || $pc['risk'] >= 30) { $notes[] = 'Network: ' . ($pc['proxy'] ? ($pc['type'] !== '' ? $pc['type'] : 'proxy') . ' flagged, ' : '') . 'IP risk ' . $pc['risk'] . '/100'; }
            } else {
                $down[] = 'IP lookup unavailable';
            }
            if (is_array($px) && isset($px['score'])) { $net = max($net, (int) round((float) $px['score'])); }
            $net = min(100, $net);
            // Second opinion only on a flag or an outage.
            if (($net >= 50 || !$pc) && ($bad = sa_fs_sfs($ip)) !== null && $bad) {
                $net = min(100, $net + 25);
                $notes[] = 'IP appears on StopForumSpam with high confidence';
            }
        }
        $points += (int) round($net * 0.6);

        // Local signals.
        $email = strtolower(trim((string) $order->get_billing_email()));
        $dom = strrchr($email, '@'); $dom = $dom === false ? '' : substr($dom, 1);
        $disp = false;
        if (function_exists('sa_local_indicators')) {
            $facts = ['email' => $email, 'first' => (string) $order->get_billing_first_name(), 'last' => (string) $order->get_billing_last_name(), 'billing_country' => strtoupper((string) $order->get_billing_country()), 'ip_country' => $ipcc, 'ip_orders' => 0, 'email_orders' => 0];
            foreach (sa_local_indicators($facts) as $line) {
                if (stripos($line, 'Disposable') === 0) { $disp = true; $points += 25; }
                elseif (stripos($line, 'Billing name') === 0) { $points += 20; $notes[] = 'Billing name looks like a placeholder'; }
                elseif (stripos($line, 'Approximate IP country') === 0) { $points += 10; $notes[] = 'IP country ' . $ipcc . ' differs from billing country'; }
            }
        }
        if (!$disp && $dom !== '' && ($m = sa_fs_domain_disposable($dom)) === true) { $disp = true; $points += 25; }
        if ($disp) { array_unshift($notes, 'Email domain is a disposable-mail domain'); }

        // Velocity: other orders from the same IP or email in the last 24h, and earlier failed or cancelled tries.
        $since = time() - DAY_IN_SECONDS;
        $same = 0; $failed = 0;
        $q = ['limit' => 20, 'date_created' => '>' . $since, 'exclude' => [$id], 'return' => 'objects'];
        if ($ip !== '') {
            foreach (wc_get_orders($q + ['customer_ip_address' => $ip]) as $o) { $same++; if (in_array($o->get_status(), ['failed', 'cancelled'], true)) { $failed++; } }
        }
        if ($email !== '') {
            foreach (wc_get_orders($q + ['billing_email' => $email]) as $o) { $same++; if (in_array($o->get_status(), ['failed', 'cancelled'], true)) { $failed++; } }
        }
        if ($same >= 3) { $points += 15; $notes[] = $same . ' other orders from this IP or email in 24h'; }
        if ($failed >= 2) { $points += 15; $notes[] = $failed . ' failed or cancelled attempts in 24h'; }

        $points = max(0, min(100, $points));
        $level = $points >= 70 ? 'High' : ($points >= 35 ? 'Review' : 'Low');
        if ($down && $level === 'Low' && !$notes) { $notes[] = 'Partly unchecked: ' . implode(', ', $down); }
        $notes = array_slice(array_values(array_unique($notes)), 0, 3);
        $text = 'Fraud score | ' . $level . "\nAssessed: " . gmdate('Y-m-d H:i:s') . ' UTC' . "\nScore: " . $level . ' (' . $points . "/100, a review aid, not a fraud verdict).";
        $text .= $notes ? "\nNotes:\n- " . implode("\n- ", $notes) : "\nNotes: nothing unusual found.";
        $text .= "\nSent out: checkout IP, email domain only. Admin-private. No block, hold or customer contact.";
        sa_risk_note($order, 'fraud_score', $text);
        $order->update_meta_data('_sa_fraud_score_v1', (string) $points);
        $order->update_meta_data('_sa_fraud_level_v1', $level);
        $order->save_meta_data();
        if ($level === 'High' && function_exists('sa_local_alert')) {
            sa_local_alert($order, 'Fraud score is High (' . $points . '/100). Review the order note privately. Nothing was blocked.');
        }
    } finally {
        delete_option($lock);
    }
}
add_action('sa_fraud_score_run', 'sa_fs_run');
add_action('woocommerce_new_order', static function ($id): void {
    add_action('shutdown', static function () use ($id): void {
        $o = wc_get_order((int) $id);
        if (!$o || !in_array($o->get_created_via(), ['checkout', 'store-api', 'sa_open_pay'], true) || $o->get_meta('_sa_fraud_queued_v1') === '1') { return; }
        $o->update_meta_data('_sa_fraud_queued_v1', '1');
        $o->save_meta_data();
        // Fifteen seconds later, so the existing Predax screening has usually cached its result first.
        if (function_exists('as_schedule_single_action')) { as_schedule_single_action(time() + 15, 'sa_fraud_score_run', [(int) $id], 'sa-private-security'); }
        else { wp_schedule_single_event(time() + 15, 'sa_fraud_score_run', [(int) $id]); }
    });
}, 97);
