<?php
// Contract: Kenyan checkout postcode is optional so an empty postcode cannot stop
// Woo's maybe_update_checkout from recalculating delivery after a county choice
// (2026-12-05: Nairobi shoppers kept courier-only rates and never saw free delivery).
define('ABSPATH', __DIR__);
$filters = [];
function add_action(...$x) {}
function add_filter(...$x) { global $filters; $filters[$x[0]][] = $x[1]; }
function wp_doing_ajax() { return false; }
require __DIR__ . '/../wp-content/plugins/supreme-autoparts-core/includes/shipping.php';
function check($v, $why) { if (!$v) throw new RuntimeException($why); echo "PASS $why\n"; }
check(!empty($filters['woocommerce_get_country_locale']), 'locale filter registered');
$cb = $filters['woocommerce_get_country_locale'][0];
$locale = ['KE' => ['postcode' => ['required' => true]], 'US' => ['postcode' => ['required' => true]], 'default' => ['postcode' => ['required' => true]]];
$out = $cb($locale);
check($out['KE']['postcode']['required'] === false, 'KE postcode optional');
check($out['US']['postcode']['required'] === true, 'US postcode still required');
check($out['default']['postcode']['required'] === true, 'default postcode still required');
$out2 = $cb([]);
check($out2['KE']['postcode']['required'] === false, 'KE key created when locale empty');
// County-must-be-chosen default-location rule stays intact.
check(!empty($filters['woocommerce_customer_default_location_array']), 'default-location filter still registered');
$dl = $filters['woocommerce_customer_default_location_array'][0];
check($dl(['country' => 'KE', 'state' => 'KE30', 'city' => 'Nairobi'])['state'] === '', 'KE default state blanked');
check($dl(['country' => 'US', 'state' => 'CA'])['state'] === 'CA', 'US default state untouched');
echo "ALL PASS\n";
