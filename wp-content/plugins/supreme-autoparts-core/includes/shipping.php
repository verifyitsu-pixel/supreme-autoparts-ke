<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Legacy zone installation is retained without a DB migration.
 * Effective policy is enforced by sa_current_delivery_rates after campaign callbacks:
 * USA free without a minimum; Kenya calculated couriers and pickup; other countries unchanged.
 */
const SA_SHIPPING_ZONES_VER = '10';
const SA_STORE_PICKUP_TITLE = 'Store pickup, Midax Plaza, Kangundo Rd';

/**
 * Is this visitor a US customer? Uses the address they entered (shipping, else billing country)
 * once they have typed any address detail; before that, the geolocated country.
 */
function sa_ship_is_us(): bool
{
    static $memo = null;
    if ($memo !== null && !wp_doing_ajax()) {
        return $memo;
    }
    $cc = '';
    if (function_exists('WC') && WC()->customer) {
        $cu = WC()->customer;
        $typed = trim((string) $cu->get_shipping_state() . $cu->get_shipping_city() . $cu->get_shipping_postcode() . $cu->get_shipping_address_1()
            . $cu->get_billing_state() . $cu->get_billing_city() . $cu->get_billing_postcode() . $cu->get_billing_address_1()) !== '';
        if ($typed) {
            $cc = (string) ($cu->get_shipping_country() ?: $cu->get_billing_country());
        }
    }
    if ($cc === '' && class_exists('SA_Geo_Detector')) {
        $cc = (string) SA_Geo_Detector::country_code();
    }
    $memo = strtoupper($cc) === 'US';
    return $memo;
}

/*
 * Rate gate (belt and braces over the zones):
 * - Free shipping only ever for US destinations.
 * - Kenya: exactly Store pickup + Fargo Courier.
 */
/**
 * County must be chosen, not assumed (fix 2026-10-25).
 * WC fills an unset state from the customer default location; this site's default is the shop
 * base (Nairobi, KE30) because shipping.php sets woocommerce_default_customer_address to
 * 'geolocation_ajax' (server-side fallback = base). That made sa_ship_is_nairobi_city() see
 * "Nairobi" for ANY Kenya shopper who had not picked a county, offering free "Nairobi"
 * delivery to upcountry addresses. Blank the state of a Kenyan default location so an
 * unchosen county stays empty: couriers then show "choose your county for the exact fee"
 * and Nairobi free delivery only applies once the customer actually selects Nairobi (KE30).
 * US geolocation and all county courier prices are unaffected.
 */
add_filter('woocommerce_customer_default_location_array', static function ($location) {
    if (is_array($location) && strtoupper((string) ($location['country'] ?? '')) === 'KE') {
        $location['state'] = '';
    }
    return $location;
}, 20);

/*
 * Kenyan addresses have no meaningful postcodes, so checkout leaves the field empty.
 * A required-but-empty postcode made Woo's maybe_update_checkout bail on every address
 * change, so picking a county never recalculated delivery: Nairobi shoppers kept the
 * courier-only rates computed from the blank-state default and never saw free Nairobi
 * delivery or Super Metro. Make the postcode optional for Kenya (fix 2026-12-05).
 */
add_filter('woocommerce_get_country_locale', static function (array $locale): array {
    $locale['KE']['postcode']['required'] = false;
    return $locale;
});

add_filter('woocommerce_package_rates', static function ($rates, $package) {
    $cc = strtoupper((string) ($package['destination']['country'] ?? ''));
    $sa_couriers_on = function_exists('sa_couriers_enabled') && sa_couriers_enabled();
    foreach ($rates as $id => $rate) {
        $mid = is_object($rate) && method_exists($rate, 'get_method_id') ? $rate->get_method_id() : '';
        if ($cc !== 'US' && $mid === 'free_shipping') {
            // Free shipping is US-only (Rock 2026-10-18: no free-shipping tier for Kenya).
            unset($rates[$id]);
            continue;
        }
        $sa_ke_ok = ['local_pickup', 'sa_fargo', 'sa_super_metro'];
        if ($sa_couriers_on) {
            $sa_ke_ok[] = 'sa_g4s';
            $sa_ke_ok[] = 'sa_speedaf';
        }
        if ($cc === 'KE' && !in_array($mid, $sa_ke_ok, true)) {
            unset($rates[$id]);
            continue;
        }
        if ($cc === 'KE' && $mid === 'local_pickup' && method_exists($rate, 'set_label')) {
            $rate->set_label(SA_STORE_PICKUP_TITLE);
        }
    }
    return $rates;
}, 50, 2);

/* Deterministic delivery chooser for Kenya: score every offered rate for this
 * customer and order best-first. WooCommerce preselects the first rate, so the
 * top score is the auto-selected option; an explicit customer choice wins (below).
 * Inputs: location (rates are already pruned to the destination), parcel weight
 * (through calculated cost and a soft size penalty), price, advertised speed,
 * availability (only offered rates are scored) and the customer's last used
 * service when known. No external calls, no AI, same inputs = same answer. */

/** The service on the customer's most recent paid order, '' for guests. */
function sa_delivery_last_method(): string
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = '';
    if (function_exists('wc_get_orders') && is_user_logged_in()) {
        $orders = wc_get_orders([
            'customer_id' => get_current_user_id(),
            'status'      => ['wc-processing', 'wc-completed', 'wc-on-hold'],
            'limit'       => 1,
            'orderby'     => 'date',
            'order'       => 'DESC',
        ]);
        if ($orders) {
            $items = $orders[0]->get_items('shipping');
            $first = is_array($items) ? reset($items) : false;
            if ($first) {
                $cache = (string) $first->get_method_id();
            }
        }
    }
    return $cache;
}

add_filter('woocommerce_package_rates', static function ($rates, $package) {
    $cc = strtoupper((string) ($package['destination']['country'] ?? ''));
    if ($cc !== 'KE' || !is_array($rates) || count($rates) < 2) {
        return $rates;
    }
    // Advertised working-day speed per service (site policy numbers, not quotes).
    static $speed = ['sa_super_metro' => 0.5, 'sa_nairobi_free' => 1.0, 'sa_fargo' => 2.0, 'sa_g4s' => 2.0, 'sa_speedaf' => 3.0, 'local_pickup' => 0.0];
    $kg = isset($package['sa_delivery_order_kg']) && is_numeric($package['sa_delivery_order_kg']) ? (float) $package['sa_delivery_order_kg'] : null;
    $last = sa_delivery_last_method();
    $score = static function ($rate) use ($speed, $kg, $last): float {
        $mid = is_object($rate) && method_exists($rate, 'get_method_id') ? $rate->get_method_id() : '';
        $cost = is_object($rate) && method_exists($rate, 'get_cost') ? (float) $rate->get_cost() : 0.0;
        // Costs are in the store base currency (USD). One day faster is worth
        // about KES 150, i.e. roughly $1.2 against the price.
        $s = $cost + ($speed[$mid] ?? 3.0) * 1.2;
        if ($mid === 'local_pickup') {
            $s += 50.0; // Collecting from the Nairobi shop is never the default; it stays one tap away.
        }
        if ($mid === 'sa_super_metro' && $kg !== null && $kg > 20.0) {
            $s += ($kg - 20.0) * 0.1; // Stage collection suits smaller parcels.
        }
        if ($last !== '' && $mid === $last) {
            $s -= 0.8; // The customer's own last service.
        }
        return $s;
    };
    uasort($rates, static function ($a, $b) use ($score): int {
        return $score($a) <=> $score($b);
    });
    return $rates;
}, 120, 2);

/** Current delivery policy: Kenya uses its calculated couriers, including Nairobi.
 * No zone/options migration is needed: this final gate also overrides old cached configuration.
 */
const SA_DELIVERY_POLICY_VERSION = '2026-12-04-chooser-v8';
/** Known shippable weight for existing courier/cache context; local free eligibility does not require weight. */
function sa_delivery_contents_kg(array $contents): ?float
{
    $kg = 0.0;
    $found = false;
    foreach ($contents as $item) {
        $product = $item['data'] ?? null;
        if (!is_object($product) || !method_exists($product, 'get_weight')) { return null; }
        if (method_exists($product, 'needs_shipping') && !$product->needs_shipping()) { continue; }
        $quantity = (float) ($item['quantity'] ?? 1);
        if ($quantity <= 0) { continue; }
        $raw = $product->get_weight();
        if (!is_numeric($raw) || (float) $raw <= 0) { return null; }
        $weight = function_exists('wc_get_weight') ? (float) wc_get_weight((float) $raw, 'kg') : (float) $raw;
        if (!is_finite($weight) || $weight <= 0) { return null; }
        $kg += $weight * $quantity;
        $found = true;
    }
    return $found ? $kg : null;
}

add_filter('woocommerce_cart_shipping_packages', static function ($packages) {
    $all_contents = [];
    foreach ($packages as $part) {
        foreach ((array) ($part['contents'] ?? []) as $item) { $all_contents[] = $item; }
    }
    $order_kg = sa_delivery_contents_kg($all_contents);
    foreach ($packages as &$package) {
        $package['sa_delivery_order_kg'] = $order_kg;
        $package['sa_delivery_policy'] = SA_DELIVERY_POLICY_VERSION;
        $country = strtoupper((string) ($package['destination']['country'] ?? ''));
        if (in_array($country, ['KE','US'], true) && function_exists('sa_ff_delivery_context_key')) {
            $package['sa_delivery_date_context'] = sa_ff_delivery_context_key($country);
        }
    }
    unset($package);
    return $packages;
}, 110);

/** Exact destination names only, paired with county; no radius or whole neighboring county. */
function sa_local_delivery_name(string $name): string
{
    $name = strtolower(trim($name));
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $name) ?? '');
}
function sa_local_free_delivery_area(array $destination): bool
{
    if (strtoupper(trim((string) ($destination['country'] ?? ''))) !== 'KE') { return false; }
    $state = strtoupper(trim((string) ($destination['state'] ?? '')));
    if (in_array($state, ['KE30', 'NAIROBI', 'NAIROBI COUNTY'], true)) { return true; }
    $towns = [
        'KE13' => ['kiambu', 'thika', 'ruiru', 'juja', 'kikuyu', 'limuru', 'karuri', 'banana', 'banana hill', 'ruaka', 'ndenderu', 'muchatha', 'kabete', 'uthiru', 'kinoo'],
        'KE10' => ['ngong', 'ongata rongai', 'rongai', 'kiserian', 'kitengela'],
        'KE22' => ['athi river', 'mavoko', 'syokimau', 'mlolongo', 'joska', 'kamulu'],
    ];
    $aliases = ['KIAMBU' => 'KE13', 'KIAMBU COUNTY' => 'KE13', 'KAJIADO' => 'KE10', 'KAJIADO COUNTY' => 'KE10', 'MACHAKOS' => 'KE22', 'MACHAKOS COUNTY' => 'KE22'];
    $state = $aliases[$state] ?? $state;
    $city = sa_local_delivery_name((string) ($destination['city'] ?? ''));
    return in_array($city, $towns[$state] ?? [], true);
}

function sa_current_delivery_rates($rates, $package)
{
    $cc = strtoupper((string) ($package['destination']['country'] ?? ''));
    if ($cc === 'US' && class_exists('WC_Shipping_Rate')) {
        $label = 'Free shipping';
        $contents = (array) ($package['contents'] ?? []);
        if (function_exists('sa_ff_contents_unknown_special_order') && sa_ff_contents_unknown_special_order((array) ($package['contents'] ?? []))) {
            $label .= ' · Special order: dates not confirmed';
        } elseif (function_exists('sa_ff_contents_lead') && sa_ff_contents_lead($contents) > 0) {
            $label .= ' · Backorder availability lead time applies';
        } else {
            $label .= ' · ' . (function_exists('sa_ff_delivery_estimate') ? sa_ff_delivery_estimate('US') : 'Estimated delivery 1-3 working days from order, excluding weekends');
        }
        return ['sa_us_free' => new WC_Shipping_Rate('sa_us_free', $label, 0, [], 'sa_us_free')];
    }
    if ($cc === 'KE') {
        if (sa_local_free_delivery_area((array) ($package['destination'] ?? [])) && class_exists('WC_Shipping_Rate')) {
            $contents = (array) ($package['contents'] ?? []);
            $label = 'Free local delivery · No weight limit';
            if (function_exists('sa_ff_contents_unknown_special_order') && sa_ff_contents_unknown_special_order($contents)) {
                $label .= ' · Special order: dates not confirmed';
            } elseif (function_exists('sa_ff_contents_lead') && sa_ff_contents_lead($contents) > 0) {
                $label .= ' · Backorder availability lead time applies';
            } else {
                $label .= ' · ' . (function_exists('sa_ff_delivery_estimate') ? sa_ff_delivery_estimate('KE') : 'Estimated delivery 1-2 working days from order, excluding weekends');
            }
            $free = ['sa_nairobi_free' => new WC_Shipping_Rate('sa_nairobi_free', $label, 0, [], 'sa_nairobi_free')];
            foreach ($rates as $id => $rate) {
                if (is_object($rate) && method_exists($rate, 'get_method_id') && in_array($rate->get_method_id(), ['local_pickup', 'sa_super_metro'], true)) {
                    $free[$id] = $rate;
                }
            }
            return $free;
        }
        $allowed = ['local_pickup', 'sa_fargo', 'sa_super_metro'];
        if (function_exists('sa_couriers_enabled') && sa_couriers_enabled()) {
            $allowed[] = 'sa_g4s';
            $allowed[] = 'sa_speedaf';
        }
        foreach ($rates as $id => $rate) {
            if (!is_object($rate) || !method_exists($rate, 'get_method_id') || !in_array($rate->get_method_id(), $allowed, true)) {
                unset($rates[$id]);
                continue;
            }
            if ($rate->get_method_id() !== 'local_pickup' && method_exists($rate, 'set_label') && method_exists($rate, 'get_label')) {
                $contents = (array) ($package['contents'] ?? []);
                if (function_exists('sa_ff_contents_unknown_special_order') && sa_ff_contents_unknown_special_order($contents)) {
                    continue; // Earlier fulfilment callback already supplies the unknown-date label.
                }
                $label = preg_replace('/\s*·\s*Estimated.*$/u', '', $rate->get_label());
                $label .= function_exists('sa_ff_contents_lead') && sa_ff_contents_lead($contents) > 0
                    ? ' · Backorder availability lead time applies'
                    : ' · ' . (function_exists('sa_ff_delivery_estimate') ? sa_ff_delivery_estimate('KE') : 'Estimated delivery 1-2 working days from order, excluding weekends');
                $rate->set_label($label);
            }
        }
    }
    return $rates;
}
add_filter('woocommerce_package_rates', 'sa_current_delivery_rates', 110, 2);
/* Default to the chooser's top rate; keep the customer's own explicit choice. */
add_filter('woocommerce_shipping_chosen_method', static function ($chosen, $rates) {
    if (is_string($chosen) && $chosen !== '' && is_array($rates) && isset($rates[$chosen])) {
        return $chosen;
    }
    if (is_array($rates) && $rates !== []) {
        $first = array_key_first($rates);
        return is_string($first) ? $first : $chosen;
    }
    return $chosen;
}, 110, 2);

/**
 * Free-shipping minimum in store currency (USD).
 */
function sa_core_shipping_free_min(): float
{
    $raw = getenv('SUPREME_FREE_SHIPPING_THRESHOLD');
    if ($raw === false || $raw === '') {
        $raw = get_option('sa_free_shipping_threshold', '199');
    }
    $usd = (float) $raw;
    if ($usd <= 0 || $usd > 1000) {
        $usd = 199.0;
    }
    return $usd;
}

/**
 * Format free-shipping method title from threshold.
 */
function sa_core_shipping_free_title(float $free_min): string
{
    return 'Free shipping';
}

/**
 * Ensure Woo shipping methods exist and US / Kenya / ROW zones are configured.
 */
function sa_core_ensure_shipping_zones(): void
{
    if (!class_exists('WooCommerce') || !class_exists('WC_Shipping_Zones')) {
        return;
    }

    // Ship worldwide; calculator on; geolocate for US-ad visitors.
    update_option('woocommerce_ship_to_countries', '');
    update_option('woocommerce_ship_to_destinations', 'billing');
    update_option('woocommerce_enable_shipping_calc', 'yes');
    update_option('woocommerce_shipping_cost_requires_address', 'no');
    update_option('woocommerce_default_customer_address', 'geolocation_ajax');

    sa_core_cleanup_everywhere_zones();

    $free_min   = sa_core_shipping_free_min();
    $free_title = sa_core_shipping_free_title($free_min);

    // --- United States (primary) ---
    $us_zone = sa_core_find_or_create_zone('United States', [['type' => 'country', 'code' => 'US']], 5);
    if ($us_zone) {
        sa_core_sync_zone_methods($us_zone, [
            [
                'id'         => 'free_shipping',
                'title'      => $free_title,
                'requires'   => 'min_amount',
                'min_amount' => (string) $free_min,
                'order'      => 0,
                'meta_key'   => '_sa_ship_code',
                'meta_val'   => 'free_us',
            ],
            [
                'id'       => 'flat_rate',
                'title'    => 'Standard Shipping (Continental US)',
                'cost'     => '8',
                'tax'      => 'no',
                'order'    => 1,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'us_standard',
            ],
            [
                'id'       => 'flat_rate',
                'title'    => 'Priority Shipping (US)',
                'cost'     => '15',
                'tax'      => 'no',
                'order'    => 2,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'us_priority',
            ],
        ]);
    }

    // --- Kenya (honest KE rates; secondary) ---
    $ke_zone = sa_core_find_or_create_zone('Kenya', [['type' => 'country', 'code' => 'KE']], 20);
    if ($ke_zone) {
        sa_core_sync_zone_methods($ke_zone, [
            [
                'id'       => 'sa_fargo',
                'title'    => 'Fargo Courier',
                'tax'      => 'none',
                'order'    => 1,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'fargo',
            ],
            [
                'id'       => 'sa_super_metro',
                'title'    => 'Super Metro',
                'tax'      => 'none',
                'order'    => 2,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'super_metro',
            ],
            // v7: G4S + Speedaf sit in the zone but only produce rates at checkout
            // while sa_couriers_enabled() is on (see the package-rates gate above).
            [
                'id'       => 'sa_g4s',
                'title'    => 'G4S Courier',
                'tax'      => 'none',
                'order'    => 2,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'g4s',
            ],
            [
                'id'       => 'sa_speedaf',
                'title'    => 'Speedaf Courier',
                'tax'      => 'none',
                'order'    => 3,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'speedaf',
            ],
            [
                'id'       => 'local_pickup',
                'title'    => SA_STORE_PICKUP_TITLE,
                'cost'     => '0',
                'tax'      => 'no',
                'order'    => 4,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'pickup',
            ],
        ]);
        // v5: Fargo Courier (weight + county) replaces the flat Nairobi / Upcountry rates.
        foreach ($ke_zone->get_shipping_methods(false) as $iid => $m) {
            $t = strtolower((string) ($m->title ?? ''));
            // v6: no legacy flat methods in Kenya. v9: no free_shipping in Kenya at all.
            if (($m->id ?? '') === 'flat_rate') {
                $ke_zone->delete_shipping_method((int) $iid);
                continue;
            }
            if (($m->id ?? '') === 'free_shipping') {
                $ke_zone->delete_shipping_method((int) $iid);
            }
        }
    }

    // --- Rest of world ---
    $row = WC_Shipping_Zones::get_zone(0);
    if ($row) {
        sa_core_sync_zone_methods($row, [
            [
                'id'       => 'flat_rate',
                'title'    => 'International shipping',
                'cost'     => '25',
                'tax'      => 'no',
                'order'    => 1,
                'meta_key' => '_sa_ship_code',
                'meta_val' => 'intl',
            ],
        ]);
        // v6: free shipping is US-only.
        foreach ($row->get_shipping_methods(false) as $iid => $m) {
            if (($m->id ?? '') === 'free_shipping') {
                $row->delete_shipping_method((int) $iid);
            }
        }
    }

    update_option('sa_shipping_zones_ver', SA_SHIPPING_ZONES_VER);
    update_option('sa_shipping_rates_doc', [
        'currency' => 'USD',
        'updated'  => gmdate('c'),
        'united_states' => [
            'standard_continental' => 8.0,
            'priority'             => 15.0,
            'free_min'             => $free_min,
        ],
        'kenya' => [
            'fargo_courier'    => 'KES rate card by town/county + weight (data/fargo-rates.json)',

            'g4s_courier'      => 'Fargo card math; pickup = base, door = base + KES 250 (behind flag)',
            'speedaf_courier'  => 'Own 2025 tariff (data/speedaf-tariff.json); pickup = base, door = base + KES 250 (behind flag)',
            'free_min'         => $free_min,
            'local_pickup'     => 0.0,
        ],
        'international' => [
            'flat'     => 25.0,
            'free_min' => $free_min,
        ],
    ]);
}

/**
 * Remove legacy "Everywhere" custom zones that shadow US/KE (zone 0 remains ROW).
 */
function sa_core_cleanup_everywhere_zones(): void
{
    if (!class_exists('WC_Shipping_Zones')) {
        return;
    }
    foreach (WC_Shipping_Zones::get_zones() as $z) {
        if (!is_array($z)) {
            continue;
        }
        $zone_id = (int) ($z['id'] ?? $z['zone_id'] ?? 0);
        if ($zone_id <= 0) {
            continue;
        }
        $zone_name = strtolower(trim((string) ($z['zone_name'] ?? '')));
        $locs = $z['zone_locations'] ?? [];
        $empty_locs = !is_array($locs) || count($locs) === 0;
        // Custom "Everywhere" / blank-location zones (not Rest of World id 0) steal matches.
        if ($empty_locs && ($zone_name === 'everywhere' || $zone_name === 'locations not covered by your other zones')) {
            $zone = WC_Shipping_Zones::get_zone($zone_id);
            if ($zone instanceof WC_Shipping_Zone) {
                $zone->delete();
            }
        }
    }
}

/**
 * @param array<int, array{type?:string,code?:string,country?:string,state?:string}> $locations
 */
function sa_core_normalize_zone_locations(array $locations): array
{
    $out = [];
    foreach ($locations as $loc) {
        if (!is_array($loc)) {
            continue;
        }
        if (isset($loc['type'], $loc['code']) && is_string($loc['type']) && is_string($loc['code'])) {
            $out[] = ['type' => $loc['type'], 'code' => $loc['code']];
            continue;
        }
        // Legacy [['country' => 'US']] → WC format.
        if (!empty($loc['country'])) {
            $code = (string) $loc['country'];
            if (!empty($loc['state'])) {
                $out[] = ['type' => 'state', 'code' => $code . ':' . (string) $loc['state']];
            } else {
                $out[] = ['type' => 'country', 'code' => $code];
            }
        }
    }
    return $out;
}

/**
 * @param array<int, array{type?:string,code?:string,country?:string,state?:string}> $locations
 */
function sa_core_find_or_create_zone(string $name, array $locations, int $order = 0): ?WC_Shipping_Zone
{
    $locations = sa_core_normalize_zone_locations($locations);

    foreach (WC_Shipping_Zones::get_zones() as $z) {
        if (!is_array($z)) {
            continue;
        }
        $zone_name = (string) ($z['zone_name'] ?? '');
        if (strcasecmp($zone_name, $name) === 0) {
            $zone = WC_Shipping_Zones::get_zone((int) ($z['id'] ?? $z['zone_id'] ?? 0));
            if ($zone instanceof WC_Shipping_Zone) {
                $zone->set_zone_order($order);
                $zone->set_locations($locations);
                $zone->save();
                return $zone;
            }
        }
    }

    $zone = new WC_Shipping_Zone();
    $zone->set_zone_name($name);
    $zone->set_zone_order($order);
    $zone->set_locations($locations);
    $zone->save();
    return $zone;
}

/**
 * Replace SA-managed methods on a zone (matched by _sa_ship_code meta).
 *
 * @param array<int, array<string,mixed>> $desired
 */
function sa_core_sync_zone_methods(WC_Shipping_Zone $zone, array $desired): void
{
    $existing = $zone->get_shipping_methods(true);
    $by_code  = [];
    foreach ($existing as $instance_id => $method) {
        if (!is_object($method) || !method_exists($method, 'get_instance_id')) {
            continue;
        }
        $code = '';
        if (method_exists($method, 'get_option')) {
            $settings = get_option('woocommerce_' . $method->id . '_' . (int) $instance_id . '_settings', []);
            if (is_array($settings) && isset($settings['_sa_ship_code'])) {
                $code = (string) $settings['_sa_ship_code'];
            }
        }
        // Also match by known titles from prior boots.
        if ($code === '' && isset($method->title)) {
            $title = strtolower((string) $method->title);
            if (str_contains($title, 'continental') || (str_contains($title, 'standard') && str_contains($title, 'us'))) {
                $code = 'us_standard';
            } elseif (str_contains($title, 'priority') && str_contains($title, 'us')) {
                $code = 'us_priority';
            } elseif (str_contains($title, 'nairobi') && str_contains($title, 'deliver')) {
                $code = 'nairobi';
            } elseif (str_contains($title, 'upcountry')) {
                $code = 'upcountry';
            } elseif (str_contains($title, 'fargo')) {
                $code = 'fargo';
            } elseif (str_contains($title, 'local pickup') || str_contains($title, 'pickup')) {
                $code = 'pickup';
            } elseif (str_contains($title, 'international')) {
                $code = 'intl';
            } elseif (str_contains($title, 'free shipping')) {
                if (str_contains($title, 'intl')) {
                    $code = 'free_intl';
                } elseif (str_contains($title, 'us')) {
                    $code = 'free_us';
                } else {
                    $code = 'free';
                }
            }
        }
        if ($code !== '') {
            $by_code[$code] = (int) $instance_id;
        }
    }

    foreach ($desired as $spec) {
        $code = (string) ($spec['meta_val'] ?? '');
        $id   = (string) ($spec['id'] ?? 'flat_rate');
        $instance_id = $by_code[$code] ?? 0;

        if ($instance_id <= 0) {
            $instance_id = $zone->add_shipping_method($id);
            if (!$instance_id) {
                continue;
            }
        }

        $opt_key = 'woocommerce_' . $id . '_' . (int) $instance_id . '_settings';
        $settings = get_option($opt_key, []);
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings['title']    = (string) ($spec['title'] ?? $id);
        $settings['tax_status'] = (string) ($spec['tax'] ?? 'none');
        if (isset($spec['cost'])) {
            $settings['cost'] = (string) $spec['cost'];
        }
        if (isset($spec['requires'])) {
            $settings['requires'] = (string) $spec['requires'];
        }
        if (isset($spec['min_amount'])) {
            $settings['min_amount'] = (string) $spec['min_amount'];
        }
        $settings['enabled'] = 'yes';
        $settings['_sa_ship_code'] = $code;
        update_option($opt_key, $settings);

        $methods = $zone->get_shipping_methods(true);
        if (isset($methods[$instance_id]) && is_object($methods[$instance_id])) {
            global $wpdb;
            if (isset($wpdb) && $wpdb instanceof wpdb) {
                $wpdb->update(
                    "{$wpdb->prefix}woocommerce_shipping_zone_methods",
                    [
                        'is_enabled'   => 1,
                        'method_order' => (int) ($spec['order'] ?? 0),
                    ],
                    ['instance_id' => (int) $instance_id],
                    ['%d', '%d'],
                    ['%d']
                );
            }
        }
        unset($by_code[$code]);
    }
}

add_action('init', static function (): void {
    if (get_option('sa_shipping_zones_ver') === SA_SHIPPING_ZONES_VER) {
        return;
    }
    if (!class_exists('WooCommerce')) {
        return;
    }
    sa_core_ensure_shipping_zones();
}, 35);

// Refresh WC shipping cache after zone sync on admin requests.
add_action('woocommerce_init', static function (): void {
    if (get_option('sa_shipping_zones_ver') !== SA_SHIPPING_ZONES_VER) {
        sa_core_ensure_shipping_zones();
        if (function_exists('WC') && WC()->shipping()) {
            WC()->shipping()->load_shipping_methods();
        }
    }
}, 40);
