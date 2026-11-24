<?php
/**
 * The SEO checks with Yoast SEO printing the head: they read the pages as visitors get them, so
 * Yoast's own settings show up in the findings. This process started before Yoast was switched on,
 * so the checks run over the MCP endpoint (mcp_tool), where Yoast is loaded as on a real site.
 */

test('with Yoast SEO set to keep pages out of search results, the pages are critical and named', function () {
    install_wordpress_org_plugin('wordpress-seo', 'wp-seo.php');
    wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Hidden by Yoast', 'post_content' => str_repeat('yarn ', 200)]);
    $titles = get_option('wpseo_titles');
    update_option('wpseo_titles', ['noindex-page' => true] + $titles); // Yoast SEO → Settings → Pages → "Show pages in search results" off.

    $report = mcp_tool('audit_run', ['section' => 'seo']);
    update_option('wpseo_titles', $titles);
    $finding = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'noindex_pages'))[0] ?? null;
    assert_true($finding !== null, 'noindex_pages: ' . implode(', ', array_column($report['findings'], 'id')));
    assert_same('critical', $finding['severity']);
    assert_contains('Hidden by Yoast', array_column($finding['items'], 'label'));
    assert_true(!in_array('Home page', array_column($finding['items'], 'label'), true), 'The home page is a list of posts, not a page');
    assert_contains('Yoast SEO', $finding['explanation']);
});

test('with Yoast SEO, a title Yoast shows twice elsewhere is a duplicate, and nothing is doubled', function () {
    $a = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshop one', 'post_content' => str_repeat('dye ', 200)]);
    $b = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Workshop two', 'post_content' => str_repeat('dye ', 200)]);
    mcp_tool('seo_meta_update', ['posts' => [['id' => $a, 'title' => 'Dyeing workshops'], ['id' => $b, 'title' => 'Dyeing workshops']]]);

    $report = mcp_tool('audit_run', ['section' => 'seo']);
    $ids = array_column($report['findings'], 'id');
    $dupes = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'duplicate_titles'))[0] ?? null;
    assert_true($dupes !== null, 'duplicate_titles: ' . implode(', ', $ids));
    assert_same(['Workshop one: “Dyeing workshops”', 'Workshop two: “Dyeing workshops”'], array_column($dupes['items'], 'label'));
    assert_contains("Yoast SEO's box", $dupes['explanation']);
    foreach (['duplicate_title_tags', 'duplicate_description_tags', 'duplicate_canonical', 'schema_invalid', 'missing_canonical', 'sitemap_missing', 'sitemap_not_in_robots'] as $id) {
        assert_true(!in_array($id, $ids, true), "No $id with Yoast printing the head");
    }
});
