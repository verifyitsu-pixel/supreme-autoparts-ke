<?php
/** Permanent redirects for the two retired Tank 300 brake pad listings (merged into one Front/Rear product, 2026-12-04). */
if (!defined('ABSPATH')) { exit; }

add_action('template_redirect', static function () {
    if (!is_404()) { return; }
    $path = trim((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
    $map = [
        'product/front-brake-pad-set-for-gwm-tank-300-2-0t-2020-2026-ref-3501119xkm01a' => 'front',
        'product/rear-brake-pad-set-for-gwm-tank-300-2-0t-2020-2026-ref-3502140xkm01a' => 'rear',
    ];
    if (!isset($map[$path])) { return; }
    $new = get_permalink(76526);
    if (!$new) { return; }
    wp_safe_redirect(add_query_arg('attribute_position', ucfirst($map[$path]), $new), 301);
    exit;
}, 1);
