<?php
/**
 * Plugin Name: SA Diag (anonymous error reports)
 * Description: Collects scrubbed storefront JS errors, checkout error categories and PHP fatals. No customer, order, IP or cookie data is stored. Read with `wp sa diag`.
 */
if (!defined('ABSPATH')) { exit; }

const SA_DIAG_OPT = 'sa_diag_groups';
const SA_DIAG_DAY = 'sa_diag_day';
const SA_DIAG_MAX_GROUPS = 150;
const SA_DIAG_DAY_CAP = 300;

/** Strip anything personal or sensitive from a string. Paid-method and risk wording is never kept. */
function sa_diag_scrub($s, $n = 200) {
    $s = (string) $s;
    $s = preg_replace('~https?://[^\s"\']+~i', '<url>', $s);
    $s = preg_replace('~[\w.+-]+@[\w-]+\.[\w.-]+~', '<email>', $s);
    $s = preg_replace('~(wc_order_|order_key=|key=)[\w-]+~i', '<key>', $s);
    $s = preg_replace('~\b[0-9a-f]{16,}\b~i', '<id>', $s);
    $s = preg_replace('~\+?\d[\d\s().-]{6,}\d~', '#', $s);
    $s = preg_replace('~\d{4,}~', '#', $s);
    if (preg_match('~fraud|risk|score|velocity|vpn|proxy|blocked|block list|blacklist|suspicious|geo|country|ip address~i', $s)) {
        return '<payment declined>';
    }
    $s = trim(preg_replace('~\s+~', ' ', $s));
    return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
}

function sa_diag_page_type() {
    if (!function_exists('is_front_page')) { return 'other'; }
    if (is_front_page()) { return 'home'; }
    if (function_exists('is_checkout') && is_checkout()) { return 'checkout'; }
    if (function_exists('is_cart') && is_cart()) { return 'cart'; }
    if (function_exists('is_product') && is_product()) { return 'product'; }
    if (function_exists('is_product_category') && is_product_category()) { return 'category'; }
    if (function_exists('is_shop') && is_shop()) { return 'shop'; }
    if (function_exists('is_account_page') && is_account_page()) { return 'account'; }
    return 'other';
}

function sa_diag_store(array $r) {
    $day = gmdate('Ymd');
    $d = get_option(SA_DIAG_DAY, []);
    if (!is_array($d) || ($d['d'] ?? '') !== $day) { $d = ['d' => $day, 'n' => 0]; }
    if ($d['n'] >= SA_DIAG_DAY_CAP) { return false; }
    $d['n']++;
    update_option(SA_DIAG_DAY, $d, false);

    $key = $r['k'] . '|' . preg_replace('~#+|<[a-z]+>~', '', $r['msg']) . '|' . ($r['src'] ?? '') . '|' . ($r['pt'] ?? '');
    $fp = substr(sha1($key), 0, 10);
    $g = get_option(SA_DIAG_OPT, []);
    if (!is_array($g)) { $g = []; }
    if (!isset($g[$fp])) {
        if (count($g) >= SA_DIAG_MAX_GROUPS) {
            uasort($g, static fn($a, $b) => ($a['last'] ?? 0) <=> ($b['last'] ?? 0));
            array_shift($g);
        }
        $g[$fp] = ['k' => $r['k'], 'msg' => $r['msg'], 'src' => $r['src'] ?? '', 'line' => $r['line'] ?? 0,
            'pt' => $r['pt'] ?? '', 'n' => 0, 'first' => time(), 'last' => time(), 'ua' => []];
    }
    $g[$fp]['n']++;
    $g[$fp]['last'] = time();
    if (!empty($r['ua'])) { $g[$fp]['ua'][$r['ua']] = ($g[$fp]['ua'][$r['ua']] ?? 0) + 1; }
    update_option(SA_DIAG_OPT, $g, false);
    return true;
}

add_action('rest_api_init', static function () {
    register_rest_route('sa/v1', '/diag', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $raw = $req->get_body();
            if (strlen($raw) > 4096) { return new WP_REST_Response(['error' => 'too large'], 413); }
            $b = json_decode($raw, true);
            if (!is_array($b) || !in_array($b['k'] ?? '', ['js', 'checkout'], true)) {
                return new WP_REST_Response(['error' => 'bad report'], 400);
            }
            $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
            $tk = 'sa_dg_' . substr(hash('sha256', $ip . gmdate('YmdH') . wp_salt('auth')), 0, 16);
            $c = (int) get_transient($tk);
            if ($c >= 20) { return new WP_REST_Response(['error' => 'slow down'], 429); }
            set_transient($tk, $c + 1, HOUR_IN_SECONDS);
            $pts = ['home', 'shop', 'category', 'product', 'cart', 'checkout', 'account', 'other'];
            $uas = ['chrome-m', 'chrome-d', 'safari-m', 'safari-d', 'firefox', 'edge', 'samsung', 'other'];
            $src = isset($b['src']) ? preg_replace('~\?.*$~', '', basename((string) $b['src'])) : '';
            $r = [
                'k' => $b['k'],
                'msg' => sa_diag_scrub($b['msg'] ?? '', 200),
                'src' => sa_diag_scrub($src, 60),
                'line' => max(0, min(99999, (int) ($b['line'] ?? 0))),
                'pt' => in_array($b['pt'] ?? '', $pts, true) ? $b['pt'] : 'other',
                'ua' => in_array($b['ua'] ?? '', $uas, true) ? $b['ua'] : 'other',
            ];
            if ($r['msg'] === '') { return new WP_REST_Response(['error' => 'bad report'], 400); }
            sa_diag_store($r);
            return new WP_REST_Response(['ok' => true], 202);
        },
    ]);
});

/** Client capture: own-origin script errors and checkout validation/payment errors only. */
add_action('wp_head', static function () {
    if (is_admin() || (function_exists('is_customize_preview') && is_customize_preview())) { return; }
    $pt = sa_diag_page_type();
    $url = esc_url_raw(rest_url('sa/v1/diag'));
    ?>
<script>
(function(){var n=0,seen={},U=<?php echo wp_json_encode($url); ?>,P=<?php echo wp_json_encode($pt); ?>;
function ua(){var s=navigator.userAgent,m=/Mobi|Android|iPhone/.test(s);if(/SamsungBrowser/.test(s))return'samsung';if(/Edg\//.test(s))return'edge';if(/Firefox\//.test(s))return'firefox';if(/Chrome\//.test(s))return m?'chrome-m':'chrome-d';if(/Safari\//.test(s))return m?'safari-m':'safari-d';return'other'}
function send(k,msg,src,line){if(n>=3||!msg)return;msg=String(msg).slice(0,200);var key=k+msg;if(seen[key])return;seen[key]=1;n++;
try{var b=JSON.stringify({k:k,msg:msg,src:src||'',line:line||0,pt:P,ua:ua()});
if(navigator.sendBeacon){navigator.sendBeacon(U,new Blob([b],{type:'application/json'}))}else{var x=new XMLHttpRequest();x.open('POST',U,true);x.setRequestHeader('Content-Type','application/json');x.send(b)}}catch(e){}}
window.addEventListener('error',function(e){if(!e.filename||e.filename.indexOf(location.origin)!==0)return;send('js',e.message,e.filename,e.lineno)});
window.addEventListener('unhandledrejection',function(e){var r=e.reason;var m=r&&r.message?r.message:'';var s=r&&r.stack?(String(r.stack).match(/https?:\/\/[^\s)]+/)||[''])[0]:'';if(s&&s.indexOf(location.origin)!==0)return;send('js','Unhandled promise: '+m,s,0)});
document.addEventListener('DOMContentLoaded',function(){if(P!=='checkout'||!window.jQuery)return;
jQuery(document.body).on('checkout_error',function(){var t=jQuery('.woocommerce-error li').first().text();send('checkout',t,'checkout',0)})});
})();
</script>
    <?php
}, 1);

/** PHP fatals on public requests, with paths made relative and the stack trace dropped. */
add_action('init', static function () {
    if (is_admin() || (defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) { return; }
    register_shutdown_function(static function () {
        try {
            $e = error_get_last();
            if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { return; }
            if (!function_exists('update_option') || !function_exists('get_option')) { return; }
            $first = strtok((string) $e['message'], "\n");
            $first = str_replace([ABSPATH, WP_CONTENT_DIR], ['', 'wp-content'], (string) $first);
            sa_diag_store([
                'k' => 'server', 'msg' => sa_diag_scrub($first, 200),
                'src' => sa_diag_scrub(basename((string) $e['file']), 60), 'line' => (int) $e['line'],
                'pt' => 'other', 'ua' => '',
            ]);
        } catch (\Throwable $t) { /* never break a request while reporting */ }
    });
}, 1);

/** Failed payments: gateway id and a category only. No order id, no customer, no fraud detail. */
add_action('woocommerce_order_status_failed', static function ($order_id) {
    try {
        $o = wc_get_order($order_id);
        $gw = $o ? sanitize_key((string) $o->get_payment_method()) : 'unknown';
        sa_diag_store(['k' => 'server', 'msg' => 'Order marked failed, gateway ' . $gw, 'src' => 'order-status', 'line' => 0, 'pt' => 'checkout', 'ua' => '']);
    } catch (\Throwable $t) { /* ignore */ }
}, 20);

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sa diag', static function ($args, $assoc) {
        $g = get_option(SA_DIAG_OPT, []);
        $d = get_option(SA_DIAG_DAY, []);
        if (!is_array($g)) { $g = []; }
        uasort($g, static fn($a, $b) => $b['n'] <=> $a['n']);
        if (isset($assoc['clear'])) { delete_option(SA_DIAG_OPT); WP_CLI::success('cleared'); return; }
        WP_CLI::line(sprintf('groups=%d today=%d/%d', count($g), (int) ($d['n'] ?? 0), SA_DIAG_DAY_CAP));
        foreach ($g as $fp => $x) {
            WP_CLI::line(sprintf('%s %-8s n=%-4d %-8s last=%s %s:%d  %s  ua=%s', $fp, $x['k'], $x['n'], $x['pt'],
                gmdate('m-d H:i', (int) $x['last']), $x['src'], $x['line'], $x['msg'], wp_json_encode($x['ua'])));
        }
    });
}
