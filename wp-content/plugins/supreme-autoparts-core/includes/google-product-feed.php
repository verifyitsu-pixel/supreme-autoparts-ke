<?php
/**
 * Google Merchant Center product feed.
 *
 * RSS 2.0 + g: namespace at /feed/google.
 * Prices are the stored WooCommerce USD amounts (get_price edit / _price),
 * never the sa-geo-currency display conversion (that plugin only filters wc_price HTML).
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Register /feed/google before the core version-bump rewrite flush (init priority 30).
 */
function sa_gpf_register(): void
{
    add_feed('google', 'sa_gpf_render');
    add_feed('google-kes', 'sa_gpf_render');
}
add_action('init', 'sa_gpf_register', 20);

/** These reviewed orderable products have no grounded shipping date. Keep out of
 * Merchant feeds until date/stock evidence is separately reviewed. Never invent
 * availability_date or call an orderable unknown-lead item in_stock/out_of_stock.
 * Fixed identity hold also fails closed if a marker is missing or later edited.
 */
function sa_gpf_unknown_lead_source_hold($product): bool
{
    return $product instanceof WC_Product
        && in_array((string) $product->get_meta('_sa_shopify_id'), ['7742545920177', '7742546018481', '7742546215089', '7678281253041', '7730383290545', '9027744071857', '9027744104625', '9027744497841', '7686474236081', '7655746830513'], true);
}

/** Apply current image and unknown-lead holds to prebuilt chunks without a catalog/cache mutation. */
function sa_gpf_apply_image_holds(string $chunk): string
{
    return (string) preg_replace_callback('#<item>\s*(.*?)</item>#s', static function(array $m): string {
        // Exact Merchant SKU tags, not substring matches against unrelated descriptions.
        if (function_exists('sa_core_image_hold_skus') && preg_match('#<g:(id|mpn)>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*</g:\1>#', $m[1], $mm) && in_array(strtoupper(trim($mm[2])), sa_core_image_hold_skus(), true)) return '';
        if (preg_match('#<g:(id|mpn)>\s*(?:<!\[CDATA\[)?(?:EBCBSD7801|EBCUSR1200|EBCDP2369/2|EBCBLA7395-4L|EBCBLA7117-2L|EBCUSR7865|EBCGD7231|EBCRK1228|EBCDP42444R|EBCBSD1340|EBCBBK054R-1F|EBCBBK056YEL-1|EBCBBK056RED-1|EBCBBK056BLK-1|EBCRK2122XD|EBCUSR7801|EBCRK7801|EBCUSR578|EBCRK425|EBCRK1043|EBCGD7768|EBCBSD7013|EBCEFA1019|CUS949 477 A|CUS949 492 C|CUS949 540 A|SPC67416|WHLKTA361|WHLKTA518|WHLKTA528|WHLW56457|WHLW93441|BIL33-245492)(?:\]\]>)?\s*</g:\1>#', $m[1])) return '';
        return $m[0];
    }, $chunk);
}

/** Exact reviewed broken-local-image replacement. No catalog/media/cache writes. */
function sa_gpf_reviewed_image_url(string $sku, string $link, string $image): string
{
    if ($sku === 'BIL46-276827' && in_array($link, ['https://www.supremeautoparts.co.ke/product/bilstein-b8-5162-series-17-18-ford-f-250-f-350-front-monotube-suspension-leveling-kit-for-2in-lift/', 'https://www.supremeautoparts.co.ke/product/bilstein-b8-5162-series-17-18-ford-f-250-f-350-front-monotube-suspension-leveling-kit-for-2in-lift/?sa_market=ke'], true)) {
        return 'https://cart.bilsteinus.com/media/catalog/product/a/p/apa_46-276827_1_20261103121034.jpg';
    }
    if ($sku === 'ICOK53299'
        && in_array($link, ['https://www.supremeautoparts.co.ke/product/icon-2024-toyota-tacoma-1-25-3in-stage-9-suspension-system-billet/', 'https://www.supremeautoparts.co.ke/product/icon-2024-toyota-tacoma-1-25-3in-stage-9-suspension-system-billet/?sa_market=ke'], true)
        && $image === 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/b969490e6d89e90af3c6794a027bb7adL.jpg') {
        return 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/b969490e6d89e90af3c6794a027bb7adL.jpg?v=1789536517&width=1200';
    }
    if ($sku === 'FRPM-6007-A52XS' && in_array($link, ['https://www.supremeautoparts.co.ke/product/ford-racing-5-2l-aluminator-xs-crate-engine-no-cancel-no-returns/', 'https://www.supremeautoparts.co.ke/product/ford-racing-5-2l-aluminator-xs-crate-engine-no-cancel-no-returns/?sa_market=ke'], true) && $image === 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/1034bfafcca53dc8ad0f4e02a5b1c6eb.jpg?v=1712136187') return 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/c715873decf4b232449fdff183a12628.jpg?v=1712136187';
    if ($sku === 'DIODD8066' && in_array($link, ['https://www.supremeautoparts.co.ke/product/diode-dynamics-15-21-subaru-wrx-c2r-4th-brake-light-kit/', 'https://www.supremeautoparts.co.ke/product/diode-dynamics-15-21-subaru-wrx-c2r-4th-brake-light-kit/?sa_market=ke'], true) && $image === 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/5f3871e0b459f423a8550b2de4560b0aL.jpg?v=1759679848') return 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/0bb6a4277769a203358604e973c31e8eL.jpg?v=1759679848';
    // Fresh exact-SKU source photographs replace only individually verified 404 URLs.
    $broken_images = [
        'FLB95900' => ['https://www.supremeautoparts.co.ke/product/fuelab-dual-500lph-fuel-pump-hanger-assembly-w-o-fuel-pumps-empty/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/a33581b628cd6062247dca60d022a18c.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/a33581b628cd6062247dca60d022a18c.jpg?v=1789495391'],
        'FRPM-1447-F15B24' => ['https://www.supremeautoparts.co.ke/product/ford-racing-24-26-f-150-black-oval-kit-w-o-camera/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/272ea928d4df7fab8e1d5b3c188be12bL.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/272ea928d4df7fab8e1d5b3c188be12bL.jpg?v=1789491126'],
        'HSLF55KDA15' => ['https://www.supremeautoparts.co.ke/product/husky-liners-15-25-ford-f-150-5-ft-7in-bed-freedom-bedliner/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/101cde5e2d61aea04823e0c2cb40ab63L_41b888b5-0bf7-45e2-ab7c-daa60ae91664.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/101cde5e2d61aea04823e0c2cb40ab63L_41b888b5-0bf7-45e2-ab7c-daa60ae91664.jpg?v=1789534685'],
        'HDSTBK0029' => ['https://www.supremeautoparts.co.ke/product/hot-rods-94-04-kawasaki-kx-250-250cc-transmission-bearing-kit/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/0cee8654c953e9603d2f8e1d6504475c.jpg', 'https://www.allballsracinggroup.com/product-images/AEP%20Product%20Images/TBK0029_1.jpg?resizeid=20&resizeh=400&resizew=400'],
        'HDSTBK0026' => ['https://www.supremeautoparts.co.ke/product/hot-rods-09-13-kawasaki-kx-250-f-250cc-transmission-bearing-kit/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/0ba76adea7248cddcd4db95082996bba.jpg', 'https://www.allballsracinggroup.com/product-images/AEP%20Product%20Images/TBK0026_1_Z.jpg?resizeid=20&resizeh=400&resizew=400'],
        'GRMGRM113083RED' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-2022-subaru-wrx-charge-pipe-kit-red/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/a3547c31d08114da6f644d850a17710eL.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/a3547c31d08114da6f644d850a17710eL.jpg?v=1789523945'],
        'GRMGRM113083BLK' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-2022-subaru-wrx-charge-pipe-kit-black/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/ebc444e9ceef307da3ceba2ef0ca7a97L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/ebc444e9ceef307da3ceba2ef0ca7a97L.jpg?v=1789523945'],
        'GRMGRM020043' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-15-21-subaru-wrx-exhaust-gasket-set/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/0858ceeb02ec6bd52eeb2843dd0e8823L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/0858ceeb02ec6bd52eeb2843dd0e8823L.jpg?v=1789523939'],
        'GRMGRM025001' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-subaru-ej-turbo-exhaust-manifold-to-crosspipe-gasket-pair/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/5ae6036e0bc03ef4302371c55c3b903fL.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/5ae6036e0bc03ef4302371c55c3b903fL.jpg?v=1789523940'],
        'GRMGRM028001' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-02-14-subaru-wrx-04-20-subaru-sti-turbo-to-downpipe-gasket-144022aa180/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/0832a59a-0685-4f8a-a387-2f3fa32e64c4-800.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/b8b55b02-39c6-4303-8ddd-e4e2c1da2898-800.jpg?v=1789523942'],
        'GRMGRM060089' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-19-20-subaru-sti-dry-con-performance-panel-air-filter/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/d4fad98df2732dabaddf900d85ce3b07_c0f96a23-59c5-49a7-a449-6c267350982e.jpg', 'https://www.grimmspeed.com/cdn/shop/files/GRM060089-34front.jpg?v=1711140409&width=1600'],
        'GRMGRM060095' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-2022-subaru-brz-toyota-gr86-dry-con-performance-panel-air-filter/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/2a01de4fcbaeffcd391172f1bf309c0f.jpg', 'https://www.grimmspeed.com/cdn/shop/files/GRM060095_1.jpg?v=1705441197&width=1600'],
        'GRMGRM020001' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-subaru-ej-fa-fb-turbo-exhaust-manifold-to-head-gasket-pair-14038aa000/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/404dcd38-934c-415c-891b-933ffbf5ef4c-800.jpg', 'https://oakos.com/cdn/shop/files/grimmspeed-exhaust-manifold-gaskets-pair-2-020001-1.jpg?v=1781889313&width=3840'],
        'GRMGRM020003' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-03-10-mitsubishi-evo-8-9-10-exhaust-manifold-to-turbo-gasket-twin-scroll/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/85b23aff08ad38b9b0bd412ef2f4dd01L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/85b23aff08ad38b9b0bd412ef2f4dd01L.jpg?v=1789523938'],
        'GRMGRM024001' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-02-10-wrx-sti-lgt-7-layer-uppipe-to-turbo-gasket/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/ec6565952b8d8a140b33ed49eb8f05d3L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/ec6565952b8d8a140b33ed49eb8f05d3L.jpg?v=1789523939'],
        'GRMGRM027001' => ['https://www.supremeautoparts.co.ke/product/grimmspeed-02-10-wrx-sti-lgt-manifold-to-uppipe-2x-thick-gasket/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/1b93579a94fc047095f30b20b2cd2926L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/1b93579a94fc047095f30b20b2cd2926L.jpg?v=1789523941'],
        'AFE56210-SP01' => ['https://www.supremeautoparts.co.ke/product/afe-sway-a-way-2-5-shock-remote-reservoir-assembly-11-75in-l/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/18e06a1f-f00b-47aa-9c66-3b4a4d54e8b2-800_257af7dc-0ff9-47f1-9811-7fc1d27145e8.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/de35d56744cf175cf8cbc69ebcb30c07L.jpg?v=1789333339'],
        'ACB2449490004' => ['https://www.supremeautoparts.co.ke/product/acerbis-x-brake-vented-disc-cover-red-white/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/9825c676f32c07a6f83e91f8b57422b8.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/9825c676f32c07a6f83e91f8b57422b8.jpg?v=1789324447'],
        'ALCALABSK4454X001' => ['https://www.supremeautoparts.co.ke/product/alcon-pro-system-toyota-lc76-79-bracket-kit-front-1/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/ae49a9b019d3ae1c420b7ddbb2396621L_21a5db9c-155d-4ae0-a1da-156fe953b1c7.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/ae49a9b019d3ae1c420b7ddbb2396621L_21a5db9c-155d-4ae0-a1da-156fe953b1c7.jpg?v=1789340069'],
        'ALCALACSK3535EW900SG' => ['https://www.supremeautoparts.co.ke/product/alcon-ford-f-150-raptor-seal-rebuild-kit-rear/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/d270c0bc1f97de539794aaae2955215b_1b89ca6f-85c5-48e1-a96e-9691a3c17626.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/d270c0bc1f97de539794aaae2955215b_1b89ca6f-85c5-48e1-a96e-9691a3c17626.jpg?v=1789340077'],
        'HRS60755-60' => ['https://www.supremeautoparts.co.ke/product/h-r-14-18-volkswagen-jetta-s-se-sel-gli-mk6-perf-camber-plate-req-h-r-coil-over-w-60mm-id-springs/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/7efd82bbc5acfec9e80b5ac57684f9d3L_ef1e8e1c-0667-488e-b6af-a952009d7c67.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/7a757d3606e18c8cfdaa1948f0f079b9.jpg?v=1725114305'],
        'FOX981-30-603-3' => ['https://www.supremeautoparts.co.ke/product/fox-3-0-factory-race-14in-internal-bypass-remote-shock-dsc-adjuster/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/3375da11d4b85c772963f22b824b8497_316719ef-c186-4b13-866b-02091c7f7db5-scaled.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/3375da11d4b85c772963f22b824b8497_316719ef-c186-4b13-866b-02091c7f7db5.jpg?v=1789492343'],
        'FOX981-20-120-3' => ['https://www.supremeautoparts.co.ke/product/fox-2-0-performance-elite-10in-remote-reservoir-coilover-shock-w-dsc-adjuster-7-8in-shaft/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/850947b4b80a6be493da5177f80f5a64L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/850947b4b80a6be493da5177f80f5a64L.jpg?v=1789492342'],
        'FOX981-20-112' => ['https://www.supremeautoparts.co.ke/product/fox-performance-elite-2-0x14-emulsion-coilover-shock-7-8in-shaft/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/9fe8caa9d2f0fb2f0183e01579ca0779L_ea48cebf-d0c4-4ff3-b4b5-294377332d40.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/9fe8caa9d2f0fb2f0183e01579ca0779L_ea48cebf-d0c4-4ff3-b4b5-294377332d40.jpg?v=1789492342'],
        'FOX981-20-111' => ['https://www.supremeautoparts.co.ke/product/fox-2-0-performance-elite-12in-emulsion-coilover-shock-7-8in-shaft/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/9fe8caa9d2f0fb2f0183e01579ca0779L_a3ee5a04-423d-43e6-9936-bee58a081013.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/9fe8caa9d2f0fb2f0183e01579ca0779L_a3ee5a04-423d-43e6-9936-bee58a081013.jpg?v=1789492340'],
        'FOX981-20-108' => ['https://www.supremeautoparts.co.ke/product/fox-2-0-performance-elite-10in-remote-reservoir-coilover-shock-5-8in-shaft/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/dbf76b3fe31f58500effd591b8355c85L.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/dbf76b3fe31f58500effd591b8355c85L.jpg?v=1789492340'],
        'KNN30-2617KC' => ['https://www.supremeautoparts.co.ke/product/k-n-15-23-ford-f-150-incl-raptor-2-7l-3-5l-v6-performance-air-intake-system/', 'https://www.supremeautoparts.co.ke/wp-content/uploads/2026/09/36d2ad56f381c36cf5c0beb8d10872a8.jpg', 'https://cdn.shopify.com/s/files/1/0643/0779/0001/products/36d2ad56f381c36cf5c0beb8d10872a8.jpg?v=1707769627'],
    ];
    if (isset($broken_images[$sku])) {
        [$canonical, $broken, $photo] = $broken_images[$sku];
        if (in_array($link, [$canonical, $canonical . '?sa_market=ke'], true) && $image === $broken) return $photo;
    }
    return $image;
}

/** Apply exact reviewed image correction to already-built chunks. */
function sa_gpf_apply_reviewed_images(string $chunk): string
{
    return (string) preg_replace_callback('#<item>\s*(.*?)</item>#s', static function(array $m): string {
        $values = [];
        foreach (['id', 'link', 'image_link'] as $tag) {
            if (!preg_match('#<g:' . $tag . '>([^<]*)</g:' . $tag . '>#', $m[1], $v)) return $m[0];
            $values[$tag] = html_entity_decode($v[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }
        $image = sa_gpf_reviewed_image_url($values['id'], $values['link'], $values['image_link']);
        if ($image === $values['image_link']) return $m[0];
        return str_replace('<g:image_link>' . sa_gpf_xml($values['image_link']) . '</g:image_link>', '<g:image_link>' . sa_gpf_xml($image) . '</g:image_link>', $m[0]);
    }, $chunk);
}

/** Both regional feeds use the store/payment USD currency. Google estimates KES. */
function sa_gpf_currency(): string
{
    return 'USD';
}

function sa_gpf_is_kenya_feed(): bool
{
    return get_query_var('feed') === 'google-kes';
}

/**
 * USD amount -> display-matching KES. Returns null when no rate is available.
 */
function sa_gpf_kes(float $usd): ?float
{
    if ($usd <= 0 || !class_exists('SA_FX_Rates')) {
        return null;
    }
    $rate = SA_FX_Rates::rate_for('KES');
    if ($rate === null || $rate <= 0) {
        return null;
    }
    $converted = $usd * $rate;
    if (class_exists('SA_GEO_Display') && method_exists('SA_GEO_Display', 'snap')) {
        return SA_GEO_Display::snap($converted, $usd, 'KES');
    }
    return (float) round($converted);
}

/** Pin only Kenya feed links, including prebuilt USD chunks. */
function sa_gpf_market_links(string $chunk): string
{
    if (!sa_gpf_is_kenya_feed()) { return $chunk; }
    return (string) preg_replace_callback(
        '#<g:link>(.*?)</g:link>#s',
        static function (array $m): string {
            $url = html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            return '<g:link>' . sa_gpf_xml(add_query_arg('sa_market', 'ke', $url)) . '</g:link>';
        },
        $chunk
    );
}

function sa_gpf_format_price(float $usd): string
{
    if (sa_gpf_currency() === 'KES') {
        $kes = sa_gpf_kes($usd);
        if ($kes !== null) {
            return number_format($kes, 0, '.', '') . ' KES';
        }
    }
    return number_format($usd, 2, '.', '') . ' USD';
}

/**
 * Enrich Woo's existing Product node. Do not print a second Product schema.
 *
 * @param mixed $markup
 * @param mixed $product
 * @return mixed
 */
function sa_gpf_enrich_product_schema($markup, $product)
{
    if (!is_array($markup) || !$product instanceof WC_Product) {
        return $markup;
    }

    $brand = sa_gpf_brand_name($product);
    if ($brand !== '') {
        $markup['brand'] = [
            '@type' => 'Brand',
            'name'  => $brand,
        ];
    }

    $markup['itemCondition'] = 'https://schema.org/NewCondition';

    $sku = trim((string) $product->get_sku());
    if ($sku !== '') {
        // Exact verified source + SKU pairs only. No global prefix stripping.
        $verified_mpn = [
            '9027744497841' => ['WHLW56457', 'W56457'],
            '7686474236081' => ['WHLW93441', 'W93441'],
            '7655746830513' => ['BIL33-245492', '33-245492'],
            '7730383290545' => ['WHLKTA361', 'KTA361'],
            '9027744071857' => ['WHLKTA518', 'KTA518'],
            '9027744104625' => ['WHLKTA528', 'KTA528'],
        ];
        $identity = $verified_mpn[(string) $product->get_meta('_sa_shopify_id')] ?? null;
        $markup['mpn'] = ($identity !== null && $sku === $identity[0]) ? $identity[1] : $sku;
    }

    $reviewed_image = $sku === 'BIL46-276827' ? sa_gpf_reviewed_image_url($sku, (string) get_permalink($product->get_id()), '') : '';
    if ($reviewed_image !== '') $markup['image'] = [$reviewed_image];

    // Match exact gallery promotions only when the guarded source pair is present.
    $gallery_primary = ['FRPM-6007-A52XS' => 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/c715873decf4b232449fdff183a12628.jpg?v=1712136187','DIODD8066' => 'https://cdn.shopify.com/s/files/1/0643/0779/0001/files/0bb6a4277769a203358604e973c31e8eL.jpg?v=1759679848'];
    if (isset($gallery_primary[$sku]) && function_exists('sa_core_get_stored_shopify_image_urls')) {
        $photos = sa_core_get_stored_shopify_image_urls($product->get_id());
        if (($photos[0] ?? '') === $gallery_primary[$sku]) $markup['image'] = [$photos[0]];
    }

    $gtin = sa_gpf_gtin($product);
    if ($gtin !== '') {
        $markup['gtin'] = $gtin;
    }

    return $markup;
}
add_filter('woocommerce_structured_data_product', 'sa_gpf_enrich_product_schema', 20, 2);

/**
 * Stream the Merchant Center feed.
 */
function sa_gpf_render(bool $for_comments = false): void
{
    global $wpdb;
    if ($for_comments || !function_exists('wc_get_product')) {
        status_header(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Feed unavailable.';
        exit;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $n = (int) get_option('sa_gpf_chunks_ready', 0);
    if (empty($_GET['live']) && $n > 0) { // phpcs:ignore
        status_header(200);
        header('Content-Type: application/rss+xml; charset=UTF-8');
        header('X-Robots-Tag: noindex, follow');
        header('Cache-Control: public, max-age=1800');
        echo sa_gpf_head();
        for ($i = 0; $i < $n; $i++) {
            // get_option retains every large feed chunk in the request's object cache.
            // Read only the current chunk so a full catalog cannot exhaust PHP memory.
            $chunk = (string) $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                'sa_gpf_chunk_r_' . $i
            ));
            if (sa_gpf_currency() === 'KES') {
                $chunk = (string) preg_replace_callback(
                    '#<g:price>([0-9]+(?:\.[0-9]+)?) USD</g:price>#',
                    static function (array $m): string {
                        $kes = sa_gpf_kes((float) $m[1]);
                        if ($kes === null) {
                            return $m[0];
                        }
                        return '<g:price>' . number_format($kes, 0, '.', '') . ' KES</g:price>';
                    },
                    $chunk
                );
            }
            $chunk = sa_gpf_market_links(sa_gpf_apply_reviewed_images(sa_gpf_apply_image_holds($chunk)));
            echo $chunk;
        }
        echo "</channel>\n</rss>\n";
        exit;
    }
    @set_time_limit(300);

    status_header(200);
    header('Content-Type: application/rss+xml; charset=UTF-8');
    header('X-Robots-Tag: noindex, follow');
    nocache_headers();

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
    echo "<channel>\n";
    echo '<title>Supreme Autoparts</title>' . "\n";
    echo '<link>https://www.supremeautoparts.co.ke/</link>' . "\n";
    echo '<description>Supreme Autoparts product catalog for Google Merchant Center. Prices in USD.</description>' . "\n";

    $per_page = 100;
    $page = 1;
    $max_pages = 1;

    do {
        $query = new WP_Query([
            'post_type'              => 'product',
            'post_status'            => 'publish',
            'posts_per_page'         => $per_page,
            'paged'                  => $page,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => false,
            'update_post_term_cache' => true,
            'update_post_meta_cache' => true,
            'ignore_sticky_posts'    => true,
            'tax_query'              => [
                [
                    'taxonomy' => 'product_visibility',
                    'field'    => 'name',
                    'terms'    => ['exclude-from-catalog'],
                    'operator' => 'NOT IN',
                ],
            ],
        ]);

        if ($page === 1) {
            $max_pages = max(1, (int) $query->max_num_pages);
        }

        $ids = is_array($query->posts) ? $query->posts : [];
        foreach ($ids as $product_id) {
            sa_gpf_render_item((int) $product_id);
        }

        wp_reset_postdata();
        foreach ($ids as $product_id) {
            clean_post_cache((int) $product_id);
        }

        $page++;
    } while ($page <= $max_pages);

    echo "</channel>\n</rss>\n";
    exit;
}

function sa_gpf_render_item(int $product_id): void
{
    $product = wc_get_product($product_id);
    if (!$product instanceof WC_Product) {
        return;
    }
    if (sa_gpf_unknown_lead_source_hold($product)) {
        return;
    }
    if ($product->get_status() !== 'publish') {
        return;
    }
    $visibility = (string) $product->get_catalog_visibility();
    if (!in_array($visibility, ['visible', 'catalog'], true)) {
        return;
    }
    if (sa_gpf_is_junk($product)) {
        return;
    }

    $price = sa_gpf_price_usd($product);
    if ($price === null) {
        return;
    }

    $sku = trim((string) $product->get_sku());
    $id = $sku !== '' ? $sku : (string) $product->get_id();
    $title = sa_gpf_plain_text((string) $product->get_name());
    if ($title === '') {
        return;
    }
    if (function_exists('mb_substr')) {
        $title = mb_substr($title, 0, 150);
    } else {
        $title = substr($title, 0, 150);
    }

    $link = get_permalink($product_id);
    if (!is_string($link) || $link === '') {
        return;
    }

    $description = sa_gpf_description($product, $title);
    $image = sa_gpf_reviewed_image_url($sku, $link, sa_gpf_image_url($product));
    if ($image === '') {
        return; // Merchant Center requires image_link; never substitute a placeholder.
    }
    $availability = $product->is_in_stock() ? 'in_stock' : 'out_of_stock';
    $brand = sa_gpf_brand_name($product);
    $gtin = sa_gpf_gtin($product);
    $product_type = sa_gpf_product_type($product);

    echo "<item>\n";
    echo '<g:id>' . sa_gpf_xml($id) . "</g:id>\n";
    echo '<g:title>' . sa_gpf_xml($title) . "</g:title>\n";
    echo '<g:description>' . sa_gpf_xml($description) . "</g:description>\n";
    if (sa_gpf_is_kenya_feed()) {
        $link = add_query_arg('sa_market', 'ke', $link);
    }
    echo '<g:link>' . sa_gpf_xml($link) . "</g:link>\n";
    if ($image !== '') {
        echo '<g:image_link>' . sa_gpf_xml($image) . "</g:image_link>\n";
    }
    echo '<g:availability>' . $availability . "</g:availability>\n";
    echo '<g:price>' . sa_gpf_xml($price) . "</g:price>\n";
    echo "<g:condition>new</g:condition>\n";
    if ($brand !== '') {
        echo '<g:brand>' . sa_gpf_xml($brand) . "</g:brand>\n";
    }
    if ($sku !== '') {
        echo '<g:mpn>' . sa_gpf_xml($sku) . "</g:mpn>\n";
    }
    if ($gtin !== '') {
        echo '<g:gtin>' . sa_gpf_xml($gtin) . "</g:gtin>\n";
    } else {
        echo "<g:identifier_exists>false</g:identifier_exists>\n";
    }
    echo "<g:google_product_category>Vehicles &amp; Parts &gt; Vehicle Parts &amp; Accessories</g:google_product_category>\n";
    if ($product_type !== '') {
        echo '<g:product_type>' . sa_gpf_xml($product_type) . "</g:product_type>\n";
    }
    echo "</item>\n";
}

function sa_gpf_is_junk(WC_Product $product): bool
{
    $title = (string) $product->get_name();
    $slug = (string) $product->get_slug();
    if (function_exists('sa_core_is_junk_product_title') && sa_core_is_junk_product_title($title, $slug)) {
        return true;
    }
    $key = sanitize_title($title . ' ' . $slug . ' ' . $product->get_sku());
    return str_contains($key, 'free-shipping-service');
}

/**
 * Stored Woo price in USD. Uses the edit context so display-currency filters cannot apply.
 */
function sa_gpf_price_usd(WC_Product $product): ?string
{
    $raw = $product->get_price('edit');
    if (($raw === '' || $raw === null) && $product->is_type('variable')) {
        $prices = $product->get_variation_prices(false);
        if (!empty($prices['price']) && is_array($prices['price'])) {
            $nums = array_filter($prices['price'], static fn ($v): bool => is_numeric($v));
            if ($nums !== []) {
                $raw = min(array_map('floatval', $nums));
            }
        }
    }
    if (($raw === '' || $raw === null)) {
        $meta = get_post_meta($product->get_id(), '_price', true);
        if (is_numeric($meta)) {
            $raw = $meta;
        }
    }
    if (!is_numeric($raw)) {
        return null;
    }
    $amount = (float) $raw;
    if ($amount < 0) {
        return null;
    }
    return sa_gpf_format_price($amount);
}

function sa_gpf_description(WC_Product $product, string $title): string
{
    $raw = (string) $product->get_description();
    if (trim(wp_strip_all_tags($raw)) === '') {
        $raw = (string) $product->get_short_description();
    }
    $text = sa_gpf_plain_text(strip_shortcodes($raw));
    if (function_exists('mb_strlen')) {
        $tiny = mb_strlen($text) < 30;
    } else {
        $tiny = strlen($text) < 30;
    }
    if ($tiny) {
        $text = $title . '. Auto part sold by Supreme Autoparts.';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, 5000);
    }
    return substr($text, 0, 5000);
}

function sa_gpf_image_url(WC_Product $product): string
{
    if (function_exists('sa_core_product_image_on_hold') && sa_core_product_image_on_hold($product)) return '';
    $image_id = (int) $product->get_image_id();
    if ($image_id <= 0) {
        $gallery = $product->get_gallery_image_ids();
        if (is_array($gallery) && isset($gallery[0])) {
            $image_id = (int) $gallery[0];
        }
    }
    if ($image_id <= 0) {
        // Real scraped supplier photo (Shopify/manufacturer CDN) stored at import.
        if (function_exists('sa_core_get_stored_shopify_image_urls')) {
            $urls = sa_core_get_stored_shopify_image_urls($product->get_id());
            if ($urls !== []) {
                return (string) $urls[0];
            }
        }
        foreach (['_sa_primary_image_url', '_sa_image_url'] as $k) {
            $u = trim((string) get_post_meta($product->get_id(), $k, true));
            if ($u !== '' && preg_match('#^https?://#i', $u)) {
                return $u;
            }
        }
        return '';
    }
    $url = wp_get_attachment_image_url($image_id, 'full');
    if (!is_string($url) || $url === '') {
        return '';
    }
    if (str_starts_with($url, '//')) {
        $url = 'https:' . $url;
    } elseif (!preg_match('#^https?://#i', $url)) {
        $url = home_url($url);
    }
    return $url;
}

function sa_gpf_brand_name(WC_Product $product): string
{
    $terms = get_the_terms($product->get_id(), 'product_cat');
    if (!is_array($terms) || $terms === []) {
        return '';
    }
    $brands_id = sa_gpf_brands_term_id();
    if ($brands_id <= 0) {
        return '';
    }
    foreach ($terms as $term) {
        if (!$term instanceof WP_Term) {
            continue;
        }
        if ((int) $term->parent === $brands_id) {
            $name = sa_gpf_plain_text($term->name);
            if ($name !== '') {
                return $name;
            }
        }
    }
    return '';
}

function sa_gpf_brands_term_id(): int
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $term = get_term_by('slug', 'brands', 'product_cat');
    $id = ($term instanceof WP_Term) ? (int) $term->term_id : 0;
    return $id;
}

function sa_gpf_product_type(WC_Product $product): string
{
    $terms = get_the_terms($product->get_id(), 'product_cat');
    if (!is_array($terms)) {
        return '';
    }
    $brands_id = sa_gpf_brands_term_id();
    $names = [];
    foreach ($terms as $term) {
        if (!$term instanceof WP_Term) {
            continue;
        }
        if ($brands_id > 0 && ((int) $term->term_id === $brands_id || (int) $term->parent === $brands_id)) {
            continue;
        }
        if (sanitize_title($term->slug) === 'uncategorized') {
            continue;
        }
        $name = sa_gpf_plain_text($term->name);
        if ($name !== '') {
            $names[$name] = true;
        }
        if (count($names) >= 5) {
            break;
        }
    }
    return implode(' > ', array_keys($names));
}

function sa_gpf_gtin(WC_Product $product): string
{
    $keys = ['_global_unique_id', '_gtin', '_barcode', '_ean', '_upc', '_wpm_gtin_code', 'hwp_product_gtin'];
    foreach ($keys as $key) {
        $value = trim((string) $product->get_meta($key, true));
        if ($value === '') {
            $value = trim((string) get_post_meta($product->get_id(), $key, true));
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $len = strlen($digits);
        if (in_array($len, [8, 12, 13, 14], true)) {
            return $digits;
        }
    }
    return '';
}

function sa_gpf_plain_text(string $value): string
{
    $value = wp_strip_all_tags($value);
    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
}

function sa_gpf_xml(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}


/* ------------------------------------------------------------------ */
/* Prebuilt feed: resumable WP-Cron batches -> uploads/sa-feed/google.xml */
/* ------------------------------------------------------------------ */

const SA_GPF_BUILD_BATCH = 800;
const SA_GPF_BUILD_VERSION = '2026-10-14b';

function sa_gpf_head(): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n<channel>\n"
        . "<title>Supreme Autoparts</title>\n<link>https://www.supremeautoparts.co.ke/</link>\n"
        . "<description>Supreme Autoparts product catalog for Google Merchant Center. Prices in USD.</description>\n";
}

/* Chunks live in the DB (container disk is not shared/persistent across Railway instances). */
function sa_gpf_build_batch(): array
{
    global $wpdb;
    $st = get_option('sa_gpf_build_state', []);
    if (!is_array($st) || ($st['version'] ?? '') !== SA_GPF_BUILD_VERSION || !empty($st['restart'])) {
        $st = ['version' => SA_GPF_BUILD_VERSION, 'last_id' => 0, 'scanned' => 0, 'items' => 0, 'chunk' => 0, 'done' => false, 'started' => time()];
    }
    if (!empty($st['done'])) {
        return $st;
    }
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type='product' AND post_status='publish' AND ID>%d ORDER BY ID ASC LIMIT %d",
        (int) $st['last_id'], SA_GPF_BUILD_BATCH
    ));
    if (!$ids) {
        // Promote the building set to the ready set atomically-ish.
        $old = (int) get_option('sa_gpf_chunks_ready', 0);
        for ($i = 0; $i < (int) $st['chunk']; $i++) {
            update_option('sa_gpf_chunk_r_' . $i, (string) get_option('sa_gpf_chunk_b_' . $i, ''), false);
            delete_option('sa_gpf_chunk_b_' . $i);
        }
        for ($i = (int) $st['chunk']; $i < $old; $i++) {
            delete_option('sa_gpf_chunk_r_' . $i);
        }
        update_option('sa_gpf_chunks_ready', (int) $st['chunk'], false);
        $st['done'] = true;
        $st['finished'] = time();
        update_option('sa_gpf_build_state', $st, false);
        return $st;
    }
    ob_start();
    foreach ($ids as $id) {
        sa_gpf_render_item((int) $id);
        $st['last_id'] = (int) $id;
        $st['scanned']++;
        clean_post_cache((int) $id);
    }
    $chunk = (string) ob_get_clean();
    $st['items'] += substr_count($chunk, "<item>\n");
    update_option('sa_gpf_chunk_b_' . (int) $st['chunk'], $chunk, false);
    $st['chunk']++;
    $st['updated'] = time();
    update_option('sa_gpf_build_state', $st, false);
    return $st;
}

add_action('sa_gpf_build_tick', static function (): void {
    if (get_transient('sa_gpf_build_lock')) {
        return;
    }
    set_transient('sa_gpf_build_lock', 1, 180);
    @set_time_limit(170);
    $st = sa_gpf_build_batch();
    delete_transient('sa_gpf_build_lock');
    if (empty($st['done'])) {
        wp_schedule_single_event(time() + 5, 'sa_gpf_build_tick');
    }
});

/* Start/resume after deploys; rebuild daily (or if the file vanished on redeploy). */
add_action('init', static function (): void {
    $st = get_option('sa_gpf_build_state', []);
    $done = is_array($st) && ($st['version'] ?? '') === SA_GPF_BUILD_VERSION && !empty($st['done']);
    if ($done && (time() - (int) ($st['finished'] ?? 0) > DAY_IN_SECONDS || (int) get_option('sa_gpf_chunks_ready', 0) === 0)) {
        $st['restart'] = 1;
        update_option('sa_gpf_build_state', $st, false);
        $done = false;
    }
    if (!$done && !wp_next_scheduled('sa_gpf_build_tick') && !get_transient('sa_gpf_build_lock')) {
        wp_schedule_single_event(time() + 5, 'sa_gpf_build_tick');
    }
}, 99);

add_action('rest_api_init', static function (): void {
    register_rest_route('sa/v1', '/feed-build', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => static function () {
            return ['state' => get_option('sa_gpf_build_state', []), 'ready_chunks' => (int) get_option('sa_gpf_chunks_ready', 0)];
        },
    ]);
    // Read-only catalog visibility audit (counts only).
    register_rest_route('sa/v1', '/catalog-visibility', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => static function () {
            $c = get_transient('sa_catalog_vis_audit');
            if (is_array($c)) {
                return $c;
            }
            global $wpdb;
            $p = $wpdb->posts; $m = $wpdb->postmeta;
            $c = [
                'by_status' => $wpdb->get_results("SELECT post_status s, COUNT(*) n FROM {$p} WHERE post_type='product' GROUP BY post_status", ARRAY_A),
                'publish_hidden_visibility' => (int) $wpdb->get_var("SELECT COUNT(DISTINCT p.ID) FROM {$p} p JOIN {$wpdb->term_relationships} tr ON tr.object_id=p.ID JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id AND tt.taxonomy='product_visibility' JOIN {$wpdb->terms} t ON t.term_id=tt.term_id AND t.slug='exclude-from-catalog' WHERE p.post_type='product' AND p.post_status='publish'"),
                'publish_no_price' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p} p LEFT JOIN {$m} pr ON pr.post_id=p.ID AND pr.meta_key='_price' WHERE p.post_type='product' AND p.post_status='publish' AND (pr.meta_value IS NULL OR pr.meta_value='' OR pr.meta_value+0<=0)"),
                'publish_outofstock' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p} p JOIN {$m} s ON s.post_id=p.ID AND s.meta_key='_stock_status' AND s.meta_value='outofstock' WHERE p.post_type='product' AND p.post_status='publish'"),
                'publish_with_attachment' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p} p JOIN {$m} t ON t.post_id=p.ID AND t.meta_key='_thumbnail_id' AND t.meta_value+0>0 WHERE p.post_type='product' AND p.post_status='publish'"),
                'publish_no_photo_at_all' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p} p WHERE p.post_type='product' AND p.post_status='publish' AND NOT EXISTS (SELECT 1 FROM {$m} x WHERE x.post_id=p.ID AND ((x.meta_key='_thumbnail_id' AND x.meta_value+0>0) OR (x.meta_key IN ('_sa_shopify_image_urls','_sa_shopify_image_src','_sa_primary_image_url','_sa_image_url') AND x.meta_value LIKE '%http%')))"),
                'publish_no_category' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p} p WHERE p.post_type='product' AND p.post_status='publish' AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id AND tt.taxonomy='product_cat' WHERE tr.object_id=p.ID)"),
                'lookup_rows' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_product_meta_lookup"),
                'woo_hide_out_of_stock' => get_option('woocommerce_hide_out_of_stock_items'),
                'at' => gmdate('c'),
            ];
            set_transient('sa_catalog_vis_audit', $c, 10 * MINUTE_IN_SECONDS);
            return $c;
        },
    ]);
});
