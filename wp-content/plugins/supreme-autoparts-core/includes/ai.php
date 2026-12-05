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

/* ---------- Engine router ----------
 * Free-tier engines share the work: one engine per request in round-robin order, each with its own daily cap.
 * An engine is skipped when it has no key, is over its cap, is cooling down after an error or limit, or (for photo jobs)
 * cannot read images. Keys live only in DB options (sa_gemini_key, sa_cf_ai_token + sa_cf_ai_account, sa_groq_key, sa_openrouter_key).
 * Prompts carry catalogue text and search words only, never customer personal data. Bots never reach this code (sa_ai_is_bot gate in callers).
 */
const SA_AI_ENGINES = [
    'gemini' => ['vision' => true,  'cap' => SA_AI_DAILY_CAP],
    'cf'     => ['vision' => true,  'cap' => 100],
    'groq'   => ['vision' => false, 'cap' => 500],
    'or'     => ['vision' => true,  'cap' => 40],
];

function sa_ai_engine_ready(string $e): bool
{
    switch ($e) {
        case 'gemini':
            return (string) get_option('sa_gemini_key', '') !== '';
        case 'cf':
            return (string) get_option('sa_cf_ai_token', '') !== '' && (string) get_option('sa_cf_ai_account', '') !== '';
        case 'groq':
            return (string) get_option('sa_groq_key', '') !== '';
        case 'or':
            return (string) get_option('sa_openrouter_key', '') !== '';
    }
    return false;
}

/** Calls used today by an engine (Gemini keeps its original counter option). */
function sa_ai_engine_count(string $e): int
{
    $day = gmdate('Ymd');
    return (int) get_option($e === 'gemini' ? 'sa_ai_count_' . $day : 'sa_ai_cnt_' . $e . '_' . $day, 0);
}

function sa_ai_engine_bump(string $e): void
{
    $day = gmdate('Ymd');
    update_option($e === 'gemini' ? 'sa_ai_count_' . $day : 'sa_ai_cnt_' . $e . '_' . $day, sa_ai_engine_count($e) + 1, false);
}

/** Engines that may take this job now, in round-robin order starting after the last one used. */
function sa_ai_engine_order(bool $vision, int $text_reserve): array
{
    $names = array_keys(SA_AI_ENGINES);
    $last = (int) get_option('sa_ai_rr', -1);
    $order = [];
    for ($i = 1; $i <= count($names); $i++) {
        $e = $names[($last + $i) % count($names)];
        $cap = SA_AI_ENGINES[$e]['cap'] - ($e === 'gemini' ? $text_reserve : 0);
        if (($vision && !SA_AI_ENGINES[$e]['vision']) || !sa_ai_engine_ready($e) || get_transient('sa_ai_skip_' . $e) || sa_ai_engine_count($e) >= $cap) {
            continue;
        }
        $order[] = $e;
    }
    return $order;
}

function sa_ai_decode(string $text): ?array
{
    $text = trim($text);
    $tries = [trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? '')];
    if (preg_match('/```(?:json)?\s*(.*?)```/is', $text, $m)) {
        $tries[] = trim($m[1]); // chatty engines wrap the answer in a fenced block and add notes after it
    }
    if (preg_match('/(\[.*\]|\{.*\})/s', $text, $m)) {
        $tries[] = $m[1];
    }
    $out = null;
    foreach ($tries as $t) {
        $d = json_decode($t, true);
        if (is_array($d)) {
            $out = $d;
            break;
        }
    }
    if (is_array($out) && count($out) === 1 && is_array(reset($out)) && array_is_list(reset($out))) {
        $out = reset($out); // json_object engines wrap a list as {"ids":[...]}
    }
    return is_array($out) ? $out : null;
}

/** One engine call. Returns decoded JSON array or null; sets the engine's cooldown on a limit or error. */
function sa_ai_engine_call(string $e, string $prompt, ?array $image, int $timeout): ?array
{
    $json = ['Content-Type' => 'application/json'];
    $res = null;
    $text = '';
    if ($e === 'gemini') {
        $parts = [['text' => $prompt]];
        if ($image) {
            $parts[] = ['inlineData' => ['mimeType' => $image['mime'], 'data' => base64_encode($image['bytes'])]];
        }
        foreach (SA_AI_MODELS as $model) {
            $res = wp_remote_post('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
                'timeout' => $timeout, 'headers' => $json + ['x-goog-api-key' => (string) get_option('sa_gemini_key', '')],
                'body' => wp_json_encode(['contents' => [['parts' => $parts]], 'generationConfig' => ['temperature' => 0.2, 'responseMimeType' => 'application/json']]),
            ]);
            if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
                $b = json_decode((string) wp_remote_retrieve_body($res), true);
                $text = (string) ($b['candidates'][0]['content']['parts'][0]['text'] ?? '');
                break;
            }
        }
    } else {
        $content = $image
            ? [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($image['bytes'])]]]
            : $prompt;
        if ($e === 'groq' && is_string($content) && stripos($prompt, 'JSON array') !== false) {
            $content .= "\n\nReturn one JSON object, with the answer inside it under the key \"data\"."; // json_object mode cannot return a bare array
        }
        $msgs = [['role' => 'user', 'content' => $content]];
        if ($e === 'cf') {
            $url = 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode((string) get_option('sa_cf_ai_account', '')) . '/ai/v1/chat/completions';
            $payload = ['model' => '@cf/meta/llama-4-scout-17b-16e-instruct', 'messages' => $msgs, 'temperature' => 0.2, 'max_tokens' => 700];
            $auth = (string) get_option('sa_cf_ai_token', '');
        } elseif ($e === 'groq') {
            $url = 'https://api.groq.com/openai/v1/chat/completions';
            $payload = ['model' => 'openai/gpt-oss-120b', 'messages' => $msgs, 'temperature' => 0.2, 'max_tokens' => 1500, 'response_format' => ['type' => 'json_object']];
            $auth = (string) get_option('sa_groq_key', '');
        } else {
            $url = 'https://openrouter.ai/api/v1/chat/completions';
            $payload = ['model' => (string) get_option('sa_or_model', 'nvidia/nemotron-3.5-super-vl:free'), 'messages' => $msgs, 'temperature' => 0.2, 'max_tokens' => 700];
            $auth = (string) get_option('sa_openrouter_key', '');
        }
        $res = wp_remote_post($url, ['timeout' => $timeout, 'headers' => $json + ['Authorization' => 'Bearer ' . $auth], 'body' => wp_json_encode($payload)]);
        if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
            $b = json_decode((string) wp_remote_retrieve_body($res), true);
            $b = $b['result'] ?? $b;
            $text = (string) ($b['choices'][0]['message']['content'] ?? '');
        }
    }
    $out = $text !== '' ? sa_ai_decode($text) : null;
    if ($out === null) {
        $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
        set_transient('sa_ai_skip_' . $e, 1, $code === 429 ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS); // auto-skip after a limit or error
        update_option('sa_ai_fail_' . $e, time() . ':' . $code, false);
    }
    return $out;
}

/**
 * Route one job. Tries the next engine in rotation; if it fails, falls through to the next one (at most $tries engines).
 * $text_reserve keeps the last Gemini calls of the day for photo search, as before.
 */
function sa_ai_route(string $prompt, ?array $image, int $timeout, int $text_reserve, int $tries = 2): ?array
{
    $names = array_keys(SA_AI_ENGINES);
    foreach (array_slice(sa_ai_engine_order($image !== null, $text_reserve), 0, $tries) as $e) {
        update_option('sa_ai_rr', (int) array_search($e, $names, true), false);
        sa_ai_engine_bump($e);
        $out = sa_ai_engine_call($e, $prompt, $image, $timeout);
        if ($out !== null) {
            update_option('sa_ai_last_engine', $e, false);
            return $out;
        }
    }
    return null;
}

function sa_ai_enabled(): bool
{
    if (get_option('sa_ai_enabled', '1') !== '1') {
        return false;
    }
    foreach (array_keys(SA_AI_ENGINES) as $e) {
        if (sa_ai_engine_ready($e)) {
            return true;
        }
    }
    return false;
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
    $out = sa_ai_route($prompt, null, $timeout, strpos($key, 'photo|') === 0 ? 0 : 100, 2); // the last 100 Gemini calls of the day are reserved for photo search
    if (is_array($out)) {
        set_transient('sa_ai_' . md5($key), $out, $ttl);
        update_option('sa_ai_last_ok', time(), false);
        return $out;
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
function sa_ai_is_bot(): bool
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' ? (!defined('DOING_CRON') && !defined('WP_CLI')) : (bool) preg_match('/bot|crawl|spider|slurp|lighthouse|pagespeed|gtmetrix|curl|python|wget|headless|monitor|uptime|facebookexternalhit|bytespider|ahrefs|semrush/i', $ua);
}

function sa_ai_queue(string $hook, array $args): void
{
    if (sa_ai_is_bot()) {
        return; // bot and crawler traffic never spends Gemini calls
    }
    if (!wp_next_scheduled($hook, $args)) {
        wp_schedule_single_event(time(), $hook, $args);
        spawn_cron();
    }
}

/** Model key: first word of the stored model, lowercased, letters and digits only (Civic, f150, crv). */
function sa_ai_model_key(string $model): string
{
    $first = preg_split('/[\s\/,(]+/', trim($model), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
    return preg_replace('/[^a-z0-9]/', '', strtolower($first)) ?? '';
}

/** Year range [from,to] from values like 16-22, 2004-2006, 2023, 2018+; null when unknown. */
function sa_ai_year_range(string $y): ?array
{
    if (!preg_match_all('/\d{2,4}/', $y, $m) || count($m[0]) > 2) {
        return null;
    }
    $out = [];
    foreach ($m[0] as $v) {
        $n = (int) $v;
        if (strlen($v) === 2) {
            $n += $n > 60 ? 1900 : 2000;
        }
        if ($n < 1950 || $n > 2035) {
            return null;
        }
        $out[] = $n;
    }
    sort($out);
    return [$out[0], $out[count($out) - 1]];
}

/**
 * Exact-fitment test: same make, same model, overlapping year range. False when any of them is unknown.
 */
function sa_ai_same_fitment(int $a, int $b): bool
{
    $ma = (string) get_post_meta($a, '_sa_make', true);
    $mb = (string) get_post_meta($b, '_sa_make', true);
    if ($ma === '' || strcasecmp($ma, $mb) !== 0) {
        return false;
    }
    $ka = sa_ai_model_key((string) get_post_meta($a, '_sa_model', true));
    if ($ka === '' || $ka !== sa_ai_model_key((string) get_post_meta($b, '_sa_model', true))) {
        return false;
    }
    $ya = sa_ai_year_range((string) get_post_meta($a, '_sa_year', true));
    $yb = sa_ai_year_range((string) get_post_meta($b, '_sa_year', true));
    return $ya !== null && $yb !== null && $ya[0] <= $yb[1] && $yb[0] <= $ya[1];
}

/**
 * Candidate pool for complementary parts: only products with the exact same make, model and overlapping years.
 * @return array<int,array{id:int,t:string,p:string,c:string}>
 */
function sa_ai_related_pool(WC_Product $product, array $rule_ids): array
{
    $pid = $product->get_id();
    $make = (string) get_post_meta($pid, '_sa_make', true);
    $key = sa_ai_model_key((string) get_post_meta($pid, '_sa_model', true));
    if ($make === '' || $key === '' || sa_ai_year_range((string) get_post_meta($pid, '_sa_year', true)) === null) {
        return [];
    }
    $model_first = preg_split('/[\s\/,(]+/', trim((string) get_post_meta($pid, '_sa_model', true)), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
    $q = new WP_Query([
        'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 250,
        'post__not_in' => [$pid], 'fields' => 'ids', 'no_found_rows' => true, 'orderby' => 'date',
        'meta_query' => [
            'relation' => 'AND',
            ['key' => '_sa_make', 'value' => $make],
            ['key' => '_sa_model', 'value' => $model_first, 'compare' => 'LIKE'],
        ],
    ]);
    $pool = [];
    foreach ($q->posts as $i) {
        $i = (int) $i;
        if (count($pool) >= 120) {
            break;
        }
        if (!sa_ai_same_fitment($pid, $i)) {
            continue;
        }
        $p = wc_get_product($i);
        if ($p instanceof WC_Product && $p->is_visible()) {
            $pool[$i] = ['id' => $i, 't' => mb_substr(wp_strip_all_tags($p->get_name()), 0, 110), 'p' => (string) $p->get_price(),
                'c' => (string) (wp_get_post_terms($i, 'product_cat', ['fields' => 'names', 'number' => 2])[0] ?? '')];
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
    // Complementary parts only. No rule fallback: a wrong-system suggestion is worse than none, so the row hides until the AI answer is cached.
    if (!sa_ai_enabled()) {
        return [];
    }
    $pool = sa_ai_related_pool($product, $rule_ids);
    if (count($pool) < 2) {
        return [];
    }
    $key = 'related|v4|' . $product->get_id() . '|' . md5(implode(',', array_keys($pool)));
    $hit = sa_ai_cached($key);
    if ($hit === null) {
        sa_ai_queue('sa_ai_related_job', [$product->get_id(), $limit]);
        return [];
    }
    return sa_ai_related_validate($hit, $pool, $limit);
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

/**
 * Aggregated, anonymous context for ranking prompts: top site search words, items bought together with this one, items viewed together.
 * Product titles and counts only. No names, emails, IPs or order ids.
 */
function sa_ai_context(WC_Product $product): string
{
    $pid = $product->get_id();
    $c = get_transient('sa_ai_ctx_' . $pid);
    if (is_string($c)) {
        return $c;
    }
    global $wpdb;
    $out = [];
    $terms = get_option('sa_search_terms', []);
    if (is_array($terms) && $terms !== []) {
        arsort($terms);
        $out[] = 'Most searched words on our site: ' . implode(', ', array_slice(array_keys($terms), 0, 15)) . '.';
    }
    $t = $wpdb->prefix . 'wc_order_product_lookup';
    $bought = $wpdb->get_col($wpdb->prepare("SELECT b.product_id FROM {$t} a JOIN {$t} b ON a.order_id=b.order_id AND b.product_id<>a.product_id WHERE a.product_id=%d GROUP BY b.product_id ORDER BY COUNT(*) DESC LIMIT 5", $pid));
    $viewed = get_option('sa_coview_pairs', []);
    $viewed = is_array($viewed[$pid] ?? null) ? $viewed[$pid] : [];
    arsort($viewed);
    foreach (['Customers bought together with this item' => $bought, 'Customers viewed together with this item' => array_keys(array_slice($viewed, 0, 5, true))] as $label => $ids) {
        $names = [];
        foreach ($ids as $i) {
            $n = get_the_title((int) $i);
            if ($n !== '') {
                $names[] = mb_substr(wp_strip_all_tags($n), 0, 80);
            }
        }
        if ($names !== []) {
            $out[] = $label . ': ' . implode(' | ', $names) . '.';
        }
    }
    $c = implode("\n", $out);
    set_transient('sa_ai_ctx_' . $pid, $c, 6 * HOUR_IN_SECONDS);
    return $c;
}

/** Count search words (aggregate only, capped). */
add_action('template_redirect', static function (): void {
    if (!is_search() || is_admin()) {
        return;
    }
    $q = strtolower(trim((string) get_search_query(false)));
    if ($q === '' || strlen($q) > 40 || strpos($q, '@') !== false || preg_match('/\d{7,}/', $q) || preg_match('/bot|crawl|spider/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
        return;
    }
    $m = get_option('sa_search_terms', []);
    $m = is_array($m) ? $m : [];
    foreach (preg_split('/\s+/', preg_replace('/[^a-z0-9 ]+/', ' ', $q)) ?: [] as $w) {
        if (strlen($w) >= 3) {
            $m[$w] = (int) ($m[$w] ?? 0) + 1;
        }
    }
    if (count($m) > 400) {
        arsort($m);
        $m = array_slice($m, 0, 300, true);
    }
    update_option('sa_search_terms', $m, false);
});

function sa_ai_related_prompt(WC_Product $product, array $pool, int $limit): string
{
    $lines = [];
    foreach ($pool as $c) {
        $lines[] = $c['id'] . ' | ' . $c['t'] . ' | ' . ($c['c'] ?? '') . ' | $' . $c['p'];
    }
    return "You choose complementary auto parts for an online shop. A customer has this part in the cart:\n"
        . wp_strip_all_tags($product->get_name()) . "\n\n"
        . (($ctx = sa_ai_context($product)) !== '' ? "Aggregated shop behaviour (use only to order candidates that already pass every rule below):\n" . $ctx . "\n\n" : '')
        . "From the candidate list pick up to " . $limit . " items that are COMPLEMENTARY to it, most useful first. Strict rules:\n"
        . "1. Same vehicle system or the same job: ignition parts go with ignition parts (plugs, coils, plug wires), brake parts with brake parts, "
        . "oil filters with oil, gaskets and hardware for the same repair, and so on.\n"
        . "2. Never a part from a different system, and never something that is a substitute for the same part (no second copy of the same kind of part).\n"
        . "3. Every candidate already fits the exact same make, model and years as the cart item. Still skip anything the customer could not install or use together with it.\n"
        . "4. If few or none qualify, return few or none. An empty list [] is a good answer. Do not pad.\n"
        . "Use only ids from the list. Reply with a JSON array of ids only, for example [12,7,31].\n\n"
        . "Candidates (id | title | category | price):\n" . implode("\n", $lines);
}

function sa_ai_related_fill(WC_Product $product, array $pool, string $key, int $limit): void
{
    $out = sa_ai_json($key, sa_ai_related_prompt($product, $pool, $limit));
    if ($out === null) {
        return;
    }
}

add_action('sa_ai_related_job', static function (int $product_id, int $limit): void {
    $product = wc_get_product($product_id);
    if (!$product instanceof WC_Product || !function_exists('sa_theme_related_product_ids')) {
        return;
    }
    $pool = sa_ai_related_pool($product, sa_theme_related_product_ids($product, 8));
    if (count($pool) < 2) {
        return;
    }
    $key = 'related|v4|' . $product_id . '|' . md5(implode(',', array_keys($pool)));
    sa_ai_related_fill($product, $pool, $key, $limit);
}, 10, 2);

/**
 * Per-product related ids with a short transient so busy product pages stay fast.
 * AI-ranked lists keep 3 days, rule fallback lists 10 minutes (so the AI order appears after the background fill).
 * @return list<int>
 */
function sa_ai_cached_related(WC_Product $product, int $limit = 8): array
{
    $tk = 'sa_rel3_' . $product->get_id();
    $v = get_transient($tk);
    if (is_array($v)) {
        return $v;
    }
    if (!function_exists('sa_theme_related_product_ids')) {
        return [];
    }
    $rule = sa_theme_related_product_ids($product, $limit);
    $ids = sa_ai_related_ids($product, $rule, $limit);
    $key = 'related|v4|' . $product->get_id() . '|' . md5(implode(',', array_keys(sa_ai_related_pool($product, $rule))));
    set_transient($tk, $ids, sa_ai_cached($key) !== null ? 3 * DAY_IN_SECONDS : 60);
    return $ids;
}


/**
 * Search typo/synonym fix for a query that found nothing. Runs only on zero-result searches,
 * with a short timeout, cached per query (also caches "no fix"). Returns a corrected query or ''.
 */
function sa_ai_fix_query(string $q): string
{
    if (sa_ai_is_bot()) {
        return '';
    }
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


/** Junk for recommendation rows: hardware pieces and products with no fitment data. */
function sa_reco_is_junk(int $id): bool
{
    $t = (string) get_the_title($id);
    return (bool) preg_match('/no applications|\bwasher\b|\bo-?ring\b|\bsnap ring\b|\bcotter\b|\bnas ?\d|\bfitting\b|squeeze air filter oil|spring compression/i', $t);
}

/**
 * Homepage/cart recommendation rows: drop junk, and for rows that start from a viewed part ("viewed", "foryou")
 * keep only parts with the same make, model and overlapping years as that part. Hide a row with fewer than 3 left.
 * Scoring is not touched; this only filters what is shown.
 */
function sa_reco_clean_rows(array $rows): array
{
    $seed = 0;
    if (function_exists('sa_rk_profile')) {
        $pz = sa_rk_profile();
        $seed = (int) (($pz['p'][0] ?? 0));
    }
    $pdp = function_exists('is_product') && is_product() ? (int) get_queried_object_id() : 0;
    if ($pdp === 0 && isset($_GET['ctx'], $_GET['pid']) && $_GET['ctx'] === 'product') { // phpcs:ignore WordPress.Security.NonceVerification
        $pdp = (int) $_GET['pid']; // rows are fetched by the product page through the recs endpoint
    }
    $out = [];
    foreach ($rows as $r) {
        $ids = array_values(array_filter($r['ids'], static fn ($id) => !sa_reco_is_junk((int) $id)));
        if ($pdp > 0) {
            // Product page: every row must match this product's make, model and year range.
            $ids = (string) get_post_meta($pdp, '_sa_make', true) !== ''
                ? array_values(array_filter($ids, static fn ($id) => sa_ai_same_fitment($pdp, (int) $id)))
                : [];
            if (count($ids) >= 2) {
                $r['ids'] = $ids;
                $out[] = $r;
            }
            continue;
        }
        if (in_array($r['key'], ['viewed', 'foryou'], true)) {
            $ids = $seed > 0 && (string) get_post_meta($seed, '_sa_make', true) !== ''
                ? array_values(array_filter($ids, static fn ($id) => sa_ai_same_fitment($seed, (int) $id)))
                : [];
        }
        if (count($ids) >= 3) {
            $r['ids'] = $ids;
            $out[] = $r;
        }
    }
    return $out;
}


/* ---------- Search by photo ----------
 * The photo is read from the upload temp file, sent to Gemini once, and discarded by PHP at the end of the request. It is never saved.
 * Uses the same daily counter and cap as all other Gemini calls (the last 100 calls of the day are reserved for this).
 */
function sa_ai_photo_identify(string $bytes, string $mime): ?array
{
    if (!sa_ai_enabled() || get_transient('sa_ai_down')) {
        return null;
    }
    $prompt = 'You identify one automotive or motorcycle part in a photo for a parts shop catalogue search. Reply with JSON only: '
        . '{"is_part":true|false,"part_type":"short generic part name such as brake caliper or cold air intake","brand":"brand only if its text is visible, else empty","part_numbers":["part number text clearly visible on the part or box"],"keywords":["2 to 4 plain search words"]}. '
        . 'Use only what is visible. Do not guess a brand or part number. If the photo is not an auto part, set is_part to false.';
    return sa_ai_route($prompt, ['mime' => $mime, 'bytes' => $bytes], 20, 0, 2);
}

function sa_ai_photo_count(string $q): int
{
    $q = trim($q);
    if ($q === '') {
        return 0;
    }
    $w = new WP_Query(['post_type' => 'product', 'post_status' => 'publish', 's' => $q, 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => false]);
    return (int) $w->found_posts;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/photo', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $fail = static fn (string $m, int $st = 200) => new WP_REST_Response(['ok' => false, 'message' => $m], $st);
            if (sa_ai_is_bot()) {
                return $fail('Not available.', 403);
            }
            $f = $_FILES['photo'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                return $fail('Choose a photo to search with.');
            }
            if ((int) $f['size'] > 4 * 1024 * 1024) {
                return $fail('That photo is too large. Use one under 4 MB.');
            }
            $info = @getimagesize((string) $f['tmp_name']);
            $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return $fail('Use a JPG, PNG or WebP photo.');
            }
            $ip = md5((string) ($_SERVER['REMOTE_ADDR'] ?? '') . wp_salt());
            $n = (int) get_transient('sa_photo_rl_' . $ip);
            if ($n >= 8) {
                return $fail('You have used photo search a lot this hour. Try again later or search by part number.');
            }
            set_transient('sa_photo_rl_' . $ip, $n + 1, HOUR_IN_SECONDS);
            $bytes = (string) file_get_contents((string) $f['tmp_name']);
            $r = sa_ai_photo_identify($bytes, $mime);
            unset($bytes);
            if ($r === null) {
                return $fail('Photo search is busy right now. Search by part number or name instead.');
            }
            if (empty($r['is_part'])) {
                return $fail('We could not see a car part in that photo. Try a closer, clearer photo of the part.');
            }
            $type = trim((string) ($r['part_type'] ?? ''));
            $brand = trim((string) ($r['brand'] ?? ''));
            $tries = [];
            foreach ((array) ($r['part_numbers'] ?? []) as $pn) {
                $pn = trim((string) $pn);
                if (strlen($pn) >= 4 && strlen($pn) <= 40) {
                    $tries[] = $pn;
                }
            }
            if ($brand !== '' && $type !== '') {
                $tries[] = $brand . ' ' . $type;
            }
            if ($type !== '') {
                $tries[] = $type;
            }
            $kw = implode(' ', array_slice(array_map('strval', (array) ($r['keywords'] ?? [])), 0, 3));
            if ($kw !== '') {
                $tries[] = $kw;
            }
            foreach (array_slice(array_values(array_unique($tries)), 0, 5) as $q) {
                $c = sa_ai_photo_count($q);
                if ($c > 0) {
                    return new WP_REST_Response(['ok' => true, 'found' => $c, 'query' => $q, 'label' => $type,
                        'url' => add_query_arg(['s' => $q, 'post_type' => 'product'], home_url('/'))], 200);
                }
            }
            return $fail('We saw ' . ($type !== '' ? 'what looks like a ' . $type : 'a part') . ' but found no match in our catalogue. Try searching by part number, or ask us.');
        },
    ]);
});

add_action('wp_footer', static function (): void {
    if (is_admin() || sa_ai_is_bot() || !sa_ai_enabled()) {
        return;
    }
    ?>
<style>
.sa-search .sa-photo-btn,.sa-ed-search .sa-photo-btn{background:var(--sa-b-surface-2)!important;color:var(--sa-b-surface-3)!important;border:0!important;box-shadow:none!important;border-radius:0!important;height:auto!important;align-self:stretch;}
.sa-photo-btn{flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;width:44px;min-width:44px;height:44px;margin:0;padding:0;background:transparent;border:0;color:var(--sa-b-surface-3);cursor:pointer}
.sa-photo-btn svg{display:block!important;width:22px!important;height:22px!important;min-width:22px;stroke:currentColor!important;fill:none!important}
.sa-ed-search .sa-photo-btn{width:44px!important;min-width:44px!important;padding:0!important;font-size:0!important}
.sa-photo-msg{position:fixed;left:var(--sa-b-s4);right:var(--sa-b-s4);bottom:var(--sa-b-s6);z-index:90;max-width:520px;margin:0 auto;padding:var(--sa-b-s3) var(--sa-b-s4);background:var(--sa-b-surface-3);color:var(--sa-b-surface-1);border-radius:var(--sa-b-r-md);font-size:var(--sa-b-t-4)}
.sa-photo-msg[hidden]{display:none}
</style>
<script>
(function(){var api=<?php echo wp_json_encode(rest_url('sa/v1/photo')); ?>;var msg=document.createElement('div');msg.className='sa-photo-msg';msg.setAttribute('role','status');msg.hidden=true;document.body.appendChild(msg);
function say(t,keep){msg.textContent=t;msg.hidden=false;if(!keep){setTimeout(function(){msg.hidden=true},9000)}}
var inp=document.createElement('input');inp.type='file';inp.accept='image/*';inp.hidden=true;document.body.appendChild(inp);
inp.addEventListener('change',function(){var f=inp.files&&inp.files[0];if(!f)return;say('Looking at your photo...',true);var im=new Image(),u=URL.createObjectURL(f);
im.onload=function(){var m=1280,r=Math.min(1,m/Math.max(im.width,im.height)),c=document.createElement('canvas');c.width=Math.round(im.width*r);c.height=Math.round(im.height*r);c.getContext('2d').drawImage(im,0,0,c.width,c.height);URL.revokeObjectURL(u);
c.toBlob(function(b){var fd=new FormData();fd.append('photo',b,'p.jpg');fetch(api,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){if(j&&j.ok&&j.url){say('Found '+j.found+' matches for '+(j.label||j.query)+'.',true);location.href=j.url}else{say((j&&j.message)||'Photo search did not work. Search by part number instead.')}}).catch(function(){say('Photo search did not work. Search by part number instead.')});inp.value=''},'image/jpeg',0.82)};
im.onerror=function(){say('That file could not be read as a photo.')};im.src=u});
document.querySelectorAll('form.sa-search,form.sa-ed-search').forEach(function(fm){var b=document.createElement('button');b.type='button';b.className='sa-photo-btn';b.setAttribute('aria-label','Search by photo');
b.innerHTML='<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>';
b.addEventListener('click',function(){inp.click()});var sub=fm.querySelector('button[type=submit]');if(sub){fm.insertBefore(b,sub)}else{fm.appendChild(b)}});})();
</script>
    <?php
}, 70);
