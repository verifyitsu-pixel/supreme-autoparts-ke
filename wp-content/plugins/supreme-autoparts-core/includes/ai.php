<?php
/**
 * Optional AI layer (Gemini free tier). Server-side only, catalog text only (no customer data).
 * Every caller has a fixed-rule fallback and never waits on the API: results are cached and
 * filled after the response is sent. Key lives in the DB option sa_gemini_key (never in source).
 */
if (!defined('ABSPATH')) {
    exit;
}

const SA_AI_MODELS = ['gemini-3.1-flash-lite', 'gemini-3.5-flash-lite'];
const SA_AI_DAILY_CAP = 600; // well under the free tier; stops calls when reached

function sa_ai_enabled(): bool
{
    return get_option('sa_ai_enabled', '1') === '1' && (string) get_option('sa_gemini_key', '') !== '';
}

/** Cached JSON result for a task key, or null when not cached. */
function sa_ai_cached(string $key)
{
    $v = get_transient('sa_ai_' . md5($key));
    return is_array($v) ? $v : null;
}

/**
 * Call Gemini and return decoded JSON (array) or null. Cached; circuit breaker and daily cap apply.
 * Call it from background jobs only (sa_ai_queue), never while a visitor waits.
 */
function sa_ai_json(string $key, string $prompt, int $ttl = 604800, int $timeout = 8): ?array
{
    $hit = sa_ai_cached($key);
    if ($hit !== null) {
        return $hit;
    }
    if (!sa_ai_enabled() || get_transient('sa_ai_down')) {
        return null;
    }
    $day = gmdate('Ymd');
    $cnt = get_option('sa_ai_count_' . $day, 0);
    if ((int) $cnt >= SA_AI_DAILY_CAP) {
        return null;
    }
    update_option('sa_ai_count_' . $day, (int) $cnt + 1, false);
    $api_key = (string) get_option('sa_gemini_key', '');
    foreach (SA_AI_MODELS as $model) {
        $res = wp_remote_post('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
            'timeout' => $timeout,
            'headers' => ['Content-Type' => 'application/json', 'x-goog-api-key' => $api_key],
            'body'    => wp_json_encode([
                'contents'         => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => ['temperature' => 0.2, 'responseMimeType' => 'application/json'],
            ]),
        ]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
            continue;
        }
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        $text = $body['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $out = json_decode((string) $text, true);
        if (is_array($out)) {
            set_transient('sa_ai_' . md5($key), $out, $ttl);
            update_option('sa_ai_last_ok', time(), false);
            return $out;
        }
    }
    // One slow or failed call must not shut the AI off: trip the breaker after 3 failures within a minute.
    $fails = (int) get_transient('sa_ai_fails') + 1;
    set_transient('sa_ai_fails', $fails, 60);
    if ($fails >= 3) {
        set_transient('sa_ai_down', 1, 300);
    }
    update_option('sa_ai_last_fail', time(), false);
    return null;
}

/** Queue background work (WP-Cron loopback, non-blocking) so visitors never wait on the API. */
function sa_ai_queue(string $hook, array $args): void
{
    if (!wp_next_scheduled($hook, $args)) {
        wp_schedule_single_event(time(), $hook, $args);
        spawn_cron();
    }
}

/**
 * Candidate pool for "more like this": same category plus same vehicle make, deduped.
 * @return array<int,array{id:int,t:string,p:string}>
 */
function sa_ai_related_pool(WC_Product $product, array $rule_ids): array
{
    $pid = $product->get_id();
    $ids = $rule_ids;
    $make = (string) get_post_meta($pid, '_sa_make', true);
    if ($make !== '') {
        $q = new WP_Query([
            'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 30,
            'post__not_in' => [$pid], 'fields' => 'ids', 'no_found_rows' => true, 'orderby' => 'date',
            'meta_query' => [['key' => '_sa_make', 'value' => $make]],
        ]);
        foreach ($q->posts as $i) {
            $ids[] = (int) $i;
        }
    }
    $pool = [];
    foreach (array_slice(array_values(array_unique($ids)), 0, 50) as $i) {
        $p = wc_get_product($i);
        if ($p instanceof WC_Product && $p->is_visible() && $i !== $pid) {
            $pool[$i] = ['id' => $i, 't' => mb_substr(wp_strip_all_tags($p->get_name()), 0, 110), 'p' => (string) $p->get_price()];
        }
    }
    return $pool;
}

/**
 * Ranked related ids for the add-to-cart sheet. Returns the AI order from cache when present,
 * otherwise the rule order, and schedules an after-response fill so the next view is smarter.
 * @param list<int> $rule_ids
 * @return list<int>
 */
function sa_ai_related_ids(WC_Product $product, array $rule_ids, int $limit = 8): array
{
    if (!sa_ai_enabled()) {
        return $rule_ids;
    }
    $pool = sa_ai_related_pool($product, $rule_ids);
    if (count($pool) < 4) {
        return $rule_ids;
    }
    $key = 'related|v1|' . $product->get_id() . '|' . md5(implode(',', array_keys($pool)));
    $hit = sa_ai_cached($key);
    if ($hit === null) {
        sa_ai_queue('sa_ai_related_job', [$product->get_id(), $limit]);
        return $rule_ids;
    }
    $ids = sa_ai_related_validate($hit, $pool, $limit);
    return $ids !== [] ? $ids : $rule_ids;
}

function sa_ai_related_validate(array $raw, array $pool, int $limit): array
{
    $ids = [];
    foreach ($raw as $v) {
        $i = (int) (is_array($v) ? ($v['id'] ?? 0) : $v);
        if ($i > 0 && isset($pool[$i]) && !in_array($i, $ids, true)) {
            $ids[] = $i;
        }
    }
    return array_slice($ids, 0, $limit);
}

function sa_ai_related_prompt(WC_Product $product, array $pool, int $limit): string
{
    $lines = [];
    foreach ($pool as $c) {
        $lines[] = $c['id'] . ' | ' . $c['t'] . ' | $' . $c['p'];
    }
    return "You rank auto parts for an online shop. A customer just added this part to the cart:\n"
        . wp_strip_all_tags($product->get_name()) . "\n\n"
        . "Pick the " . $limit . " best items from the candidate list to show next, most useful first. Rules: "
        . "prefer parts that fit the SAME vehicle (make, model, year range); then parts that are commonly bought together with it "
        . "(for example gaskets, sensors, filters, fluids or hardware that go with the same job); "
        . "skip near-duplicates of the added part and anything for a different make unless nothing else fits. "
        . "Use only ids from the list. Reply with a JSON array of ids only, for example [12,7,31].\n\n"
        . "Candidates (id | title | price):\n" . implode("\n", $lines);
}

function sa_ai_related_fill(WC_Product $product, array $pool, string $key, int $limit): void
{
    $out = sa_ai_json($key, sa_ai_related_prompt($product, $pool, $limit));
    if ($out === null) {
        return;
    }
    if (sa_ai_related_validate($out, $pool, $limit) === []) {
        delete_transient('sa_ai_' . md5($key)); // unusable answer, do not keep it
    }
}

add_action('sa_ai_related_job', static function (int $product_id, int $limit): void {
    $product = wc_get_product($product_id);
    if (!$product instanceof WC_Product || !function_exists('sa_theme_related_product_ids')) {
        return;
    }
    $pool = sa_ai_related_pool($product, sa_theme_related_product_ids($product, 8));
    if (count($pool) < 4) {
        return;
    }
    $key = 'related|v1|' . $product_id . '|' . md5(implode(',', array_keys($pool)));
    sa_ai_related_fill($product, $pool, $key, $limit);
}, 10, 2);

/**
 * Per-product related ids with a short transient so busy product pages stay fast.
 * AI-ranked lists keep 3 days, rule fallback lists 10 minutes (so the AI order appears after the background fill).
 * @return list<int>
 */
function sa_ai_cached_related(WC_Product $product, int $limit = 8): array
{
    $tk = 'sa_rel_' . $product->get_id();
    $v = get_transient($tk);
    if (is_array($v)) {
        return $v;
    }
    if (!function_exists('sa_theme_related_product_ids')) {
        return [];
    }
    $rule = sa_theme_related_product_ids($product, $limit);
    $ids = sa_ai_related_ids($product, $rule, $limit);
    set_transient($tk, $ids, $ids !== $rule ? 3 * DAY_IN_SECONDS : 600);
    return $ids;
}


/**
 * Search typo/synonym fix for a query that found nothing. Runs only on zero-result searches,
 * with a short timeout, cached per query (also caches "no fix"). Returns a corrected query or ''.
 */
function sa_ai_fix_query(string $q): string
{
    $q = trim(preg_replace('/\s+/', ' ', $q) ?? '');
    if ($q === '' || strlen($q) > 80 || !sa_ai_enabled()) {
        return '';
    }
    $key = 'qfix|v1|' . strtolower($q);
    $hit = sa_ai_cached($key);
    if ($hit === null) {
        $prompt = "An auto parts shop search for \"" . $q . "\" found nothing. If it has a typo, abbreviation or an uncommon word, "
            . "reply with the corrected short search a shopper meant, using common auto parts words (for example brake pads, MAF sensor, "
            . "control arm, spark plug). Keep part numbers, brands and vehicle names as typed unless clearly misspelled. "
            . "If the query is fine or you are not sure, reply with an empty string. Reply as JSON: {\"q\": \"...\"}";
        $hit = sa_ai_json($key, $prompt, 30 * DAY_IN_SECONDS, 5);
        if ($hit === null) {
            return '';
        }
    }
    $fixed = trim((string) ($hit['q'] ?? ''));
    if ($fixed === '' || strcasecmp($fixed, $q) === 0 || strlen($fixed) > 80) {
        return '';
    }
    return wp_strip_all_tags($fixed);
}

add_action('template_redirect', static function (): void {
    global $wp_query;
    if (!is_search() || is_admin() || isset($_GET['sa_fixed']) || !($wp_query instanceof WP_Query)) { // phpcs:ignore WordPress.Security.NonceVerification
        return;
    }
    // Nothing found, or only a few loose close-match results (typo that landed on something unrelated).
    $loose = ((int) $wp_query->get('sa_fuzzy_matches') > 0)
        || ((int) $wp_query->found_posts === 1 && !apply_filters('woocommerce_redirect_single_search_result', true));
    if (!$loose && (int) $wp_query->found_posts > 0) {
        // Close-match results: if the top hit lacks a typed word (and the query is not a part number), treat it as a possible typo.
        $qs = strtolower(trim((string) get_query_var('s')));
        $top = $wp_query->posts[0] ?? null;
        if ($top instanceof WP_Post && $qs !== '' && !preg_match('/\d/', $qs)) {
            $title = ' ' . strtolower(preg_replace('/[^a-z0-9]+/i', ' ', wp_strip_all_tags($top->post_title))) . ' ';
            foreach (preg_split('/[^a-z0-9]+/', $qs, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                if (strlen($w) >= 3 && strpos($title, ' ' . $w) === false) {
                    $loose = true;
                    break;
                }
            }
        }
    }
    if ((int) $wp_query->found_posts > 0 && !$loose) {
        return;
    }
    $orig = trim((string) get_query_var('s'));
    $fixed = sa_ai_fix_query($orig);
    if ($fixed === '') {
        return;
    }
    wp_safe_redirect(add_query_arg(['s' => $fixed, 'post_type' => 'product', 'sa_fixed' => rawurlencode($orig)], home_url('/')), 302);
    exit;
}, 20);

add_action('woocommerce_before_shop_loop', static function (): void {
    if (!is_search() || !isset($_GET['sa_fixed'])) { // phpcs:ignore WordPress.Security.NonceVerification
        return;
    }
    $orig = sanitize_text_field(rawurldecode((string) wp_unslash($_GET['sa_fixed']))); // phpcs:ignore WordPress.Security.NonceVerification
    echo '<p class="sa-search-fixed">' . esc_html(sprintf(__('Showing results for "%1$s". Searched for "%2$s".', 'supreme-autoparts'), (string) get_query_var('s'), $orig)) . '</p>';
}, 5);


/**
 * Jump straight to a product page only when the single hit is a clear match: the query is its SKU,
 * or every word typed appears as a whole word in its title. A loose partial hit ("padd" inside "padded")
 * is shown in the results list instead.
 */
add_filter('woocommerce_redirect_single_search_result', static function ($redirect) {
    global $wp_query;
    if (!$redirect || !($wp_query instanceof WP_Query)) {
        return $redirect;
    }
    if ((int) $wp_query->get('sa_fuzzy_matches') > 0) {
        return false;
    }
    $post = $wp_query->posts[0] ?? null;
    $q = strtolower(trim((string) $wp_query->get('s')));
    if (!$post instanceof WP_Post || $q === '') {
        return $redirect;
    }
    $product = wc_get_product($post->ID);
    $sku = $product ? strtolower((string) $product->get_sku()) : '';
    $qn = preg_replace('/[^a-z0-9]+/', '', $q);
    if ($sku !== '' && ($sku === $qn || $sku === preg_replace('/\s+/', '', $q))) {
        return true;
    }
    $title = ' ' . strtolower(preg_replace('/[^a-z0-9]+/i', ' ', wp_strip_all_tags($post->post_title))) . ' ';
    if (strpos(str_replace(' ', '', $title), $qn) !== false && preg_match('/\d/', $qn)) {
        return true; // part number typed with different spacing
    }
    foreach (preg_split('/[^a-z0-9]+/', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        if (strpos($title, ' ' . $w . ' ') === false) {
            return false;
        }
    }
    return true;
});
