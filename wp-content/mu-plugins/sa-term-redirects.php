<?php
/**
 * Plugin Name: Supreme merged category redirects
 * Description: 301 from the URL of a merged or removed product category to the category that replaced it. Map lives in the option sa_term_redirects (old path => new URL).
 */
if (!defined('ABSPATH')) { exit; }

add_action('template_redirect', static function (): void {
    if (is_admin() || !is_404()) {
        return;
    }
    $map = get_option('sa_term_redirects', []);
    if (!is_array($map) || !$map) {
        return;
    }
    $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $path = '/' . trim(strtolower($path), '/') . '/';
    // Strip a pagination suffix so /old/page/2/ lands on the new category.
    $base = preg_replace('~page/\d+/$~', '', $path);
    foreach ([$path, $base] as $try) {
        if (isset($map[$try]) && is_string($map[$try]) && $map[$try] !== '') {
            wp_safe_redirect(esc_url_raw($map[$try]), 301);
            exit;
        }
    }
}, 1);
