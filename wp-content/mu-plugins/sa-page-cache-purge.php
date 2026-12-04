<?php
/**
 * SA page cache purge: clears the advanced-cache.php drop-in's file cache on
 * content changes (products, posts, reviews, theme/plugin updates) and from
 * the admin bar. Cache TTL is 30 minutes; this makes edits visible at once.
 */
if (!defined('ABSPATH')) {
    exit;
}

function sa_page_cache_dir(): string {
    return WP_CONTENT_DIR . '/cache/sa-page';
}

function sa_page_cache_purge(bool $force = false): int {
    $dir = sa_page_cache_dir();
    if (!is_dir($dir)) {
        return 0;
    }
    // Coalesce automatic purges: bulk imports/updates save posts continuously and
    // a full wipe per save kept every visitor on a cold cache. Automatic purges
    // run at most once a minute; manual purges (admin bar, WP-CLI) stay instant.
    $marker = $dir . '/.last-purge';
    if (!$force && is_file($marker) && (time() - (int) filemtime($marker)) < 60) {
        // Never drop a skipped purge: run one full purge when the window ends.
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled('sa_page_cache_deferred_purge')) {
            wp_schedule_single_event(time() + 65 - (time() - (int) filemtime($marker)), 'sa_page_cache_deferred_purge');
        }
        return 0;
    }
    $cleared = 0;
    foreach (glob($dir . '/*.html') ?: [] as $file) {
        if (unlink($file)) {
            $cleared++;
        }
    }
    touch($marker);
    if (function_exists('do_action')) {
        do_action('sa_page_cache_full_purge', $cleared);
    }
    return $cleared;
}

add_action('sa_page_cache_deferred_purge', static function () {
    sa_page_cache_purge(true);
});

/**
 * Immediate targeted purge for one product: removes every cached page that links
 * to it (its own page, its categories, home rows, search) the moment price, stock
 * or status changes. A full purge still follows within about a minute because a
 * price change can reorder lists that do not contain the product.
 */
function sa_page_cache_purge_product(int $product_id): int {
    static $calls = 0;
    $dir = sa_page_cache_dir();
    if ($product_id <= 0 || !is_dir($dir)) {
        return 0;
    }
    $link = get_permalink($product_id);
    $path = $link ? (string) wp_parse_url($link, PHP_URL_PATH) : '';
    $files = glob($dir . '/*.html') ?: [];
    if ($path === '' || ++$calls > 20 || count($files) > 3000) {
        return sa_page_cache_purge(false); // bulk edit: coalesced full purge
    }
    $cleared = 0;
    foreach ($files as $file) {
        $body = @file_get_contents($file);
        if ($body !== false && strpos($body, $path) !== false && @unlink($file)) {
            $cleared++;
        }
    }
    sa_page_cache_purge(false); // full purge now or deferred to the end of the window
    return $cleared;
}
foreach (['woocommerce_update_product', 'woocommerce_new_product', 'woocommerce_update_product_variation', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status'] as $sa_pc_ph) {
    add_action($sa_pc_ph, static function ($id) {
        sa_page_cache_purge_product((int) $id);
    }, 19);
}
add_action('woocommerce_product_set_stock', static function ($product) {
    if (is_object($product) && method_exists($product, 'get_id')) {
        sa_page_cache_purge_product((int) $product->get_id());
    }
}, 19);
add_action('woocommerce_variation_set_stock', static function ($product) {
    if (is_object($product) && method_exists($product, 'get_parent_id')) {
        sa_page_cache_purge_product((int) $product->get_parent_id());
    }
}, 19);
add_action('woocommerce_scheduled_sales', static function () {
    sa_page_cache_purge(true);
}, 99);
add_action('updated_post_meta', static function ($mid, $post_id, $key) {
    if (in_array($key, ['_price', '_regular_price', '_sale_price', '_stock', '_stock_status'], true)) {
        sa_page_cache_purge_product((int) $post_id);
    }
}, 19, 3);

foreach (['save_post', 'deleted_post', 'trashed_post', 'comment_post', 'wp_set_comment_status', 'woocommerce_update_product', 'woocommerce_product_set_stock', 'switch_theme', 'upgrader_process_complete', 'customize_save_after'] as $sa_pc_hook) {
    add_action($sa_pc_hook, static function () {
        sa_page_cache_purge(false);
    }, 20);
}

add_action('admin_bar_menu', static function (WP_Admin_Bar $bar): void {
    if (!current_user_can('manage_options')) {
        return;
    }
    $bar->add_node([
        'id'    => 'sa-purge-page-cache',
        'title' => 'Purge page cache',
        'href'  => wp_nonce_url(add_query_arg('sa_purge_page_cache', '1'), 'sa_purge_page_cache'),
    ]);
}, 100);

add_action('admin_init', static function (): void {
    if (!current_user_can('manage_options') || !isset($_GET['sa_purge_page_cache'])) {
        return;
    }
    check_admin_referer('sa_purge_page_cache');
    $cleared = sa_page_cache_purge(true);
    wp_safe_redirect(add_query_arg('sa_page_cache_purged', $cleared, remove_query_arg(['sa_purge_page_cache', '_wpnonce'])));
    exit;
});

add_action('admin_notices', static function (): void {
    if (isset($_GET['sa_page_cache_purged'])) {
        echo '<div class="notice notice-success is-dismissible"><p>Page cache purged (' . esc_html((string) absint($_GET['sa_page_cache_purged'])) . ' entries).</p></div>';
    }
});

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sa purge-page-cache', static function (): void {
        WP_CLI::success('Purged ' . sa_page_cache_purge(true) . ' cached pages.');
    });
}
