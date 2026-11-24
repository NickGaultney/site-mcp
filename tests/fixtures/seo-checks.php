<?php
/* Problems test-seo-checks.php plants in what the site serves, switched on per post with test meta. */

add_filter('wp_robots', function ($robots) {
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_noindex', true)) {
        $robots['noindex'] = true;
    }
    return $robots;
});

add_action('template_redirect', function () {
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_x_robots', true)) {
        header('X-Robots-Tag: noindex, nofollow');
    }
});

add_filter('wp_sitemaps_enabled', fn ($on) => get_option('test_no_sitemap') ? false : $on);

add_filter('robots_txt', fn ($txt) => get_option('test_robots_without_sitemap') ? preg_replace('/^Sitemap:.*$/mi', '', $txt) : $txt, 5);

add_filter('pre_get_document_title', function ($title) {
    return is_singular() && get_post_meta(get_queried_object_id(), '_test_no_title', true) ? ' ' : $title;
}, 30);

add_action('wp_head', function () {
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_second_tags', true)) {
        echo "<title>A second title</title>\n<meta name=\"description\" content=\"A second description from a theme.\" />\n";
    }
}, 50);

add_filter('render_block', function ($html, $block) {
    if ($block['blockName'] === 'core/post-title' && is_singular() && get_post_meta(get_queried_object_id(), '_test_no_h1', true)) {
        return str_replace(['<h1', '</h1>'], ['<h2', '</h2>'], $html);
    }
    return $html;
}, 10, 2);

add_action('template_redirect', function () {
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_no_canonical', true)) {
        remove_action('wp_head', 'rel_canonical');
    }
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_second_canonical', true)) {
        add_action('wp_head', fn () => print('<link rel="canonical" href="' . esc_url(home_url('/elsewhere/')) . '" />' . "\n"), 50);
    }
});

add_filter('site_mcp_seo_schema', function ($nodes, $post) {
    $schema = $post ? get_post_meta($post->ID, '_test_schema', true) : '';
    if ($schema === 'none') {
        return [];
    }
    if ($schema === 'webpage') {
        return [['@type' => 'WebPage', 'name' => $post->post_title]];
    }
    return $nodes;
}, 10, 2);
