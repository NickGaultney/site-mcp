<?php
/* The AI & LLMs checks with real shop and SEO plugins from WordPress.org, run over the MCP endpoint so the site's plugins are loaded (see test-seo-yoast.php). */

function llm_plugin_finding($id)
{
    foreach (mcp_tool('audit_run', ['section' => 'llm'])['findings'] as $finding) {
        if ($finding['id'] === $id) {
            return $finding;
        }
    }
    return null;
}

test("Fluent Cart's own product schema is read: a product with a price and stock is only asked for its picture and description", function () {
    install_wordpress_org_plugin('fluent-cart', 'fluent-cart.php');
    delete_option('rewrite_rules');
    mcp_tool('product_create', ['title' => 'Merino DK', 'status' => 'publish', 'variants' => [['title' => 'Skein', 'price' => 28]]]);
    $finding = llm_plugin_finding('product_schema_incomplete');
    assert_true($finding !== null, 'The product has no image or description');
    assert_same(['Merino DK: no image or description'], array_column($finding['items'], 'label'));
});

test('with Yoast SEO active, business findings say to fill in its settings', function () {
    install_wordpress_org_plugin('wordpress-seo', 'wp-seo.php');
    $finding = llm_plugin_finding('business_schema_incomplete') ?? llm_plugin_finding('business_schema_missing');
    assert_true($finding !== null, 'A fresh Yoast has no complete business details');
    assert_contains('Yoast SEO → Settings → Site representation', $finding['explanation']);
});
