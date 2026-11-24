<?php
/**
 * With Yoast SEO active, Site MCP prints no tags of its own and seo_meta_update writes Yoast's
 * fields. Uses the real Yoast SEO from WordPress.org. This process started before Yoast was
 * switched on, so tools run over the MCP endpoint (mcp_tool), where Yoast is loaded as on a real site.
 */

require __DIR__ . '/lib/seo.php';

test('Yoast SEO is installed and active', function () {
    install_wordpress_org_plugin('wordpress-seo', 'wp-seo.php');
    assert_true(is_plugin_active('wordpress-seo/wp-seo.php'));
});

test('a post has one set of tags, all from Yoast', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Spring colours', 'post_excerpt' => 'New colours for spring.', 'post_content' => 'Greens and yellows.']);
    $head = seo_head(wp_make_link_relative(get_permalink($id)));
    assert_contains('Yoast SEO', $head['html'], 'Yoast prints the head');

    assert_same(1, count($head['title']), 'one <title>');
    foreach (['description', 'og:title', 'og:type', 'og:url', 'og:site_name', 'twitter:card'] as $key) {
        assert_true(count($head['meta'][$key] ?? []) <= 1, "at most one $key: " . wp_json_encode($head['meta'][$key] ?? []));
    }
    assert_same(1, count($head['canonical']), 'one canonical link');
    assert_same(1, count($head['json_ld']), "one JSON-LD block (Yoast's)");
    assert_same(1, count(array_filter(seo_nodes($head), fn ($n) => in_array('Article', (array) ($n['@type'] ?? []), true))), 'one Article node');

    $home = seo_head('/');
    assert_same(1, count($home['json_ld']), 'one JSON-LD block on the home page');
    assert_same(1, count(array_filter(seo_nodes($home), fn ($n) => in_array('WebSite', (array) ($n['@type'] ?? []), true))), 'one WebSite node');
});

test('seo_meta_update writes Yoast fields, which Yoast then prints', function () {
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshops', 'post_content' => 'Learn to dye.']);
    seo_head(wp_make_link_relative(get_permalink($id))); // Yoast builds and caches the page's data on the first visit.
    $image = seo_image();

    $result = mcp_tool('seo_meta_update', ['id' => $id, 'title' => 'Dyeing workshops in Hillsboro', 'description' => 'Two-hour classes, all materials included.', 'og_image' => $image]);
    assert_same('yoast', $result['mode']);
    assert_contains("Yoast SEO's fields", $result['message']);

    $head = seo_head(wp_make_link_relative(get_permalink($id)));
    assert_same(['Dyeing workshops in Hillsboro'], $head['title']);
    assert_same(['Two-hour classes, all materials included.'], $head['meta']['description'] ?? null);
    assert_same([wp_get_attachment_url($image)], $head['meta']['og:image'] ?? null);
    assert_same(1, count($head['json_ld']));

    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('seo_meta_update', $log['tool']);
    assert_same('ok', $log['status']);
});

test('the adapter reads back what Yoast stores', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Read back']);
    mcp_tool('seo_meta_update', ['posts' => [['id' => $id, 'title' => 'Read back title', 'description' => 'Read back description.']]]);
    $page = Site_MCP_Seo::page($id);
    assert_same('Read back title', $page['title']);
    assert_same('Read back description.', $page['description']);
    assert_same(1, $page['counts']['title']);
    assert_same(1, $page['counts']['json_ld']);
    assert_same(0, $page['json_ld_errors']);
});
