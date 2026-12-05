<?php
// Lead-event tracking: site-form success payload, honeypot exclusion, enquiry channel hook, contact-click listener.
// Local fixtures only. Does not boot WordPress, call a gateway, or write a store.
define('ABSPATH', __DIR__);
$actions = [];
function add_action($hook, $cb, $prio = 10) { global $actions; $actions[$hook . ':' . $prio][] = $cb; }
function is_admin() { return false; }
function is_user_logged_in() { return false; }
function current_user_can($cap) { return false; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function wp_json_encode($v, $flags = 0) { return json_encode($v); }
require __DIR__ . '/../wp-content/mu-plugins/sa-google-analytics.php';
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }

check(isset($actions['wp_footer:29']), 'lead payload hook registered before the tracker script');
$lead = $actions['wp_footer:29'][0];
$run = static function (array $get) use ($lead): string {
    $_GET = $get;
    ob_start();
    $lead();
    return (string) ob_get_clean();
};

$out = $run(['sa_form' => 'sent', 'ref' => 'SA-000001', 't' => 'part']);
check(strpos($out, 'window.SA_GA4_LEAD=') !== false, 'real submission emits lead payload');
check(preg_match('/window\.SA_GA4_LEAD=(\{[^<]+\});/', $out, $m) === 1, 'lead payload is a JSON object');
$d = json_decode($m[1], true);
check(($d['lead_type'] ?? '') === 'site_form' && ($d['form_type'] ?? '') === 'part', 'lead payload carries form type');
check(!preg_match('/email|address|phone|customer|name/i', json_encode($d)), 'lead payload has no identity fields');

check($run(['sa_form' => 'sent']) === '', 'honeypot success (no ref) emits nothing');
check($run(['sa_form' => 'sent', 'ref' => 'SA-1', 't' => 'bogus']) === '', 'unknown form type emits nothing');
check($run(['sa_form' => 'error', 'ref' => 'SA-1', 't' => 'part']) === '', 'failed submission emits nothing');
check($run([]) === '', 'plain page emits nothing');
echo "PASS site-form lead payload: real send tracked, honeypot/error/unknown excluded, no identity fields\n";

$plugin = file_get_contents(__DIR__ . '/../wp-content/mu-plugins/sa-google-analytics.php');
check(strpos($plugin, 'window.saGa4Event') !== false, 'queued event API exposed');
check(strpos($plugin, '"contact_click"') !== false && strpos($plugin, 'wa\\.me') !== false && strpos($plugin, 'tel:') !== false, 'WhatsApp and call click listener present');
check(strpos($plugin, '[data-sa-enquire]') !== false, 'enquire form excluded from generic click listener');
check(strpos($plugin, 'SA_GA4_LEAD') !== false && strpos($plugin, '"generate_lead"') !== false, 'tracker consumes the lead payload');
echo "PASS tracker script: queue API, contact_click listener, enquire guard, lead consumption\n";

$theme = file_get_contents(__DIR__ . '/../wp-content/themes/supreme-autoparts/assets/js/theme.js');
check(substr_count($theme, "saGa4Event('generate_lead'") === 1, 'enquire channel click reports generate_lead once');
check(strpos($theme, "'part_enquiry'") !== false, 'enquiry lead type present');
$posEvt = strpos($theme, "saGa4Event('generate_lead'");
$posInvalid = strpos($theme, 'saEnquireValid(fields)');
check($posInvalid !== false && $posEvt > $posInvalid, 'lead event fires only after validation');
echo "PASS theme.js: part-enquiry channel leads fire after validation\n";

$forms = file_get_contents(__DIR__ . '/../wp-content/plugins/supreme-autoparts-core/includes/site-forms.php');
check(preg_match("/\\\$go\('sent', \\\$ref, \\\$type\);/", $forms) === 1, 'success redirect carries the form type');
check(preg_match("/if \(trim\(\(string\) \(\\\$_POST\['website'\][\s\S]{0,120}\\\$go\('sent'\);/", $forms) === 1, 'honeypot redirect still carries no ref and no type');
echo "PASS site forms: success redirect typed, honeypot untouched\n";
