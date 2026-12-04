<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

remove_action('woocommerce_before_main_content', 'woocommerce_output_content_wrapper', 10);
remove_action('woocommerce_after_main_content', 'woocommerce_output_content_wrapper_end', 10);

add_action('woocommerce_before_main_content', static function (): void {
    echo '<main id="primary" class="sa-main sa-woo"><div class="sa-container">';
}, 10);

add_action('woocommerce_after_main_content', static function (): void {
    echo '</div></main>';
}, 10);

add_filter('woocommerce_enqueue_styles', static function (array $styles): array {
    return $styles;
});

add_filter('loop_shop_per_page', static fn (): int => 24);
add_filter('loop_shop_columns', static fn (): int => 4);

// Mega-store default: popularity, then newest — not random clone dumps.
add_filter('woocommerce_default_catalog_orderby', static fn (): string => 'popularity');
add_filter('woocommerce_catalog_orderby', static function (array $options): array {
    // Lead with shopper-familiar labels; keep Woo keys intact.
    $ordered = [];
    foreach (['popularity' => __('Best selling', 'supreme-autoparts'), 'date' => __('Newest', 'supreme-autoparts'), 'price' => __('Price: low to high', 'supreme-autoparts'), 'price-desc' => __('Price: high to low', 'supreme-autoparts')] as $key => $label) {
        if (isset($options[$key])) {
            $ordered[$key] = $label;
        }
    }
    foreach ($options as $key => $label) {
        if (!isset($ordered[$key])) {
            $ordered[$key] = $label;
        }
    }
    return $ordered;
});


add_filter('woocommerce_product_add_to_cart_text', static function (string $text): string {
    return __('Add to cart', 'supreme-autoparts');
});

add_filter('woocommerce_add_to_cart_fragments', static function (array $fragments): array {
    $count = (function_exists('WC') && WC()->cart) ? (int) WC()->cart->get_cart_contents_count() : 0;
    $fragments['span.sa-cart-count'] = '<span class="sa-cart-count" data-sa-cart-count>' . esc_html((string) $count) . '</span>';
    ob_start();
    woocommerce_mini_cart();
    $mini = ob_get_clean();
    $fragments['div.widget_shopping_cart_content'] = '<div class="widget_shopping_cart_content">' . $mini . '</div>';
    return $fragments;
});

// Quantity steppers markup wrapper.
add_action('wp_footer', static function (): void {
    if (!function_exists('is_woocommerce')) {
        return;
    }
}, 5);

add_filter('woocommerce_sale_flash', static function (string $html): string {
    return '<span class="onsale sa-badge sa-badge--sale">' . esc_html__('Sale', 'supreme-autoparts') . '</span>';
});


add_filter('woocommerce_loop_add_to_cart_args', static function (array $args): array {
    $class = isset($args['class']) ? (string) $args['class'] : 'button';
    if (strpos($class, 'sa-btn') === false) {
        $class .= ' sa-btn sa-btn--block sa-product-card__atc';
    }
    $args['class'] = trim(preg_replace('/\s+/', ' ', $class));
    return $args;
});

// Keep KES code readable when display currency is KES (geo layer may pass KES).
add_filter('woocommerce_currency_symbol', static function (string $symbol, string $currency): string {
    if (strtoupper($currency) === 'KES' && $symbol !== '' && stripos($symbol, 'KES') === false) {
        return 'KES';
    }
    return $symbol;
}, 10, 2);

// Custom product cards — suppress default loop title/price/thumb/button (rendered in content-product.php).
add_action('init', static function (): void {
    remove_action('woocommerce_before_shop_loop_item_title', 'woocommerce_show_product_loop_sale_flash', 10);
    remove_action('woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10);
    remove_action('woocommerce_shop_loop_item_title', 'woocommerce_template_loop_product_title', 10);
    remove_action('woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10);
    remove_action('woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_rating', 5);
    remove_action('woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10);
    remove_action('woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10);
    remove_action('woocommerce_after_shop_loop_item', 'woocommerce_template_loop_product_link_close', 5);
});


/**
 * Checkout / order-received body classes for styling hooks.
 */
add_filter('body_class', static function (array $classes): array {
    if (function_exists('is_checkout') && is_checkout()) {
        $classes[] = 'sa-is-checkout';
    }
    if (function_exists('is_order_received_page') && is_order_received_page()) {
        $classes[] = 'sa-is-order-received';
    }
    return $classes;
});

/**
 * Empty checkout cart → redirect to cart (which shows enquire CTA).
 */
add_action('template_redirect', static function (): void {
    if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page() || (function_exists('is_checkout_pay_page') && is_checkout_pay_page())) {
        return;
    }
    if (!function_exists('WC') || !WC()->cart) {
        return;
    }
    if (WC()->cart->is_empty()) {
        wp_safe_redirect(wc_get_cart_url());
        exit;
    }
}, 20);

/**
 * Default create-account checkbox off (guest-friendly); remember me handled in templates.
 */
add_filter('woocommerce_create_account_default_checked', static fn (): bool => false);

add_filter('gettext', static function ($translated, $text, $domain) {
    if (is_string($text) && $text === 'Proceed to checkout' && in_array($domain, ['woocommerce', 'default'], true)) {
        return __('Checkout', 'supreme-autoparts');
    }
    return $translated;
}, 20, 3);

/**
 * WooCommerce transactional email branding (light logo on light header).
 */
add_filter('woocommerce_email_header_image', static function ($url) {
    // Always prefer a stable theme-hosted logo so every transactional email shows brand.
    foreach (['logo-light.jpg', 'logo-light.png', 'logo.png', 'icon.png'] as $f) {
        if (is_readable(SA_THEME_DIR . '/assets/' . $f)) {
            return set_url_scheme(SA_THEME_URI . '/assets/' . $f . '?v=emblem2', 'https');
        }
    }
    $forced = (string) get_option('sa_email_logo_url', '');
    if ($forced !== '' && filter_var($forced, FILTER_VALIDATE_URL)) {
        return set_url_scheme($forced, 'https');
    }
    $opt = (string) get_option('woocommerce_email_header_image', '');
    if ($opt !== '' && filter_var($opt, FILTER_VALIDATE_URL)) {
        return set_url_scheme($opt, 'https');
    }
    if (function_exists('sa_theme_logo_url')) {
        return set_url_scheme(sa_theme_logo_url(true), 'https');
    }
    return $url;
});

add_filter('woocommerce_email_styles', static function (string $css): string {
    $css .= "\nbody { background-color: #f4f4f5; }\n";
    $css .= "#wrapper { background-color: #f4f4f5; }\n";
    $css .= "#template_header { background-color: #ffffff !important; border-radius: 8px 8px 0 0; }\n";
    $css .= "#template_header h1 { color: #0B0B0D !important; }\n";
    $css .= "#template_header_image img { max-height: 64px; width: auto; max-width: 220px; margin: 16px 0; }\n";
    $css .= "#template_footer { color: #71717a; }\n";
    $css .= "a { color: #F5A623; }\n";
    // Order line-item product thumbnails (email clients).
    $css .= "td.td img, #body_content_inner img.sa-email-product-thumb, #body_content_inner table.td img {";
    $css .= " height: auto !important; max-width: 64px !important; width: 64px !important;";
    $css .= " border: 0; display: block; object-fit: contain; }\n";
    $css .= "td.td img.sa-shopify-cdn-photo { max-width: 64px !important; }\n";
    return $css;
});

add_filter('woocommerce_email_base_color', static fn (): string => '#0B0B0D');
add_filter('woocommerce_email_background_color', static fn (): string => '#F4F4F5');
add_filter('woocommerce_email_body_background_color', static fn (): string => '#ffffff');
add_filter('woocommerce_email_text_color', static fn (): string => '#0B0B0D');

/** Friendly From name — never the mailbox address as the visible label. */
add_filter('woocommerce_email_from_name', static fn (): string => 'Supreme Autoparts', 100);

/**
 * Storefront product-loop dedupe: hide near-identical titles on one page of results.
 * Instant relief while DB cleanup drafts the clones. Keep first occurrence.
 */
add_filter('the_posts', static function (array $posts, $query) {
    if (is_admin() || !($query instanceof WP_Query) || !$query->is_main_query()) {
        return $posts;
    }
    if (!function_exists('is_shop')) {
        return $posts;
    }
    $on_catalog = is_shop() || is_product_category() || is_product_tag() || is_search();
    if (!$on_catalog) {
        return $posts;
    }
    if (!function_exists('sa_product_loop_fingerprint')) {
        return $posts;
    }

    $seen = [];
    $out = [];
    foreach ($posts as $post) {
        if (!($post instanceof WP_Post) || $post->post_type !== 'product') {
            $out[] = $post;
            continue;
        }
        $fp = sa_product_loop_fingerprint($post);
        if ($fp !== '' && isset($seen[$fp])) {
            continue; // drop near-duplicate
        }
        if ($fp !== '') {
            $seen[$fp] = true;
        }
        $out[] = $post;
    }
    return $out;
}, 20, 2);


/**
 * Checkout order-summary qty update (AJAX) — refreshes review + shipping totals.
 */
function sa_theme_checkout_update_qty(): void
{
    if (!check_ajax_referer('sa_checkout_qty', 'nonce', false)) {
        wp_send_json_error(['message' => 'Invalid nonce'], 403);
    }
    if (!function_exists('WC') || !WC()->cart) {
        wp_send_json_error(['message' => 'Cart unavailable'], 400);
    }

    $key = isset($_POST['cart_key']) ? wc_clean(wp_unslash((string) $_POST['cart_key'])) : '';
    $qty = isset($_POST['qty']) ? (float) wp_unslash($_POST['qty']) : -1;
    if ($key === '' || $qty < 0) {
        wp_send_json_error(['message' => 'Missing cart key or quantity'], 400);
    }

    $cart = WC()->cart->get_cart();
    if (!isset($cart[$key])) {
        wp_send_json_error(['message' => 'Item not in cart'], 404);
    }

    $qty = (int) floor($qty);
    if ($qty <= 0) {
        WC()->cart->remove_cart_item($key);
    } else {
        WC()->cart->set_quantity($key, $qty, true);
    }

    WC()->cart->calculate_totals();

    if (WC()->cart->is_empty()) {
        wp_send_json_success([
            'empty'    => true,
            'redirect' => wc_get_cart_url(),
        ]);
    }

    wp_send_json_success([
        'empty' => false,
        'count' => (int) WC()->cart->get_cart_contents_count(),
        'total' => wp_strip_all_tags(WC()->cart->get_cart_total()),
    ]);
}
add_action('wp_ajax_sa_checkout_update_qty', 'sa_theme_checkout_update_qty');
add_action('wp_ajax_nopriv_sa_checkout_update_qty', 'sa_theme_checkout_update_qty');

/**
 * USD amount that qualifies the cart for free US shipping. Store option, default 199.
 */
function sa_theme_free_ship_amount(): float
{
    return 0.0; // USA shipping has no minimum.
}

/**
 * True only when the cart merchandise total (after discounts, store currency) meets the threshold.
 */
function sa_theme_cart_has_free_shipping(): bool
{
    if (!function_exists('WC') || !WC()->cart) {
        return false;
    }
    if (function_exists('sa_ship_is_us') && !sa_ship_is_us()) {
        return false; // Free shipping is a US-only offer.
    }
    $subtotal = (float) WC()->cart->get_subtotal();
    $discount = (float) WC()->cart->get_discount_total();
    if ($discount > 0) {
        $subtotal -= $discount;
    }
    if ($subtotal < 0) {
        $subtotal = 0.0;
    }
    return $subtotal + 0.001 >= sa_theme_free_ship_amount();
}

/**
 * Stock and business shipping reach. Fees and eligibility remain checkout rules.
 */
function sa_theme_product_card_meta(WC_Product $product): string
{
    if (!$product->is_in_stock()) {
        return __('Out of stock', 'supreme-autoparts');
    }
    $stock = $product->is_on_backorder(1)
        ? __('Available on backorder', 'supreme-autoparts')
        : __('In stock', 'supreme-autoparts');
    return $stock . ' · ' . __('Ships worldwide', 'supreme-autoparts');
}

/**
 * Buy now: add the simple product and continue to checkout. Pay still leaves the site for Whop.
 */
add_filter('woocommerce_add_to_cart_redirect', static function ($url) {
    if (isset($_REQUEST['sa_buy_now']) && (string) wp_unslash($_REQUEST['sa_buy_now']) === '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : $url;
    }
    return $url;
});

add_action('woocommerce_after_add_to_cart_button', static function (): void {
    global $product;
    if (!$product instanceof WC_Product) {
        return;
    }
    if (!$product->is_type('simple') || !$product->is_purchasable() || !$product->is_in_stock()) {
        return;
    }
    $url = add_query_arg(
        [
            'add-to-cart' => $product->get_id(),
            'sa_buy_now'  => '1',
        ],
        $product->get_permalink()
    );
    printf(
        '<a class="button sa-btn sa-btn--buy" href="%s">%s</a>',
        esc_url($url),
        esc_html__('Buy now', 'supreme-autoparts')
    );
});

/**
 * Real min/max price on shop and search. Empty fields are ignored.
 */
add_action('pre_get_posts', static function ($query): void {
    if (is_admin() || !($query instanceof WP_Query) || !$query->is_main_query()) {
        return;
    }
    if (!function_exists('sa_core_is_catalog_product_query') || !sa_core_is_catalog_product_query($query)) {
        return;
    }
    $read = static function (string $key): ?float {
        if (!isset($_GET[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return null;
        }
        $raw = trim((string) wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        return (float) $raw;
    };
    $min = $read('min_price');
    $max = $read('max_price');
    if ($min === null && $max === null) {
        return;
    }
    if ($min !== null && $min < 0) {
        $min = 0.0;
    }
    if ($max !== null && $min !== null && $max < $min) {
        return;
    }
    $meta = $query->get('meta_query');
    if (!is_array($meta)) {
        $meta = [];
    }
    $clause = [
        'key'     => '_price',
        'type'    => 'DECIMAL(10,2)',
        'compare' => 'BETWEEN',
        'value'   => [$min ?? 0, $max ?? 99999999],
    ];
    $meta[] = $clause;
    $query->set('meta_query', $meta);
}, 30);

/**
 * Same-category products for the add-to-cart sheet. Brand-only terms are skipped when a real category exists.
 *
 * @return list<int>
 */
function sa_theme_related_product_ids(WC_Product $product, int $limit = 8): array
{
    $cat_ids = array_map('intval', $product->get_category_ids());
    $brand_ids = [];
    $brands = get_term_by('slug', 'brands', 'product_cat');
    if ($brands instanceof WP_Term) {
        $children = get_term_children((int) $brands->term_id, 'product_cat');
        if (is_array($children)) {
            $brand_ids = array_map('intval', $children);
        }
        $brand_ids[] = (int) $brands->term_id;
    }
    $use = array_values(array_diff($cat_ids, $brand_ids));
    if ($use === []) {
        $use = $cat_ids;
    }
    if ($use === []) {
        return [];
    }
    $q = new WP_Query([
        'post_type'           => 'product',
        'post_status'         => 'publish',
        'posts_per_page'      => $limit,
        'post__not_in'        => [$product->get_id()],
        'fields'              => 'ids',
        'no_found_rows'       => true,
        'ignore_sticky_posts' => true,
        'tax_query'           => [[
            'taxonomy' => 'product_cat',
            'field'    => 'term_id',
            'terms'    => $use,
        ]],
        'orderby'             => 'date',
        'order'               => 'DESC',
    ]);
    $ids = [];
    foreach ($q->posts as $id) {
        $ids[] = (int) $id;
    }
    return $ids;
}

function sa_theme_added_sheet(): void
{
    $id = isset($_REQUEST['product_id']) ? absint(wp_unslash($_REQUEST['product_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $product = $id > 0 ? wc_get_product($id) : false;
    if (!$product instanceof WC_Product || $product->get_status() !== 'publish') {
        wp_send_json_error(['message' => 'missing'], 404);
    }

    $cart_url = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart/');
    $image = $product->get_image('woocommerce_thumbnail', [
        'class'    => 'sa-added__img',
        'loading'  => 'lazy',
        'decoding' => 'async',
        'alt'      => $product->get_name(),
    ]);

    ob_start();
    ?>
    <div class="sa-added__sheet" role="dialog" aria-modal="true" aria-labelledby="sa-added-title">
      <button type="button" class="sa-added__close" data-sa-added-close aria-label="<?php esc_attr_e('Close', 'supreme-autoparts'); ?>">&times;</button>
      <p class="sa-added__status" id="sa-added-title">
        <span class="sa-added__check" aria-hidden="true">&#10003;</span>
        <?php esc_html_e('Added to cart', 'supreme-autoparts'); ?>
      </p>
      <div class="sa-added__item">
        <div class="sa-added__thumb"><?php echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
        <div>
          <p class="sa-added__name"><?php echo esc_html($product->get_name()); ?></p>
          <p class="sa-added__price"><?php echo wp_kses_post($product->get_price_html()); ?></p>
        </div>
      </div>
      <a class="sa-btn sa-btn--block sa-added__go" href="<?php echo esc_url($cart_url); ?>"><?php esc_html_e('Go to cart', 'supreme-autoparts'); ?></a>
      <?php
      $related = function_exists('sa_ai_cached_related')
          ? sa_ai_cached_related($product, 8)
          : sa_theme_related_product_ids($product, 8);
      if ($related !== []) :
          ?>
        <h3 class="sa-added__more-title"><?php esc_html_e('More like this', 'supreme-autoparts'); ?></h3>
        <ul class="sa-added__row">
          <?php foreach ($related as $rel_id) :
              $rel = wc_get_product($rel_id);
              if (!$rel instanceof WC_Product || !$rel->is_visible()) {
                  continue;
              }
              $rel_img = $rel->get_image('woocommerce_thumbnail', [
                  'class'    => 'sa-added__card-img',
                  'loading'  => 'lazy',
                  'decoding' => 'async',
                  'alt'      => '',
              ]);
              ?>
            <li class="sa-added__card">
              <a href="<?php echo esc_url($rel->get_permalink()); ?>">
                <span class="sa-added__card-photo"><?php echo $rel_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                <span class="sa-added__card-name"><?php echo esc_html($rel->get_name()); ?></span>
                <span class="sa-added__card-price"><?php echo wp_kses_post($rel->get_price_html()); ?></span>
                <span class="sa-added__card-meta"><?php echo esc_html(sa_theme_product_card_meta($rel)); ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php
    $html = (string) ob_get_clean();
    wp_send_json_success(['html' => $html]);
}
add_action('wp_ajax_sa_added_sheet', 'sa_theme_added_sheet');
add_action('wp_ajax_nopriv_sa_added_sheet', 'sa_theme_added_sheet');

/**
 * Shipping option label: name, small secondary line, price (or Free) on the right. No "label:" colon.
 */
add_filter('woocommerce_cart_shipping_method_full_label', static function ($label, $method) {
    if (!$method instanceof \WC_Shipping_Rate) {
        return $label;
    }
    $meta = $method->get_meta_data();
    $sub = '';
    $cost = (float) $method->get_cost();
    $is_fargo = str_contains(strtolower($method->get_method_id() . ' ' . $method->get_label()), 'fargo');
    if ($is_fargo && isset($meta['Weight (kg)']) && (float) $meta['Weight (kg)'] > 0) {
        $sub = sprintf(__('%s kg parcel', 'supreme-autoparts'), rtrim(rtrim(number_format((float) $meta['Weight (kg)'], 1), '0'), '.'));
    } elseif (str_starts_with((string) $method->get_method_id(), 'local_pickup') || $method->get_label() === (defined('SA_STORE_PICKUP_TITLE') ? SA_STORE_PICKUP_TITLE : '')) {
        $sub = __('Ground floor, Njiru, Nairobi', 'supreme-autoparts');
    }
    if ($cost > 0) {
        $price = WC()->cart && WC()->cart->display_prices_including_tax() ? $cost + array_sum($method->get_taxes()) : $cost;
        $price_html = wc_price($price);
    } elseif ($is_fargo) {
        $price_html = esc_html__('Quoted before dispatch', 'supreme-autoparts');
        $sub = '';
    } else {
        $price_html = esc_html__('Free', 'supreme-autoparts');
    }
    return '<span class="sa-ship__name">' . esc_html($method->get_label()) . ($sub !== '' ? '<small class="sa-ship__sub">' . esc_html($sub) . '</small>' : '') . '</span><span class="sa-ship__price">' . $price_html . '</span>';
}, 20, 2);


/**
 * Product page "You may also like" row. Same ranked list as the add-to-cart sheet (AI order when cached,
 * newest-in-category rules otherwise).
 */
function sa_theme_pdp_more_row(): void
{
    $product = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : false;
    if (!$product instanceof WC_Product || !function_exists('sa_ai_cached_related')) {
        return;
    }
    $ids = sa_ai_cached_related($product, 8);
    if ($ids === []) {
        return;
    }
    $has_make = (string) get_post_meta($product->get_id(), '_sa_make', true) !== '';
    echo '<section class="sa-pdp-more" aria-label="' . esc_attr__('More parts', 'supreme-autoparts') . '"><h2 class="sa-pdp-more__title">'
        . esc_html($has_make ? __('You may also like', 'supreme-autoparts') : __('More like this', 'supreme-autoparts'))
        . '</h2><ul class="sa-added__row sa-pdp-more__row">';
    foreach ($ids as $rel_id) {
        $rel = wc_get_product($rel_id);
        if (!$rel instanceof WC_Product || !$rel->is_visible()) {
            continue;
        }
        echo '<li class="sa-added__card"><a href="' . esc_url($rel->get_permalink()) . '"><span class="sa-added__card-photo">'
            . $rel->get_image('woocommerce_thumbnail', ['class' => 'sa-added__card-img', 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '', 'onerror' => "this.closest('li').remove()"]) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '</span><span class="sa-added__card-name">' . esc_html($rel->get_name()) . '</span><span class="sa-added__card-price">'
            . wp_kses_post($rel->get_price_html()) . '</span><span class="sa-added__card-meta">' . esc_html(sa_theme_product_card_meta($rel))
            . '</span></a></li>';
    }
    echo '</ul></section>';
}

/**
 * Cart page upsell row: parts that go with the latest item in the cart (same ranked list as the product page,
 * AI order when cached, rules otherwise), minus anything already in the cart.
 */
add_action('woocommerce_after_cart', static function (): void {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty() || !function_exists('sa_ai_cached_related')) {
        return;
    }
    $in_cart = [];
    $seeds = [];
    foreach (array_reverse(WC()->cart->get_cart()) as $item) { // newest first
        $pid = (int) ($item['product_id'] ?? 0);
        $in_cart[] = $pid;
        $p = wc_get_product($pid);
        if ($p instanceof WC_Product && count($seeds) < 3) {
            $seeds[] = $p;
        }
    }
    $ids = [];
    foreach ($seeds as $seed) {
        foreach (array_slice(array_diff(sa_ai_cached_related($seed, 8), $in_cart), 0, 3) as $rid) {
            $ids[(int) $rid] = (int) $rid;
        }
    }
    $ids = array_slice(array_values($ids), 0, 6);
    if ($ids === []) {
        return;
    }
    echo '<section class="sa-pdp-more sa-cart-more" aria-label="' . esc_attr__('Parts that go with your order', 'supreme-autoparts') . '"><h2 class="sa-pdp-more__title">'
        . esc_html__('Often added with this', 'supreme-autoparts') . '</h2><ul class="sa-added__row sa-pdp-more__row">';
    foreach ($ids as $rel_id) {
        $rel = wc_get_product($rel_id);
        if (!$rel instanceof WC_Product || !$rel->is_visible()) {
            continue;
        }
        echo '<li class="sa-added__card"><a href="' . esc_url($rel->get_permalink()) . '"><span class="sa-added__card-photo">'
            . $rel->get_image('woocommerce_thumbnail', ['class' => 'sa-added__card-img', 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '', 'onerror' => "this.closest('li').remove()"]) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '</span><span class="sa-added__card-name">' . esc_html($rel->get_name()) . '</span><span class="sa-added__card-price">'
            . wp_kses_post($rel->get_price_html()) . '</span></a></li>';
    }
    echo '</ul></section>';
}, 20);

/* Wishlist: guests use localStorage, signed-in customers are saved to their account. */
add_action('woocommerce_after_add_to_cart_button', static function (): void {
    global $product;
    if (!$product instanceof WC_Product) {
        return;
    }
    $saved = is_user_logged_in() ? in_array($product->get_id(), array_map('intval', (array) get_user_meta(get_current_user_id(), 'sa_wishlist', true)), true) : false;
    echo '<button type="button" class="sa-wish" data-id="' . (int) $product->get_id() . '" data-user="' . (is_user_logged_in() ? '1' : '0') . '" data-saved="' . ($saved ? '1' : '0') . '" data-nonce="' . esc_attr(wp_create_nonce('sa_wish')) . '" aria-pressed="false">'
        . '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0 1 12 7.6a4.3 4.3 0 0 1 7.5 2.7c0 5.6-7.5 10.2-7.5 10.2z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>'
        . '<span>Add to wishlist</span></button>';
}, 30);
add_action('wp_ajax_sa_wish_toggle', static function (): void {
    check_ajax_referer('sa_wish', 'nonce');
    $id = (int) ($_POST['id'] ?? 0);
    $uid = get_current_user_id();
    if (!$id || !$uid || get_post_type($id) !== 'product') {
        wp_send_json_error();
    }
    $list = array_values(array_unique(array_map('intval', (array) get_user_meta($uid, 'sa_wishlist', true))));
    $on = !in_array($id, $list, true);
    $list = $on ? array_merge($list, [$id]) : array_values(array_diff($list, [$id]));
    update_user_meta($uid, 'sa_wishlist', $list);
    wp_send_json_success(['saved' => $on]);
});
add_action('wp_footer', static function (): void {
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    ?>
<script>
(function(){var b=document.querySelector('.sa-wish');if(!b)return;var id=b.dataset.id,K='sa_wishlist';
function get(){try{return JSON.parse(localStorage.getItem(K)||'[]')}catch(e){return[]}}
function paint(on){b.setAttribute('aria-pressed',on?'true':'false');b.classList.toggle('is-on',on);b.querySelector('span').textContent=on?'Saved to wishlist':'Add to wishlist';b.querySelector('path').setAttribute('fill',on?'currentColor':'none')}
var on=b.dataset.user==='1'?b.dataset.saved==='1':get().indexOf(+id)>-1;paint(on);
b.addEventListener('click',function(){
 if(b.dataset.user==='1'){var f=new FormData();f.append('action','sa_wish_toggle');f.append('id',id);f.append('nonce',b.dataset.nonce);
  fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>',{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(j&&j.success)paint(j.data.saved)});return}
 var l=get(),i=l.indexOf(+id);if(i>-1)l.splice(i,1);else l.push(+id);localStorage.setItem(K,JSON.stringify(l));paint(i===-1)});})();
</script>
    <?php
}, 50);

/* Buy box: percent off, stock line, reassurance box, heading, confidence rows, empty-reviews tab. */
add_filter('woocommerce_get_price_html', static function ($html, $product) {
    if (is_admin() || !$product instanceof WC_Product || !$product->is_on_sale() || $product->is_type('variable') || strpos($html, 'sa-pct') !== false) {
        return $html;
    }
    $reg = (float) $product->get_regular_price();
    $sale = (float) $product->get_sale_price();
    if ($reg <= 0 || $sale <= 0 || $sale >= $reg) {
        return $html;
    }
    return $html . ' <span class="sa-pct">(' . (int) round((1 - $sale / $reg) * 100) . '% off)</span>';
}, 20, 2);
add_action('woocommerce_single_product_summary', static function (): void {
    global $product;
    if (!$product instanceof WC_Product) {
        return;
    }
    if (!$product->is_in_stock()) {
        echo '<p class="sa-stock sa-stock--out">Out of stock</p>';
    } elseif ($product->get_manage_stock() && $product->get_stock_quantity() !== null && $product->get_stock_quantity() > 0 && $product->get_stock_quantity() <= 5) {
        echo '<p class="sa-stock">Only ' . (int) $product->get_stock_quantity() . ' left</p>';
    } else {
        echo '<p class="sa-stock">In stock</p>';
    }
}, 11);
add_action('woocommerce_single_product_summary', static function (): void {
    echo '<div class="sa-reassure"><p><strong>Easy returns.</strong> 15-day return window.</p><p><strong>Real help.</strong> Ask us on WhatsApp before you order.</p></div>';
    echo '<h2 class="sa-blockhead">Shipping, returns, and payments</h2>';
}, 31);
add_action('woocommerce_single_product_summary', static function (): void {
    echo '<div class="sa-confidence"><h2 class="sa-blockhead">Shop with confidence</h2>'
        . '<div class="sa-conf-row"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2"/></svg><div><strong>Fitment check</strong><span>Send your VIN and we confirm the part number before you order.</span></div></div>'
        . '<div class="sa-conf-row"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M9 7L5 11l4 4M5 11h9a5 5 0 0 1 0 10h-3" fill="none" stroke="currentColor" stroke-width="2"/></svg><div><strong>15-day returns</strong><span>Tell us within 15 days and we will arrange the return.</span></div></div></div>';
}, 36);
add_filter('woocommerce_product_tabs', static function ($tabs) {
    global $product;
    if ($product instanceof WC_Product && (int) $product->get_review_count() === 0) {
        unset($tabs['reviews']);
    }
    return $tabs;
}, 99);

/* Item specifics grid (only rows with real data). */
add_action('woocommerce_after_single_product_summary', static function (): void {
    global $product;
    if (!$product instanceof WC_Product) {
        return;
    }
    $id = $product->get_id();
    $brand = '';
    $cats = [];
    foreach ((array) get_the_terms($id, 'product_cat') as $t) {
        if (!$t instanceof WP_Term) {
            continue;
        }
        $par = $t->parent ? get_term($t->parent, 'product_cat') : null;
        if ($par instanceof WP_Term && strtolower($par->name) === 'brands') {
            $brand = $t->name;
        } elseif (!$par || strtolower($par->name) !== 'brands') {
            $cats[] = $t;
        }
    }
    $make = (string) get_post_meta($id, '_sa_make', true);
    $model = (string) get_post_meta($id, '_sa_model', true);
    $year = (string) get_post_meta($id, '_sa_year', true);
    $fits = trim($make . ' ' . $model . ($year !== '' ? ' ' . $year : ''));
    $catname = $cats ? $cats[0]->name : '';
    $rows = ['Brand' => $brand, 'Part number' => (string) $product->get_sku(), 'Fits' => $fits, 'Category' => $catname];
    $rows = array_filter($rows, static fn ($v) => $v !== '');
    if (!$rows) {
        return;
    }
    echo '<section class="sa-specifics"><h2 class="sa-blockhead">Item specifics</h2><dl>';
    foreach ($rows as $k => $v) {
        echo '<div><dt>' . esc_html($k) . '</dt><dd>' . esc_html($v) . '</dd></div>';
    }
    echo '</dl></section>';
    echo sa_theme_fitcheck_html($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}, 8);

/* Make an offer: opens WhatsApp with a pre-filled message. */
add_action('woocommerce_after_add_to_cart_button', static function (): void {
    global $product;
    if (!$product instanceof WC_Product) {
        return;
    }
    $msg = "Hi, I'd like to make an offer on: " . wp_strip_all_tags($product->get_name()) . ($product->get_sku() ? ' (SKU ' . $product->get_sku() . ')' : '') . ' - ' . get_permalink($product->get_id()) . ' - My offer: ';
    echo '<a class="sa-offer" target="_blank" rel="noopener" href="' . esc_url('https://wa.me/19174375121?text=' . rawurlencode($msg)) . '">Make an offer</a>';
}, 32);

/* Similar items: same make, same model, overlapping years, same category. Fewer or none beats padding. */
add_filter('woocommerce_related_products', static function ($ids, $product_id) {
    if (!function_exists('sa_ai_same_fitment')) {
        return [];
    }
    $make = (string) get_post_meta($product_id, '_sa_make', true);
    $model = (string) get_post_meta($product_id, '_sa_model', true);
    if ($make === '' || $model === '') {
        return [];
    }
    $first = preg_split('/[\s\/,(]+/', trim($model), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
    $cats = wp_get_post_terms($product_id, 'product_cat', ['fields' => 'ids']);
    $leaf = [];
    foreach ((array) $cats as $c) {
        if (!get_term_children($c, 'product_cat')) {
            $leaf[] = (int) $c;
        }
    }
    if (!$leaf) {
        return [];
    }
    $q = new WP_Query([
        'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 60, 'fields' => 'ids', 'no_found_rows' => true,
        'post__not_in' => [(int) $product_id], 'orderby' => 'rand',
        'meta_query' => [['key' => '_sa_make', 'value' => $make], ['key' => '_sa_model', 'value' => $first, 'compare' => 'LIKE']],
        'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $leaf]],
    ]);
    $out = [];
    foreach ($q->posts as $i) {
        if (sa_ai_same_fitment((int) $product_id, (int) $i)) {
            $out[] = (int) $i;
        }
        if (count($out) >= 8) {
            break;
        }
    }
    return count($out) >= 2 ? $out : [];
}, 99, 2);
add_filter('woocommerce_product_related_products_heading', static fn () => 'Similar items');

/* Phone: sticky Add to cart bar once the main buttons scroll out of view. */
add_action('wp_footer', static function (): void {
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    global $product;
    if (!$product instanceof WC_Product || !$product->is_purchasable() || !$product->is_in_stock()) {
        return;
    }
    ?>
<div class="sa-sticky" id="sa-sticky" hidden><div class="sa-sticky__price"><?php echo wp_kses_post($product->get_price_html()); ?></div><button type="button" class="sa-sticky__btn">Add to cart</button></div>
<script>
(function(){var bar=document.getElementById('sa-sticky'),btn=document.querySelector('.single_add_to_cart_button'),ft=document.querySelector('.sa-foot--full,.sa-foot'),out=false,fin=false;if(!bar||!btn||!('IntersectionObserver' in window))return;
document.body.classList.add('sa-has-pdp-bar');document.documentElement.style.setProperty('--sa-sticky-h','72px');
function up(){var show=out&&!fin;bar.hidden=!show;document.body.classList.toggle('sa-has-sticky',show)}
new IntersectionObserver(function(e){out=!e[0].isIntersecting&&e[0].boundingClientRect.top<0;up()}).observe(btn);
if(ft)new IntersectionObserver(function(e){fin=e[0].isIntersecting;up()}).observe(ft);
bar.querySelector('button').addEventListener('click',function(){btn.click()});})();
</script>
    <?php
}, 60);

/* Carousel arrows for product-page rows (desktop). */
add_action('wp_footer', static function (): void {
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    ?>
<script>
(function(){function wire(list){if(list.dataset.car)return;list.dataset.car='1';var host=list.parentElement;host.style.position='relative';
function mk(c,t,d){var b=document.createElement('button');b.type='button';b.className='sa-car-arrow '+c;b.setAttribute('aria-label',d>0?'Next':'Previous');b.textContent=t;b.onclick=function(){list.scrollBy({left:d*list.clientWidth*.8,behavior:'smooth'})};host.appendChild(b);return b}
var p=mk('sa-car-arrow--prev','\u2039',-1),n=mk('sa-car-arrow--next','\u203A',1);
function up(){var m=list.scrollWidth>list.clientWidth+4;p.classList.toggle('is-on',m&&list.scrollLeft>4);n.classList.toggle('is-on',m&&list.scrollLeft+list.clientWidth<list.scrollWidth-4)}
list.addEventListener('scroll',up,{passive:true});window.addEventListener('resize',up);setTimeout(up,300);setTimeout(up,1500)}
function scan(){document.querySelectorAll('.sa-reco__list,.related ul.products,.sa-pdp-more__row').forEach(wire)}
scan();new MutationObserver(scan).observe(document.body,{childList:true,subtree:true});})();
</script>
    <?php
}, 61);


/* Round back-to-top button on long pages. */
add_action('wp_footer', static function (): void {
    if (function_exists('is_checkout') && (is_checkout() || is_cart())) {
        return;
    }
    ?>
<button type="button" class="sa-totop" id="sa-totop" hidden aria-label="Back to top"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
<script>
(function(){var b=document.getElementById('sa-totop');if(!b)return;function t(){b.hidden=window.scrollY<(window.innerHeight*2)}window.addEventListener('scroll',t,{passive:true});t();b.addEventListener('click',function(){window.scrollTo({top:0,behavior:'smooth'})})})();
</script>
    <?php
}, 61);


/* Stacked lazy rows under the item (eBay style): more for this vehicle, popular in this category, recently viewed. */
function sa_theme_row_card_html(WC_Product $rel): string
{
    return '<li class="sa-added__card"><a href="' . esc_url($rel->get_permalink()) . '"><span class="sa-added__card-photo">'
        . $rel->get_image('woocommerce_thumbnail', ['class' => 'sa-added__card-img', 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '', 'onerror' => "this.closest('li').remove()"])
        . '</span><span class="sa-added__card-name">' . esc_html($rel->get_name()) . '</span><span class="sa-added__card-price">'
        . wp_kses_post($rel->get_price_html()) . '</span></a></li>';
}

/** Brand label: product_brand term, else a category whose name starts the title (for example BBK). */
function sa_theme_row_brand(WC_Product $product): ?WP_Term
{
    $terms = get_the_terms($product->get_id(), 'product_brand');
    if (is_array($terms) && $terms !== []) {
        return reset($terms);
    }
    $title = strtolower(wp_strip_all_tags($product->get_name()));
    $cats = get_the_terms($product->get_id(), 'product_cat');
    foreach (is_array($cats) ? $cats : [] as $c) {
        $n = strtolower($c->name);
        if (strlen($n) >= 2 && strpos($title, $n . ' ') === 0 && $c->count >= 2) {
            return $c;
        }
    }
    return null;
}

/** True when the category sits under the Brands root. Brand categories never scope a row: with no detected brand the row would turn into site-wide filler. */
function sa_theme_cat_in_brands(WP_Term $t): bool
{
    $r = $t;
    while ($r->parent > 0) {
        $up = get_term((int) $r->parent, 'product_cat');
        if (!$up instanceof WP_Term) {
            break;
        }
        $r = $up;
    }
    return $r->name === 'Brands';
}

/** @return int[] visible, in-stock candidate ids */
function sa_theme_row_clean(array $ids, int $pid, int $limit = 12): array
{
    $out = [];
    foreach ($ids as $i) {
        $i = (int) $i;
        if ($i < 1 || $i === $pid || in_array($i, $out, true)) {
            continue;
        }
        $r = wc_get_product($i);
        if ($r instanceof WC_Product && $r->is_visible() && $r->is_in_stock() && ($r->get_image_id() || (string) get_post_meta($i, '_sa_shopify_image_src', true) !== '') && (!function_exists('sa_core_product_image_on_hold') || !sa_core_product_image_on_hold($r))) {
            $out[] = $i;
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/** Ordered, sensible candidates for filling rows and the endless list: same specific category, other categories of the item, same brand, then best sellers. @return int[] */
function sa_theme_more_pool(int $pid): array
{
    $tk = 'sa_more4_' . $pid;
    $hit = get_transient($tk);
    if (is_array($hit)) {
        return $hit;
    }
    $product = wc_get_product($pid);
    if (!$product instanceof WC_Product) {
        return [];
    }
    $base = [
        'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'no_found_rows' => true, 'posts_per_page' => 60,
        'post__not_in' => [$pid], 'meta_query' => [['key' => '_stock_status', 'value' => 'instock'], ['key' => '_thumbnail_id', 'compare' => 'EXISTS']],
        'orderby' => 'date', 'order' => 'DESC',
    ];
    $br = sa_theme_row_brand($product);
    $terms = get_the_terms($pid, 'product_cat');
    $terms = is_array($terms) ? array_filter($terms, static fn ($t) => !($br instanceof WP_Term && $t->term_id === $br->term_id)) : [];
    usort($terms, static fn ($a, $b) => $a->count <=> $b->count);
    $all = [];
    $big = array_filter($terms, static fn ($t) => $t->count > 600);
    $terms = array_filter($terms, static fn ($t) => $t->count <= 600);
    foreach ($terms as $t) {
        $q = new WP_Query($base + ['tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$t->term_id], 'include_children' => $t->count < 400]]]);
        $all = array_merge($all, array_map('intval', $q->posts));
        if (count($all) >= 90) {
            break;
        }
    }
    if ($br instanceof WP_Term) {
        $q = new WP_Query($base + ['tax_query' => [['taxonomy' => $br->taxonomy, 'field' => 'term_id', 'terms' => [$br->term_id]]]]);
        $all = array_merge($all, array_map('intval', $q->posts));
    }
    foreach (array_slice(array_values($big), 0, 1) as $t) {
        $q = new WP_Query($base + ['tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$t->term_id], 'include_children' => false]]]);
        $all = array_merge($all, array_map('intval', $q->posts));
    }
    $q = new WP_Query(array_merge($base, ['meta_key' => 'total_sales', 'orderby' => 'meta_value_num', 'order' => 'DESC', 'posts_per_page' => 40]));
    $all = array_merge($all, array_map('intval', $q->posts));
    $all = array_values(array_unique($all));
    if ($all !== []) {
        update_meta_cache('post', array_slice($all, 0, 260));
    }
    $ids = sa_theme_row_clean($all, $pid, 200);
    set_transient($tk, $ids, $ids === [] ? 300 : 3 * HOUR_IN_SECONDS);
    return $ids;
}

/** Themed, finite sections after the main rows. Each has its own reason; returns ids (min 4 or empty). @return int[] */
function sa_theme_themed_ids(int $pid, string $kind): array
{
    $tk = 'sa_lazy9_' . $kind . '_' . $pid;
    $hit = get_transient($tk);
    if (is_array($hit)) {
        return $hit;
    }
    $product = wc_get_product($pid);
    if (!$product instanceof WC_Product) {
        return [];
    }
    $base = [
        'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'no_found_rows' => true, 'posts_per_page' => 150,
        'post__not_in' => [$pid], 'meta_query' => [['key' => '_stock_status', 'value' => 'instock']],
    ];
    $br = sa_theme_row_brand($product);
    $terms = get_the_terms($pid, 'product_cat');
    $terms = is_array($terms) ? array_filter($terms, static fn ($t) => !($br instanceof WP_Term && $t->term_id === $br->term_id) && $t->count >= 3 && !sa_theme_cat_in_brands($t)) : [];
    usort($terms, static fn ($a, $b) => $a->count <=> $b->count);
    $spec = $terms !== [] ? reset($terms) : null;
    $ids = [];
    if ($kind === 'liked') {
        // Best sellers inside the same top-level department only (never site-wide), so the row stays on topic.
        if ($spec instanceof WP_Term) {
            // Scope to the top department, stopping before wrapper roots like Collections and Brands.
            $root = $spec;
            while ($root->parent > 0) {
                $up = get_term((int) $root->parent, 'product_cat');
                if (!$up instanceof WP_Term) {
                    break;
                }
                if ($up->parent === 0 && in_array($up->name, ['Collections', 'Brands'], true)) {
                    break;
                }
                $root = $up;
            }
            $q = new WP_Query($base + ['meta_key' => 'total_sales', 'orderby' => 'meta_value_num', 'order' => 'DESC', 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$root->term_id], 'include_children' => true]]]);
            $ids = array_map('intval', $q->posts);
            if ((string) get_post_meta($pid, '_sa_make', true) !== '' && function_exists('sa_ai_same_fitment')) {
                $ids = array_values(array_filter($ids, static fn ($i) => sa_ai_same_fitment($pid, (int) $i)));
            }
        }
    } elseif ($kind === 'brands' && $spec instanceof WP_Term) {
        $q = new WP_Query($base + ['orderby' => 'date', 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$spec->term_id], 'include_children' => false]]]);
        $seen = [];
        $mine = $br instanceof WP_Term ? strtolower($br->name) : '';
        foreach ($q->posts as $i) {
            $rp = wc_get_product((int) $i);
            if (!$rp instanceof WC_Product) {
                continue;
            }
            $b = sa_theme_row_brand($rp);
            $key = $b instanceof WP_Term ? strtolower($b->name) : strtolower(strtok(wp_strip_all_tags($rp->get_name()), ' '));
            if ($key === '' || $key === $mine || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = (int) $i;
        }
        $ids = array_values($seen);
    } elseif ($kind === 'goes') {
        // Other kinds of part from the same department (sibling categories), best sellers first.
        // For a vehicle-specific part, only parts that fit the same vehicle.
        if ($spec instanceof WP_Term && $spec->parent > 0) {
            $sib = get_terms(['taxonomy' => 'product_cat', 'parent' => (int) $spec->parent, 'exclude' => [$spec->term_id], 'fields' => 'ids', 'hide_empty' => true]);
            if (is_array($sib) && $sib !== []) {
                $q = new WP_Query($base + ['meta_key' => 'total_sales', 'orderby' => 'meta_value_num', 'order' => 'DESC', 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array_map('intval', $sib), 'include_children' => true]]]);
                $ids = array_map('intval', $q->posts);
                if ((string) get_post_meta($pid, '_sa_make', true) !== '' && function_exists('sa_ai_same_fitment')) {
                    $ids = array_values(array_filter($ids, static fn ($i) => sa_ai_same_fitment($pid, (int) $i)));
                }
            }
        }
    } elseif ($kind === 'samecat' && $spec instanceof WP_Term) {
        $q = new WP_Query($base + ['orderby' => 'date', 'order' => 'DESC', 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$spec->term_id], 'include_children' => false]]]);
        $ids = array_map('intval', $q->posts);
    }
    $ids = sa_theme_row_clean($ids, $pid, 40);
    set_transient($tk, $ids, $ids === [] ? 300 : 3 * HOUR_IN_SECONDS);
    return $ids;
}

/** @return int[] */
function sa_theme_lazy_row_ids(int $pid, string $kind): array
{
    $product = wc_get_product($pid);
    if (!$product instanceof WC_Product) {
        return [];
    }
    $tk = 'sa_lazy5_' . $kind . '_' . $pid;
    $hit = get_transient($tk);
    if (is_array($hit)) {
        return $hit;
    }
    global $wpdb;
    $has_fit = (string) get_post_meta($pid, '_sa_make', true) !== '' && function_exists('sa_ai_same_fitment');
    $ids = [];
    $cats = array_map('intval', $product->get_category_ids());
    if ($kind === 'bought') {
        $t = $wpdb->prefix . 'wc_order_product_lookup';
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT b.product_id FROM {$t} a JOIN {$t} b ON a.order_id=b.order_id AND b.product_id<>a.product_id WHERE a.product_id=%d GROUP BY b.product_id ORDER BY COUNT(*) DESC LIMIT 24",
            $pid
        ));
        $ids = sa_theme_row_clean($rows, $pid);
    } elseif ($kind === 'coviewed') {
        $map = get_option('sa_coview_pairs', []);
        $m = is_array($map[$pid] ?? null) ? $map[$pid] : [];
        arsort($m);
        $ids = sa_theme_row_clean(array_keys($m), $pid);
    } elseif ($kind === 'fitment' && $has_fit && function_exists('sa_ai_related_pool')) {
        $ids = sa_theme_row_clean(array_keys(sa_ai_related_pool($product, [])), $pid);
        $ids = array_values(array_filter($ids, static fn ($i) => sa_ai_same_fitment($pid, (int) $i)));
    } elseif (($kind === 'category' || $kind === 'brand') && ($kind === 'brand' || $cats !== [])) {
        $args = [
            'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 40, 'fields' => 'ids', 'no_found_rows' => true,
            'post__not_in' => [$pid], 'meta_query' => [['key' => '_stock_status', 'value' => 'instock']],
        ];
        if ($kind === 'brand') {
            $br = sa_theme_row_brand($product);
            if (!$br instanceof WP_Term) {
                return [];
            }
            $args['tax_query'] = [['taxonomy' => $br->taxonomy, 'field' => 'term_id', 'terms' => [$br->term_id]]];
        } else {
            // Most specific category first (smallest count), never the brand category; keeps the row on the same kind of part.
            $br = sa_theme_row_brand($product);
            $terms = get_the_terms($pid, 'product_cat');
            $terms = is_array($terms) ? array_filter($terms, static fn ($t) => !($br instanceof WP_Term && $t->term_id === $br->term_id) && $t->count >= 3 && !sa_theme_cat_in_brands($t)) : [];
            usort($terms, static fn ($a, $b) => $a->count <=> $b->count);
            if ($terms === []) {
                return [];
            }
            $args['tax_query'] = [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$terms[0]->term_id], 'include_children' => false]];
        }
        $top = new WP_Query($args + ['meta_key' => 'total_sales', 'orderby' => 'meta_value_num', 'order' => 'DESC']);
        $found = array_map('intval', $top->posts);
        $new = new WP_Query($args + ['orderby' => 'date', 'order' => 'DESC']);
        $pool = array_values(array_unique(array_merge($found, array_map('intval', $new->posts))));
        $ids = sa_theme_row_clean($pool, $pid, 24);
        // Gemini orders the candidates when its cached answer exists; otherwise the order stays by sales then newest.
        if (count($ids) > 3 && function_exists('sa_ai_cached')) {
            $rk = 'rowrank|v2|' . $kind . '|' . $pid . '|' . md5(implode(',', $ids));
            $c = sa_ai_cached($rk);
            if ($c !== null) {
                $ranked = array_values(array_intersect(array_map('intval', $c), $ids));
                $ids = array_merge($ranked, array_diff($ids, $ranked));
            } elseif (function_exists('sa_ai_queue')) {
                sa_ai_queue('sa_theme_row_rank_job', [$pid, $kind, $ids]);
            }
        }
        $ids = array_slice($ids, 0, 12);
    }
    set_transient($tk, $ids, $ids === [] ? 600 : 3 * HOUR_IN_SECONDS);
    return $ids;
}

add_action('sa_theme_row_rank_job', static function (int $pid, string $kind, array $ids): void {
    $product = wc_get_product($pid);
    if (!$product instanceof WC_Product || !function_exists('sa_ai_json')) {
        return;
    }
    $lines = [];
    foreach ($ids as $i) {
        $r = wc_get_product((int) $i);
        if ($r instanceof WC_Product) {
            $lines[] = $i . ' | ' . wp_strip_all_tags($r->get_name()) . ' | $' . $r->get_price();
        }
    }
    $ctx = function_exists('sa_ai_context') ? sa_ai_context($product) : '';
    $prompt = "An auto parts shop shows a row of related products under this item: " . wp_strip_all_tags($product->get_name())
        . ($ctx !== '' ? "\nAggregated shop behaviour (anonymous, use only to order the candidates):\n" . $ctx : '')
        . "\nOrder the candidates so the most useful and most relevant to this item come first (same part family and same job before others). "
        . "Use only the ids listed, each once. Reply with a JSON array of ids only.\n\nCandidates (id | title | price):\n" . implode("\n", $lines);
    sa_ai_json('rowrank|v2|' . $kind . '|' . $pid . '|' . md5(implode(',', $ids)), $prompt, 7 * DAY_IN_SECONDS, 15);
}, 10, 3);

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/rows', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $pid = absint($req->get_param('pid'));
            $kind = (string) $req->get_param('kind');
            if (!in_array($kind, ['bought', 'coviewed', 'fitment', 'category', 'brand', 'viewed', 'more', 'liked', 'brands', 'goes', 'samecat'], true) || $pid < 1) {
                return new WP_REST_Response(['html' => '', 'ids' => []], 200);
            }
            $seen = array_values(array_diff(array_map('absint', explode(',', (string) $req->get_param('ids'))), [0, $pid]));
            $ex = array_map('absint', explode(',', (string) $req->get_param('ex')));
            if ($kind === 'viewed') {
                $ids = array_slice($seen, 0, 12);
            } elseif (in_array($kind, ['liked', 'brands', 'goes', 'samecat'], true)) {
                $ids = sa_theme_themed_ids($pid, $kind);
                if (count(array_diff($ids, $ex)) < 4) {
                    $ids = [];
                }
            } elseif ($kind === 'more') {
                $ids = sa_theme_more_pool($pid);
            } else {
                $ids = sa_theme_lazy_row_ids($pid, $kind);
                if ($kind === 'category' || $kind === 'brand') {
                    // Keep rows full: top up with the next most related catalogue items (labelled not matched to the vehicle).
                    $ids = array_merge($ids, sa_theme_more_pool($pid));
                }
            }
            $ids = array_slice(array_values(array_unique(array_diff($ids, $ex, [$pid]))), 0, 12);
            $html = '';
            $got = [];
            foreach ($ids as $i) {
                $p = wc_get_product($i);
                if ($p instanceof WC_Product && $p->is_visible()) {
                    $html .= sa_theme_row_card_html($p);
                    $got[] = (int) $i;
                }
            }
            $title = '';
            if ($kind === 'brand' && $got !== []) {
                $br = sa_theme_row_brand(wc_get_product($pid));
                $title = $br instanceof WP_Term ? sprintf(__('More from %s', 'supreme-autoparts'), $br->name) : '';
            }
            $res = new WP_REST_Response(['html' => $got === [] ? '' : $html, 'ids' => $got, 'title' => $title], 200);
            $res->header('Cache-Control', $kind === 'viewed' ? 'no-store' : 'public, max-age=900');
            return $res;
        },
    ]);
    // Aggregated co-view counts: product ids only, no visitor data stored.
    register_rest_route('sa/v1', '/coview', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $a = absint($req->get_param('a'));
            $b = absint($req->get_param('b'));
            if ($a < 1 || $b < 1 || $a === $b || get_post_type($a) !== 'product' || get_post_type($b) !== 'product') {
                return new WP_REST_Response(['ok' => false], 200);
            }
            $map = get_option('sa_coview_pairs', []);
            $map = is_array($map) ? $map : [];
            if (count($map) > 3000) {
                $map = array_slice($map, -2000, null, true);
            }
            foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
                $map[$x][$y] = (int) ($map[$x][$y] ?? 0) + 1;
            }
            update_option('sa_coview_pairs', $map, false);
            delete_transient('sa_lazy5_coviewed_' . $a);
            delete_transient('sa_lazy5_coviewed_' . $b);
            return new WP_REST_Response(['ok' => true], 200);
        },
    ]);
});

function sa_theme_pdp_lazy_rows(): void
{
    $pid = get_the_ID();
    $rows = [
        'bought'   => [__('Frequently bought together', 'supreme-autoparts'), ''],
        'coviewed' => [__('Customers also viewed', 'supreme-autoparts'), ''],
        'fitment'  => [__('More for this vehicle', 'supreme-autoparts'), ''],
        'category' => [__('Top sellers in this category', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'brand'    => [__('More from this brand', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'liked'    => [__('What people like', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'brands'   => [__('Popular brands for this kind of part', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'goes'     => [__('Goes with this', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'samecat'  => [__('Newest in this category', 'supreme-autoparts'), __('Not matched to your vehicle. Check fitment on each item.', 'supreme-autoparts')],
        'viewed'   => [__('Recently viewed', 'supreme-autoparts'), ''],
    ];
    echo '<div class="sa-lazyrows" data-pid="' . (int) $pid . '" data-api="' . esc_url(rest_url('sa/v1/rows')) . '" data-co="' . esc_url(rest_url('sa/v1/coview')) . '">';
    foreach ($rows as $k => [$title, $note]) {
        echo '<section class="sa-pdp-more sa-lazyrow" data-kind="' . esc_attr($k) . '"><h2 class="sa-pdp-more__title">' . esc_html($title) . '</h2>'
            . ($note !== '' ? '<p class="sa-pdp-more__note">' . esc_html($note) . '</p>' : '')
            . '<ul class="sa-added__row sa-pdp-more__row"></ul></section>';
    }
    echo '</div>';
    ?>
<script>
(function(){var h=document.querySelector('.sa-lazyrows');if(!h)return;var pid=h.dataset.pid,api=h.dataset.api,v=[],shown=[];
try{v=JSON.parse(localStorage.getItem('sa_viewed')||'[]').filter(function(x){return x!=pid});var n=[pid].concat(v).slice(0,20);localStorage.setItem('sa_viewed',JSON.stringify(n))}catch(e){}
try{if(v.length&&!sessionStorage.getItem('sa_co_'+pid+'_'+v[0])){sessionStorage.setItem('sa_co_'+pid+'_'+v[0],'1');var f=new FormData();f.append('a',pid);f.append('b',v[0]);fetch(h.dataset.co,{method:'POST',body:f})}}catch(e){}
var secs=[].slice.call(h.querySelectorAll('.sa-lazyrow')),i=0,busy=false;
function next(){if(busy||i>=secs.length)return;var s=secs[i];var r=s.getBoundingClientRect();if(r.top>window.innerHeight+900&&i>0)return;busy=true;i++;var k=s.dataset.kind,u=api+(api.indexOf('?')>-1?'&':'?')+'pid='+pid+'&kind='+k+'&ex='+shown.join(',')+(k==='viewed'?'&ids='+v.slice(0,12).join(','):'');
fetch(u).then(function(r){return r.json()}).then(function(j){if(j&&j.html){s.querySelector('ul').innerHTML=j.html;if(j.title){s.querySelector('h2').textContent=j.title}s.classList.add('is-on');shown=shown.concat(j.ids||[])}else{s.remove()}}).catch(function(){s.remove()}).then(function(){busy=false;next()})}
window.addEventListener('scroll',next,{passive:true});next();setTimeout(next,1500);
})();
</script>
    <?php
}


/* Cart: old price struck through plus percent off beside the unit price. */
add_filter('woocommerce_cart_item_price', static function ($html, $item) {
    $product = $item['data'] ?? null;
    if (!$product instanceof WC_Product || !$product->is_on_sale() || strpos((string) $html, 'sa-pct') !== false) {
        return $html;
    }
    $reg = (float) $product->get_regular_price();
    $now = (float) $product->get_price();
    if ($reg <= 0 || $now <= 0 || $now >= $reg) {
        return $html;
    }
    return '<del>' . wc_price($reg) . '</del> ' . $html . ' <span class="sa-pct">(' . (int) round((1 - $now / $reg) * 100) . '% off)</span>';
}, 20, 2);


/*
 * URL leak fix: WooCommerce's geolocation redirect adds ?v=<hash> to the URL. Search bots and speed tests
 * never get that redirect (they see the clean URL); shoppers keep it so US/Kenya geo still works.
 * Schema breadcrumb ids never carry it.
 */
add_action('init', static function (): void {
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
    if ($ua !== '' && preg_match('/bot|crawl|spider|slurp|google|bing|duckduck|yandex|baidu|facebookexternalhit|lighthouse|pagespeed|gtmetrix|pingdom/i', $ua)) {
        remove_action('template_redirect', ['WC_Cache_Helper', 'geolocation_ajax_redirect']);
    }
}, 20);
add_filter('woocommerce_structured_data_breadcrumblist', static function ($markup) {
    if (is_array($markup) && isset($markup['itemListElement']) && is_array($markup['itemListElement'])) {
        foreach ($markup['itemListElement'] as $k => $el) {
            if (isset($el['item']['@id']) && is_string($el['item']['@id'])) {
                $markup['itemListElement'][$k]['item']['@id'] = remove_query_arg('v', html_entity_decode($el['item']['@id']));
            }
        }
    }
    return $markup;
}, 20);


/* Does it fit my car: checks the entered car against this listing's stored make, model and years only. Never infers. */
function sa_theme_fitcheck_html(WC_Product $product): string
{
    static $css = false;
    $pid = $product->get_id();
    $out = '<section class="sa-fitcheck" data-pid="' . (int) $pid . '" data-api="' . esc_url(rest_url('sa/v1/fit')) . '"><h2 class="sa-blockhead">' . esc_html__('Does it fit my car?', 'supreme-autoparts') . '</h2>'
        . '<form class="sa-fitcheck__f" novalidate><input name="year" inputmode="numeric" maxlength="4" placeholder="' . esc_attr__('Year', 'supreme-autoparts') . '" aria-label="Year">'
        . '<input name="make" placeholder="' . esc_attr__('Make', 'supreme-autoparts') . '" aria-label="Make"><input name="model" placeholder="' . esc_attr__('Model', 'supreme-autoparts') . '" aria-label="Model">'
        . '<button type="submit" class="sa-btn">' . esc_html__('Check', 'supreme-autoparts') . '</button></form><p class="sa-fitcheck__r" role="status" aria-live="polite"></p></section>';
    if (!$css) {
        $css = true;
        $out .= '<script>(function(){var s=document.querySelector(".sa-fitcheck");if(!s)return;var f=s.querySelector("form"),r=s.querySelector(".sa-fitcheck__r");try{var g=JSON.parse(localStorage.getItem("sa_fitcar")||"{}");["year","make","model"].forEach(function(k){if(g[k])f[k].value=g[k]})}catch(e){}'
            . 'f.addEventListener("submit",function(e){e.preventDefault();e.stopPropagation();var q="pid="+s.dataset.pid+"&year="+encodeURIComponent(f.year.value)+"&make="+encodeURIComponent(f.make.value)+"&model="+encodeURIComponent(f.model.value);try{localStorage.setItem("sa_fitcar",JSON.stringify({year:f.year.value,make:f.make.value,model:f.model.value}))}catch(x){}'
            . 'r.textContent="Checking...";fetch(s.dataset.api+(s.dataset.api.indexOf("?")>-1?"&":"?")+q).then(function(x){return x.json()}).then(function(j){r.textContent=j.message||"";if(j.ask){var a=document.createElement("a");a.href=j.ask;a.target="_blank";a.rel="noopener";a.textContent=" Ask us on WhatsApp";r.appendChild(a)}}).catch(function(){r.textContent="Could not check right now."})})})();</script>';
    }
    return $out;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/fit', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $pid = absint($req->get_param('pid'));
            $product = $pid ? wc_get_product($pid) : null;
            if (!$product instanceof WC_Product || !function_exists('sa_ai_model_key')) {
                return new WP_REST_Response(['message' => ''], 200);
            }
            $year = (int) preg_replace('/\D/', '', (string) $req->get_param('year'));
            $make = trim(wp_strip_all_tags((string) $req->get_param('make')));
            $model = trim(wp_strip_all_tags((string) $req->get_param('model')));
            if ($year < 1950 || $year > 2035 || $make === '' || $model === '') {
                return new WP_REST_Response(['message' => 'Enter the year, make and model of your car.'], 200);
            }
            $pm = (string) get_post_meta($pid, '_sa_make', true);
            $pmod = (string) get_post_meta($pid, '_sa_model', true);
            $py = sa_ai_year_range((string) get_post_meta($pid, '_sa_year', true));
            $listed = trim($pm . ' ' . $pmod . ' ' . (string) get_post_meta($pid, '_sa_year', true));
            $wa = 'https://wa.me/19174375121?text=' . rawurlencode('Hi, does this fit my ' . $year . ' ' . $make . ' ' . $model . '? ' . wp_strip_all_tags($product->get_name()) . ' - ' . get_permalink($pid));
            if ($pm === '' || $pmod === '' || $py === null) {
                return new WP_REST_Response(['message' => 'We cannot confirm fit for this part from our listing. Send us your car details and we will check.', 'ask' => $wa], 200);
            }
            if (strcasecmp($pm, $make) !== 0 || sa_ai_model_key($pmod) !== sa_ai_model_key($model)) {
                return new WP_REST_Response(['message' => 'Not listed for a ' . $year . ' ' . $make . ' ' . $model . '. This part is listed for: ' . $listed . '.', 'ask' => $wa], 200);
            }
            if ($year < $py[0] || $year > $py[1]) {
                return new WP_REST_Response(['message' => 'Not listed for ' . $year . '. This part is listed for: ' . $listed . '.', 'ask' => $wa], 200);
            }
            return new WP_REST_Response(['message' => 'Listed for your car: ' . $listed . '. Check the Fits table below for submodel and engine.'], 200);
        },
    ]);
});


/* Infinite scroll for product lists (shop, category, brand, search). The numbered pagination stays in the HTML, visually hidden, so crawlers and no-JS visitors still get real page links. */
add_action('wp_footer', static function (): void {
    if (is_admin() || !(is_shop() || is_product_taxonomy() || is_search())) {
        return;
    }
    ?>
<style>
nav.woocommerce-pagination.sa-pg-hidden{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);clip-path:inset(50%);white-space:nowrap}
.sa-more-list{display:flex;justify-content:center;margin:var(--sa-b-s5) 0}
.sa-more-list__btn{min-width:200px;height:48px;border:0;border-radius:var(--sa-b-r-md);background:var(--sa-b-surface-3);color:var(--sa-b-surface-1);font-weight:700;font-size:var(--sa-b-t-4);cursor:pointer}
.sa-more-list__s{text-align:center;color:var(--sa-b-surface-3);font-size:var(--sa-b-t-4);margin:var(--sa-b-s4) 0;min-height:1px}
</style>
<script>
(function(){var nav=document.querySelector('nav.woocommerce-pagination'),ul=document.querySelector('ul.products');if(!nav||!ul||!('IntersectionObserver' in window))return;
var nx=nav.querySelector('a.next');if(!nx)return;var url=nx.href,busy=false,auto=0,MAX=3;nav.classList.add('sa-pg-hidden');
var st=document.createElement('div');st.className='sa-more-list__s';st.setAttribute('role','status');ul.parentNode.insertBefore(st,ul.nextSibling);
var bw=document.createElement('div');bw.className='sa-more-list';bw.hidden=true;var bt=document.createElement('button');bt.type='button';bt.className='sa-more-list__btn';bt.textContent='Load more';bw.appendChild(bt);st.parentNode.insertBefore(bw,st.nextSibling);
function ids(){var o={};ul.querySelectorAll(':scope>li').forEach(function(l){var m=/post-(\d+)/.exec(l.className);if(m)o[m[1]]=1});return o}
function load(){if(busy||!url)return;busy=true;st.textContent='Loading more parts...';fetch(url,{credentials:'same-origin'}).then(function(r){return r.text()}).then(function(h){var d=new DOMParser().parseFromString(h,'text/html'),nu=d.querySelector('ul.products');if(!nu){url=null;return}
var have=ids(),n=0;nu.querySelectorAll(':scope>li').forEach(function(l){var m=/post-(\d+)/.exec(l.className);if(m&&have[m[1]])return;ul.appendChild(document.importNode(l,true));n++});
var a=d.querySelector('nav.woocommerce-pagination a.next');url=a?a.href:null;auto++;var rc=document.querySelector('.woocommerce-result-count');if(rc)rc.hidden=true}).catch(function(){url=null}).then(function(){busy=false;st.textContent='';if(!url){bw.hidden=true;io.disconnect();return}
if(auto>=MAX){bw.hidden=false;io.disconnect()}else{chk()}})}
function chk(){var r=st.getBoundingClientRect();if(r.top<window.innerHeight+800)load()}
var io=new IntersectionObserver(function(es){if(es[0].isIntersecting&&auto<MAX)load()},{rootMargin:'800px 0px'});io.observe(st);
bt.addEventListener('click',function(){auto=0;bw.hidden=true;io.observe(st);load()});})();
</script>
    <?php
}, 72);


/*
 * Homepage flow (eBay style): finite themed rows, then a fresh feed with scroll batches and Load more.
 * Same rules as the product page rows: only in-stock items with a real photo, rows under 4 items hide,
 * nothing repeats across rows, no filler. Rows load over REST so the cached page stays fast and "fresh" differs per visit.
 */
function sa_theme_home_pool(string $kind, string $dept = ''): array
{
    global $wpdb;
    $tk = 'sa_homepool3_' . $kind . '_' . $dept;
    $hit = get_transient($tk);
    if (is_array($hit)) {
        return $hit;
    }
    $img = "(img.meta_value LIKE 'http%' OR (th.meta_value IS NOT NULL AND th.meta_value > 0))";
    $join = "FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = '_stock_status' AND st.meta_value = 'instock'
        LEFT JOIN {$wpdb->postmeta} img ON img.post_id = p.ID AND img.meta_key = '_sa_shopify_image_src'
        LEFT JOIN {$wpdb->postmeta} th ON th.post_id = p.ID AND th.meta_key = '_thumbnail_id'
        JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = '_price' AND pr.meta_value + 0 >= 5";
    $where = "WHERE p.post_type = 'product' AND p.post_status = 'publish' AND {$img}";
    if ($kind === 'dept') {
        $t = get_term_by('slug', $dept, 'product_cat');
        if (!$t instanceof WP_Term) {
            return [];
        }
        $tids = array_map('intval', array_merge([$t->term_id], (array) get_term_children($t->term_id, 'product_cat')));
        $in = implode(',', $tids);
        $join .= " JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$in})
            LEFT JOIN {$wpdb->postmeta} ts ON ts.post_id = p.ID AND ts.meta_key = 'total_sales'";
        $sql = "SELECT DISTINCT p.ID {$join} {$where} ORDER BY COALESCE(ts.meta_value + 0, 0) DESC, p.ID DESC LIMIT 60";
    } elseif ($kind === 'popular') {
        $join .= " JOIN {$wpdb->postmeta} ts ON ts.post_id = p.ID AND ts.meta_key = 'total_sales' AND ts.meta_value + 0 > 0";
        $sql = "SELECT p.ID {$join} {$where} ORDER BY ts.meta_value + 0 DESC LIMIT 60";
    } else {
        $sql = "SELECT p.ID {$join} {$where} ORDER BY RAND() LIMIT 700";
    }
    $ids = array_map('intval', (array) $wpdb->get_col($sql)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    set_transient($tk, $ids, $ids === [] ? 300 : 6 * HOUR_IN_SECONDS);
    return $ids;
}

/* Rebuild the home pools hourly in the background so no shopper ever waits for a cold build (each takes 3 to 15 seconds). */
add_action('sa_home_pool_warm', static function (): void {
    foreach (sa_theme_home_rows_def() as [, $pk, $dept]) {
        delete_transient('sa_homepool3_' . $pk . '_' . $dept);
        sa_theme_home_pool($pk, $dept);
    }
});
add_action('init', static function (): void {
    if (!wp_next_scheduled('sa_home_pool_warm')) {
        wp_schedule_event(time() + 3000, 'hourly', 'sa_home_pool_warm');
    }
});

function sa_theme_home_rows_def(): array
{
    return [
        'popular' => [__('Popular right now', 'supreme-autoparts'), 'popular', ''],
        'fresh'   => [__('Fresh picks for you', 'supreme-autoparts'), 'fresh', ''],
        'brakes'  => [__('Top sellers in brakes', 'supreme-autoparts'), 'dept', 'brakes'],
        'susp'    => [__('Top sellers in suspension', 'supreme-autoparts'), 'dept', 'suspension'],
        'intake'  => [__('Top sellers in air intake', 'supreme-autoparts'), 'dept', 'air-intake'],
        'light'   => [__('Top sellers in lighting', 'supreme-autoparts'), 'dept', 'lighting'],
    ];
}

function sa_theme_home_lazy_rows(): void
{
    echo '<div class="sa-lazyrows sa-homerows" data-api="' . esc_url(rest_url('sa/v1/home')) . '">';
    foreach (sa_theme_home_rows_def() as $k => [$title]) {
        echo '<section class="sa-pdp-more sa-lazyrow" data-kind="' . esc_attr($k) . '"><div class="sa-container"><h2 class="sa-pdp-more__title">' . esc_html($title) . '</h2>'
            . '<ul class="sa-added__row sa-pdp-more__row"></ul></div></section>';
    }
    echo '</div>';
    ?>
<script>
(function(){var h=document.querySelector('.sa-homerows');if(!h)return;var api=h.dataset.api,shown=[];
var secs=[].slice.call(h.querySelectorAll('.sa-lazyrow')),i=0,busy=false;
function next(){if(busy||i>=secs.length)return;var s=secs[i];var r=s.getBoundingClientRect();if(r.top>window.innerHeight+900&&i>0)return;busy=true;i++;
fetch(api+'?kind='+s.dataset.kind+'&ex='+shown.join(',')).then(function(r){return r.json()}).then(function(j){if(j&&j.html){s.querySelector('ul').innerHTML=j.html;s.classList.add('is-on');shown=shown.concat(j.ids||[]);window.saHomeShown=shown}else{s.remove()}}).catch(function(){s.remove()}).then(function(){busy=false;next()})}
window.addEventListener('scroll',next,{passive:true});next();setTimeout(next,1200);
})();
</script>
    <?php
}

function sa_theme_home_explore(): void
{
    ?>
<section class="sa-ed-sec sa-homefeed" data-api="<?php echo esc_url(rest_url('sa/v1/home')); ?>" aria-labelledby="sa-homefeed-h" hidden>
  <div class="sa-container">
    <div class="sa-ed-head"><h2 id="sa-homefeed-h"><?php esc_html_e('More to explore', 'supreme-autoparts'); ?></h2><a href="<?php echo esc_url(function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/shop/')); ?>"><?php esc_html_e('View all parts', 'supreme-autoparts'); ?> &rarr;</a></div>
    <ul class="sa-homefeed__grid"></ul>
    <div class="sa-more-list sa-homefeed__more" hidden><button type="button" class="sa-more-list__btn"><?php esc_html_e('Load more', 'supreme-autoparts'); ?></button></div>
    <div class="sa-more-list__s sa-homefeed__s" role="status"></div>
  </div>
</section>
<script>
(function(){var sec=document.querySelector('.sa-homefeed');if(!sec||!('IntersectionObserver' in window))return;
var api=sec.dataset.api,ul=sec.querySelector('ul'),more=sec.querySelector('.sa-homefeed__more'),btn=more.querySelector('button'),st=sec.querySelector('.sa-homefeed__s');
var seed=Math.floor(Math.random()*1e9),page=0,auto=0,MAX=3,busy=false,done=false,seen={};
function load(){if(busy||done)return;busy=true;st.textContent='Loading more parts...';
var ex=(window.saHomeShown||[]).join(',');
fetch(api+'?kind=feed&seed='+seed+'&page='+(page+1)+'&ex='+ex).then(function(r){return r.json()}).then(function(j){
if(j&&j.html){var t=document.createElement('ul');t.innerHTML=j.html;[].slice.call(t.children).forEach(function(l){ul.appendChild(l)});page++;auto++;sec.hidden=false}
if(!j||!j.more){done=true}}).catch(function(){done=true}).then(function(){busy=false;st.textContent='';
if(done){more.hidden=true;io.disconnect();return}
if(auto>=MAX){more.hidden=false;io.disconnect()}else{chk()}})}
function chk(){var r=st.getBoundingClientRect();if(r.top<window.innerHeight+800)load()}
var io=new IntersectionObserver(function(es){if(es[0].isIntersecting&&auto<MAX)load()},{rootMargin:'800px 0px'});
sec.hidden=false;io.observe(st);
btn.addEventListener('click',function(){auto=0;more.hidden=true;io.observe(st);load()});
})();
</script>
    <?php
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/home', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $kind = (string) $req->get_param('kind');
            $ex = array_values(array_filter(array_map('absint', explode(',', (string) $req->get_param('ex')))));
            $def = sa_theme_home_rows_def();
            $more = false;
            if (isset($def[$kind])) {
                [, $pk, $dept] = $def[$kind];
                $pool = sa_theme_home_pool($pk, $dept);
                if ($pk === 'dept') {
                    // Row-level sanity: source catalog has some mis-tagged items (for example intercooler couplers filed under Brakes). Drop obvious off-department titles, never edit the catalog.
                    $bad = [
                        'brakes'     => 'intercooler|cold air intake|supercharger|turbocharger|muffler|cat-back|catalytic',
                        'suspension' => 'intercooler|cold air intake|muffler|cat-back|catalytic|brake pad|brake rotor|brake caliper',
                        'air-intake' => 'brake pad|brake rotor|brake caliper|coilover|sway bar|muffler|cat-back|catalytic|shock absorber',
                        'lighting'   => 'intercooler|brake pad|brake rotor|coilover|sway bar|muffler|cat-back|catalytic',
                    ];
                    if (isset($bad[$dept])) {
                        $pool = array_values(array_filter($pool, static function ($i) use ($bad, $dept) {
                            return !preg_match('/' . $bad[$dept] . '/i', (string) get_the_title((int) $i));
                        }));
                    }
                }
                if ($pk === 'fresh') {
                    shuffle($pool);
                }
                $ids = array_slice(array_values(array_diff($pool, $ex)), 0, 40);
                $ids = sa_theme_row_clean($ids, 0, 12);
                $nostore = $pk === 'fresh';
            } elseif ($kind === 'feed') {
                $seed = absint($req->get_param('seed'));
                $page = max(1, absint($req->get_param('page')));
                $pool = array_values(array_diff(sa_theme_home_pool('fresh'), $ex));
                mt_srand($seed);
                shuffle($pool);
                mt_srand();
                $per = 24;
                $slice = array_slice($pool, ($page - 1) * $per, $per + 12);
                $ids = sa_theme_row_clean($slice, 0, $per);
                $more = count($pool) > $page * $per && count($ids) > 0 && $page < 12;
                $nostore = true;
            } else {
                return new WP_REST_Response(['html' => '', 'ids' => [], 'more' => false], 200);
            }
            $html = '';
            $got = [];
            foreach ($ids as $i) {
                $p = wc_get_product($i);
                if ($p instanceof WC_Product && $p->is_visible()) {
                    $html .= sa_theme_row_card_html($p);
                    $got[] = (int) $i;
                }
            }
            if ($kind !== 'feed' && count($got) < 4) {
                return new WP_REST_Response(['html' => '', 'ids' => [], 'more' => false], 200);
            }
            $res = new WP_REST_Response(['html' => $html, 'ids' => $got, 'more' => $more], 200);
            $res->header('Cache-Control', $nostore ? 'no-store' : 'private, max-age=300');
            return $res;
        },
    ]);
});
