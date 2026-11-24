<?php
/* The layout check: fingerprints of the key pages, taken before a run and compared after each update. */

test('a baseline records the structure of each key page, and an unchanged site passes', function () {
    $baseline = Site_MCP_Fingerprint::capture();

    $home = $baseline['pages']['/'];
    assert_same(200, $home['status']);
    foreach (['header', 'nav', 'main', 'footer'] as $part) {
        assert_true($home[$part], "The home page has a $part");
    }
    foreach (['headings', 'links'] as $count) {
        assert_true($home[$count] > 0, "The home page has $count");
    }
    assert_true($home['text'] > 100, 'The home page has text');
    assert_true($home['js']['files'] > 0, 'The home page has scripts: ' . wp_json_encode($home['js']));
    assert_same([], $home['js']['broken']);
    assert_same([], $home['php']);
    assert_same([], $home['unrendered']);

    assert_same([], Site_MCP_Fingerprint::check($baseline));
});

test('pages are fetched as a logged-out visitor, with a cache-buster', function () {
    $log = wp_upload_dir()['basedir'] . '/fixture-requests.jsonl';
    publish_plugin('fixture-requests', '1.0', "add_action('template_redirect', fn () => file_put_contents(" . var_export($log, true) . ", wp_json_encode([\$_SERVER['REQUEST_URI'], is_user_logged_in()]) . \"\\n\", FILE_APPEND));");
    install_plugin('fixture-requests', '1.0');
    assert_true(is_user_logged_in(), 'The test itself is signed in');

    Site_MCP_Fingerprint::capture(['/', '/sample-page/']);
    Site_MCP_Fingerprint::capture(['/', '/sample-page/']);

    $requests = array_map(fn ($line) => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES));
    assert_same(4, count($requests), wp_json_encode($requests));
    $busters = [];
    foreach ($requests as [$uri, $logged_in]) {
        assert_same(false, $logged_in, "$uri was fetched logged out");
        parse_str((string) wp_parse_url($uri, PHP_URL_QUERY), $query);
        assert_true(!empty($query['site_mcp_nocache']), "$uri has a cache-buster");
        $busters[] = $query['site_mcp_nocache'];
    }
    assert_same(4, count(array_unique($busters)), 'A new cache-buster each time');
    deactivate_plugins('fixture-requests/fixture-requests.php');
});

/** The differences check() found, as "page signal" strings, for a short assertion. */
function flagged(array $differences)
{
    return array_map(fn ($d) => "{$d['page']} {$d['signal']}", $differences);
}

test('a shortcode left showing as text fails, naming the page and the signal', function () {
    publish_plugin('fixture-shortcode', '1.0', "add_shortcode('fixture_signup', fn () => '<p>Join our newsletter.</p>');");
    install_plugin('fixture-shortcode', '1.0');
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Newsletter', 'post_content' => '<!-- wp:shortcode -->[fixture_signup id=3]<!-- /wp:shortcode -->']);
    $page = wp_make_link_relative(get_permalink($id));
    $baseline = Site_MCP_Fingerprint::capture();
    assert_same([], $baseline['pages'][$page]['unrendered'], 'The shortcode works at first');

    deactivate_plugins('fixture-shortcode/fixture-shortcode.php');
    $differences = Site_MCP_Fingerprint::check($baseline);

    assert_same(["$page unrendered"], flagged($differences));
    assert_same([], $differences[0]['before']);
    assert_same(['[fixture_signup id=3]'], $differences[0]['after']);
    assert_contains($page, $differences[0]['message']);
    assert_contains('[fixture_signup id=3]', $differences[0]['message']);
});

test('small natural changes pass: one more post on the home page', function () {
    for ($i = 1; $i <= 4; $i++) {
        wp_insert_post(['post_status' => 'publish', 'post_title' => "Spring colours $i", 'post_content' => "<!-- wp:paragraph --><p>New skeins in batch $i, dyed this week.</p><!-- /wp:paragraph -->", 'post_date' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS * (10 - $i))]);
    }
    $baseline = Site_MCP_Fingerprint::capture();

    wp_insert_post(['post_status' => 'publish', 'post_title' => 'Autumn colours', 'post_content' => '<!-- wp:paragraph --><p>Rust, plum and moss, out now.</p><!-- /wp:paragraph -->']);
    $home = Site_MCP_Fingerprint::capture(['/'])['pages']['/'];
    assert_true($home['headings'] > $baseline['pages']['/']['headings'], 'The home page shows the new post');

    assert_same([], Site_MCP_Fingerprint::check($baseline));
});

test('a stylesheet that stops loading fails', function () {
    publish_plugin('fixture-styles', '1.0', "add_action('wp_enqueue_scripts', fn () => wp_enqueue_style('fixture-styles', plugins_url('style.css', __FILE__)));", ['style.css' => 'body { color: #222; }']);
    install_plugin('fixture-styles', '1.0');
    $baseline = Site_MCP_Fingerprint::capture();
    assert_same(['files' => 1, 'broken' => []], $baseline['pages']['/']['css'], 'The plugin\'s stylesheet loads');

    unlink(WP_PLUGIN_DIR . '/fixture-styles/style.css');
    $differences = Site_MCP_Fingerprint::check($baseline);

    assert_contains('/ css', flagged($differences));
    $home = array_values(array_filter($differences, fn ($d) => $d['page'] === '/'))[0];
    assert_same(['/wp-content/plugins/fixture-styles/style.css: 404'], $home['after']);
    assert_contains('fixture-styles/style.css', $home['message']);
    assert_same([], array_filter($differences, fn ($d) => $d['signal'] !== 'css'), 'Nothing else changed');
});

test('a PHP warning printed on the page fails', function () {
    $baseline = Site_MCP_Fingerprint::capture();
    publish_plugin('fixture-warning', '1.0', "add_action('wp_footer', function () { ini_set('display_errors', '1'); trigger_error('Fixture settings are missing', E_USER_WARNING); });");
    install_plugin('fixture-warning', '1.0');

    $differences = Site_MCP_Fingerprint::check($baseline);

    assert_contains('/ php', flagged($differences));
    $home = array_values(array_filter($differences, fn ($d) => $d['page'] === '/' && $d['signal'] === 'php'))[0];
    assert_same(1, count($home['after']));
    assert_contains('Warning: Fixture settings are missing in', $home['after'][0]);
    deactivate_plugins('fixture-warning/fixture-warning.php');
});

test('a missing footer fails', function () {
    $baseline = Site_MCP_Fingerprint::capture();
    publish_plugin('fixture-no-footer', '1.0', "add_filter('render_block', fn (\$html, \$block) => \$block['blockName'] === 'core/template-part' && (\$block['attrs']['slug'] ?? '') === 'footer' ? '' : \$html, 10, 2);");
    install_plugin('fixture-no-footer', '1.0');

    $differences = Site_MCP_Fingerprint::check($baseline);

    $footer = array_values(array_filter($differences, fn ($d) => $d['page'] === '/' && $d['signal'] === 'footer'));
    assert_same(1, count($footer), wp_json_encode($differences));
    assert_same([true, false], [$footer[0]['before'], $footer[0]['after']]);
    assert_contains('footer is missing on /', $footer[0]['message']);
});

test('the key pages are the check pages, the 5 most-visited pages, the cart, the checkout and a form page', function () {
    $page = fn ($title, $content = '') => wp_make_link_relative(get_permalink(wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content])));
    $cart = $page('Cart', '[fluent_cart_cart]');
    $checkout = $page('Checkout', '[fluent_cart_checkout]');
    update_option('fluent_cart_store_settings', ['cart_page_id' => url_to_postid($cart), 'checkout_page_id' => url_to_postid($checkout)]);
    $contact = $page('Contact us', '<!-- wp:fluentfom/guten-block {"formId":"3"} /-->');
    $visited = [];
    foreach (['Patterns', 'Kits', 'Workshops', 'About', 'Stockists', 'Gift cards'] as $i => $title) {
        $visited[$title] = $page($title);
    }
    $page('Newest page');
    // Visits: Gift cards most, then Kits, Patterns, ..., About least (left out of the top 5). A 404 never counts.
    global $wpdb;
    $views = ['Gift cards' => 9, 'Kits' => 8, 'Patterns' => 7, 'Workshops' => 6, 'Stockists' => 5, 'About' => 1];
    foreach ($views as $title => $n) {
        for ($i = 0; $i < $n; $i++) {
            $wpdb->insert(Site_MCP_Analytics::table(), ['created' => current_time('mysql', true), 'day' => wp_date('Y-m-d'), 'visitor' => "v$title$i", 'type' => 'pageview', 'path' => $visited[$title]]);
        }
    }
    for ($i = 0; $i < 20; $i++) {
        $wpdb->insert(Site_MCP_Analytics::table(), ['created' => current_time('mysql', true), 'day' => wp_date('Y-m-d'), 'visitor' => "nf$i", 'type' => 'pageview', 'path' => '/old-shop/', 'label' => '404']);
    }

    $pages = Site_MCP_Fingerprint::pages();

    $checked = Site_MCP_Code::theme()->check_paths();
    foreach ($checked as $path) {
        if ($path === '/wp-admin/') {
            assert_true(!isset($pages[$path]), 'The admin is left out: a logged-out visitor only sees the login page');
        } else {
            assert_true(isset($pages[$path]), "$path (a check page) is a key page");
        }
    }
    foreach (['Gift cards', 'Kits', 'Patterns', 'Workshops', 'Stockists'] as $title) {
        assert_true(isset($pages[$visited[$title]]), "$title is one of the most visited");
        assert_same('one of the 5 most-visited pages', $pages[$visited[$title]]);
    }
    assert_true(!isset($pages[$visited['About']]), 'Only the top 5');
    assert_true(!isset($pages['/old-shop/']), 'Pages that were not found are left out');
    assert_same('the cart', $pages[$cart]);
    assert_same('the checkout', $pages[$checkout]);
    assert_same('a page with a form', $pages[$contact]);
    assert_same(count($checked) - 1 + 5 + 3, count($pages));
});
