<?php
/**
 * Shop and search list extras (eBay pattern): an "In stock" toggle chip above results and a
 * "Recently viewed" strip built in the browser from the shopper's own view history (sa_pz cookie,
 * already set by the site, absent when Do Not Track is on). Nothing is stored or sent beyond product ids.
 * Strip is finite: up to 4 in-stock, priced, visible products with a real photo; hidden when fewer than 2.
 */
if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/viewed', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $req->get_param('ids')))))), 0, 12);
            $out = [];
            foreach ($ids as $id) {
                $p = wc_get_product($id);
                if (!$p instanceof WC_Product || !$p->is_visible() || !$p->is_in_stock() || (float) $p->get_price() < 1 || !$p->get_image_id()) {
                    continue;
                }
                $img = wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail');
                if (!$img) {
                    continue;
                }
                $out[] = ['t' => wp_strip_all_tags($p->get_name()), 'u' => get_permalink($id), 'i' => $img, 'p' => html_entity_decode(wp_strip_all_tags(wc_price(wc_get_price_to_display($p))), ENT_QUOTES, 'UTF-8')];
                if (count($out) >= 4) {
                    break;
                }
            }
            return new WP_REST_Response(['items' => $out], 200);
        },
    ]);
});

add_action('woocommerce_before_shop_loop', static function (): void {
    if (is_admin() || !(function_exists('is_shop') && (is_shop() || is_product_taxonomy() || is_search()))) {
        return;
    }
    $on = isset($_GET['instock']) && $_GET['instock'] === '1'; // phpcs:ignore WordPress.Security.NonceVerification
    $url = $on ? remove_query_arg(['instock', 'paged']) : add_query_arg('instock', '1', remove_query_arg('paged'));
    ?>
<div class="sa-shopx">
  <?php if (!$on) : /* when on, the active-filter chip above already shows it with an x */ ?><div class="sa-shopx__chips"><a class="sa-chip" href="<?php echo esc_url($url); ?>" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>"><?php esc_html_e('In stock', 'supreme-autoparts'); ?></a></div><?php endif; ?>
  <section class="sa-rv" data-sa-rv hidden aria-label="<?php esc_attr_e('Recently viewed', 'supreme-autoparts'); ?>">
    <h2 class="sa-rv__h"><?php esc_html_e('Recently viewed', 'supreme-autoparts'); ?></h2>
    <ul class="sa-rv__list"></ul>
  </section>
</div>
<style>
.sa-shopx{margin:0 0 var(--sa-b-s4)}
.sa-chip{display:inline-block;padding:var(--sa-b-s2) var(--sa-b-s4);border:1px solid var(--sa-b-line);border-radius:999px;background:var(--sa-b-surface-1);color:var(--sa-b-surface-3);font-size:var(--sa-b-t-4);text-decoration:none;line-height:1.2}
.sa-chip.is-on{background:var(--sa-b-surface-3);color:var(--sa-b-surface-1);border-color:var(--sa-b-surface-3)}
.sa-rv{margin-top:var(--sa-b-s4)}
.sa-rv[hidden]{display:none}
.sa-rv__h{font-size:var(--sa-b-t-4);margin:0 0 var(--sa-b-s2);font-weight:600}
.sa-rv__list{display:flex;gap:var(--sa-b-s3);margin:0;padding:0;list-style:none;overflow-x:auto;scrollbar-width:none}
.sa-rv__list::-webkit-scrollbar{display:none}
.sa-rv__list li{flex:0 0 132px;margin:0}
.sa-rv__list a{display:block;color:var(--sa-b-surface-3);text-decoration:none;font-size:var(--sa-b-t-5)}
.sa-rv__list img{display:block;width:132px;height:132px;object-fit:cover;background:var(--sa-b-surface-2)}
.sa-rv__t{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;margin-top:var(--sa-b-s2);line-height:1.3}
.sa-rv__p{display:block;font-weight:600;margin-top:2px}
</style>
<script>
(function(){
var sec=document.querySelector('[data-sa-rv]'); if(!sec)return;
var m=document.cookie.match(/(?:^|; )sa_pz=([^;]*)/); if(!m)return;
var raw; try{raw=JSON.parse(decodeURIComponent(m[1]))}catch(e){return}
var ids=((raw&&raw.p)||[]).map(Number).filter(Boolean).slice(0,12); if(ids.length<2)return;
var api=<?php echo wp_json_encode(rest_url('sa/v1/viewed')); ?>;
fetch(api+'?ids='+ids.join(','),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
  var it=(j&&j.items)||[]; if(it.length<2)return;
  var ul=sec.querySelector('ul');
  it.forEach(function(x){var li=document.createElement('li'),a=document.createElement('a'),im=document.createElement('img'),t=document.createElement('span'),p=document.createElement('span');
    a.href=x.u;im.src=x.i;im.alt='';im.width=132;im.height=132;t.className='sa-rv__t';t.textContent=x.t;p.className='sa-rv__p';p.textContent=x.p;
    a.appendChild(im);a.appendChild(t);a.appendChild(p);li.appendChild(a);ul.appendChild(li)});
  sec.hidden=false;
}).catch(function(){});
})();
</script>
    <?php
}, 6);

/* Prices are never underlined in order emails either; the old price keeps its strike-through. */
add_filter('woocommerce_email_styles', static function ($css) {
    return (string) $css . ' ins,ins .amount{text-decoration:none !important;}';
}, 99);
