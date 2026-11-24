<?php
/**
 * The SEO checks with Rank Math printing the head and serving its own sitemap. Run over the MCP
 * endpoint, where Rank Math is loaded (see test-seo-checks-yoast.php).
 */

test('with Rank Math, its sitemap counts, and descriptions it shows twice are duplicates', function () {
    install_wordpress_org_plugin('seo-by-rank-math', 'rank-math.php');
    update_option('rank_math_registration_skip', true);
    delete_option('rewrite_rules'); // So the site rebuilds its rules with Rank Math's sitemap.
    $a = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshop one', 'post_content' => str_repeat('dye ', 200)]);
    $b = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshop two', 'post_content' => str_repeat('dye ', 200)]);
    mcp_tool('seo_meta_update', ['posts' => [
        ['id' => $a, 'description' => 'Two-hour dyeing classes in the studio, with every material included.'],
        ['id' => $b, 'description' => 'Two-hour dyeing classes in the studio, with every material included.'],
    ]]);

    $report = mcp_tool('audit_run', ['section' => 'seo']);
    $ids = array_column($report['findings'], 'id');
    $dupes = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'duplicate_meta_descriptions'))[0] ?? null;
    assert_true($dupes !== null, 'duplicate_meta_descriptions: ' . implode(', ', $ids));
    assert_same([$a, $b], array_column($dupes['items'], 'post_id'));
    assert_contains("Rank Math's box", $dupes['explanation']);
    foreach (['sitemap_missing', 'sitemap_not_in_robots', 'duplicate_title_tags', 'duplicate_description_tags', 'duplicate_canonical', 'schema_invalid', 'missing_canonical'] as $id) {
        assert_true(!in_array($id, $ids, true), "No $id with Rank Math printing the head");
    }
});
