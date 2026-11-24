<?php
/* A stand-in shop for test-ai-llms.php: a "product" post type whose pages print the Product schema saved in each product's _test_schema meta, as a shop plugin would. */

function test_ai_llms_shop_type()
{
    register_post_type('product', ['public' => true, 'label' => 'Products', 'rewrite' => ['slug' => 'product']]);
}
did_action('init') ? test_ai_llms_shop_type() : add_action('init', 'test_ai_llms_shop_type');

add_action('wp_head', function () {
    if (is_singular('product') && ($schema = get_post_meta(get_queried_object_id(), '_test_schema', true))) {
        echo '<script type="application/ld+json">' . wp_json_encode(['@context' => 'https://schema.org'] + $schema) . "</script>\n";
    }
});
