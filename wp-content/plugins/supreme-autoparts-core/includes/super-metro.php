<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Super Metro parcel drop-off for Nairobi metro destinations.
 *
 * Flat KES 250 per parcel (owner instruction, Dec 2026), parcels travel on the
 * Sacco's passenger buses and are collected at the Super Metro stage in the
 * destination town. Shows only when the delivery address is on a route the
 * Sacco actually serves: Nairobi CBD, Kiambu (Thika, Juja, Kikuyu),
 * Kajiado (Kitengela, Ngong Town) and Machakos (Athi River, Syokimau, Mlolongo).
 * Sources: tuko.co.ke/511306 (routes + parcel service), mnetizen.co.ke parcel
 * routes. Public sources say price "depends on parcel size"; KES 250 flat is the
 * owner's stated fee, so the label marks it as estimated.
 */

const SA_SM_FEE_KES = 250;

/** Normalized destination towns Super Metro serves, with the WC county they sit in. */
function sa_sm_routes(): array
{
    return [
        'Nairobi' => 'Nairobi',
        'Kiambu'  => ['Thika', 'Juja', 'Kikuyu'],
        'Kajiado' => ['Kitengela', 'Ngong Town'],
        'Machakos'=> ['Athi River', 'Syokimau', 'Mlolongo'],
    ];
}

/**
 * @return array{town:string,county:string}|null town the parcel is collected at
 */
function sa_sm_destination(string $state, string $city): ?array
{
    $county = function_exists('sa_fargo_county_name') ? sa_fargo_county_name($state) : '';
    if ($county === '') {
        return null;
    }
    $routes = sa_sm_routes();
    if (isset($routes[$county]) && is_string($routes[$county])) {
        return ['town' => 'Nairobi CBD', 'county' => 'Nairobi'];
    }
    if ($county === 'Nairobi') {
        return ['town' => 'Nairobi CBD', 'county' => 'Nairobi'];
    }
    $towns = $routes[$county] ?? null;
    if (!is_array($towns)) {
        return null;
    }
    $cityn = function_exists('sa_fargo_norm') ? sa_fargo_norm($city) : strtolower(trim($city));
    $town = '';
    if ($cityn !== '') {
        foreach ($towns as $t) {
            $tn = function_exists('sa_fargo_norm') ? sa_fargo_norm($t) : strtolower($t);
            if ($tn === $cityn) {
                $town = $t;
                break;
            }
        }
        // Suburbs inside a served town (Roysambu is Nairobi county; Kinoo/Uthiru
        // are Kiambu county but not served) never match, so the offer stays honest.
        if ($town === '' && in_array($county, ['Kiambu'], true)) {
            foreach (['ruiru' => 'Thika', 'kahawa west' => 'Thika', 'ndumberi' => 'Thika'] as $near => $t) {
                if ($cityn === $near) {
                    $town = $t;
                    break;
                }
            }
        }
    }
    if ($town === '') {
        $town = $towns[0]; // county default: nearest stage on the route
    }
    return ['town' => $town, 'county' => $county];
}

/** Super Metro serves this county at all (for product-page estimates). */
function sa_sm_serves_county(string $state): bool
{
    $county = function_exists('sa_fargo_county_name') ? sa_fargo_county_name($state) : '';
    return $county !== '' && array_key_exists($county, sa_sm_routes());
}

function sa_sm_fee_store(): ?float
{
    return function_exists('sa_fargo_kes_to_store') ? sa_fargo_kes_to_store(SA_SM_FEE_KES) : null;
}

add_action('woocommerce_shipping_init', static function (): void {
    if (class_exists('SA_SuperMetro_Shipping_Method')) {
        return;
    }

    class SA_SuperMetro_Shipping_Method extends WC_Shipping_Method
    {
        public function __construct($instance_id = 0)
        {
            $this->id                 = 'sa_super_metro';
            $this->instance_id        = absint($instance_id);
            $this->method_title       = 'Super Metro';
            $this->method_description = 'Flat KES 250 parcel drop-off on Super Metro bus routes; collected at their stage.';
            $this->supports           = ['shipping-zones', 'instance-settings'];
            $this->instance_form_fields = [
                'title' => ['title' => 'Title', 'type' => 'text', 'default' => 'Super Metro'],
            ];
            $this->init_settings();
            $this->title   = (string) $this->get_option('title', 'Super Metro');
            $this->enabled = 'yes';
        }

        public function calculate_shipping($package = []): void
        {
            $dest = $package['destination'] ?? [];
            if (strtoupper((string) ($dest['country'] ?? '')) !== 'KE') {
                return;
            }
            $state = (string) ($dest['state'] ?? '');
            if ($state === '') {
                return; // wait for the county choice, same as Fargo's placeholder
            }
            $d = sa_sm_destination($state, (string) ($dest['city'] ?? ''));
            $cost = $d ? sa_sm_fee_store() : null;
            if (!$d || $cost === null) {
                return; // off the routes: hide it, no invented coverage
            }
            $this->add_rate([
                'id'        => $this->get_rate_id(),
                'label'     => sprintf('%s, flat KES %d, collect at their %s stage', $this->title, SA_SM_FEE_KES, $d['town']),
                'cost'      => $cost,
                'taxes'     => false,
                'meta_data' => ['Super Metro stage' => $d['town'], 'County' => $d['county'], 'Fee (KES)' => SA_SM_FEE_KES],
            ]);
        }
    }
});

add_filter('woocommerce_shipping_methods', static function (array $methods): array {
    $methods['sa_super_metro'] = 'SA_SuperMetro_Shipping_Method';
    return $methods;
});
