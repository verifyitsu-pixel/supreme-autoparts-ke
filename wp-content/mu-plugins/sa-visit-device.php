<?php
/**
 * Plugin Name: SA Private Visit Device Detail
 * Description: Consent-controlled, browser-reported device detail (model, screen, language, timezone, network type) for private order and journey review. No fingerprint hash, replay, precise location or customer-facing use.
 * Version: 1.0.0
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

function sa_visit_device_table(): string { global $wpdb; return $wpdb->prefix . 'sa_visit_device'; }

add_action('init', static function (): void {
    if (get_option('sa_visit_device_schema') === '1') { return; }
    global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = sa_visit_device_table(); $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE {$table} (
        session char(32) NOT NULL,
        visitor char(32) NOT NULL,
        ts datetime NOT NULL,
        summary varchar(600) NOT NULL DEFAULT '',
        detail varchar(1200) NOT NULL DEFAULT '',
        network_ip varchar(45) NOT NULL DEFAULT '',
        fwd varchar(190) NOT NULL DEFAULT '',
        PRIMARY KEY (session), KEY visitor_ts (visitor,ts), KEY ts (ts)
    ) {$charset};");
    update_option('sa_visit_device_schema', '1', false);
});

add_action('sa_journey_prune', static function (): void {
    global $wpdb; $table = sa_visit_device_table();
    $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE ts < %s", gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)));
    $cut = $wpdb->get_var("SELECT session FROM {$table} ORDER BY ts DESC LIMIT 1 OFFSET 50000");
    if ($cut) { $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE ts <= (SELECT ts FROM (SELECT ts FROM {$table} WHERE session=%s) x)", $cut)); }
});

/** Compact one-line rendering of a stored device row, with honest provenance labels. */
function sa_visit_device_summary(array $d): string {
    $bits = [];
    if (!empty($d['summary'])) { $bits[] = $d['summary']; }
    return implode(' · ', $bits);
}

/** Latest stored device detail for a browser session, or []. */
function sa_visit_device_for_session(string $session): array {
    if (!function_exists('sa_journey_id') || sa_journey_id($session) === '') { return []; }
    global $wpdb; $table = sa_visit_device_table();
    $row = $wpdb->get_row($wpdb->prepare("SELECT summary, detail, ts, network_ip, fwd FROM {$table} WHERE session=%s", $session), ARRAY_A);
    return is_array($row) ? $row : [];
}

/** @param string[] $sessions */
function sa_visit_device_for_sessions(array $sessions): array {
    global $wpdb;
    $sessions = array_values(array_filter(array_map('sa_journey_id', $sessions)));
    if (!$sessions) { return []; }
    $table = sa_visit_device_table();
    $in = implode(',', array_fill(0, count($sessions), '%s'));
    $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT session, summary, detail, ts, network_ip, fwd FROM {$table} WHERE session IN ({$in})", $sessions), ARRAY_A);
    $out = [];
    foreach ($rows as $r) { $out[$r['session']] = $r; }
    return $out;
}

/** Describe the client-supplied forwarding headers against the edge-verified peer. Never trusts their content. */
function sa_journey_forwarding(array $server): string {
    $peer = (string) ($server['REMOTE_ADDR'] ?? '');
    $xff = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));
    $others = [];
    foreach (['HTTP_FORWARDED' => 'Forwarded', 'HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP', 'HTTP_VIA' => 'Via'] as $k => $label) {
        if (!empty($server[$k])) { $others[] = $label; }
    }
    // X-Real-IP is not client-supplied on this stack: nginx (our edge proxy) sets it
    // from the connection peer, and it is the source of the verified peer IP.
    $realip = !empty($server['HTTP_X_REAL_IP']);
    if ($xff === '') {
        $t = $realip ? 'X-Real-IP set by our edge proxy, source of the verified peer' : 'No forwarding headers observed; peer verified at site edge';
        return $others ? $t . '; other forwarding headers present (' . implode(', ', $others) . '), content unverified' : $t;
    }
    $hops = array_values(array_filter(array_map('trim', explode(',', $xff))));
    $valid = array_values(array_filter($hops, static fn($h) => filter_var($h, FILTER_VALIDATE_IP)));
    $n = count($hops);
    $right = $n ? $hops[$n - 1] : '';
    $same = $right !== '' && $peer !== '' && strcasecmp($right, $peer) === 0;
    $claimed = array_slice($valid, 0, $same ? -1 : null);
    $txt = $n . ' X-Forwarded-For hop' . ($n === 1 ? '' : 's') . ' present';
    $txt .= $same ? '; last hop matches the edge-verified peer (added by our proxy)' : '; last hop does not match the edge peer, chain inconsistent';
    if ($claimed) { $txt .= '; earlier client-claimed hops: ' . implode(', ', array_slice($claimed, 0, 4)) . (count($claimed) > 4 ? '…' : '') . ' (unverified)'; }
    if ($realip) { $txt .= '; X-Real-IP set by our edge proxy, source of the verified peer'; }
    if ($others) { $txt .= '; also: ' . implode(', ', $others) . ' (unverified)'; }
    return substr($txt, 0, 190);
}

/** Cached proxycheck.io verdict for an IP, local read only. Never spends an API call here. */
function sa_visit_ip_cached_verdict(string $ip): string {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { return ''; }
    $hit = get_transient('sa_fs_pc_' . hash_hmac('sha256', $ip, wp_salt('auth')));
    if (!is_array($hit)) { return ''; }
    return 'VPN/proxy: proxycheck.io cache - proxy ' . (!empty($hit['proxy']) ? 'YES' : 'no')
        . ', risk ' . (int) ($hit['risk'] ?? 0) . '/100' . (!empty($hit['type']) ? ', ' . $hit['type'] : '')
        . (!empty($hit['country']) ? ', ' . $hit['country'] : '') . ' (cached, at most 12h old; network signal, not a fraud verdict)';
}

add_action('wc_ajax_sa_visit_device', static function (): void {
    nocache_headers();
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) parse_url(home_url(), PHP_URL_HOST);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $origin === '' || parse_url($origin, PHP_URL_HOST) !== $host || (is_user_logged_in() && current_user_can('manage_options'))) { wp_send_json(['accepted' => false], 403); }
    if (($_COOKIE['sa_tconsent'] ?? '') === '0') { wp_send_json(['accepted' => false], 403); }
    $cc = strtoupper((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
    if (!preg_match('/^[A-Z]{2}$/D', $cc) || in_array($cc, ['XX', 'T1'], true)) { $cc = strtoupper((string) ($_COOKIE['sa_geo_cc'] ?? '')); }
    if (in_array($cc, explode(' ', 'AT BE BG HR CY CZ DK EE FI FR DE GR HU IS IE IT LV LI LT LU MT NL NO PL PT RO SK SI ES SE GB CH'), true) && ($_COOKIE['sa_tconsent'] ?? '') !== '1') { wp_send_json(['accepted' => false], 403); }
    $v = sa_journey_id($_COOKIE['sa_jv'] ?? ''); $s = sa_journey_id($_COOKIE['sa_js'] ?? '');
    if (!$v || !$s) { wp_send_json(['accepted' => false], 400); }

    $clean = static function (string $k, string $re, int $max): string {
        $val = substr((string) wp_unslash($_POST[$k] ?? ''), 0, $max * 2);
        return preg_match($re, $val) ? substr($val, 0, $max) : '';
    };
    $model = $clean('model', '/^[A-Za-z0-9 ._+\-()]{0,60}$/D', 60);
    $platform = $clean('platform', '/^[A-Za-z0-9 ._+\-()]{0,40}$/D', 40);
    $arch = $clean('arch', '/^[a-z0-9_\-]{0,20}$/D', 20);
    $bitness = $clean('bitness', '/^[0-9]{1,3}$/D', 3);
    $mobile_hint = $clean('mobile_hint', '/^[01?]$/D', 1);
    $brands = $clean('brands', '/^[A-Za-z0-9 ._;+\-()]{0,190}$/D', 190);
    $screen = $clean('screen', '/^[0-9]{2,5}x[0-9]{2,5}$/D', 24);
    $viewport = $clean('viewport', '/^[0-9]{2,5}x[0-9]{2,5}$/D', 24);
    $dpr = $clean('dpr', '/^[0-9]{1,2}(\.[0-9]{1,2})?$/D', 8);
    $touch = $clean('touch', '/^[0-9]{1,2}$/D', 2);
    $cores = $clean('cores', '/^[0-9]{1,3}$/D', 3);
    $mem = $clean('mem', '/^[0-9]{1,2}(\.[0-9])?$/D', 5);
    $net = $clean('net', '/^(slow-2g|2g|3g|4g)?,?[0-9.]{0,6},?[0-9]{0,4},?[01]?$/D', 40);
    $langs = $clean('langs', '/^[A-Za-z0-9,\-]{0,90}$/D', 90);
    $tz = $clean('tz', '/^[A-Za-z0-9_+\-\/]{0,60}$/D', 60);
    $tzoff = $clean('tzoff', '/^-?[0-9]{1,4}$/D', 5);

    $parts = [];
    if ($brands !== '') { $parts[] = $brands; }
    if ($platform !== '') { $parts[] = $platform; }
    if ($model !== '') { $parts[] = 'model ' . $model; }
    if ($mobile_hint !== '' && $mobile_hint !== '?') { $parts[] = $mobile_hint === '1' ? 'mobile client hint' : 'desktop client hint'; }
    if ($arch !== '') { $parts[] = $arch . ($bitness !== '' ? ' ' . $bitness . '-bit' : ''); }
    $summary = substr(implode(' · ', $parts), 0, 600);

    $detail = [];
    if ($screen !== '') { $detail[] = 'screen ' . $screen . ($dpr !== '' ? ' @' . $dpr . 'x' : ''); }
    if ($viewport !== '') { $detail[] = 'viewport ' . $viewport; }
    if ($touch !== '') { $detail[] = 'touch ' . $touch . 'pt'; }
    if ($cores !== '') { $detail[] = (int) $cores . ' cores'; }
    if ($mem !== '') { $detail[] = '~' . $mem . 'GB RAM (browser estimate)'; }
    if ($net !== '') { $detail[] = 'net ' . $net; }
    if ($langs !== '') { $detail[] = 'lang ' . $langs; }
    if ($tz !== '') { $detail[] = 'TZ ' . $tz . ($tzoff !== '' ? ' (UTC' . ((int) $tzoff <= 0 ? '+' : '-') . sprintf('%d:%02d', intdiv(abs((int) $tzoff), 60), abs((int) $tzoff) % 60) . ')' : ''); }

    $network = sa_journey_network($_SERVER);
    $fwd = sa_journey_forwarding($_SERVER);

    global $wpdb; $table = sa_visit_device_table();
    if ($wpdb->get_var($wpdb->prepare("SELECT session FROM {$table} WHERE session=%s", $s))) { wp_send_json(['accepted' => true, 'duplicate' => true]); }
    $hour = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE network_ip=%s AND ts >= %s", $network['ip'], gmdate('Y-m-d H:i:s', time() - 3600)));
    if ((int) $hour >= 20) { wp_send_json(['accepted' => false], 429); }
    $ok = $wpdb->insert($table, [
        'session' => $s, 'visitor' => $v, 'ts' => gmdate('Y-m-d H:i:s'),
        'summary' => $summary, 'detail' => substr(implode(' · ', $detail), 0, 1200),
        'network_ip' => $network['ip'], 'fwd' => $fwd,
    ], ['%s', '%s', '%s', '%s', '%s', '%s', '%s']);
    wp_send_json(['accepted' => (bool) $ok], $ok ? 200 : 503);
});

add_action('wp_footer', static function (): void {
    if (function_exists('sa_tracking_policy_page') && sa_tracking_policy_page()) { return; }
    if (!function_exists('sa_ga4_allowed') || !sa_ga4_allowed()) { return; }
    if (is_user_logged_in() && current_user_can('manage_options')) { return; }
    ?>
<script>
(function(){
'use strict';
function cookie(n){try{var m=document.cookie.match(new RegExp('(?:^|; )'+n+'=([^;]*)'));return m?decodeURIComponent(m[1]):'';}catch(e){return '';}}
function post(d){var data=new URLSearchParams(d);fetch('/?wc-ajax=sa_visit_device',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:data.toString(),keepalive:true}).catch(function(){});}
function gather(ua){
try{
var s=cookie('sa_js');if(!/^[a-f0-9]{32}$/.test(s))return;
var flag='sa_vd_'+s;try{if(window.localStorage&&localStorage.getItem(flag))return;}catch(e){}
var d={};
d.screen=(window.screen?screen.width+'x'+screen.height:'');
d.viewport=(window.innerWidth||0)+'x'+(window.innerHeight||0);
d.dpr=String(window.devicePixelRatio||'');
d.touch=String(navigator.maxTouchPoints||0);
d.cores=String(navigator.hardwareConcurrency||'');
d.mem=String(navigator.deviceMemory||'');
var c=navigator.connection||{};d.net=[c.effectiveType||'',c.downlink!=null?c.downlink:'',c.rtt!=null?c.rtt:'',c.saveData?'1':''].join(',');
try{d.langs=(navigator.languages||[navigator.language||'']).slice(0,4).join(',');}catch(e){d.langs=navigator.language||'';}
try{d.tz=Intl.DateTimeFormat().resolvedOptions().timeZone||'';}catch(e){d.tz='';}
d.tzoff=String(new Date().getTimezoneOffset());
d.mobile_hint=ua&&typeof ua.mobile==='boolean'?(ua.mobile?'1':'0'):'?';
if(ua){d.platform=[ua.platform||'',ua.platformVersion||''].join(' ').trim();
if(ua.model)d.model=ua.model;
if(ua.architecture)d.arch=ua.architecture;
if(ua.bitness)d.bitness=ua.bitness;
if(ua.fullVersionList&&ua.fullVersionList.length){d.brands=ua.fullVersionList.slice(0,4).map(function(b){return b.brand+' '+b.version;}).join(';');}
else if(ua.brands&&ua.brands.length){d.brands=ua.brands.slice(0,4).map(function(b){return b.brand+' '+b.version;}).join(';');}}
try{if(window.localStorage)localStorage.setItem(flag,'1');}catch(e){}
post(d);
}catch(e){}
}
function start(){
if(window.SA_ANALYTICS_CONSENT!==true)return;
if(cookie('sa_tconsent')==='0')return;
if(cookie('sa_geo_cc')&&' AT BE BG HR CY CZ DK EE FI FR DE GR HU IS IE IT LV LI LT LU MT NL NO PL PT RO SK SI ES SE GB CH '.indexOf(' '+cookie('sa_geo_cc')+' ')>-1&&cookie('sa_tconsent')!=='1')return;
var ua=navigator.userAgentData;
if(ua&&ua.getHighEntropyValues){ua.getHighEntropyValues(['architecture','bitness','model','platform','platformVersion','uaFullVersion','fullVersionList','wow64']).then(function(h){gather(h);},function(){gather(ua);});}
else{gather(null);}
}
if(document.readyState==='complete'||document.readyState==='interactive'){start();}
else{window.addEventListener('DOMContentLoaded',start);}
window.addEventListener('sa:analytics-consent-granted',start);
})();
</script>
<?php
}, 26);

/** Assess order-linked visit IPs (checkout IP + session-observed IPs) with the existing free proxycheck.io budget and cache. Order events only: page renders and bots never spend calls. */
add_action('woocommerce_checkout_order_created', 'sa_visit_device_order_assess', 95);
add_action('woocommerce_store_api_checkout_order_processed', 'sa_visit_device_order_assess', 95);
function sa_visit_device_order_assess($order): void {
    if (!is_object($order) || !method_exists($order, 'get_meta') || $order->get_meta('_sa_visit_ipcheck') || !function_exists('sa_fs_proxycheck')) { return; }
    $ips = [];
    $ip = (string) $order->get_customer_ip_address();
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { $ips[] = $ip; }
    $s = function_exists('sa_journey_id') ? sa_journey_id($order->get_meta('_sa_journey_session')) : '';
    if ($s !== '') {
        global $wpdb;
        $rows = (array) $wpdb->get_col($wpdb->prepare('SELECT DISTINCT network_ip FROM ' . sa_journey_table() . " WHERE session=%s AND network_ip<>'' LIMIT 5", $s));
        foreach ($rows as $r) { if (filter_var($r, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { $ips[] = $r; } }
    }
    $ips = array_values(array_unique($ips));
    if (!$ips) { return; }
    $out = [];
    foreach (array_slice($ips, 0, 5) as $one) {
        $r = sa_fs_proxycheck($one);
        $out[$one] = is_array($r)
            ? ['risk' => (int) $r['risk'], 'proxy' => !empty($r['proxy']), 'type' => (string) $r['type'], 'country' => (string) $r['country'], 'at' => gmdate('Y-m-d H:i:s')]
            : ['unavailable' => true, 'at' => gmdate('Y-m-d H:i:s')];
    }
    $order->update_meta_data('_sa_visit_ipcheck', $out);
    $order->save_meta_data();
}

/** Format order-linked IP verdicts for private admin display. */
function sa_visit_ipcheck_lines($order): array {
    $m = $order->get_meta('_sa_visit_ipcheck');
    if (!is_array($m) || !$m) { return []; }
    $lines = [];
    foreach ($m as $ip => $r) {
        if (!is_array($r)) { continue; }
        $lines[] = $ip . ': ' . (!empty($r['unavailable'])
            ? 'not assessed (free-quota safety cap or provider pause); no conclusion inferred'
            : 'proxy ' . (!empty($r['proxy']) ? 'YES' : 'no') . ', risk ' . (int) ($r['risk'] ?? 0) . '/100' . (!empty($r['type']) ? ', ' . $r['type'] : '') . (!empty($r['country']) ? ', ' . $r['country'] : '') . ' (proxycheck.io, ' . (string) ($r['at'] ?? '') . ' UTC; network signal, not a fraud verdict)');
    }
    return $lines;
}
