<?php
/**
 * Live search suggestions (eBay pattern): matching product titles drop down while typing.
 * Cached per query (24h), 8 rows max, same catalogue query the shop page uses (published, in stock first,
 * priced). No AI calls, no new styles beyond brand tokens.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Suggestion rows for a query: title, url, price, thumb, in-stock flag. Cached 24h per query. */
function sa_suggest_rows(string $q): array
{
    $q = trim(preg_replace('/\s+/', ' ', $q) ?? '');
    if ($q === '' || strlen($q) < 2 || strlen($q) > 80) {
        return [];
    }
    $key = 'sa_sug_' . md5(strtolower($q));
    $hit = get_transient($key);
    if (is_array($hit)) {
        return $hit;
    }
    $query = new WP_Query([
        'post_type' => 'product', 'post_status' => 'publish', 's' => $q,
        'posts_per_page' => 8, 'fields' => 'ids', 'no_found_rows' => true,
        'orderby' => 'relevance',
    ]);
    $rows = [];
    foreach ($query->posts as $id) {
        $id = (int) $id;
        $p = wc_get_product($id);
        if (!$p instanceof WC_Product || !$p->is_visible()) {
            continue;
        }
        $rows[] = [
            't' => wp_strip_all_tags($p->get_name()),
            'u' => get_permalink($id),
            'p' => wc_get_price_to_display($p) > 0 ? wc_price(wc_get_price_to_display($p)) : '',
            's' => $p->is_in_stock() ? 1 : 0,
        ];
    }
    usort($rows, static fn ($a, $b) => $b['s'] <=> $a['s']); // in stock first
    set_transient($key, $rows, DAY_IN_SECONDS);
    return $rows;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/suggest', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $req) {
            $rows = sa_suggest_rows((string) $req->get_param('q'));
            return new WP_REST_Response(['q' => array_map(static fn ($r) => ['t' => $r['t'], 'u' => $r['u'], 'p' => $r['p']], $rows)], 200);
        },
    ]);
});

add_action('wp_footer', static function (): void {
    if (is_admin() || (function_exists('sa_ai_is_bot') && sa_ai_is_bot())) {
        return;
    }
    ?>
<style>
.sa-sug{position:absolute;left:0;right:0;top:100%;z-index:95;background:var(--sa-b-surface-1);border:1px solid var(--sa-b-line);border-top:0;margin:0;padding:0;list-style:none;box-shadow:var(--sa-b-shadow)}
.sa-sug li{margin:0;padding:0}
.sa-sug a{display:flex;justify-content:space-between;gap:var(--sa-b-s3);align-items:baseline;padding:var(--sa-b-s2) var(--sa-b-s3);color:var(--sa-b-surface-3);text-decoration:none;font-size:var(--sa-b-t-4);line-height:1.3}
.sa-sug a:hover,.sa-sug a[aria-selected="true"]{background:var(--sa-b-surface-2)}
.sa-sug .sa-sug__p{white-space:nowrap;color:var(--sa-b-surface-3);font-size:var(--sa-b-t-5)}
.sa-sug [hidden]{display:none}
</style>
<script>
(function(){
var api=<?php echo wp_json_encode(rest_url('sa/v1/suggest')); ?>;
function attach(inp){
  if(inp.__saSug)return; inp.__saSug=1;
  var form=inp.closest('form'); if(!form)return;
  var wrap=inp.parentNode; if(getComputedStyle(wrap).position==='static')wrap.style.position='relative';
  var box=document.createElement('ul'); box.className='sa-sug'; box.hidden=true; box.setAttribute('role','listbox'); wrap.appendChild(box);
  var rows=[],t=null,cur=-1;
  function close(){box.hidden=true;rows=[];cur=-1;inp.setAttribute('aria-expanded','false')}
  function open(){box.hidden=false;inp.setAttribute('aria-expanded','true')}
  function render(){
    box.innerHTML='';
    rows.forEach(function(r,i){
      var li=document.createElement('li'),a=document.createElement('a');
      a.href=r.u;a.id='sa-sug-'+i;a.setAttribute('role','option');
      a.innerHTML='<span></span>'+(r.p?'<span class="sa-sug__p"></span>':'');
      a.firstChild.textContent=r.t; if(r.p)a.lastChild.textContent=r.p.replace(/<[^>]*>/g,'');
      li.appendChild(a);box.appendChild(li);
    });
    if(rows.length)open();else close();
  }
  inp.setAttribute('autocomplete','off');inp.setAttribute('aria-expanded','false');
  inp.addEventListener('input',function(){
    var q=inp.value.trim(); clearTimeout(t);
    if(q.length<2){close();return}
    t=setTimeout(function(){
      fetch(api+'?q='+encodeURIComponent(q),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
        if(inp.value.trim()!==q)return; rows=(j&&j.q)||[]; render();
      }).catch(function(){close()});
    },250);
  });
  inp.addEventListener('keydown',function(e){
    if(box.hidden)return;
    if(e.key==='Escape'){close();return}
    if(e.key!=='ArrowDown'&&e.key!=='ArrowUp'&&e.key!=='Enter')return;
    if(e.key==='Enter'){ if(cur>=0){e.preventDefault();location.href=rows[cur].u} return; }
    e.preventDefault(); cur=(cur+(e.key==='ArrowDown'?1:-1)+rows.length)%rows.length;
    box.querySelectorAll('a').forEach(function(a,i){a.setAttribute('aria-selected',i===cur?'true':'false'); if(i===cur)inp.setAttribute('aria-activedescendant',a.id)});
  });
  document.addEventListener('click',function(e){if(!wrap.contains(e.target))close()});
}
document.querySelectorAll('form.sa-search input[name="s"]').forEach(attach);
/* Warm pages before the click: prefetch internal product/category links on hover or touch (eBay pattern). */
try{
  if(!navigator.connection||!(navigator.connection.saveData||(navigator.connection.effectiveType||'')==='slow-2g'||(navigator.connection.effectiveType||'')==='2g')){
    var done={};
    window.addEventListener('pointerover',function(e){
      var a=e.target.closest&&e.target.closest('a[href]'); if(!a)return;
      var h=a.href; if(done[h]||h.indexOf(location.origin)!==0||/[?&](add-to-cart|add_to_cart)=/.test(h))return;
      if(!/\/product\//.test(h)&&!/\/product-category\//.test(h))return;
      done[h]=1; var l=document.createElement('link'); l.rel='prefetch'; l.href=h; document.head.appendChild(l);
    },{passive:true});
  }
}catch(_){}
})();
</script>
    <?php
}, 90);
