<?php
/**
 * With Rank Math active, Site MCP prints no tags of its own and seo_meta_update writes Rank Math's
 * fields. Uses the real Rank Math from WordPress.org, through the MCP endpoint (see test-seo-yoast.php).
 */

require __DIR__ . '/lib/seo.php';

test('Rank Math is installed and active', function () {
    install_wordpress_org_plugin('seo-by-rank-math', 'rank-math.php');
    update_option('rank_math_registration_skip', true); // Rank Math prints nothing until its setup's account step is done or skipped.
    assert_true(is_plugin_active('seo-by-rank-math/rank-math.php'));
});

test('a post has one set of tags, all from Rank Math', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Spring colours', 'post_excerpt' => 'New colours for spring.', 'post_content' => 'Greens and yellows.']);
    $head = seo_head(wp_make_link_relative(get_permalink($id)));
    assert_contains('Rank Math', $head['html'], 'Rank Math prints the head');

    assert_same(1, count($head['title']), 'one <title>');
    foreach (['description', 'og:title', 'og:type', 'og:url', 'og:site_name', 'twitter:card'] as $key) {
        assert_true(count($head['meta'][$key] ?? []) <= 1, "at most one $key: " . wp_json_encode($head['meta'][$key] ?? []));
    }
    assert_same(1, count($head['canonical']), 'one canonical link');
    assert_same(1, count($head['json_ld']), "one JSON-LD block (Rank Math's)");
    assert_same(1, count(array_filter(seo_nodes($head), fn ($n) => array_intersect(['Article', 'BlogPosting'], (array) ($n['@type'] ?? [])))), 'one Article or BlogPosting node');

    $home = seo_head('/');
    assert_same(1, count($home['json_ld']), 'one JSON-LD block on the home page');
    assert_same(1, count(array_filter(seo_nodes($home), fn ($n) => in_array('WebSite', (array) ($n['@type'] ?? []), true))), 'one WebSite node');
});

test('seo_meta_update writes Rank Math fields, which Rank Math then prints', function () {
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshops', 'post_content' => 'Learn to dye.']);
    $image = seo_image();

    $result = mcp_tool('seo_meta_update', ['id' => $id, 'title' => 'Dyeing workshops in Hillsboro', 'description' => 'Two-hour classes, all materials included.', 'og_image' => $image]);
    assert_same('rank-math', $result['mode']);
    assert_contains("Rank Math's fields", $result['message']);

    $head = seo_head(wp_make_link_relative(get_permalink($id)));
    assert_same(['Dyeing workshops in Hillsboro'], $head['title']);
    assert_same(['Two-hour classes, all materials included.'], $head['meta']['description'] ?? null);
    assert_same([wp_get_attachment_url($image)], $head['meta']['og:image'] ?? null);
    assert_same(1, count($head['json_ld']));

    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('seo_meta_update', $log['tool']);
    assert_same('ok', $log['status']);
});

test('the adapter reads back what Rank Math stores', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Read back']);
    mcp_tool('seo_meta_update', ['posts' => [['id' => $id, 'title' => 'Read back title', 'description' => 'Read back description.']]]);
    $page = Site_MCP_Seo::page($id);
    assert_same('Read back title', $page['title']);
    assert_same('Read back description.', $page['description']);
    assert_same(1, $page['counts']['title']);
    assert_same(1, $page['counts']['json_ld']);
    assert_same(0, $page['json_ld_errors']);
});
