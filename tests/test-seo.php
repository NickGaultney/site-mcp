<?php
/**
 * SEO output with no SEO plugin: Site MCP prints the title, meta description,
 * Open Graph tags and JSON-LD itself, and seo_meta_update writes its own fields.
 */

require __DIR__ . '/lib/seo.php';

test('a post has a description, Open Graph tags and Article JSON-LD', function () {
    $id = wp_insert_post([
        'post_type'    => 'post',
        'post_status'  => 'publish',
        'post_title'   => 'How we dye our yarn',
        'post_excerpt' => 'Every skein is dyed by hand in small batches.',
        'post_content' => '<!-- wp:paragraph --><p>Long story about dye pots.</p><!-- /wp:paragraph -->',
    ]);
    $head = seo_head(wp_make_link_relative(get_permalink($id)));

    assert_same(['Every skein is dyed by hand in small batches.'], $head['meta']['description'] ?? null);
    assert_same(['How we dye our yarn'], $head['meta']['og:title'] ?? null);
    assert_same(['Every skein is dyed by hand in small batches.'], $head['meta']['og:description'] ?? null);
    assert_same(['article'], $head['meta']['og:type'] ?? null);
    assert_same([get_permalink($id)], $head['meta']['og:url'] ?? null);
    assert_same(['Site MCP Tests'], $head['meta']['og:site_name'] ?? null);
    assert_same(1, count($head['title']), 'one <title>');
    assert_same(1, count($head['json_ld']), 'one JSON-LD block');

    $article = seo_node($head, 'Article');
    assert_same('How we dye our yarn', $article['headline']);
    assert_same(get_permalink($id), $article['url'] ?? $article['mainEntityOfPage'] ?? null);
    assert_true(!empty($article['datePublished']), 'Article has datePublished');
});

test('the home page has WebSite and LocalBusiness JSON-LD', function () {
    update_option('blogdescription', 'Hand-dyed yarn from the hills');
    update_option(Site_MCP_Seo::BUSINESS, [
        'telephone'     => '+1 555 0100',
        'address'       => ['street' => '1 Mill Lane', 'locality' => 'Hillsboro', 'region' => 'OR', 'postal_code' => '97123', 'country' => 'US'],
        'opening_hours' => ['Mo-Fr 09:00-17:00'],
        'same_as'       => ['https://www.instagram.com/example'],
    ]);
    $head = seo_head('/');

    assert_same(['Hand-dyed yarn from the hills'], $head['meta']['description'] ?? null);
    assert_same(['website'], $head['meta']['og:type'] ?? null);
    assert_same([home_url('/')], $head['canonical'], 'one canonical link on a latest-posts home page');

    $site = seo_node($head, 'WebSite');
    assert_same(home_url('/'), $site['url']);
    $business = seo_node($head, 'LocalBusiness');
    assert_same('Site MCP Tests', $business['name']);
    assert_same('+1 555 0100', $business['telephone']);
    assert_same('Hillsboro', $business['address']['addressLocality']);
    assert_same(['Mo-Fr 09:00-17:00'], $business['openingHours']);
    assert_same(['https://www.instagram.com/example'], $business['sameAs']);
});

test('without an address the home page says Organization', function () {
    delete_option(Site_MCP_Seo::BUSINESS);
    $node = seo_node(seo_head('/'), 'Organization');
    assert_same(home_url('/'), $node['url']);
});

test('seo_meta_update sets the title, description and share image of several posts, and is logged', function () {
    $a = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About', 'post_content' => 'About us.']);
    $b = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'News', 'post_content' => 'Some news.']);
    $image = seo_image();

    $result = tool('seo_meta_update', ['posts' => [
        ['id' => $a, 'title' => 'About our dye studio', 'description' => 'Meet the people who dye every skein.', 'og_image' => $image],
        ['id' => $b, 'description' => 'What is new this month.'],
    ]]);
    assert_same('site-mcp', $result['mode']);
    assert_same(2, count($result['posts']));

    $head = seo_head(wp_make_link_relative(get_permalink($a)));
    assert_same(['About our dye studio'], $head['title']);
    assert_same(['About our dye studio'], $head['meta']['og:title'] ?? null);
    assert_same(['Meet the people who dye every skein.'], $head['meta']['description'] ?? null);
    assert_same([wp_get_attachment_url($image)], $head['meta']['og:image'] ?? null);
    assert_same(['1200'], $head['meta']['og:image:width'] ?? null);
    assert_same(['What is new this month.'], seo_head(wp_make_link_relative(get_permalink($b)))['meta']['description'] ?? null);

    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('seo_meta_update', $log['tool']);
    assert_same('ok', $log['status']);
    assert_contains('2 posts', $log['message']);
});

test('seo_meta_update takes a single post, and an empty value goes back to the default', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Shearing day', 'post_excerpt' => 'The sheep get haircuts.']);
    tool('seo_meta_update', ['id' => $id, 'title' => 'Shearing day at the farm', 'description' => 'Custom words.']);
    $result = tool('seo_meta_update', ['id' => $id, 'description' => '']);
    assert_same('Shearing day at the farm', $result['posts'][0]['title']);
    assert_same('', $result['posts'][0]['description']);
    assert_same('Custom words.', $result['posts'][0]['before']['description']);
    assert_same(['The sheep get haircuts.'], seo_head(wp_make_link_relative(get_permalink($id)))['meta']['description'] ?? null);
});

test('seo_meta_update changes nothing when one of the posts is wrong', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Kept']);
    $error = tool_error('seo_meta_update', ['posts' => [['id' => $id, 'title' => 'Changed'], ['id' => 999999, 'title' => 'Nope']]]);
    assert_contains('999999', $error);
    assert_same('', Site_MCP_Seo::get($id)['title']);
});

test('seo_meta_update needs permission to edit each post', function () {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Not yours', 'post_author' => 1]);
    $author = wp_insert_user(['user_login' => 'writer', 'user_pass' => wp_generate_password(), 'role' => 'author']);
    $admin = get_current_user_id();
    wp_set_current_user($author);
    try {
        assert_contains('not allowed', tool_error('seo_meta_update', ['id' => $id, 'title' => 'Mine now']));
    } finally {
        wp_set_current_user($admin);
    }
});

test('the audits group can switch seo_meta_update off', function () {
    update_option('site_mcp_groups', array_values(array_diff(array_keys(Site_MCP_Tools::GROUPS), ['audits'])));
    assert_contains('Unknown or disabled', tool_error('seo_meta_update', ['id' => 1, 'title' => 'x']));
    delete_option('site_mcp_groups');
});

test('another SEO plugin, such as All in One SEO, also gets the head to itself', function () {
    publish_plugin('stand-in-aioseo', '1.0', "define('AIOSEO_VERSION', '4.0');");
    install_plugin('stand-in-aioseo', '1.0');
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Quiet', 'post_excerpt' => 'Nothing from Site MCP.']);
    $head = seo_head(wp_make_link_relative(get_permalink($id)));
    assert_same([], array_intersect_key($head['meta'], ['description' => 1, 'og:title' => 1, 'twitter:card' => 1]));
    assert_same([], $head['json_ld']);
});
