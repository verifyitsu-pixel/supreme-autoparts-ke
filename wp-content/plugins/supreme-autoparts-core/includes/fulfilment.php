<?php
/**
 * Fulfilment: fitted-at-garage package, estimated Fargo delivery dates, store pickup slots.
 * Delivery dates are ESTIMATES (see docs/DELIVERY-ESTIMATES.md for sources and assumptions).
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/* =========================================================
 * Working days (Fargo: no Sunday / Kenyan public holiday deliveries assumed)
 * ======================================================= */
function sa_ff_holidays(): array
{
    return ['2026-10-10', '2026-10-20', '2026-12-12', '2026-12-25', '2026-12-26', '2027-01-01', '2027-03-26', '2027-03-29', '2027-05-01', '2027-06-01', '2027-10-10', '2027-10-20', '2027-12-12', '2027-12-25', '2027-12-26'];
}
function sa_ff_is_workday(DateTimeImmutable $d): bool
{
    return (int) $d->format('w') !== 0 && !in_array($d->format('Y-m-d'), sa_ff_holidays(), true);
}
function sa_ff_add_workdays(DateTimeImmutable $d, int $n): DateTimeImmutable
{
    while ($n > 0) {
        $d = $d->modify('+1 day');
        if (sa_ff_is_workday($d)) {
            $n--;
        }
    }
    return $d;
}
function sa_ff_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', wp_timezone());
}
/** Hand-over to Fargo: today if a working day before 14:00 EAT, else the next working day. */
function sa_ff_dispatch_day(int $lead = 0): DateTimeImmutable
{
    $n = sa_ff_now();
    $d = $n->setTime(0, 0);
    if (!sa_ff_is_workday($d) || (int) $n->format('G') >= 14) {
        $d = sa_ff_add_workdays($d, 1);
    }
    return $lead > 0 ? sa_ff_add_workdays($d, $lead) : $d;
}
/** Stock lead time in working days: only when the product has one set (meta _sa_stock_lead_days) and is on backorder / out of stock. */
function sa_ff_lead_days($product): int
{
    if (!$product instanceof WC_Product || $product->is_in_stock() && !$product->is_on_backorder()) {
        return 0;
    }
    $id = $product->get_parent_id() ?: $product->get_id();
    return max(0, (int) get_post_meta($id, '_sa_stock_lead_days', true));
}
/** Source-marked orderable items with no verified lead time; historical function name retained. */
function sa_ff_unknown_special_order($product): bool
{
    return $product instanceof WC_Product
        && ($product->get_meta('_sa_source_special_order') === 'yes'
            || $product->get_meta('_sa_source_orderable_unknown') === 'yes')
        && $product->is_on_backorder(1)
        && (string) $product->get_meta('_sa_stock_lead_days') === '';
}
function sa_ff_unknown_order_label(array $contents): string
{
    foreach ($contents as $item) {
        $p=$item['data']??null;
        if (sa_ff_unknown_special_order($p) && $p->get_meta('_sa_source_special_order') === 'yes') return 'Special order';
    }
    return 'Available to order';
}
function sa_ff_contents_unknown_special_order(array $contents): bool
{
    foreach ($contents as $item) {
        if (sa_ff_unknown_special_order($item['data'] ?? null)) {
            return true;
        }
    }
    return false;
}
function sa_ff_cart_unknown_special_order(): bool
{
    return function_exists('WC') && WC()->cart
        && sa_ff_contents_unknown_special_order(WC()->cart->get_cart());
}

function sa_ff_contents_lead(array $contents): int
{
    $l = 0;
    foreach ($contents as $i) {
        $l = max($l, sa_ff_lead_days($i['data'] ?? null));
    }
    return $l;
}

/* =========================================================
 * Fargo estimate tiers
 * ======================================================= */
/** @return array{0:int,1:int} working days after dispatch */
function sa_ff_fargo_tier(string $state, string $city): array
{
    $d = function_exists('sa_fargo_destination') ? sa_fargo_destination($state, $city) : null;
    if (!$d) {
        return [3, 5];
    }
    $card = sa_fargo_card();
    $remote = array_merge((array) ($card['remote_150_towns'] ?? []), (array) ($card['starred_towns'] ?? []));
    if ($d['nearest_for'] !== '' || in_array($d['town'], $remote, true)) {
        return [3, 5];
    }
    if ($d['county'] === 'Nairobi') {
        return [1, 2];
    }
    return [1, 3];
}
function sa_ff_range_label(DateTimeImmutable $a, DateTimeImmutable $b): string
{
    if ($a->format('Y-m-d') === $b->format('Y-m-d')) {
        return $a->format('D j M');
    }
    return $a->format('M') === $b->format('M') ? $a->format('D j') . ' – ' . $b->format('D j M') : $a->format('D j M') . ' – ' . $b->format('D j M');
}
/** Delivery estimates use the owner-confirmed order-to-delivery calendar.
 * Keep the separate pickup-slot/garage calendar unchanged.
 */
function sa_ff_delivery_add_workdays(DateTimeImmutable $date, int $days): DateTimeImmutable
{
    while ($days > 0) {
        $date = $date->modify('+1 day');
        if ((int) $date->format('N') < 6) {
            $days--;
        }
    }
    return $date;
}
/** Confirmed delivery cutoffs use the fulfilment origin's local clock, not shopper location.
 * Weekend checkout origin is not yet settled: no calendar-date promise on Saturday/Sunday.
 */
function sa_ff_delivery_clock(string $country, ?DateTimeImmutable $now = null): DateTimeImmutable
{
    $zone = new DateTimeZone($country === 'US' ? 'Etc/GMT+5' : 'Africa/Nairobi');
    return $now ? $now->setTimezone($zone) : new DateTimeImmutable('now', $zone);
}
function sa_ff_delivery_origin(string $country, ?DateTimeImmutable $now = null): ?DateTimeImmutable
{
    $clock = sa_ff_delivery_clock($country, $now);
    if ((int) $clock->format('N') >= 6) return null;
    $origin = $clock->setTime(0, 0);
    return (int) $clock->format('G') >= 15 ? sa_ff_delivery_add_workdays($origin, 1) : $origin;
}
function sa_ff_delivery_context_key(string $country, ?DateTimeImmutable $now = null): string
{
    $clock = sa_ff_delivery_clock($country, $now);
    return $country . '|' . $clock->format('Y-m-d') . '|' . ((int) $clock->format('G') >= 15 ? 'after-cutoff' : 'before-cutoff');
}
function sa_ff_delivery_estimate(string $country, int $lead = 0, ?DateTimeImmutable $now = null): string
{
    $country = strtoupper($country);
    if (!in_array($country, ['KE','US'], true)) return '';
    $days = $country === 'US' ? '1-3' : '1-2';
    $origin = sa_ff_delivery_origin($country, $now);
    if (!$origin) return 'Estimated delivery ' . $days . ' working days, excluding weekends; checkout date estimate to be confirmed';
    $ready = $lead > 0 ? sa_ff_delivery_add_workdays($origin, $lead) : $origin;
    $last = $country === 'US' ? 3 : 2;
    $range = sa_ff_range_label(sa_ff_delivery_add_workdays($ready, 1), sa_ff_delivery_add_workdays($ready, $last));
    $clock = sa_ff_delivery_clock($country, $now);
    $basis = (int) $clock->format('G') >= 15
        ? 'count starts next weekday after 3pm local time'
        : 'from order, excluding weekends';
    return 'Estimated arrival ' . $range . ' · ' . $days . ' working days ' . $basis;
}
function sa_ff_fargo_eta(string $state, string $city, int $lead = 0): string
{
    return sa_ff_delivery_estimate('KE', $lead);
}

/* =========================================================
 * Store pickup slots (shop hours from the booking settings: Mon–Fri 08–17, Sat 08–13, Sun closed)
 * ======================================================= */
function sa_pk_capacity(): int
{
    return max(1, (int) get_option('sa_pickup_slot_capacity', 3));
}
function sa_pk_hours(DateTimeImmutable $d): array
{
    $w = (int) $d->format('w');
    if ($w === 0 || in_array($d->format('Y-m-d'), sa_ff_holidays(), true)) {
        return [];
    }
    return [8, $w === 6 ? 13 : 17];
}
/** Earliest ready time: 2 h after payment, rounded up to the hour, plus any stock lead time. */
function sa_pk_ready_from(int $lead = 0): DateTimeImmutable
{
    $t = sa_ff_now()->modify('+2 hours');
    $t = $t->setTime((int) $t->format('G') + ((int) $t->format('i') > 0 ? 1 : 0), 0);
    if ($lead > 0) {
        $t = sa_ff_add_workdays($t->setTime(8, 0), $lead);
    }
    return $t;
}
function sa_pk_taken(string $date): array
{
    if (!function_exists('wc_get_orders')) {
        return [];
    }
    $ids = wc_get_orders(['limit' => 200, 'return' => 'ids', 'status' => ['pending', 'processing', 'on-hold', 'ready-pickup'], 'meta_key' => '_sa_pickup_date', 'meta_value' => $date]);
    $c = [];
    foreach ($ids as $id) {
        $o = wc_get_order($id);
        if ($o && ($o->get_status() !== 'pending' || $o->get_date_created() && $o->get_date_created()->getTimestamp() > time() - HOUR_IN_SECONDS)) {
            $t = (string) $o->get_meta('_sa_pickup_time');
            $c[$t] = ($c[$t] ?? 0) + 1;
        }
    }
    return $c;
}
/** @return array<int,array{date:string,time:string,label:string,full:bool}> */
function sa_pk_slots(int $lead = 0, int $days = 6): array
{
    $from = sa_pk_ready_from($lead);
    $out = [];
    $d = $from->setTime(0, 0);
    for ($i = 0, $open = 0; $i < 14 && $open < $days; $i++, $d = $d->modify('+1 day')) {
        $h = sa_pk_hours($d);
        if (!$h) {
            continue;
        }
        $taken = sa_pk_taken($d->format('Y-m-d'));
        $any = false;
        for ($x = $h[0]; $x < $h[1]; $x++) {
            $start = $d->setTime($x, 0);
            if ($start < $from) {
                continue;
            }
            $t = sprintf('%02d:00', $x);
            $out[] = ['date' => $d->format('Y-m-d'), 'time' => $t, 'label' => $d->format('D j M') . ', ' . $t . '–' . sprintf('%02d:00', $x + 1), 'full' => ($taken[$t] ?? 0) >= sa_pk_capacity()];
            $any = true;
        }
        if ($any) {
            $open++;
        }
    }
    return $out;
}
function sa_pk_first_label(int $lead = 0): string
{
    foreach (sa_pk_slots($lead, 2) as $s) {
        if (!$s['full']) {
            return $s['label'];
        }
    }
    return '';
}
function sa_pk_address(): string
{
    return 'Ground Floor, Midax Plaza, Kangundo Rd, Njiru, Nairobi';
}
function sa_pk_map(): string
{
    return function_exists('sa_svc_map_url') ? sa_svc_map_url() : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode('Midax Plaza, Kangundo Rd, Njiru, Nairobi');
}
function sa_pk_slot_text(WC_Order $o): string
{
    $d = (string) $o->get_meta('_sa_pickup_date');
    $t = (string) $o->get_meta('_sa_pickup_time');
    if ($d === '' || $t === '') {
        return '';
    }
    $dt = new DateTimeImmutable($d . ' ' . $t, wp_timezone());
    return $dt->format('D j M') . ', ' . $t . '–' . $dt->modify('+1 hour')->format('H:i');
}

/* =========================================================
 * Cart packages: fitted lines are taken out of the shipping package (no Fargo weight/fee).
 * One package only: WooCommerce drops Local pickup when a cart has several packages.
 * ======================================================= */
function sa_ff_is_fitted(array $item): bool
{
    return !empty($item['sa_fit']);
}
add_filter('woocommerce_cart_shipping_packages', static function (array $packages): array {
    $out = [];
    foreach ($packages as $p) {
        $ship = array_filter($p['contents'], static fn($i) => !sa_ff_is_fitted($i));
        if (count($ship) === count($p['contents'])) {
            $out[] = $p;
        } elseif ($ship) {
            $out[] = array_merge($p, ['contents' => $ship, 'contents_cost' => array_sum(array_map(static fn($i) => (float) ($i['line_total'] ?? 0), $ship)), 'sa_has_fitted' => 1]);
        }
    }
    return array_values($out);
}, 50);

/* Review row listing the fitted items. */
function sa_ff_fitted_row(): void
{
    if (!function_exists('WC') || !WC()->cart) {
        return;
    }
    $n = [];
    foreach (WC()->cart->get_cart() as $i) {
        if (sa_ff_is_fitted($i)) {
            $n[] = $i['data']->get_name() . ' ×' . (int) $i['quantity'];
        }
    }
    if ($n) {
        echo '<tr class="sa-ff-line"><td colspan="2"><div class="sa-ff-line__in"><span class="sa-ff-line__k">Fitted at our garage</span><span class="sa-ff-line__v">No shipping</span></div><small>' . esc_html(implode(', ', $n)) . '. Kept at our garage and fitted there.</small></td></tr>';
    }
}
add_action('woocommerce_review_order_after_shipping', 'sa_ff_fitted_row', 5);
add_action('woocommerce_cart_totals_after_shipping', 'sa_ff_fitted_row', 5);
add_action('woocommerce_review_order_before_order_total', static function (): void {
    if (function_exists('WC') && WC()->cart && !WC()->cart->needs_shipping()) {
        sa_ff_fitted_row(); // all fitted: no shipping rows are printed
    }
}, 1);

add_filter('woocommerce_package_rates', static function ($rates, $package) {
    $cc = strtoupper((string) ($package['destination']['country'] ?? ''));
    if ($cc !== 'KE') {
        return $rates;
    }
    if (sa_ff_contents_unknown_special_order((array) ($package['contents'] ?? []))) {
        foreach ($rates as $rate) {
            if (is_object($rate) && method_exists($rate, 'set_label')) {
                $label = preg_replace('/\s*·\s*Estimated.*$/u', '', $rate->get_label());
                $rate->set_label($label . ' · ' . sa_ff_unknown_order_label((array) ($package['contents'] ?? [])) . ': dates not confirmed');
            }
        }
        return $rates;
    }
    $lead = sa_ff_contents_lead((array) ($package['contents'] ?? []));
    foreach ($rates as $rate) {
        if (!is_object($rate) || !method_exists($rate, 'set_label')) {
            continue;
        }
        $mid = $rate->get_method_id();
        if ($mid === 'sa_super_metro' && !str_contains($rate->get_label(), 'Same day')) {
            $rate->set_label($rate->get_label() . ' · Same day when dropped before noon');
        } elseif ($mid === 'sa_fargo' && !str_contains($rate->get_label(), 'Estimated')) {
            $rate->set_label($rate->get_label() . ' · ' . sa_ff_fargo_eta((string) ($package['destination']['state'] ?? ''), (string) ($package['destination']['city'] ?? ''), $lead));
        } elseif ($mid === 'local_pickup' && !str_contains($rate->get_label(), 'Estimated')) {
            $rate->set_label($rate->get_label() . ' · Pickup readiness will be confirmed after your order is checked');
        }
    }
    return $rates;
}, 70, 2);

/* All items fitted → no shipping needed. */
add_filter('woocommerce_cart_needs_shipping', static function ($needs) {
    if (!$needs || !function_exists('WC') || !WC()->cart) {
        return $needs;
    }
    foreach (WC()->cart->get_cart() as $i) {
        if (!sa_ff_is_fitted($i) && $i['data'] instanceof WC_Product && $i['data']->needs_shipping()) {
            return true;
        }
    }
    return false;
}, 20);

/* =========================================================
 * Checkout: pickup slot picker (inside the order review, re-rendered on update)
 * ======================================================= */
function sa_pk_chosen(): bool
{
    if (!function_exists('WC') || !WC()->session || !WC()->cart || !WC()->cart->needs_shipping()) {
        return false;
    }
    foreach ((array) WC()->session->get('chosen_shipping_methods') as $m) {
        if (str_starts_with((string) $m, 'local_pickup')) {
            return true;
        }
    }
    return false;
}
function sa_pk_cart_lead(): int
{
    $c = array_filter(WC()->cart->get_cart(), static fn($i) => !sa_ff_is_fitted($i));
    return sa_ff_contents_lead($c);
}
add_action('woocommerce_checkout_update_order_review', static function ($post): void {
    parse_str((string) $post, $a);
    if (WC()->session && isset($a['sa_pickup_slot'])) {
        WC()->session->set('sa_pickup_slot', sanitize_text_field((string) $a['sa_pickup_slot']));
    }
});
add_action('woocommerce_review_order_after_shipping', static function (): void {
    if (!sa_pk_chosen()) {
        return;
    }
    if (sa_ff_cart_unknown_special_order()) {
        echo '<tr class="sa-pk-row"><td colspan="2">' . esc_html(sa_ff_unknown_order_label(WC()->cart->get_cart())) . '. Delivery and collection dates are not confirmed.</td></tr>';
        return;
    }
    $cur = WC()->session ? (string) WC()->session->get('sa_pickup_slot') : '';
    $slots = sa_pk_slots(sa_pk_cart_lead());
    echo '<tr class="sa-pk-row"><td colspan="2"><div class="sa-pk"><strong>Requested collection time</strong>'
        . '<span class="sa-pk__addr">' . esc_html(sa_pk_address()) . ' · <a href="' . esc_url(sa_pk_map()) . '" target="_blank" rel="noopener">Map</a></span>'
        . '<label>Request a 1-hour collection window <select name="sa_pickup_slot" class="sa-pk__sel" onchange="jQuery(document.body).trigger(\'update_checkout\')"><option value="">Choose a requested time</option>';
    $day = '';
    foreach ($slots as $s) {
        if ($s['date'] !== $day) {
            echo ($day !== '' ? '</optgroup>' : '') . '<optgroup label="' . esc_attr(wp_date('l j M', strtotime($s['date']))) . '">';
            $day = $s['date'];
        }
        $v = $s['date'] . '|' . $s['time'];
        echo '<option value="' . esc_attr($v) . '"' . selected($cur, $v, false) . disabled($s['full'], true, false) . '>' . esc_html($s['label'] . ($s['full'] ? ' (full)' : '')) . '</option>';
    }
    echo ($day !== '' ? '</optgroup>' : '') . '</select></label>';
    if ($cur !== '' && str_contains($cur, '|')) {
        [$d, $t] = explode('|', $cur);
        echo '<span class="sa-pk__ready">Requested collection: ' . esc_html(wp_date('D j M', strtotime($d)) . ', ' . $t) . '. This is not a ready-for-pickup confirmation.</span>';
    }
    echo '<small>Pickup readiness will be confirmed after your order is checked. Wait for our ready-for-pickup email before travelling.</small><small>Shop hours: Mon–Fri 08:00–17:00, Sat 08:00–13:00, closed Sundays and public holidays.</small></div></td></tr>';
});
add_action('woocommerce_after_checkout_validation', static function ($data, $errors): void {
    if (!sa_pk_chosen()) {
        return;
    }
    if (sa_ff_cart_unknown_special_order()) {
        return;
    }
    $v = sanitize_text_field(wp_unslash((string) ($_POST['sa_pickup_slot'] ?? '')));
    $ok = false;
    foreach (sa_pk_slots(sa_pk_cart_lead()) as $s) {
        if ($s['date'] . '|' . $s['time'] === $v) {
            $ok = !$s['full'];
            if ($s['full']) {
                $errors->add('sa_pk', 'That pickup window just filled up. Please choose another time.');
            }
        }
    }
    if (!$ok && !$errors->get_error_message('sa_pk')) {
        $errors->add('sa_pk', 'Please choose a pickup time for Store pickup.');
    }
}, 10, 2);
add_action('woocommerce_checkout_create_order', static function ($order): void {
    if (sa_pk_chosen() && !sa_ff_cart_unknown_special_order()) {
        $v = sanitize_text_field(wp_unslash((string) ($_POST['sa_pickup_slot'] ?? '')));
        if (str_contains($v, '|')) {
            [$d, $t] = explode('|', $v, 2);
            $order->update_meta_data('_sa_pickup_date', $d);
            $order->update_meta_data('_sa_pickup_time', $t);
        }
    }
    // Delivery estimate snapshot for emails / thank-you.
    foreach ($order->get_shipping_methods() as $sm) {
        if (preg_match('/Estimated (arrival|ready from) [^·]+$/', (string) $sm->get_name(), $m)) {
            $order->update_meta_data('_sa_eta', trim($m[0]));
        }
    }
}, 20);
add_action('woocommerce_checkout_create_order_shipping_item', static function ($item, $pkg_key, $package): void {
    if (!empty($package['sa_has_fitted'])) {
        $item->add_meta_data('Note', 'Fitted items are not in this shipment (fitted at our garage)', true);
    }
}, 10, 3);

/* =========================================================
 * Show on thank-you / My Account / emails / admin
 * ======================================================= */
function sa_ff_order_block(WC_Order $o, bool $email = false): string
{
    $rows = [];
    $pk = sa_pk_slot_text($o);
    if ($pk !== '') {
        $rows[] = '<strong>Store pickup:</strong> ' . esc_html($pk) . ' at ' . esc_html(sa_pk_address()) . ' (<a href="' . esc_url(sa_pk_map()) . '">map</a>). ' . ($o->has_status('ready-pickup') ? 'Your order is ready: show your pickup code at the store.' : 'We email you when it is ready.');
    }
    $eta = (string) $o->get_meta('_sa_eta');
    if ($eta !== '' && $pk === '') {
        $rows[] = '<strong>Delivery:</strong> ' . esc_html($eta) . ' (estimate, not a guaranteed date).';
    }
    $fit = [];
    foreach ($o->get_items() as $it) {
        if ($it->get_meta('_sa_fit')) {
            $fit[] = $it->get_name();
        }
    }
    if ($fit) {
        $rows[] = '<strong>Fitted at our garage (not shipped):</strong> ' . esc_html(implode(', ', $fit)) . '.';
    }
    if (!$rows) {
        return '';
    }
    return $email ? '<div style="margin:18px 0 8px;padding:14px 16px;background:#f6f6f4;border-radius:8px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#222222">' . implode('<div style="height:8px;line-height:8px;font-size:8px">&nbsp;</div>', $rows) . '</div>'
        : '<div class="sa-ff-block">' . implode('<br>', $rows) . '</div>';
}
add_action('woocommerce_order_details_after_order_table', static function ($o): void {
    if ($o instanceof WC_Order) {
        echo sa_ff_order_block($o); // phpcs:ignore
    }
}, 5);
add_action('woocommerce_email_after_order_table', static function ($o, $admin = false): void {
    if ($o instanceof WC_Order) {
        echo sa_ff_order_block($o, true); // phpcs:ignore
    }
}, 4, 2);
add_action('woocommerce_admin_order_data_after_shipping_address', static function ($o): void {
    $b = $o instanceof WC_Order ? sa_ff_order_block($o) : '';
    if ($b !== '') {
        echo '<div style="clear:both;padding-top:8px">' . $b . '</div>'; // phpcs:ignore
    }
});
/* Ready-for-pickup email: add the slot. */
add_filter('sa_ol_ready_pickup_extra', static function (string $h, WC_Order $o): string {
    $s = sa_pk_slot_text($o);
    return $s !== '' ? $h . '<p>Your pickup window: <strong>' . esc_html($s) . '</strong>.</p>' : $h;
}, 10, 2);

/* Reminder ~2 hours before the pickup window. */
add_action('init', static function (): void {
    if (!wp_next_scheduled('sa_pk_reminders')) {
        wp_schedule_event(time() + 300, 'hourly', 'sa_pk_reminders');
    }
});
add_action('sa_pk_reminders', static function (): void {
    $today = sa_ff_now()->format('Y-m-d');
    $ids = wc_get_orders(['limit' => 100, 'return' => 'ids', 'status' => ['processing', 'ready-pickup'], 'meta_key' => '_sa_pickup_date', 'meta_value' => $today]);
    foreach ($ids as $id) {
        $o = wc_get_order($id);
        if (!$o || $o->get_meta('_sa_pickup_reminded')) {
            continue;
        }
        $start = new DateTimeImmutable($today . ' ' . $o->get_meta('_sa_pickup_time'), wp_timezone());
        $mins = ($start->getTimestamp() - time()) / 60;
        if ($mins > 150 || $mins < 0) {
            continue;
        }
        $inner = '<p>' . sa_email_greeting($o) . '</p><p>A quick reminder from our garage: your pickup window for order #' . esc_html($o->get_order_number()) . ' is <strong>' . esc_html(sa_pk_slot_text($o)) . '</strong>.</p><p>' . esc_html(sa_pk_address()) . '</p><p>Please bring your order number and the phone number used at checkout.</p>';
        $html = function_exists('sa_customer_mail_layout') ? sa_customer_mail_layout('Pickup reminder', $inner, 'Get directions', sa_pk_map()) : $inner;
        wp_mail($o->get_billing_email(), 'Reminder: pick up order #' . $o->get_order_number() . ' today', $html, ['Content-Type: text/html; charset=UTF-8']);
        $o->update_meta_data('_sa_pickup_reminded', time());
        $o->add_order_note('Pickup reminder sent.');
        $o->save();
    }
});

/* =========================================================
 * Product page estimate (county remembered from the customer, default Nairobi)
 * ======================================================= */
/** Date range only ("Tue 8 – Wed 9 Dec") for a country, same working-day maths as the estimate; '' when unknown. */
function sa_ff_delivery_range_only(string $country, int $lead = 0): string
{
    $country = strtoupper($country);
    if (!in_array($country, ['KE', 'US'], true)) {
        return '';
    }
    $origin = sa_ff_delivery_origin($country, null);
    if (!$origin) {
        return '';
    }
    $ready = $lead > 0 ? sa_ff_delivery_add_workdays($origin, $lead) : $origin;
    return sa_ff_range_label(sa_ff_delivery_add_workdays($ready, 1), sa_ff_delivery_add_workdays($ready, $country === 'US' ? 3 : 2));
}

add_action('woocommerce_single_product_summary', static function (): void {
    global $product;
    if (!$product instanceof WC_Product || !$product->needs_shipping() || !function_exists('WC') || !WC()->customer) {
        return;
    }
    $row = static function (string $k, string $v, string $extra = ''): string {
        return '<div class="sa-ff-row"><dt>' . esc_html($k) . '</dt><dd>' . $v . $extra . '</dd></div>';
    };
    if (sa_ff_unknown_special_order($product)) {
        echo '<div class="sa-ff-pdp"><dl>' . $row('Delivery', esc_html(sa_ff_unknown_order_label([['data' => $product]]) . '. Delivery and collection dates are not confirmed.'), '') . '</dl></div>';
        return;
    }
    $c = WC()->customer;
    $country = $c->get_shipping_country() ?: $c->get_billing_country();
    if ($country === '' && class_exists('WC_Geolocation')) {
        $country = (string) (WC_Geolocation::geolocate_ip()['country'] ?? '');
    }
    $country = strtoupper((string) $country);
    $lead = sa_ff_lead_days($product);
    $change = ' <a class="sa-ff-change" href="' . esc_url(wc_get_checkout_url()) . '">Change</a>';
    $rows = '';
    // 2026-12-04: chips must match what checkout actually offers. Card only
    // (Visa, Mastercard) while Whop stays hidden - Apple Pay / Google Pay are
    // not available, so they must not be promised here. Re-add them if Whop
    // returns. KE adds M-Pesa below.
    $pay = ['visa', 'mc'];
    if ($country === 'KE') {
        $state = $c->get_shipping_state() ?: $c->get_billing_state() ?: 'KE30';
        $city = $c->get_shipping_city() ?: $c->get_billing_city() ?: 'Nairobi';
        $county = function_exists('sa_fargo_county_name') ? (sa_fargo_county_name($state) ?: 'Nairobi') : 'Nairobi';
        $range = sa_ff_delivery_range_only('KE', $lead);
        $freeLocal = function_exists('sa_local_free_delivery_area') && sa_local_free_delivery_area(['country' => 'KE', 'state' => $state, 'city' => $city]);
        $when = $range !== '' ? 'Estimated ' . $range : 'Date shown at checkout';
        if ($freeLocal) {
            $rows .= $row('Shipping', '<strong>Free</strong>');
            $rows .= $row('Delivery', esc_html($when . ' to ' . $county), $change);
        } elseif (function_exists('sa_sm_serves_county') && sa_sm_serves_county($state)) {
            $smDest = function_exists('sa_sm_destination') ? sa_sm_destination($state, $city) : null;
            $rows .= $row('Shipping', '<strong>KES 250</strong> flat');
            $rows .= $row('Delivery', esc_html('Collect at ' . ($smDest['town'] ?? $county) . ' stage'), $change);
        } else {
            $fee = '';
            if (function_exists('sa_fargo_destination') && function_exists('sa_fargo_fee_kes')) {
                $dest = sa_fargo_destination($state, $city);
                if (is_array($dest) && isset($dest['kes'], $dest['excess'])) {
                    $fee = 'KES ' . number_format(sa_fargo_fee_kes($dest, sa_fargo_item_kg($product)));
                }
            }
            $rows .= $row('Shipping', $fee !== '' ? '<strong>' . esc_html($fee) . '</strong>' : 'Calculated at checkout');
            $rows .= $row('Delivery', esc_html($when . ' to ' . $county), $change);
        }
        if (sa_pk_first_label($lead) !== '') {
            $rows .= $row('Pickup', '<strong>Free</strong> store pickup in Nairobi');
        }
        $pay[] = 'mpesa';
    } elseif ($country === 'US') {
        $range = sa_ff_delivery_range_only('US', $lead);
        $rows .= $row('Shipping', '<strong>Free</strong>');
        $rows .= $row('Delivery', esc_html($range !== '' ? 'Estimated ' . $range : 'Date shown at checkout'), $change);
    } else {
        $rows .= $row('Shipping', 'Calculated at checkout');
        $rows .= $row('Delivery', 'Estimate shown at checkout', $change);
    }
    $rows .= $row('Returns', '15 days');
    $marks = [
        'visa'   => ['Visa', '<svg viewBox="0 0 48 30" role="img" aria-label="Visa"><rect width="48" height="30" rx="4" fill="#fff"/><text x="24" y="21" text-anchor="middle" font-family="Arial,sans-serif" font-size="15" font-weight="900" font-style="italic" fill="#1A1F71">VISA</text></svg>'],
        'mc'     => ['Mastercard', '<svg viewBox="0 0 48 30" role="img" aria-label="Mastercard"><rect width="48" height="30" rx="4" fill="#fff"/><circle cx="19" cy="15" r="9" fill="#EB001B"/><circle cx="29" cy="15" r="9" fill="#F79E1B"/><path d="M24 7.8a9 9 0 0 1 0 14.4 9 9 0 0 1 0-14.4z" fill="#FF5F00"/></svg>'],
        'apple'  => ['Apple Pay', '<svg viewBox="0 0 48 30" role="img" aria-label="Apple Pay"><rect width="48" height="30" rx="4" fill="#000"/><text x="24" y="19" text-anchor="middle" font-family="Arial,sans-serif" font-size="9" font-weight="700" fill="#fff" textLength="38" lengthAdjust="spacingAndGlyphs">Apple Pay</text></svg>'],
        'google' => ['Google Pay', '<svg viewBox="0 0 48 30" role="img" aria-label="Google Pay"><rect width="48" height="30" rx="4" fill="#fff"/><text x="9" y="20" font-family="Arial,sans-serif" font-size="13" font-weight="700"><tspan fill="#4285F4">G</tspan></text><text x="20" y="20" font-family="Arial,sans-serif" font-size="11" font-weight="700" fill="#5F6368">Pay</text></svg>'],
        'mpesa'  => ['M-Pesa', '<svg viewBox="0 0 48 30" role="img" aria-label="M-Pesa"><rect width="48" height="30" rx="4" fill="#4CAF50"/><text x="24" y="20" text-anchor="middle" font-family="Arial,sans-serif" font-size="11" font-weight="800" fill="#fff">M-PESA</text></svg>'],
    ];
    $chips = '';
    foreach ($pay as $m) {
        $chips .= '<span class="sa-ff-chip" title="' . esc_attr($marks[$m][0]) . '">' . $marks[$m][1] . '</span>';
    }
    $rows .= $row('Payments', '<span class="sa-ff-chips">' . $chips . '</span>');
    echo '<div class="sa-ff-pdp"><dl>' . $rows . '</dl></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}, 34);
