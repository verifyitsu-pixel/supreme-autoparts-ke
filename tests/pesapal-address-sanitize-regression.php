<?php
require __DIR__.'/../wp-content/plugins/pesapal-woocommerce/lib/address-sanitize.php';

// The Dec 3 failure: Pesapal INVALID INPUT 02 on Address Line 2.
$cases = [
    ['Westlands, Nairobi', 'Westlands Nairobi'],
    ['Plot #45, 3rd Floor', 'Plot 45 3rd Floor'],
    ['Apt 4/B (rear)', 'Apt 4 B rear'],
    ["O'Brien St.", 'O Brien St.'],
    ['P.O. Box 123:4', 'P.O. Box 123:4'],   // dots and colons are allowed
    ['user@host', 'user@host'],             // @ is allowed
    ['dash-ok under_score ok', 'dash-ok under_score ok'],
    ['  spaced   out  ', 'spaced out'],
    ['', ''],
    ['Nairobi, Kenyatta Ave; opp. mall!', 'Nairobi Kenyatta Ave opp. mall'],
];
foreach ($cases as [$in, $want]) {
    $got = sa_pesapal_sanitize_address_line($in);
    if ($got !== $want) {
        throw new Exception("FAIL sanitize('$in') = '$got', want '$want'");
    }
    if (preg_match('/[^A-Za-z0-9 \-_.:@]/', $got)) {
        throw new Exception("FAIL disallowed char remains in '$got'");
    }
}
echo "PASS Pesapal address line sanitize strips disallowed characters\n";
