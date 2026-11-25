<?php
/* A worker that dies while an update that crashes every request is in place: the run's own requests leave the item out, so the run puts it back by itself. */

load_everywhere(__DIR__ . '/fixtures/die-mid-update.php');

function hub_site()
{
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    assert_same(1, count($fleet), 'one registration');
    return $fleet[0];
}

/** Registers the site with the hub and has the maintainer approve it, so the hub can wake it. */
function connected()
{
    if (!hub_admin('GET', '/v1/admin/fleet')) {
        run_cron('site_mcp_hub_sync');
        hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/approve', ['approved' => true]);
        run_cron('site_mcp_health_check');
    }
}

/** Has the test hub wake the site now, as it does every minute while a run is going. Returns the site's answer. */
function hub_wake()
{
    delete_option('site_mcp_tick');
    return hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/wake');
}

test('a plugin update that crashes every request, whose worker died after installing it, is put back by the next wake-up, and held', function () {
    connected();
    live_updates();
    publish_plugin('fixture-dies', '1.0', signup('dies_signup'));
    install_plugin('fixture-dies', '1.0');
    publish_plugin('fixture-dies', '2.0', "throw new Error('Broken on every request');");
    $page = shortcode_page('Dies', '<!-- wp:shortcode -->[dies_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-dies/fixture-dies.php';
    run_to_items();

    touch(SITE_MCP_TESTS_UPDATES . 'die-mid-update');
    carry_on(); // The worker dies once version 2's files are in place.
    unlink(SITE_MCP_TESTS_UPDATES . 'die-mid-update');
    assert_same(503, http('GET', '')['status'], 'Maintenance mode for now');
    assert_true(file_exists(WPMU_PLUGIN_DIR . '/site-mcp-updates.php'), 'While version 2 may be in place, Site MCP keeps a must-use loader');
    minutes_pass(16);

    // Everyone else still gets the site as it is: the plugin isn't left out for them.
    assert_same(500, http('GET', '')['status'], 'Version 2 crashes every page');
    assert_same(500, admin_http('GET', 'wp-admin/')['status'], 'and the admin');
    assert_same(500, http('POST', '?rest_route=/site-mcp/v1/tick', ['json' => ['key' => 'guess']])['status'], 'and a wake-up without the key');
    assert_same(500, http('POST', 'wp-json/site-mcp/v1/updates/continue', ['body' => ['key' => 'guess']])['status'], 'and a request to carry on without the run\'s key');

    $wake = hub_wake();
    assert_same(true, $wake['woken'] ?? null, 'The hub\'s wake-up gets an answer: ' . wp_json_encode($wake));
    $run = wait_for_run();

    assert_same('done', $run['status'], wp_json_encode($run['steps']));
    $item = run_item($run, $file);
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_contains('Updated Fixture Dies from 1.0 to 2.0, but the layout check failed, so it was put back to 1.0.', $item['message']);
    assert_contains("It's held", $item['message']);
    assert_same('1.0', plugin_version($file));
    assert_true(plugin_active($file), 'Switched on');
    assert_same(200, http('GET', '')['status'], 'The site serves pages again');
    assert_contains('Join our newsletter.', http('GET', ltrim($page, '/'))['body']);
    assert_true(!file_exists(ABSPATH . '.maintenance'), 'Maintenance mode is off');
    assert_true(!file_exists(WPMU_PLUGIN_DIR . '/site-mcp-updates.php'), 'Site MCP has removed its must-use loader');
    assert_true(!file_exists(Site_MCP_Backup::dir() . '/undo/in-progress.php'), 'and the note for recover.php');
});

test('a request to carry on that dies loading a crashing update part-way through the item is followed by one that leaves it out', function () {
    publish_plugin('fixture-crash', '1.0', signup('crash_signup'));
    install_plugin('fixture-crash', '1.0');
    publish_plugin('fixture-crash', '2.0', "throw new Error('Broken on every request');");
    shortcode_page('Crash', '<!-- wp:shortcode -->[crash_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-crash/fixture-crash.php';
    run_to_items();

    // This process updates it, and the request ends between pieces, before the check.
    hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    for ($i = 0; $i < 10 && (Site_MCP_Updates::run()['items'][0]['undo']['phase'] ?? '') !== 'check'; $i++) {
        Site_MCP_Updates::work();
    }
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();
    assert_same('2.0', plugin_version($file));

    assert_same(500, carry_on()['status'], 'The first request to carry on loads version 2, which crashes it');
    assert_same(500, http('GET', '')['status'], 'and so do pages');
    assert_same(204, carry_on()['status'], 'The next leaves the plugin out');
    $run = wait_for_run();

    $item = run_item($run, $file);
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_same('1.0', plugin_version($file));
    assert_same(200, http('GET', '')['status']);
    assert_true(!file_exists(WPMU_PLUGIN_DIR . '/site-mcp-updates.php'), 'The loader is gone');
});

test('a theme update that crashes every request, whose worker died after installing it, is put back by the next wake-up', function () {
    foreach (['fixture-dies', 'fixture-crash'] as $held) {
        tool('updates_exclude', ['item' => $held]); // Held from the tests before; not part of this one.
    }
    $page = "<!doctype html><html><body><header>Shop</header><main><h1>Welcome</h1><p>Hand-dyed yarn.</p></main><footer>Thanks</footer></body></html>";
    publish_theme('fixture-theme-dies', '1.0', ['index.php' => "<?php ?>$page"]);
    install_theme('fixture-theme-dies', '1.0');
    publish_theme('fixture-theme-dies', '2.0', ['index.php' => "<?php ?>$page", 'functions.php' => "<?php\nthrow new Error('Broken theme');\n"]);
    theme_updates();
    run_to_items();

    touch(SITE_MCP_TESTS_UPDATES . 'die-mid-update');
    carry_on();
    unlink(SITE_MCP_TESTS_UPDATES . 'die-mid-update');
    minutes_pass(16);
    assert_same(500, http('GET', '')['status'], 'Version 2 crashes every page');
    assert_same(500, http('POST', '?rest_route=/site-mcp/v1/tick', ['json' => ['key' => 'guess']])['status'], 'and a wake-up without the key');

    $wake = hub_wake();
    assert_same(true, $wake['woken'] ?? null, wp_json_encode($wake));
    $run = wait_for_run();

    $item = run_item($run, 'fixture-theme-dies');
    assert_same('rolled_back', $item['status'], $item['message']);
    wp_clean_themes_cache();
    assert_same('1.0', wp_get_theme('fixture-theme-dies')->get('Version'));
    wp_cache_flush();
    assert_same('fixture-theme-dies', get_option('stylesheet'), 'Still the active theme');
    $home = http('GET', '');
    assert_same(200, $home['status']);
    assert_contains('Hand-dyed yarn.', $home['body']);
});
