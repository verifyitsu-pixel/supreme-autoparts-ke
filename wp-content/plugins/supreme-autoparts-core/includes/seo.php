<?php
declare(strict_types=1);

/**
 * Lean technical SEO for Supreme Autoparts (US-primary storefront discoverability).
 *
 * Pure PHP in wp_head — no SEO plugin JS. Complements WooCommerce Product /
 * BreadcrumbList JSON-LD; adds Organization, WebSite, Store, FAQ, OG/Twitter,
 * titles, meta descriptions, canonicals, robots, image alts, share helper.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Meta key for per-post title override. */
const SA_SEO_TITLE_META = '_sa_seo_title';
/** Meta key for per-post description override. */
const SA_SEO_DESC_META = '_sa_seo_description';
/** Meta key for optional FAQ JSON (array of {q,a}) on pages. */
const SA_SEO_FAQ_META = '_sa_seo_faq';

/**
 * Brand / store identity used in schema + OG.
 *
 * @return array{
 *   name:string,legal:string,url:string,email:string,phone:string,phone_e164:string,
 *   logo:string,og_image:string,same_as:array<int,string>,area_served:array<int,array<string,string>>
 * }
 */
function sa_seo_brand(): array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $url = home_url('/');
    $logo = '';
    if (defined('SA_THEME_URI')) {
        foreach (['logo-stacked.png', 'logo-light.png', 'logo.png', 'logo-light.jpg', 'logo.jpg'] as $f) {
            $path = (defined('SA_THEME_DIR') ? SA_THEME_DIR : '') . '/assets/' . $f;
            if ($path !== '/assets/' . $f && is_readable($path)) {
                $logo = trailingslashit(SA_THEME_URI) . 'assets/' . $f;
                break;
            }
        }
    }
    if ($logo === '' && function_exists('sa_theme_logo_url')) {
        $logo = (string) sa_theme_logo_url(false);
    }
    if ($logo === '') {
        $logo = home_url('/wp-content/themes/supreme-autoparts/assets/logo.png');
    }
    $logo = set_url_scheme($logo, 'https');

    // Prefer a wide logo for OG (WhatsApp/Telegram); fall back to square icon.
    $og = $logo;
    if (defined('SA_THEME_DIR') && defined('SA_THEME_URI')) {
        foreach (['og-image.jpg', 'logo-light.jpg', 'logo.jpg', 'icon.png'] as $f) {
            if (is_readable(SA_THEME_DIR . '/assets/' . $f)) {
                $og = set_url_scheme(SA_THEME_URI . '/assets/' . $f, 'https');
                break;
            }
        }
    }

    $cached = [
        'name'         => 'Supreme Autoparts',
        'legal'        => 'Supreme Autoparts',
        'url'          => $url,
        'email'        => function_exists('sa_core_store_email') ? sa_core_store_email() : 'calvin@supremeautoparts.co.ke',
        'phone'        => '+254 714 498 451',
        'phone_e164'   => '+254714498451',
        'phone_intl_e164' => '+19174375121',
        'logo'         => $logo,
        'og_image'     => $og,
        'same_as'      => array_values(array_filter([
            // Add social profile URLs here when claimed (Instagram, Facebook, X, YouTube).
        ])),
        'area_served'  => [
            ['@type' => 'Country', 'name' => 'Kenya'],
            ['@type' => 'Country', 'name' => 'United States'],
        ],
    ];

    return $cached;
}

/**
 * Google Search Console verification token (meta content=).
 * Env SA_GOOGLE_SITE_VERIFICATION wins; else option sa_google_site_verification.
 */
function sa_seo_google_verification(): string
{
    $env = getenv('SA_GOOGLE_SITE_VERIFICATION');
    if (is_string($env) && $env !== '') {
        return trim($env);
    }
    $opt = get_option('sa_google_site_verification', '');
    return is_string($opt) ? trim($opt) : '';
}

/**
 * Bing Webmaster Tools verification token (meta msvalidate.01).
 * Env SA_BING_SITE_VERIFICATION wins; else option sa_bing_site_verification.
 */
function sa_seo_bing_verification(): string
{
    $env = getenv('SA_BING_SITE_VERIFICATION');
    if (is_string($env) && $env !== '') {
        return trim($env);
    }
    $opt = get_option('sa_bing_site_verification', '');
    return is_string($opt) ? trim($opt) : '';
}

/** Known virtual routes have no queried page object. Never canonicalise them to home. */
/** Search-led title and meta for individual service pages. @return array{0:string,1:string}|null */
function sa_seo_service_override(string $slug): ?array
{
    $m = [
        'ac-service' => ['Car AC Gas Refill & Recharge', 'Full AC recover, vacuum and recharge with leak and outlet-temperature check. Book online.'],
    ];
    return $m[$slug] ?? null;
}

function sa_seo_virtual_context(): ?array
{
    $svc = (string) get_query_var('sa_svc_view');
    $rs = (string) get_query_var('sa_rs_view');
    $routes = [
        'index' => ['services/', 'Car Services & Repairs', 'Explore car servicing and repairs at Supreme Autoparts. Check the service details and request a booking.', false],
        'book' => ['book-service/', 'Book a Service', 'Choose a vehicle service and enter your booking details.', true],
        'confirmed' => ['book-service/confirmed/', 'Booking confirmation', 'View your service booking confirmation.', true],
        'pay' => ['book-service/pay/', 'Booking payment', 'Complete your service booking payment.', true],
        'manage' => ['manage-booking/', 'Manage booking', 'Manage an existing service booking.', true],
        'track' => ['track-order/', 'Track your order', 'Check an existing order using its reference and billing email.', true],
        'terms' => ['booking-terms/', 'Booking Terms & Policies', 'Read the service booking, rescheduling and cancellation terms.', false],
    ];
    if ($svc === 'detail' && function_exists('sa_svc_catalog')) {
        $slug = (string) get_query_var('sa_svc');
        $catalog = sa_svc_catalog();
        if (isset($catalog[$slug])) {
            $name = (string) $catalog[$slug]['name'];
            $summary = trim((string) ($catalog[$slug]['summary'] ?? ''));
            $description = $summary !== '' ? $name . '. ' . $summary : 'Read the service details and request a booking with Supreme Autoparts.';
            $ov = sa_seo_service_override($slug);
            if ($ov !== null) {
                $name = $ov[0];
                $description = $ov[1];
            }
            return ['services/' . $slug . '/', $name, $description, false];
        }
        return null;
    }
    if ($svc !== '') return $routes[$svc] ?? null;
    $roadside = [
        'index' => ['roadside/', 'Roadside Rescue & Assistance', 'Explore roadside assistance from Supreme Autoparts and request help for your vehicle.', false],
        'terms' => ['roadside-terms/', 'Roadside Terms', 'Read the terms for roadside assistance.', false],
        'join' => ['roadside/join/', 'Become a roadside responder', 'Read about joining the roadside responder network.', false],
        'request' => ['roadside/request/', 'Request roadside help', 'Enter the details of your roadside assistance request.', true],
        'status' => ['roadside/status/', 'Roadside request status', 'View an existing roadside request.', true],
        'track' => ['roadside/track/', 'Track a roadside request', 'Look up an existing roadside request.', true],
        'provider' => ['roadside/provider/', 'Responder dashboard', 'Manage roadside response work.', true],
        'thanks' => ['roadside/thanks/', 'Application received', 'Roadside responder application confirmation.', true],
    ];
    if ($rs !== '') return $roadside[$rs] ?? null;
    $path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
    if ($path === 'pricing') return ['pricing/', 'Car Service Prices in Nairobi', 'Compare vehicle software, diagnostics and maintenance services. See assessment fees and booking details before arranging your visit.', false];
    return null;
}

/**
 * Whether the current view should be noindexed (cart, checkout, account, thank-you, search).
 */
function sa_seo_should_noindex(): bool
{
    if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return false;
    }
    $virtual = sa_seo_virtual_context();
    if ($virtual !== null && $virtual[3]) return true;
    if (function_exists('is_cart') && is_cart()) {
        return true;
    }
    if (function_exists('is_checkout') && is_checkout()) {
        return true;
    }
    if (function_exists('is_account_page') && is_account_page()) {
        return true;
    }
    if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received')) {
        return true;
    }
    if (is_search() || is_404()) {
        return true;
    }
    // Utility pages that shouldn't rank.
    if (is_page(['cart', 'checkout', 'my-account', 'pay'])) {
        return true;
    }
    return (bool) apply_filters('sa_seo_should_noindex', false);
}

/**
 * Absolute canonical URL for the current request (respects WC/WP permalinks).
 */
function sa_seo_canonical_url(): string
{
    $virtual = sa_seo_virtual_context();
    if ($virtual !== null) return home_url('/' . $virtual[0]);
    // Each archive page contains different products. Do not collapse page 2+
    // into page 1; use WordPress's permalink-aware pagination URL.
    if (!is_singular() && (int) get_query_var('paged') > 1) {
        return remove_query_arg(['sa_view', 'region', 'orderby', 'min_price', 'max_price'],
            (string) get_pagenum_link((int) get_query_var('paged'), false));
    }
    if (function_exists('is_singular') && is_singular()) {
        $url = get_permalink();
        return is_string($url) ? $url : home_url('/');
    }
    if (function_exists('is_product_category') && is_product_category()) {
        $term = get_queried_object();
        if ($term instanceof WP_Term) {
            $link = get_term_link($term);
            return is_string($link) ? $link : home_url('/');
        }
    }
    if (function_exists('is_product_tag') && is_product_tag()) {
        $term = get_queried_object();
        if ($term instanceof WP_Term) {
            $link = get_term_link($term);
            return is_string($link) ? $link : home_url('/');
        }
    }
    if (function_exists('is_shop') && is_shop()) {
        $shop = function_exists('wc_get_page_id') ? (int) wc_get_page_id('shop') : 0;
        if ($shop > 0) {
            $p = get_permalink($shop);
            return is_string($p) ? $p : home_url('/shop/');
        }
        return home_url('/shop/');
    }
    if (is_home() || is_front_page()) {
        return home_url('/');
    }
    if (is_category() || is_tag() || is_tax()) {
        $term = get_queried_object();
        if ($term instanceof WP_Term) {
            $link = get_term_link($term);
            return is_string($link) ? $link : home_url('/');
        }
    }
    global $wp;
    $req = isset($wp->request) ? (string) $wp->request : '';
    return home_url('/' . ltrim($req, '/'));
}

/**
 * Truncate plain text for meta/OG (word-safe).
 */
function sa_seo_clip(string $text, int $max = 160): string
{
    $text = wp_strip_all_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if (mb_strlen($text) <= $max) {
        return $text;
    }
    $cut = mb_substr($text, 0, $max - 1);
    $sp  = mb_strrpos($cut, ' ');
    if ($sp !== false && $sp > (int) ($max * 0.6)) {
        $cut = mb_substr($cut, 0, $sp);
    }
    return rtrim($cut, '.,;: ') . '…';
}

/** Use the same stored photo as the gallery when an old upload is missing. */
function sa_seo_product_image_fallback($product): string
{
    if (!$product instanceof WC_Product
        || !function_exists('sa_core_product_has_real_local_image')
        || sa_core_product_has_real_local_image($product)
        || !function_exists('sa_core_get_stored_shopify_image_urls')) {
        return '';
    }
    $urls = sa_core_get_stored_shopify_image_urls($product->get_id());
    return $urls !== [] ? (string) $urls[0] : '';
}

function sa_seo_product_schema_image($markup, $product)
{
    if (!is_array($markup)) {
        return $markup;
    }
    $image = sa_seo_product_image_fallback($product);
    if ($image !== '') {
        $markup['image'] = $image;
    }
    return $markup;
}
add_filter('woocommerce_structured_data_product', 'sa_seo_product_schema_image', 30, 2);

/**
 * Shipping and return policy on each Product offer. States only what the live Shipping,
 * Refund and Returns pages say: free shipping, delivery 1-3 working days, 15-day returns,
 * free return shipping for approved returns.
 */
function sa_seo_product_policy_schema($markup, $product)
{
    if (!is_array($markup) || empty($markup['offers']) || !is_array($markup['offers'])) {
        return $markup;
    }
    $shipping = [
        '@type'               => 'OfferShippingDetails',
        'shippingRate'        => ['@type' => 'MonetaryAmount', 'value' => '0', 'currency' => 'USD'],
        'shippingDestination' => [['@type' => 'DefinedRegion', 'addressCountry' => 'KE'], ['@type' => 'DefinedRegion', 'addressCountry' => 'US']],
        'deliveryTime'        => [
            '@type'        => 'ShippingDeliveryTime',
            'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'],
            'transitTime'  => ['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 3, 'unitCode' => 'DAY'],
        ],
    ];
    $returns = [
        '@type'                => 'MerchantReturnPolicy',
        'applicableCountry'    => ['KE', 'US'],
        'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
        'merchantReturnDays'   => 15,
        'returnMethod'         => 'https://schema.org/ReturnByMail',
        'returnFees'           => 'https://schema.org/FreeReturn',
        'merchantReturnLink'   => home_url('/returns/'),
    ];
    foreach ($markup['offers'] as $i => $offer) {
        if (is_array($offer)) {
            $markup['offers'][$i]['shippingDetails'] = $shipping;
            $markup['offers'][$i]['hasMerchantReturnPolicy'] = $returns;
        }
    }
    return $markup;
}
add_filter('woocommerce_structured_data_product', 'sa_seo_product_policy_schema', 40, 2);

/**
 * Resolve title + description + image for the current view.
 *
 * @return array{title:string,description:string,image:string,type:string}
 */
/**
 * Search-led title and description for the top category pages: searched phrase first,
 * lowest in-stock catalog price (ignoring placeholder prices under $5), In stock, no country words.
 *
 * @return array{0:string,1:string}|null
 */
function sa_seo_top_category_copy(WP_Term $term, string $site): ?array
{
    $map = [
        'brake-pads'    => '4x4 Brake Pads',
        'cat-back-exhaust' => 'Cat-Back Exhaust',
        'headlights'    => 'Headlights',
        'fox'           => 'Fox Shocks',
        'shocks-struts' => 'Shocks & Struts',
        'exhaust'       => 'Exhaust Systems',
        'cat-back'      => 'Cat-Back Exhaust',
        'brakes'        => 'Brakes',
        'brake-fluid'   => 'Brake Fluid',
        'coilovers'     => 'Coilovers',
        'ngk'           => 'NGK Spark Plugs',
    ];
    if (!isset($map[$term->slug]) || !in_array($term->taxonomy, ['product_cat', 'product_brand'], true)) {
        return null;
    }
    $phrase = $map[$term->slug];
    $key = 'sa_seo_minp1_' . $term->term_id;
    $min = get_transient($key);
    if ($min === false) {
        global $wpdb;
        $ttid = (int) $wpdb->get_var($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id=%d AND taxonomy=%s", $term->term_id, $term->taxonomy));
        $min = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(l.min_price) FROM {$wpdb->prefix}wc_product_meta_lookup l JOIN {$wpdb->term_relationships} r ON r.object_id=l.product_id WHERE r.term_taxonomy_id=%d AND l.stock_status='instock' AND l.min_price>=5",
            $ttid
        ));
        set_transient($key, (string) $min, 12 * HOUR_IN_SECONDS);
    }
    $min = (float) $min;
    $from = $min > 0 ? ' from $' . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.') : '';
    $title = $phrase . $from . ' | In Stock | ' . $site;
    if (strlen($title) > 60) {
        $title = $phrase . $from . ' | ' . $site;
    }
    $desc = sa_seo_clip('Shop ' . $phrase . $from . '. In stock now. Check fitment by vehicle before you order. Delivery to your door.', 155);
    return [$title, $desc];
}

function sa_seo_context(): array
{
    $brand = sa_seo_brand();
    $site  = $brand['name'];
    $img   = $brand['og_image'];
    $type  = 'website';

    // Meta is the same for every visitor (crawlers and link previews fetch from datacentres
    // with no real geo), so it is written Kenya-first and neutral, never US-only.
    $default_desc = 'Car and motorcycle parts for most makes. Search by part number or vehicle. Worldwide delivery and store pickup in Nairobi.';

    $title = $site;
    $desc  = $default_desc;

    $virtual = sa_seo_virtual_context();
    if ($virtual !== null) {
        $title = $virtual[1] . ' | ' . $site;
        $desc = $virtual[2];
    } elseif (is_front_page() || is_home()) {
        $title = 'Supreme Auto Parts | Car & Motorcycle Parts, Shipped Worldwide';
        $desc  = 'Car and motorcycle parts, riding gear and accessories for all makes. Search by part number or vehicle. Worldwide delivery and store pickup in Nairobi.';
    } elseif (function_exists('is_product') && is_product()) {
        $product = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : null;
        $name    = get_the_title();
        $title   = $name . ' | ' . $site;
        if ($product instanceof WC_Product) {
            $type = 'product';
            // Built from the product's own data only (name, part number, stock). Vendor copy is
            // often cut mid-sentence and repeats across sellers, so it is not used for the snippet.
            $sku_txt = trim((string) $product->get_sku());
            $tail    = ($product->is_in_stock() ? 'In stock.' : 'Ask us about availability.') . ' Check fitment by vehicle before you order.';
            $mid     = $sku_txt !== '' ? ' Part no. ' . $sku_txt . '.' : '';
            $room    = 158 - strlen($mid) - strlen($tail) - 2;
            $nm      = html_entity_decode(wp_strip_all_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $cut = false;
            if (strlen($nm) > $room) {
                $nm  = substr($nm, 0, max(20, $room - 1));
                $sp  = strrpos($nm, ' ');
                $nm  = rtrim($sp !== false && $sp > 20 ? substr($nm, 0, $sp) : $nm, " ,-/(");
                // Never end inside an open bracket: drop the dangling bracket and what follows it.
                if (substr_count($nm, '(') > substr_count($nm, ')')) {
                    $nm = rtrim(substr($nm, 0, (int) strrpos($nm, '(')), " ,-/");
                }
                $nm  = rtrim($nm, " ,-/&+");
                $cut = true;
            }
            $desc = $nm . ($cut ? '…' : '.') . $mid . ' ' . $tail;
            $thumb = (int) $product->get_image_id();
            if ($thumb > 0) {
                $src = wp_get_attachment_image_url($thumb, 'large');
                if (is_string($src) && $src !== '') {
                    $img = set_url_scheme($src, 'https');
                }
            } else {
                // CDN-only products may store URL in meta.
                $cdn = (string) get_post_meta($product->get_id(), '_sa_primary_image_url', true);
                if ($cdn === '') {
                    $cdn = (string) get_post_meta($product->get_id(), '_sa_image_url', true);
                }
                if ($cdn !== '' && preg_match('#^https?://#i', $cdn)) {
                    $img = set_url_scheme($cdn, 'https');
                }
            }
            $fallback_image = sa_seo_product_image_fallback($product);
            if ($fallback_image !== '') {
                $img = $fallback_image;
            }
            $override_t = (string) get_post_meta($product->get_id(), SA_SEO_TITLE_META, true);
            $override_d = (string) get_post_meta($product->get_id(), SA_SEO_DESC_META, true);
            if ($override_t !== '') {
                $title = $override_t;
            }
            if ($override_d !== '') {
                $desc = sa_seo_clip($override_d, 160);
            }
        }
    } elseif (function_exists('is_product_category') && is_product_category()) {
        $term = get_queried_object();
        if ($term instanceof WP_Term) {
            $title = $term->name . ' Parts & Accessories | ' . $site;
            $tdesc = term_description($term);
            if (is_string($tdesc) && trim(wp_strip_all_tags($tdesc)) !== '') {
                $desc = sa_seo_clip($tdesc, 158);
            } else {
                $sa_moto_slugs = array(
                    'motorcycle-boots', 'helmets-and-accessories', 'hand-guards', 'sprockets',
                    'handlebars', 'handlebars-powersports', 'motorcycle-tires-on-road', 'motorcycle-tires-off-road',
                    'one-piece-motorcycle-seats', 'two-piece-motorcycle-seats', 'passenger-motorcycle-seats', 'solo-motorcycle-seats',
                    'bike-stands', 'bike-racks', 'bike-covers', 'bags-bike-bags', 'bags-saddlebags',
                    'bikemaster', 'bikers-choice', 'mustang-motorcycle', 'motorcycle-slip-on',
                );
                if (in_array($term->slug, $sa_moto_slugs, true)) {
                    $desc = sa_seo_clip(
                        'Shop ' . $term->name . ' for motorcycles at Supreme Autoparts. Parts, gear and accessories for sport, cruiser and dirt bikes, shipped worldwide.',
                        158
                    );
                } else {
                    $desc = sa_seo_clip(
                        'Shop ' . $term->name . ' for cars, trucks and SUVs at Supreme Autoparts. Search by part number or vehicle, with worldwide delivery.',
                        158
                    );
                }
            }
            // Search Console shows demand for 4x4 brake pads. Describe the
            // existing category precisely, without promising universal fitment.
            $sa_top = sa_seo_top_category_copy($term, $site);
            if ($sa_top !== null) {
                [$title, $desc] = $sa_top;
            }
            if (function_exists('sa_category_image_url')) {
                $cat_img = sa_category_image_url($term->slug);
                if ($cat_img !== '') {
                    $img = set_url_scheme($cat_img, 'https');
                }
            }
        }
    } elseif (function_exists('is_product_tag') && is_product_tag()) {
        $term = get_queried_object();
        if ($term instanceof WP_Term) {
            $title = $term->name . ' Parts | ' . $site;
            $desc  = sa_seo_clip('Shop ' . $term->name . ' parts at Supreme Autoparts. Search by part number or vehicle, with worldwide delivery.', 158);
        }
    } elseif (function_exists('is_shop') && is_shop()) {
        $title = 'Shop Car Parts Online | Brakes, Suspension, Wheels & More | ' . $site;
        $desc  = 'Browse brakes, suspension, wheels, lighting and more. Search by part number, brand or vehicle. Worldwide delivery.';
    } elseif (is_singular(['page', 'post'])) {
        $id    = get_the_ID();
        $name  = get_the_title();
        $title = $name . ' | ' . $site;
        $override_t = (string) get_post_meta($id, SA_SEO_TITLE_META, true);
        $override_d = (string) get_post_meta($id, SA_SEO_DESC_META, true);
        if ($override_t !== '') {
            $title = $override_t;
        }
        if ($override_d !== '') {
            $desc = sa_seo_clip($override_d, 160);
        } else {
            $excerpt = get_the_excerpt($id);
            if (is_string($excerpt) && trim($excerpt) !== '') {
                $desc = sa_seo_clip($excerpt, 158);
            } else {
                $content = get_post_field('post_content', $id);
                if (is_string($content) && $content !== '') {
                    $desc = sa_seo_clip($content, 158);
                }
            }
        }
        if (has_post_thumbnail($id)) {
            $src = get_the_post_thumbnail_url($id, 'large');
            if (is_string($src) && $src !== '') {
                $img = set_url_scheme($src, 'https');
            }
        }
        // Known high-intent pages — stronger dual-market titles when no override.
        $slug = get_post_field('post_name', $id);
        // Keep this shipping snippet aligned with the current visible delivery terms.
        if ($slug === 'guides') {
            $title = 'Nairobi Garage Comparison & Parts Guides | ' . $site;
            $desc = 'Compare AutoXpress, Kingsway Tyres, CFAO, AutoFast and Insignia Bosch service lists with Supreme. Get vehicle-specific quotes and parts-ordering help.';
        } elseif ($slug === 'about-us') {
            $desc = 'Car and motorcycle parts, vehicle servicing and roadside help from Supreme Autoparts in Nairobi. Shop parts for worldwide delivery.';
        } elseif ($slug === 'shipping-to-kenya') {
            $desc = 'Free delivery across Nairobi and listed nearby towns with no weight limit. Other Kenya courier rates depend on destination and weight. Store pickup is free.';
        } elseif ($slug === 'contact') {
            $desc = 'Questions about fitment, delivery or a special order? Contact Supreme Autoparts by WhatsApp, phone or email and our team will help.';
        } elseif ($slug === 'shipping-policy') {
            $desc = 'Worldwide delivery with options and prices shown at checkout for your address. Free local delivery in Nairobi and nearby towns, free store pickup in Nairobi.';
        } elseif ($slug === 'free-shipping') {
            $desc = 'See delivery rules for your destination, including free shipping, local delivery with no weight limit, courier rates and store pickup. Confirm options at checkout.';
        }
        if ($override_t === '' && is_string($slug)) {
            $special = [
                'shipping-to-kenya' => 'Shipping Auto Parts to Kenya | Import & Delivery | ' . $site,
                'how-to-order'      => 'How to Order Car Parts Online | ' . $site,
                'fitment-guide'     => 'Vehicle Fitment Guide | Year / Make / Model | ' . $site,
                'auto-parts-kenya'  => 'Buy Car Parts in Kenya | Delivery to All 47 Counties | ' . $site,
                'performance-truck-parts' => 'Performance Truck & Off-Road Parts | ' . $site,
                'guides'            => 'Nairobi Garage Comparison & Parts Guides | ' . $site,
                'contact'           => 'Contact ' . $site . ' | WhatsApp, Phone & Email',
                'contact-us'        => 'Contact ' . $site . ' | WhatsApp, Phone & Email',
                'about-us'          => $site . ' | Parts & Nairobi Garage',
            ];
            if (isset($special[$slug])) {
                $title = $special[$slug];
            }
        }
    } elseif (is_singular()) {
        $title = get_the_title() . ' | ' . $site;
    }

    return [
        'title'       => $title,
        'description' => $desc,
        'image'       => $img,
        'type'        => $type,
    ];
}

/**
 * Document title parts — unique templates; allow post meta override.
 *
 * @param array<string,string> $parts
 * @return array<string,string>
 */
function sa_seo_document_title_parts(array $parts): array
{
    if (is_admin() || wp_doing_ajax()) {
        return $parts;
    }
    $ctx = sa_seo_context();
    // Use our full title string; clear tagline to avoid "Title — Tagline — Site" bloat.
    $parts['title']   = $ctx['title'];
    $parts['tagline'] = '';
    $parts['site']    = '';
    // If title already includes brand, leave as single segment.
    return $parts;
}
add_filter('document_title_parts', 'sa_seo_document_title_parts', 50);

// Keep "4x4" as typed (the core title filter would turn it into a multiplication sign).
add_filter('pre_get_document_title', static function ($t) {
    if (function_exists('is_product_category') && is_product_category('brake-pads') && !is_admin()) {
        $ctx = sa_seo_context();
        return html_entity_decode((string) $ctx['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return $t;
}, 98);

add_filter('document_title_separator', static fn (): string => '–');

/**
 * Emit robots, description, canonical, OG, Twitter, verification, JSON-LD.
 */
function sa_seo_wp_head(): void
{
    if (is_admin()) {
        return;
    }

    $ctx   = sa_seo_context();
    $brand = sa_seo_brand();
    $url   = sa_seo_canonical_url();
    $noindex = sa_seo_should_noindex();

    // Robots
    if ($noindex) {
        echo '<meta name="robots" content="noindex, nofollow" />' . "\n";
    } elseif (function_exists('is_product_tag') && is_product_tag()) {
        // Product-tag archives are supplier-junk thin pages: out of the index, links still flow.
        echo '<meta name="robots" content="noindex, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1" />' . "\n";
    } else {
        echo '<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1" />' . "\n";
    }

    // Meta description
    if ($ctx['description'] !== '') {
        printf(
            '<meta name="description" content="%s" />' . "\n",
            esc_attr($ctx['description'])
        );
    }

    // Canonical (skip if noindex utility — still helpful for cart/checkout self-ref)
    printf('<link rel="canonical" href="%s" />' . "\n", esc_url($url));

    // Google site verification
    $gsc = sa_seo_google_verification();
    if ($gsc !== '') {
        printf(
            '<meta name="google-site-verification" content="%s" />' . "\n",
            esc_attr($gsc)
        );
    }

    $bing = sa_seo_bing_verification();
    if ($bing !== '') {
        printf(
            '<meta name="msvalidate.01" content="%s" />' . "\n",
            esc_attr($bing)
        );
    }

    // Geo / market hints (single English site — no hreflang duplicates)
    echo '<meta name="geo.region" content="US" />' . "\n";
    echo '<meta name="geo.region" content="KE" />' . "\n";

    // Open Graph
    $og_type = $ctx['type'] === 'product' ? 'product' : 'website';
    printf('<meta property="og:locale" content="en_KE" />' . "\n");
    printf('<meta property="og:locale:alternate" content="en_US" />' . "\n");
    printf('<meta property="og:type" content="%s" />' . "\n", esc_attr($og_type));
    printf('<meta property="og:site_name" content="%s" />' . "\n", esc_attr($brand['name']));
    printf('<meta property="og:title" content="%s" />' . "\n", esc_attr($ctx['title']));
    printf('<meta property="og:description" content="%s" />' . "\n", esc_attr($ctx['description']));
    printf('<meta property="og:url" content="%s" />' . "\n", esc_url($url));
    if ($ctx['image'] !== '') {
        printf('<meta property="og:image" content="%s" />' . "\n", esc_url($ctx['image']));
        printf('<meta property="og:image:alt" content="%s" />' . "\n", esc_attr($ctx['title']));
    }

    // Product OG extras
    if ($ctx['type'] === 'product' && function_exists('wc_get_product')) {
        $product = wc_get_product(get_the_ID());
        if ($product instanceof WC_Product) {
            $price = $product->get_price();
            if ($price !== '' && $price !== null) {
                printf('<meta property="product:price:amount" content="%s" />' . "\n", esc_attr((string) $price));
                printf('<meta property="product:price:currency" content="USD" />' . "\n");
            }
            $avail = $product->is_in_stock()
                ? 'https://schema.org/InStock'
                : 'https://schema.org/OutOfStock';
            printf('<meta property="product:availability" content="%s" />' . "\n", esc_attr($avail));
        }
    }

    // Twitter / X card
    echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
    printf('<meta name="twitter:title" content="%s" />' . "\n", esc_attr($ctx['title']));
    printf('<meta name="twitter:description" content="%s" />' . "\n", esc_attr($ctx['description']));
    if ($ctx['image'] !== '') {
        printf('<meta name="twitter:image" content="%s" />' . "\n", esc_url($ctx['image']));
    }

    // JSON-LD graph (Organization + WebSite always; Store; FAQ when present)
    // WooCommerce already emits Product + BreadcrumbList — do not duplicate.
    if (!$noindex) {
        sa_seo_print_json_ld($ctx, $brand, $url);
    }
}
add_action('wp_head', 'sa_seo_wp_head', 1);

/**
 * Print Organization / WebSite / Store / FAQ JSON-LD.
 *
 * @param array{title:string,description:string,image:string,type:string} $ctx
 * @param array<string,mixed> $brand
 */
function sa_seo_print_json_ld(array $ctx, array $brand, string $url): void
{
    $org_id    = trailingslashit($brand['url']) . '#organization';
    $website_id = trailingslashit($brand['url']) . '#website';
    $store_id  = trailingslashit($brand['url']) . '#store';

    $org = [
        '@type'       => 'Organization',
        '@id'         => $org_id,
        'name'        => $brand['name'],
        'url'         => $brand['url'],
        'email'       => $brand['email'],
        'telephone'   => $brand['phone_e164'],
        'logo'        => [
            '@type' => 'ImageObject',
            'url'   => $brand['logo'],
        ],
        'areaServed'  => $brand['area_served'],
        'description' => 'Car and motorcycle parts for all makes, shipped worldwide, with store pickup in Nairobi and WhatsApp support.',
    ];
    if (!empty($brand['same_as'])) {
        $org['sameAs'] = $brand['same_as'];
    }

    $website = [
        '@type'           => 'WebSite',
        '@id'             => $website_id,
        'url'             => $brand['url'],
        'name'            => $brand['name'],
        'description'     => 'Car and motorcycle parts and accessories, shipped worldwide.',
        'publisher'       => ['@id' => $org_id],
        'inLanguage'      => 'en',
        'potentialAction' => [
            '@type'       => 'SearchAction',
            'target'      => [
                '@type'       => 'EntryPoint',
                'urlTemplate' => home_url('/?s={search_term_string}&post_type=product'),
            ],
            'query-input' => 'required name=search_term_string',
        ],
    ];

    // Store (not Kenya-only LocalBusiness) — dual market areaServed.
    $store = [
        '@type'       => ['AutoPartsStore', 'Organization'],
        '@id'         => $store_id,
        'openingHoursSpecification' => [['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], 'opens' => '07:30', 'closes' => '17:30']],
        'name'        => $brand['name'],
        'url'         => $brand['url'],
        'email'       => $brand['email'],
        'telephone'   => $brand['phone_e164'],
        'image'       => $brand['logo'],
        'priceRange'  => '$$',
        'currenciesAccepted' => 'KES, USD',
        'paymentAccepted'    => 'Credit Card, Debit Card, M-Pesa',
        'areaServed'  => $brand['area_served'],
        'address'     => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => 'Ground Floor, Midax Plaza, Kangundo Rd, Njiru',
            'addressLocality' => 'Nairobi',
            'addressCountry'  => 'KE',
        ],
        'location' => [[
            '@type'   => 'Place',
            'name'    => 'Supreme Autoparts, Portland',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => '12800 NE Sandy Blvd', 'addressLocality' => 'Portland', 'addressRegion' => 'OR', 'postalCode' => '97230', 'addressCountry' => 'US'],
            'telephone' => '+19174375121',
        ]],
        'contactPoint' => [
            [
                '@type'       => 'ContactPoint',
                'telephone'   => $brand['phone_e164'],
                'contactType' => 'customer service',
                'email'       => $brand['email'],
                'areaServed'  => ['KE'],
                'availableLanguage' => ['English'],
            ],
            [
                '@type'       => 'ContactPoint',
                'telephone'   => $brand['phone_intl_e164'],
                'contactType' => 'customer service',
                'email'       => $brand['email'],
                'areaServed'  => ['US'],
                'availableLanguage' => ['English'],
            ],
        ],
        'parentOrganization' => ['@id' => $org_id],
    ];

    $graph = [$org, $website, $store];

    // FAQPage when page has FAQs (meta or known guide slugs).
    $faqs = sa_seo_faqs_for_current();
    if ($faqs !== []) {
        $main = [];
        foreach ($faqs as $i => $row) {
            $q = isset($row['q']) ? (string) $row['q'] : '';
            $a = isset($row['a']) ? (string) $row['a'] : '';
            if ($q === '' || $a === '') {
                continue;
            }
            $main[] = [
                '@type'          => 'Question',
                'name'           => $q,
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text'  => wp_strip_all_tags($a),
                ],
            ];
        }
        if ($main !== []) {
            $graph[] = [
                '@type'      => 'FAQPage',
                '@id'        => $url . '#faq',
                'mainEntity' => $main,
            ];
        }
    }

    $collection = sa_seo_collection_entity($ctx, $url, $website_id, $org_id);
    if ($collection !== []) {
        $graph[] = $collection;
    }

    // On front page only: WebPage entity for richer home rich results.
    if (is_front_page()) {
        $graph[] = [
            '@type'       => 'WebPage',
            '@id'         => trailingslashit($brand['url']) . '#webpage',
            'url'         => $brand['url'],
            'name'        => $ctx['title'],
            'description' => $ctx['description'],
            'isPartOf'    => ['@id' => $website_id],
            'about'       => ['@id' => $org_id],
            'inLanguage'  => 'en',
        ];
    }

    $payload = [
        '@context' => 'https://schema.org',
        '@graph'   => $graph,
    ];

    $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || $json === '') {
        return;
    }
    echo '<script type="application/ld+json" id="sa-seo-graph">' . $json . '</script>' . "\n";
}

/**
 * FAQs for current page (from post meta or built-in guide FAQs).
 *
 * @return array<int, array{q:string,a:string}>
 */
function sa_seo_faqs_for_current(): array
{
    if (!is_singular('page')) {
        return [];
    }
    $id = get_the_ID();
    // These legacy FAQs are not visible on their pages; shipping terms also changed.
    // Preserve page copy and other entities without emitting hidden FAQ claims.
    $shipping_slug = (string) get_post_field('post_name', $id);
    if (in_array($shipping_slug, ['how-to-order', 'free-shipping', 'shipping-to-kenya', 'guides', 'fitment-guide', 'auto-parts-kenya', 'performance-truck-parts', 'contact'], true)) {
        return [];
    }
    $raw = get_post_meta($id, SA_SEO_FAQ_META, true);
    if (is_array($raw) && $raw !== []) {
        return $raw;
    }
    // Try JSON string.
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    $slug = (string) get_post_field('post_name', $id);
    $map  = sa_seo_builtin_faqs();
    return $map[$slug] ?? [];
}

/**
 * Built-in FAQs for guide / key pages (US + Kenya).
 *
 * @return array<string, array<int, array{q:string,a:string}>>
 */
function sa_seo_builtin_faqs(): array
{
    $email = 'calvin@supremeautoparts.co.ke';

    return [
        'how-to-order' => [
            [
                'q' => 'How do I order from Supreme Autoparts?',
                'a' => 'Browse the shop or search by part name, add items to your cart, and check out. Create an account or checkout as a guest. You will receive order confirmation by email.',
            ],
            [
                'q' => 'What currency am I charged in?',
                'a' => 'Prices and totals are shown before you pay. The amount at checkout is the amount you pay.',
            ],
            [
                'q' => 'Do you ship within the United States?',
                'a' => 'Yes. We ship across the continental United States — free shipping on qualifying orders $199+, Standard from $8, Priority $15. International delivery is also available. Support: chat with us on WhatsApp (the Chat on WhatsApp button on our site) or email ' . $email . '.',
            ],
            [
                'q' => 'What if I cannot find my part?',
                'a' => 'Use the “Can’t find a part?” enquire form with year, make, model, and the part you need. We will check availability and pricing.',
            ],
        ],
        'shipping-to-kenya' => [
            [
                'q' => 'Do you ship auto parts to Kenya?',
                'a' => 'Yes. When your checkout country is Kenya you can choose Fargo Courier delivery to any of the 47 counties, priced by town and weight, or free pickup from our shop at Midax Plaza, Kangundo Road, Njiru.',
            ],
            [
                'q' => 'Is there free shipping?',
                'a' => 'Qualifying orders over the threshold shown in the site banner may include complimentary shipping. Oversized or direct-ship items can be excluded — always confirm on the product page and at checkout.',
            ],
            [
                'q' => 'Who do I contact about a delivery?',
                'a' => 'Email ' . $email . ', chat on WhatsApp (button on our site), or call us with your order number.',
            ],
        ],
        'fitment-guide' => [
            [
                'q' => 'How do I confirm a part fits my vehicle?',
                'a' => 'Match year, make, model, and engine/trim notes on the product title and description. If unsure, send us the VIN or exact trim before ordering.',
            ],
            [
                'q' => 'Are these parts OEM or aftermarket?',
                'a' => 'We sell aftermarket and performance parts from brands stocked in the catalog (for example suspension, brakes, wheels). Brand and part number are listed on the product page when available.',
            ],
            [
                'q' => 'I drive an imported vehicle. Will parts fit?',
                'a' => 'Many popular trucks and SUVs share global platforms. Confirm year/make/model carefully; contact ' . $email . ' with your vehicle details if the listing is unclear.',
            ],
        ],
        'auto-parts-kenya' => [
            [
                'q' => 'Can I order auto parts online and have them shipped to me?',
                'a' => 'Yes. Shop online, complete checkout, and we arrange shipping per the live Shipping Policy. Local support is available on WhatsApp - use the Chat on WhatsApp button on our site.',
            ],
            [
                'q' => 'Do you have a physical walk-in store in Nairobi?',
                'a' => 'Supreme Autoparts is primarily an online storefront with customer service reachable by email and WhatsApp. Contact us for order status and fitment help.',
            ],
        ],
        'performance-truck-parts' => [
            [
                'q' => 'What truck and off-road categories do you carry?',
                'a' => 'Browse suspension, brakes, wheels, tires, lighting, drivetrain, exhaust, and exterior accessories — including popular performance brands for trucks and SUVs.',
            ],
            [
                'q' => 'Do you ship performance parts to my address?',
                'a' => 'Checkout supports online payment for customers we ship to. Confirm shipping options and rates on the cart/checkout pages for your address.',
            ],
        ],
        'guides' => [
            [
                'q' => 'Where should I start if I am new to ordering?',
                'a' => 'Read How to Order, then the Fitment Guide. Kenya-bound orders should also review Shipping to Kenya. Contact support anytime on WhatsApp or email.',
            ],
        ],
        'contact' => [
            [
                'q' => 'What is the fastest way to reach Supreme Autoparts?',
                'a' => 'Chat with us on WhatsApp or SMS (buttons on our site) for quick fitment and order questions. Email ' . $email . ' for RMA, invoices, and detailed requests. Hours: Monday–Saturday, 7:30am–5:30pm (Africa/Nairobi).',
            ],
        ],
        'free-shipping' => [
            [
                'q' => 'Where is delivery free?',
                'a' => 'USA shipping is free with no minimum. Local delivery across Nairobi County and the nearby towns listed on our delivery page is free with no weight limit. Other Kenya destinations use the courier rates shown at checkout.',
            ],
        ],
    ];
}

/**
 * Fill empty product image alt attributes with the product title.
 *
 * @param array<string,string> $attr
 * @param WP_Post $attachment
 * @return array<string,string>
 */
function sa_seo_attachment_image_attributes(array $attr, $attachment, $size = null): array
{
    $alt = isset($attr['alt']) ? trim((string) $attr['alt']) : '';
    if ($alt !== '') {
        return $attr;
    }
    if (function_exists('is_product') && (is_product() || is_shop() || (function_exists('is_product_category') && is_product_category()))) {
        $title = get_the_title();
        if (is_string($title) && $title !== '') {
            $attr['alt'] = wp_strip_all_tags($title);
        }
    } elseif ($attachment instanceof WP_Post) {
        $parent = (int) $attachment->post_parent;
        if ($parent > 0 && get_post_type($parent) === 'product') {
            $attr['alt'] = wp_strip_all_tags(get_the_title($parent));
        }
    }
    return $attr;
}
add_filter('wp_get_attachment_image_attributes', 'sa_seo_attachment_image_attributes', 20, 3);

/**
 * WooCommerce product loop/thumbnail alt fallback.
 *
 * @param string $image
 * @param WC_Product|null $product
 */
add_filter('woocommerce_product_get_image', static function ($image, $product = null) {
    // String HTML — only patch empty alt if we can do so safely.
    if (!is_string($image) || $image === '' || !($product instanceof WC_Product)) {
        return $image;
    }
    if (stripos($image, 'alt=""') === false && !preg_match('/\balt=([\'"])\s*\1/', $image)) {
        return $image;
    }
    $alt = esc_attr(wp_strip_all_tags($product->get_name()));
    return preg_replace('/alt=(["\'])\s*\1/', 'alt="' . $alt . '"', $image, 1) ?: $image;
}, 20, 2);

/**
 * Exclude thin/utility pages from WP core sitemaps.
 *
 * @param array<int, WP_Post> $posts
 * @return array<int, WP_Post>
 */
function sa_seo_filter_sitemap_posts($posts, $post_type = '')
{
    if (!is_array($posts)) {
        return $posts;
    }
    $block = ['cart', 'checkout', 'my-account', 'pay', 'home'];
    return array_values(array_filter($posts, static function ($p) use ($block) {
        if (!$p instanceof WP_Post) {
            return false;
        }
        return !in_array($p->post_name, $block, true);
    }));
}
add_filter('wp_sitemaps_posts_entry', static function ($entry, $post) {
    if ($post instanceof WP_Post && in_array($post->post_name, ['cart', 'checkout', 'my-account', 'pay'], true)) {
        return [];
    }
    return $entry;
}, 10, 2);

/**
 * Drop users sitemap (thin) — products/categories/pages remain.
 *
 * @param array<string, WP_Sitemaps_Provider> $providers
 * @return array<string, WP_Sitemaps_Provider>
 */
add_filter('wp_sitemaps_add_provider', static function ($provider, $name) {
    if ($name === 'users') {
        return false;
    }
    return $provider;
}, 10, 2);

/**
 * PDP “Share this part” — native share / copy link (lightweight, no SDK).
 */
function sa_seo_render_share_button(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    $done = true;
    $url   = get_permalink();
    $title = get_the_title();
    if (!is_string($url) || $url === '') {
        return;
    }
    $wa = 'https://wa.me/?text=' . rawurlencode($title . ' ' . $url);
    ?>
    <div class="sa-share" data-sa-share>
      <span class="sa-share__label"><?php esc_html_e('Share this part', 'supreme-autoparts-core'); ?></span>
      <div class="sa-share__actions">
        <button type="button" class="sa-btn sa-btn--outline sa-btn--sm" data-sa-share-native
          data-url="<?php echo esc_url($url); ?>"
          data-title="<?php echo esc_attr($title); ?>">
          <?php esc_html_e('Share', 'supreme-autoparts-core'); ?>
        </button>
        <button type="button" class="sa-btn sa-btn--outline sa-btn--sm" data-sa-share-copy
          data-url="<?php echo esc_url($url); ?>">
          <?php esc_html_e('Copy link', 'supreme-autoparts-core'); ?>
        </button>
        <a class="sa-btn sa-btn--outline sa-btn--sm" href="<?php echo esc_url($wa); ?>" target="_blank" rel="noopener noreferrer">
          <?php esc_html_e('WhatsApp', 'supreme-autoparts-core'); ?>
        </a>
      </div>
      <span class="sa-share__status" data-sa-share-status hidden></span>
    </div>
    <?php
}
add_action('woocommerce_share', 'sa_seo_render_share_button', 10);
// Fallback if theme/template never calls woocommerce_share:
add_action('woocommerce_single_product_summary', 'sa_seo_render_share_button', 45);

/**
 * Inline share JS once on product pages (tiny; no external SEO scripts).
 */
function sa_seo_share_script(): void
{
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    ?>
    <script>
    (function () {
      function status(el, msg) {
        var s = el.querySelector('[data-sa-share-status]');
        if (!s) return;
        s.hidden = false;
        s.textContent = msg;
        setTimeout(function () { s.hidden = true; }, 2000);
      }
      document.querySelectorAll('[data-sa-share]').forEach(function (root) {
        var nativeBtn = root.querySelector('[data-sa-share-native]');
        var copyBtn = root.querySelector('[data-sa-share-copy]');
        if (nativeBtn) {
          nativeBtn.addEventListener('click', function () {
            var url = nativeBtn.getAttribute('data-url') || '';
            var title = nativeBtn.getAttribute('data-title') || '';
            if (navigator.share) {
              navigator.share({ title: title, url: url }).catch(function () {});
            } else if (copyBtn) {
              copyBtn.click();
            }
          });
        }
        if (copyBtn) {
          copyBtn.addEventListener('click', function () {
            var url = copyBtn.getAttribute('data-url') || '';
            if (navigator.clipboard && navigator.clipboard.writeText) {
              navigator.clipboard.writeText(url).then(function () {
                status(root, 'Link copied');
              }).catch(function () {
                status(root, url);
              });
            } else {
              status(root, url);
            }
          });
        }
      });
    })();
    </script>
    <?php
}
add_action('wp_footer', 'sa_seo_share_script', 40);

/**
 * Seed SEO title/description meta on guide pages after pages seed.
 */
function sa_seo_seed_page_meta(): void
{
    $map = [
        'how-to-order' => [
            'title' => 'How to Order Car Parts Online | Supreme Autoparts',
            'desc'  => 'How to find the right part, check out as a guest, choose delivery or pickup, and get help on WhatsApp or email if you are unsure.',
        ],
        'shipping-to-kenya' => [
            'title' => 'Shipping Auto Parts to Kenya | Import & Delivery | Supreme Autoparts',
            'desc'  => 'Free delivery across Nairobi and listed nearby towns with no weight limit. Other Kenya destinations use courier rates shown at checkout.',
        ],
        'fitment-guide' => [
            'title' => 'Vehicle Fitment Guide | Year / Make / Model | Supreme Autoparts',
            'desc'  => 'Confirm year, make and model before you buy, with tips for imported cars. Send us your VIN if you are unsure.',
        ],
        'auto-parts-kenya' => [
            'title' => 'Buy Car Parts in Kenya | Delivery to All 47 Counties | Supreme Autoparts',
            'desc'  => 'Order car parts online in Kenya. Delivery to every county by Fargo Courier or pickup at our shop on Kangundo Road, Njiru. Pay by M-Pesa or card.',
        ],
        'performance-truck-parts' => [
            'title' => 'Performance Truck & Off-Road Parts | Supreme Autoparts',
            'desc'  => 'Suspension, brakes, wheels, lighting and drivetrain parts for trucks and SUVs from well-known performance brands.',
        ],
        'guides' => [
            'title' => 'Guides: Ordering, Fitment & Shipping | Supreme Autoparts',
            'desc'  => 'Practical guides: how to order, checking fitment, delivery and shipping options, and buying car parts online.',
        ],
    ];

    foreach ($map as $slug => $meta) {
        $page = get_page_by_path($slug);
        if (!$page) {
            continue;
        }
        update_post_meta((int) $page->ID, SA_SEO_TITLE_META, $meta['title']);
        update_post_meta((int) $page->ID, SA_SEO_DESC_META, $meta['desc']);
        if (isset(sa_seo_builtin_faqs()[$slug])) {
            update_post_meta((int) $page->ID, SA_SEO_FAQ_META, sa_seo_builtin_faqs()[$slug]);
        }
    }
}

/**
 * Remove duplicate WP default robots / rel_canonical when we print our own at priority 1.
 * Keep WC structured data (Product) intact.
 */
remove_action('wp_head', 'rel_canonical');
// WP 5.7+ may print robots via wp_robots — filter instead of remove.
add_filter('wp_robots', static function (array $robots): array {
    // Always suppress core robots meta — sa_seo_wp_head prints the single canonical robots tag.
    return [];
}, 20);

// Re-seed page SEO meta once after the Kenya-first rewrite (v3).
add_action('init', static function (): void {
    if (get_option('sa_seo_meta_ver') === '3' || !function_exists('sa_seo_seed_page_meta')) {
        return;
    }
    sa_seo_seed_page_meta();
    update_option('sa_seo_meta_ver', '3');
}, 40);

// --- SEO: drop product-tag archives from core sitemaps (reversible) ---
add_filter('wp_sitemaps_taxonomies', function (array $taxonomies): array {
    // Keys must stay the taxonomy names: the core taxonomies sitemap provider
    // builds index URLs from array keys, and array_values() here produced
    // broken wp-sitemap-taxonomies-<n>-1.xml entries that 404.
    return array_filter($taxonomies, function ($t) {
        return $t->name !== 'product_tag';
    });
});

/** Connect an existing product category to the same store entity, without new URLs or offers. */
function sa_seo_collection_entity(array $ctx, string $url, string $website_id, string $org_id): array
{
    if (!function_exists('is_product_category') || !is_product_category() || sa_seo_should_noindex()) {
        return [];
    }
    $term = get_queried_object();
    if (!$term instanceof WP_Term || $term->taxonomy !== 'product_cat') {
        return [];
    }
    $page = [
        '@type' => 'CollectionPage',
        '@id' => $url . '#webpage',
        'url' => $url,
        'name' => wp_strip_all_tags((string) $term->name),
        'isPartOf' => ['@id' => $website_id],
        'publisher' => ['@id' => $org_id],
        'inLanguage' => 'en',
    ];
    // Only use the actual visible category description, never generated keyword claims.
    $description = trim(wp_strip_all_tags((string) $term->description));
    if ($description !== '' && (int) get_query_var('paged') < 2) {
        $page['description'] = $description;
    }
    return $page;
}

/** Useful buying checks on the existing camber-kit category, not a keyword doorway. */
function sa_seo_camber_buying_help(): void
{
    if (!function_exists('is_product_category') || !is_product_category('camber-kits')
        || (int) get_query_var('paged') > 1 || is_search()) {
        return;
    }
    $guide = get_page_by_path('fitment-guide', OBJECT, 'page');
    if (!$guide instanceof WP_Post || $guide->post_status !== 'publish') {
        return;
    }
    $guide_url = get_permalink($guide);
    if (!is_string($guide_url) || $guide_url === '') {
        return;
    }
    echo '<section class="sa-camber-buying-help" aria-label="Choosing a camber kit">';
    echo '<h2>Choosing a camber kit</h2>';
    echo '<p>Start with the manufacturer part number, then check your vehicle build date, chassis and suspension details. A model and year label alone is not a fitment confirmation.</p>';
    echo '<p>Check the pack contents: one arm, a pair and a complete kit are different listings. Read the installation notes for the product and confirm availability and delivery timing before planning the work.</p>';
    echo '<p><a href="' . esc_url($guide_url) . '">Check vehicle fitment before ordering</a>. Send the product link and your vehicle details if you need help.</p>';
    echo '</section>';
}
add_action('woocommerce_after_shop_loop', 'sa_seo_camber_buying_help', 20);


/** Only public, canonical virtual pages. Private booking and request flows stay out. */
function sa_seo_public_virtual_sitemap_urls(): array
{
    $paths = ['services/', 'pricing/', 'roadside/', 'booking-terms/', 'roadside-terms/', 'roadside/join/'];
    if (function_exists('sa_svc_catalog')) {
        foreach (array_keys(sa_svc_catalog()) as $slug) {
            if (is_string($slug) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
                $paths[] = 'services/' . $slug . '/';
            }
        }
    }
    return array_map(static fn ($path): array => ['loc' => home_url('/' . $path)], array_values(array_unique($paths)));
}

add_action('wp_sitemaps_init', static function ($server): void {
    if (!class_exists('WP_Sitemaps_Provider') || !isset($server->registry)) return;
    $server->registry->add_provider('supreme', new class extends WP_Sitemaps_Provider {
        public function __construct() { $this->name = 'supreme'; $this->object_type = 'supreme'; }
        public function get_url_list($page_num, $object_subtype = '') {
            return (int) $page_num === 1 && $object_subtype === '' ? sa_seo_public_virtual_sitemap_urls() : [];
        }
        public function get_max_num_pages($object_subtype = '') { return $object_subtype === '' ? 1 : 0; }
    });
});

/** /contact-us/ has no page of its own: send it to /contact/ (permanent). */
add_action('template_redirect', static function (): void {
    $path = trim((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
    if ($path === 'contact-us') {
        wp_safe_redirect(home_url('/contact/'), 301);
        exit;
    }
}, 1);

/**
 * ItemList for product category pages: the products on the first page of results, in order.
 */
add_action('wp_footer', static function (): void {
    if (is_admin() || !function_exists('is_product_category') || !is_product_category() || sa_seo_should_noindex()) {
        return;
    }
    global $wp_query;
    $items = [];
    $pos = 0;
    foreach ((array) $wp_query->posts as $p) {
        if (!$p instanceof WP_Post || $p->post_type !== 'product') {
            continue;
        }
        $pos++;
        $items[] = ['@type' => 'ListItem', 'position' => $pos, 'url' => get_permalink($p), 'name' => wp_strip_all_tags(get_the_title($p))];
        if ($pos >= 24) {
            break;
        }
    }
    if (count($items) < 2) {
        return;
    }
    $term = get_queried_object();
    $data = ['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $term instanceof WP_Term ? $term->name : 'Products', 'itemListElement' => $items];
    echo '<script type="application/ld+json">' . wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
}, 40);
