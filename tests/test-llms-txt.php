<?php
test('/llms.txt is plain-text markdown headed by the site name and tagline', function () {
    update_option('blogdescription', 'Hand-dyed yarn from a small studio');
    $res = http('GET', 'llms.txt');
    assert_same(200, $res['status']);
    assert_contains('text/plain', $res['headers']['content-type']);
    assert_contains('charset=utf-8', strtolower($res['headers']['content-type']));
    assert_true(str_starts_with($res['body'], "# Site MCP Tests\n\n> Hand-dyed yarn from a small studio\n"), 'Starts with the name and tagline');
});

/** Creates a published page and returns its ID. */
function llms_page($title, array $extra = [])
{
    return wp_insert_post($extra + ['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => "<p>$title</p>"]);
}

test('main pages are listed with their excerpts; drafts and sub-pages are left out', function () {
    wp_delete_post(get_page_by_path('sample-page')->ID, true);
    $about = llms_page('About us', ['post_excerpt' => 'Who dyes the yarn & how', 'menu_order' => 2]);
    $faq = llms_page('FAQ', ['menu_order' => 1]);
    llms_page('Team', ['post_parent' => $about]);
    llms_page('Secret plans', ['post_status' => 'draft']);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("\n## Pages\n\n- [FAQ](" . get_permalink($faq) . ")\n- [About us](" . get_permalink($about) . "): Who dyes the yarn & how\n", $body);
    assert_true(!str_contains($body, 'Team'), 'Sub-pages are left out');
    assert_true(!str_contains($body, 'Secret plans'), 'Drafts are left out');
});

test('contact pages get their own section, policies go under Optional, and checkout pages are left out', function () {
    $contact = llms_page('Contact us');
    $privacy = llms_page('Privacy Policy');
    update_option('wp_page_for_privacy_policy', $privacy);
    llms_page('Checkout');
    llms_page('My account', ['post_name' => 'my-account']);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("\n## Contact\n\n- [Contact us](" . get_permalink($contact) . ")\n", $body);
    assert_contains("\n## Optional\n\n- [Privacy Policy](" . get_permalink($privacy) . ")\n", $body);
    assert_same(1, substr_count($body, 'Contact us'), 'Contact page listed once');
    assert_true(!str_contains($body, 'Checkout') && !str_contains($body, 'My account'), 'Checkout and account pages are left out');
    assert_true(strpos($body, '## Pages') < strpos($body, '## Contact') && strpos($body, '## Contact') < strpos($body, '## Optional'), 'Optional comes last');
});

/** A stand-in for Fluent Cart: its product post type and category taxonomy, on the server too. */
function llms_shop()
{
    publish_plugin('fixture-shop', '1.0', "add_action('init', function () {\n    register_post_type('fluent-products', ['public' => true, 'label' => 'Products', 'has_archive' => 'items', 'rewrite' => ['slug' => 'items']]);\n    register_taxonomy('product-categories', 'fluent-products', ['public' => true, 'rewrite' => ['slug' => 'product-categories']]);\n});");
    install_plugin('fixture-shop', '1.0');
    do_action('init');
}

test('the shop page and product categories with products are listed under Shop', function () {
    llms_shop();
    $shop = llms_page('Shop');
    update_option('fluent_cart_store_settings', ['shop_page_id' => (string) $shop, 'checkout_page_id' => '']);
    $sock = wp_insert_term('Sock yarn', 'product-categories', ['description' => '<p>Fingering weight, for socks and shawls.</p>']);
    wp_insert_term('Empty shelf', 'product-categories');
    $product = wp_insert_post(['post_type' => 'fluent-products', 'post_status' => 'publish', 'post_title' => 'Blue socks yarn']);
    wp_set_object_terms($product, [$sock['term_id']], 'product-categories');
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("\n## Shop\n\n- [Shop](" . get_permalink($shop) . ")\n- [Sock yarn](" . get_term_link($sock['term_id']) . "): Fingering weight, for socks and shawls.\n", $body);
    assert_true(!str_contains($body, 'Empty shelf'), 'Empty categories are left out');
    assert_same(1, substr_count($body, '[Shop]'), 'The shop page is listed once');
});

test("the store's address is given before the lists", function () {
    update_option('fluent_cart_store_settings', get_option('fluent_cart_store_settings') + ['store_address1' => '12 Mill Lane', 'store_address2' => '', 'store_city' => 'Hebden Bridge', 'store_state' => '', 'store_postcode' => 'HX7 8AA', 'store_country' => 'GB']);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("> Hand-dyed yarn from a small studio\n\nAddress: 12 Mill Lane, Hebden Bridge, HX7 8AA, GB\n\n## Pages", $body);
});

test('llms_txt_update replaces the intro, and /llms.txt shows it straight away', function () {
    assert_contains('> Hand-dyed yarn from a small studio', http('GET', 'llms.txt')['body']);
    $result = tool('llms_txt_update', ['intro' => "We dye yarn in small batches in Hebden Bridge.\n\nOrders ship within 3 days.\n## Not a heading"]);
    assert_same(home_url('/llms.txt'), $result['url']);
    $body = http('GET', 'llms.txt')['body'];
    assert_true(str_starts_with($body, "# Site MCP Tests\n\n> We dye yarn in small batches in Hebden Bridge.\n\nOrders ship within 3 days.\nNot a heading\n\nAddress: "), 'The intro replaces the tagline, without headings');
    assert_same($body, $result['llms_txt']);
    assert_same('llms_txt_update', Site_MCP_Log::recent(1)[0]['tool']);

    tool('llms_txt_update', ['intro' => '']);
    assert_contains("\n> Hand-dyed yarn from a small studio\n", http('GET', 'llms.txt')['body'], 'An empty intro goes back to the tagline');
});

test('llms_txt_update chooses the pages listed, in order, and "auto" goes back to choosing them automatically', function () {
    $about = get_page_by_path('about-us')->ID;
    $contact = get_page_by_path('contact-us')->ID;
    $team = get_page_by_path('about-us/team')->ID;
    $result = tool('llms_txt_update', ['pages' => [$team, $about, $contact]]);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("\n## Pages\n\n- [Team](" . get_permalink($team) . ")\n- [About us](" . get_permalink($about) . "): Who dyes the yarn & how\n\n## Shop", $body);
    assert_contains("\n## Contact\n\n- [Contact us](" . get_permalink($contact) . ")\n", $body);
    assert_true(!str_contains($body, 'FAQ') && !str_contains($body, 'Privacy'), 'Pages not chosen are left out');
    assert_same([$team, $about, $contact], $result['pages']);

    $draft = get_page_by_path('secret-plans', OBJECT, 'page') ?: get_posts(['post_type' => 'page', 'post_status' => 'draft', 'title' => 'Secret plans'])[0];
    assert_contains((string) $draft->ID, tool_error('llms_txt_update', ['pages' => [$about, $draft->ID]]));
    assert_same($body, http('GET', 'llms.txt')['body'], 'Nothing is saved when a page is wrong');

    tool('llms_txt_update', ['pages' => 'auto']);
    assert_contains('[FAQ]', http('GET', 'llms.txt')['body']);
});

test('edits to the site show straight away: page titles, the tagline, new products in a category', function () {
    http('GET', 'llms.txt');
    $about = get_page_by_path('about-us')->ID;
    wp_update_post(['ID' => $about, 'post_title' => 'Our story']);
    update_option('blogdescription', 'Yarn dyed by hand');
    $lace = wp_insert_term('Lace weight', 'product-categories');
    $product = wp_insert_post(['post_type' => 'fluent-products', 'post_status' => 'publish', 'post_title' => 'Cobweb lace']);
    wp_set_object_terms($product, [$lace['term_id']], 'product-categories');
    $body = http('GET', 'llms.txt')['body'];
    assert_contains('- [Our story](', $body);
    assert_contains('> Yarn dyed by hand', $body);
    assert_contains('- [Lace weight](', $body);
    wp_trash_post($about);
    assert_true(!str_contains(http('GET', 'llms.txt')['body'], 'Our story'), 'A trashed page goes');
});

test('answers HEAD without a body, and a repeat request with a matching ETag gets 304', function () {
    $first = http('GET', 'llms.txt');
    assert_true(!empty($first['headers']['etag']), 'Has an ETag');
    $again = http('GET', 'llms.txt', ['headers' => ['If-None-Match' => $first['headers']['etag']]]);
    assert_same(304, $again['status']);
    assert_same('', $again['body']);
    $head = http('HEAD', 'llms.txt');
    assert_same(200, $head['status']);
    assert_same('', $head['body']);
    assert_contains('text/plain', $head['headers']['content-type']);
});

/** Signed-in cookies for the current user, for real requests to wp-admin. */
function llms_admin_cookies()
{
    $expires = time() + HOUR_IN_SECONDS;
    $token = WP_Session_Tokens::get_instance(get_current_user_id())->create($expires);
    $cookies = [];
    foreach ([AUTH_COOKIE => 'auth', SECURE_AUTH_COOKIE => 'secure_auth', LOGGED_IN_COOKIE => 'logged_in'] as $name => $scheme) {
        $cookies[$name] = wp_generate_auth_cookie(get_current_user_id(), $expires, $scheme, $token);
    }
    return $cookies;
}

test('Settings → Site MCP edits the intro and the pages listed', function () {
    $cookies = llms_admin_cookies();
    $page = http('GET', 'wp-admin/options-general.php?page=site-mcp', ['cookies' => $cookies]);
    assert_same(200, $page['status']);
    assert_true((bool) preg_match('/<form[^>]*id="smcp-llms".*?<\/form>/s', $page['body'], $form), 'The llms.txt card is on the page');
    assert_contains(home_url('/llms.txt'), $form[0]);
    assert_contains('[FAQ]', http('GET', 'llms.txt')['body']);
    preg_match('/name="_wpnonce" value="([^"]+)"/', $form[0], $nonce);
    $faq = get_page_by_path('faq')->ID;
    $contact = get_page_by_path('contact-us')->ID;
    assert_true((bool) preg_match('/value="' . $faq . '"[^>]*checked/', $form[0]), 'Listed pages are ticked');

    $save = http('POST', 'wp-admin/admin-post.php', ['cookies' => $cookies, 'body' => ['action' => 'site_mcp_llms', '_wpnonce' => $nonce[1], 'intro' => 'Hand-dyed yarn, posted worldwide.', 'pages' => [$contact]]]);
    assert_same(302, $save['status']);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains("\n> Hand-dyed yarn, posted worldwide.\n", $body);
    assert_true(!str_contains($body, '[FAQ]'), 'Unticked pages are left out');
    assert_contains('[Contact us]', $body);

    http('POST', 'wp-admin/admin-post.php', ['cookies' => $cookies, 'body' => ['action' => 'site_mcp_llms', '_wpnonce' => $nonce[1], 'intro' => '', 'auto' => '1']]);
    $body = http('GET', 'llms.txt')['body'];
    assert_contains('[FAQ]', $body, 'Automatic again');
    assert_contains('> Yarn dyed by hand', $body);
});

test('llms_txt_update is in the audits group, can be switched off, and is for administrators only', function () {
    update_option('site_mcp_groups', array_values(array_diff(array_keys(Site_MCP_Tools::GROUPS), ['audits'])));
    assert_contains('Unknown or disabled tool', tool_error('llms_txt_update', ['intro' => 'x']));
    update_option('site_mcp_groups', array_keys(Site_MCP_Tools::GROUPS));
    $admin = get_current_user_id();
    wp_set_current_user(wp_insert_user(['user_login' => 'llms-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']));
    assert_contains('Unknown or disabled tool', tool_error('llms_txt_update', ['intro' => 'x']));
    wp_set_current_user($admin);
    assert_contains('> Yarn dyed by hand', http('GET', 'llms.txt')['body'], 'Nothing changed');
});
