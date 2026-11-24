<?php
/**
 * Product schema with no SEO plugin: every Fluent Cart product page carries exactly one Product
 * node with its offers, whether Fluent Cart prints it (2.3 and later) or Site MCP does. Uses the
 * real Fluent Cart from WordPress.org, through the MCP endpoint (see test-seo-yoast.php).
 */

require __DIR__ . '/lib/seo.php';

function seo_products($head)
{
    return array_values(array_filter(seo_nodes($head), fn ($n) => in_array('Product', (array) ($n['@type'] ?? []), true)));
}

test('Fluent Cart is installed and active', function () {
    install_wordpress_org_plugin('fluent-cart', 'fluent-cart.php');
    delete_option('rewrite_rules'); // The next request rebuilds them with Fluent Cart's product URLs, which this process never loaded.
    assert_true(is_plugin_active('fluent-cart/fluent-cart.php'));
});

$product = null;

test('a product page has one Product node with its price', function () use (&$product) {
    $product = mcp_tool('product_create', ['title' => 'Merino DK', 'status' => 'publish', 'excerpt' => 'Soft merino in double knit.', 'variants' => [['title' => 'Skein', 'price' => 28]]]);
    $head = seo_head(wp_make_link_relative($product['link']));
    $nodes = seo_products($head);
    assert_same(1, count($nodes), 'one Product node: ' . wp_json_encode($head['json_ld']));
    assert_same('Merino DK', $nodes[0]['name']);
    $offer = isset($nodes[0]['offers'][0]) ? $nodes[0]['offers'][0] : $nodes[0]['offers'];
    assert_same(28.0, (float) $offer['price']);
    assert_same('USD', $offer['priceCurrency']);
    assert_same(['product'], $head['meta']['og:type'] ?? null);
});

test("Site MCP prints the Product node when Fluent Cart's own is off", function () use (&$product) {
    file_put_contents(WPMU_PLUGIN_DIR . '/no-fluent-cart-schema.php', "<?php\nadd_filter('fluent_cart/product/schema_enabled', '__return_false');\n");
    $variants = mcp_tool('product_create', ['title' => 'Sock Set', 'status' => 'publish', 'variants' => [['title' => 'Mini', 'price' => 12], ['title' => 'Full', 'price' => 30, 'available' => 0, 'manage_stock' => true]]]);

    $nodes = seo_products(seo_head(wp_make_link_relative($product['link'])));
    assert_same(1, count($nodes));
    assert_same('Offer', $nodes[0]['offers']['@type']);
    assert_same('28.00', $nodes[0]['offers']['price']);
    assert_same('https://schema.org/InStock', $nodes[0]['offers']['availability']);
    assert_same('Soft merino in double knit.', $nodes[0]['description']);

    $nodes = seo_products(seo_head(wp_make_link_relative($variants['link'])));
    assert_same(1, count($nodes));
    assert_same('AggregateOffer', $nodes[0]['offers']['@type']);
    assert_same(['12.00', '30.00'], [$nodes[0]['offers']['lowPrice'], $nodes[0]['offers']['highPrice']]);
});

test('seo_meta_update works on products too', function () use (&$product) {
    mcp_tool('seo_meta_update', ['id' => $product['id'], 'title' => 'Merino DK yarn, hand-dyed']);
    assert_same(['Merino DK yarn, hand-dyed'], seo_head(wp_make_link_relative($product['link']))['title']);
});
