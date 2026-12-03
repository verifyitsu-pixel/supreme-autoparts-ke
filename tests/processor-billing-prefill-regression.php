<?php
// Execute the actual source mapping with a synthetic order, no provider I/O.
$s=file_get_contents(__DIR__.'/../wp-content/plugins/pesapal-woocommerce/thebunchke_pesapal_woocommerce.php');
class BillingOrder{function get_billing_address_1(){return '  123 Main Street  ';}function get_billing_address_2(){return 'Apartment B, 2nd Floor';}}
$order=new BillingOrder;$request=new stdClass;
require_once __DIR__.'/../wp-content/plugins/pesapal-woocommerce/lib/address-sanitize.php';
if(strpos($s,"lib/address-sanitize.php")===false)throw new Exception('Sanitizer not loaded by gateway');
foreach(['billing_address_1','billing_address_2'] as $f){if(!preg_match('/\$request->'.$f.' = sa_pesapal_sanitize_address_line\(\$order->get_'.$f.'\(\)\);/',$s,$m))throw new Exception('Sanitized mapping absent '.$f);eval($m[0]);}
if($request->billing_address_1!=='123 Main Street'||$request->billing_address_2!=='Apartment B 2nd Floor')throw new Exception('Address damaged');
foreach([$request->billing_address_1,$request->billing_address_2] as $line){if(preg_match('/[^A-Za-z0-9 \-_.:@]/',$line))throw new Exception('Pesapal-disallowed character in '.$line);}
$h=file_get_contents(__DIR__.'/../wp-content/plugins/pesapal-woocommerce/lib/pesapalV30Helper.php');foreach(['line_1'=>'billing_address_1','line_2'=>'billing_address_2','email_address'=>'billing_email','phone_number'=>'billing_phone','country_code'=>'billing_country','first_name'=>'billing_first_name','last_name'=>'billing_last_name','city'=>'billing_city'] as $field=>$source){if(strpos($h,'$postData["billing_address"]["'.$field.'"] = $request->'.$source)===false)throw new Exception('Payload mapping '.$field);}
echo "PASS Pesapal actual address preserves street/spaces/unit and 8 documented billing payload mappings. No HTTP/order writes.\n";
