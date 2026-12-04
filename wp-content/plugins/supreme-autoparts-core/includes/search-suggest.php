<?php
/**
 * Live search suggestions (eBay pattern) for the header search bars and the search panel.
 * The homepage hero already has them; this extends the same cached, typo-tolerant
 * admin-ajax endpoint (action=sa_suggest) to the rest of the site. No new styles beyond brand tokens.
 */
if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_footer', static function (): void {
    if (is_admin() || (function_exists('sa_ai_is_bot') && sa_ai_is_bot())) {
        return;
    }
    ?>
<style>
.sa-sug{position:absolute;left:0;right:0;top:100%;z-index:95;background:var(--sa-b-surface-1);border:1px solid var(--sa-b-line);border-top:0;margin:0;padding:0;list-style:none;box-shadow:var(--sa-b-shadow)}
.sa-sug li{margin:0;padding:0}
.sa-sug a{display:flex;align-items:center;gap:var(--sa-b-s3);padding:var(--sa-b-s2) var(--sa-b-s3);color:var(--sa-b-surface-3);text-decoration:none;font-size:var(--sa-b-t-4);line-height:1.3}
.sa-sug a:hover,.sa-sug a.is-active{background:var(--sa-b-surface-2)}
.sa-sug img{width:36px;height:36px;object-fit:cover;flex:0 0 36px}
.sa-sug .sa-sug__noimg{display:block;width:36px;height:36px;flex:0 0 36px;background:var(--sa-b-surface-2)}
.sa-sug .sa-sug__all{font-size:var(--sa-b-t-5)}
.sa-sug[hidden]{display:none}
</style>
<script>
(function(){
var ajax=(window.saSearchPanel&&window.saSearchPanel.ajaxUrl)||(window.saHero&&window.saHero.ajaxUrl);
if(!ajax)return;
var esc=function(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML};
function attach(inp,scope){
  if(inp.__saSug)return; inp.__saSug=1;
  var form=inp.closest('form')||inp.parentNode;
  var wrap=inp.parentNode; if(getComputedStyle(wrap).position==='static')wrap.style.position='relative';
  var box=document.createElement('ul'); box.className='sa-sug'; box.hidden=true; box.setAttribute('role','listbox'); wrap.appendChild(box);
  var rows=[],t=null,ctl=null,cur=-1;
  var close=function(){box.hidden=true;rows=[];cur=-1;inp.setAttribute('aria-expanded','false')};
  var paint=function(rows,q){
    if(!rows.length){close();return}
    box.innerHTML=rows.map(function(p,i){
      var img=p.images&&p.images[0]?(p.images[0].thumbnail||''):'';
      var name=document.createElement('textarea'); name.innerHTML=p.name;
      return '<li role="option" id="sa-sug-o'+i+'"><a href="'+esc(p.permalink)+'">'+(img?'<img src="'+esc(img)+'" alt="" width="36" height="36" loading="lazy">':'<span class="sa-sug__noimg"></span>')+'<span>'+esc(name.value)+'</span></a></li>';
    }).join('')+'<li class="sa-sug__all"><a href="'+esc(form.action&&form.action.indexOf('http')===0?form.action:location.origin+'/')+'?post_type=product&s='+encodeURIComponent(q)+'">See all results for \u201c'+esc(q)+'\u201d</a></li>';
    box.hidden=false; inp.setAttribute('aria-expanded','true');
  };
  inp.setAttribute('autocomplete','off'); inp.setAttribute('role','combobox'); inp.setAttribute('aria-autocomplete','list'); inp.setAttribute('aria-expanded','false');
  inp.addEventListener('input',function(){
    var q=inp.value.trim(); clearTimeout(t);
    if(q.length<2){close();return}
    t=setTimeout(function(){
      if(ctl)ctl.abort(); ctl='AbortController' in window?new AbortController():null;
      var u=new URL(ajax,location.href); u.searchParams.set('action','sa_suggest'); u.searchParams.set('q',q);
      if(scope){var c=scope(); if(c)u.searchParams.set('sa_cat',c)}
      fetch(u.toString(),{signal:ctl?ctl.signal:undefined,credentials:'same-origin'}).then(function(r){return r.ok?r.json():{}}).then(function(j){return j&&j.success?j.data:[]}).then(function(rs){if(inp.value.trim()===q)paint(rs||[],q)}).catch(function(){});
    },220);
  });
  inp.addEventListener('keydown',function(e){
    var items=box.querySelectorAll('li a'); if(box.hidden||!items.length)return;
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();cur=(cur+(e.key==='ArrowDown'?1:-1)+items.length)%items.length;items.forEach(function(a,i){a.classList.toggle('is-active',i===cur)});inp.setAttribute('aria-activedescendant','sa-sug-o'+cur)}
    else if(e.key==='Enter'&&cur>-1){e.preventDefault();location.href=items[cur].href}
    else if(e.key==='Escape'){close()}
  });
  document.addEventListener('click',function(e){if(!wrap.contains(e.target))close()});
}
document.querySelectorAll('form.sa-search input[name="s"]').forEach(function(i){attach(i,null)});
/* Panel input: scoped by its category filter. */
var pi=document.querySelector('.sa-sp__q');
if(pi)attach(pi,function(){var c=document.querySelector('.sa-sp [data-k=cat]');return c?c.value:''});
/* Warm pages before the click: prefetch product and category links on hover or touch (eBay pattern). */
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
