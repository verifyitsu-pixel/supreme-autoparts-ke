<?php
/** Execute exact source functions in isolation. No geo HTTP, cookies or address writes. */
function load_function($src,$name){$start=strpos($src,'function '.$name.'(');$open=strpos($src,'{',$start);$depth=1;$i=$open+1;for(;$depth;$i++){if($src[$i]==='{')$depth++;elseif($src[$i]==='}')$depth--;}eval(substr($src,$start,$i-$start));}
$source=file_get_contents(__DIR__.'/../wp-content/plugins/sa-geo-currency/sa-geo-currency.php');$detected='KE';function sa_geo_country(){global $detected;return $detected;}load_function($source,'sa_storefront_country');load_function($source,'sa_geo_business');load_function($source,'sa_geo_map_url');
function check($ok,$s){if(!$ok)throw new Exception($s);echo "PASS $s\n";}

// Automatic storefront (owner 2026-12-04): detection decides; there is no manual Kenya/US switch.
foreach(['US'=>'US','KE'=>'KE','GB'=>'KE','NG'=>'KE',''=>'KE'] as $ip=>$expected){$_GET=$_COOKIE=[];$detected=$ip;check(sa_storefront_country()===$expected,'detected '.$ip.' -> '.$expected);}
foreach(['US','KE'] as $ip){$detected=$ip;foreach(['ke','us'] as $choice){$_GET=['sa_view'=>$choice];$_COOKIE=['sa_storefront_view'=>$choice];check(sa_storefront_country()===($ip==='US'?'US':'KE'),'legacy sa_view ignored for detected '.$ip.' with stale '.$choice);}}
check(!str_contains($source,'function sa_storefront_switch('),'storefront switch UI removed');
check(!str_contains($source,'sa_storefront_view'),'no manual-view cookie handling remains');
check(!str_contains($source,'function sa_geo_ke_swap('),'legacy +1 to +254 swap removed (would rewrite the new WhatsApp destination)');
check(!str_contains($source,'function sa_geo_ke_web_swap('),'web swap removed');

$service_region='KE';function sa_svc_region(){global $service_region;return $service_region;}function esc_html($s){return htmlspecialchars((string)$s);}function esc_attr($s){return htmlspecialchars((string)$s);}function esc_url($s){return htmlspecialchars((string)$s);}function sa_svc_icon($s){return '';}
if(!function_exists('sa_whatsapp_url')){function sa_whatsapp_url(string $prefill=''): string {return 'https://wa.me/19174375121';}}
load_function(file_get_contents(__DIR__.'/../wp-content/plugins/supreme-autoparts-core/includes/car-services.php'),'sa_svc_map_url');define('SA_SVC_GARAGE_ADDRESS','Midax Plaza Nairobi garage');define('SA_SVC_GARAGE_POSTAL','00100');load_function(file_get_contents(__DIR__.'/../wp-content/plugins/supreme-autoparts-core/includes/car-services.php'),'sa_svc_address_html');

foreach(['KE'=>'Midax Plaza','US'=>'Portland'] as $cc=>$text){$h=sa_svc_address_html(false,$cc);check(strpos($h,$text)!==false,'contact selected address '.$cc);}
$h=sa_svc_address_html(false,'KE');check(strpos($h,'+254 714 498 451')===false,'Kenya call line hidden (owner 2026-12-04 ca02d6c)');check(strpos($h,'Chat on WhatsApp')!==false,'Kenya contact offers WhatsApp entry point');
$h=sa_svc_address_html(false,'US');check(strpos($h,'(917')===false && strpos($h,'tel:+1917')===false && strpos($h,'+1 917')===false,'US display number hidden');
check(strpos($h,'Chat on WhatsApp')!==false,'US contact offers WhatsApp entry point');
check(strpos(sa_svc_address_html(),'Nairobi garage')!==false,'actual garage directions unchanged');

check(!str_contains(file_get_contents(__DIR__.'/../wp-content/advanced-cache.php'),'sa_storefront_view'),'origin cache no longer bypasses on a manual view that cannot happen');

// One WhatsApp destination for every region (owner 2026-12-04), never printed as digits.
check(sa_geo_business('KE')['whatsapp']==='19174375121','Kenya WhatsApp routes to the confirmed business line');
check(sa_geo_business('US')['whatsapp']==='19174375121','US WhatsApp routes to the confirmed business line');
check(sa_geo_business('GB')['whatsapp']==='19174375121','ROW WhatsApp routes to the confirmed business line');
check(sa_geo_business('US')['phone_display']==='','US phone display hidden');
check(sa_geo_business('KE')['phone_display']==='','Kenya call line display hidden (owner 2026-12-04 ca02d6c)');

foreach (['KE','US'] as $region) { $service_region=$region;
 check(str_contains(sa_svc_address_html(),'Nairobi garage'),'actual garage card not relocated by service region '.$region);
 check(str_contains(sa_svc_map_url(),rawurlencode('Midax Plaza, Kangundo Rd, Njiru, Nairobi')),'actual garage map not relocated '.$region);
 check(str_contains(sa_svc_address_html(false,'US'),'Portland'),'explicit US business contact preserved '.$region);
}
$svc=file_get_contents(__DIR__.'/../wp-content/plugins/supreme-autoparts-core/includes/car-services.php');
check(!str_contains($svc,"rawurlencode(function_exists('sa_geo_business') ? sa_geo_business()['map_q']"),'garage embed no longer follows business country');

check(!str_contains($svc,'<iframe title="Garage map"'),'unconfirmed garage pin not presented in embedded map');
check(str_contains($svc,'<div class="sa-svc-locbar"><?php echo sa_svc_address_html(); ?></div>'),'known garage address card retained without uncertain marker');

check(sa_geo_business('KE')['postal']==='00516','Kenya contact postcode matches owner-confirmed Midax postcode');
check(sa_geo_business('US')['postal']==='97230','US contact postcode unchanged');
