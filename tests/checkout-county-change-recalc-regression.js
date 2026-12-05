// Contract: changing the county (billing_state / shipping_state select) at checkout must
// retrigger Woo's update_checkout so delivery rates recalculate. 2026-12-05: a required-but-
// empty Kenyan postcode made core's maybe_update_checkout bail on every address change, and no
// theme path retriggered, so a county choice never refreshed rates (Nairobi free delivery and
// Super Metro never appeared for real customers).
const fs = require('fs'), assert = require('assert');
const s = fs.readFileSync(__dirname + '/../wp-content/themes/supreme-autoparts/assets/js/theme.js', 'utf8');
const line = s.split('\n').find(l => l.includes("addEventListener('change'") && l.includes('ship_to_different'));
assert(line, 'one-page checkout change listener present');
assert(/billing\|shipping\)_state\$/.test(line) || /_state\$/.test(line), 'county select change detected');
assert(line.includes("trigger('update_checkout')"), 'county change triggers update_checkout');
assert(line.includes('unchangedField'), 'unchanged-value guard retained');
assert(line.includes('reopen()'), 'address gate reopen retained');
console.log('PASS county change retrigger contract');
