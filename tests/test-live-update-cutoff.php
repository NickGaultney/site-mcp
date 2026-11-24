<?php
/* A live update run whose worker really dies part-way through an item: the lock is taken over, the plugin put back, and the item given up on after three tries. */

load_everywhere(__DIR__ . '/fixtures/die-mid-update.php');

/** Time passes for the run's lock and the maintenance file, as if the worker had died $minutes ago. */
function minutes_pass($minutes)
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value = option_value - %d WHERE option_name = %s", $minutes * MINUTE_IN_SECONDS, Site_MCP_Updates::LOCK));
    if (file_exists(ABSPATH . '.maintenance')) {
        file_put_contents(ABSPATH . '.maintenance', '<?php $upgrading = ' . (time() - $minutes * MINUTE_IN_SECONDS) . '; ?>');
    }
}

/** The run's request to itself to carry on, made by the site (as WP-Cron, the hub's wake-up or the run itself would). */
function carry_on()
{
    return http('POST', 'wp-json/site-mcp/v1/updates/continue', ['body' => ['key' => Site_MCP_Updates::run()['key']], 'timeout' => 120]);
}

test('a worker that dies part-way through an item is taken over later, and the item is put back and given up on after three tries', function () {
    live_updates();
    publish_plugin('fixture-dies', '1.0', signup('dies_signup'));
    install_plugin('fixture-dies', '1.0');
    publish_plugin('fixture-dies', '2.0', signup('dies_signup'));
    $page = shortcode_page('Dies', '<!-- wp:shortcode -->[dies_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-dies/fixture-dies.php';
    touch(SITE_MCP_TESTS_UPDATES . 'die-mid-update');

    // Up to the items in this process.
    hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 40 && Site_MCP_Updates::run()['steps']['fingerprint']['status'] !== 'done'; $i++) {
        Site_MCP_Updates::work();
    }
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();
    assert_same('pending', Site_MCP_Updates::run()['items'][0]['status']);

    for ($try = 1; $try <= 3; $try++) {
        carry_on(); // The site's worker dies part-way through the update.
        $item = Site_MCP_Updates::run()['items'][0];
        assert_same(['started', $try], [$item['status'], $item['attempts']], "Try $try was cut off");
        assert_true(file_exists(ABSPATH . '.maintenance'), "Try $try died mid-update, with maintenance mode on");
        assert_same(503, http('GET', '')['status'], 'So visitors get the maintenance page for now');

        Site_MCP_Updates::work();
        carry_on();
        assert_same($try, Site_MCP_Updates::run()['items'][0]['attempts'], 'Nothing takes the run over while the dead worker\'s lock is fresh');

        minutes_pass(16);
    }
    assert_same(200, http('GET', '')['status'], 'WordPress ignores maintenance mode after ten minutes');

    carry_on(); // Takes the stuck lock over, and gives up on the item.

    wp_cache_flush();
    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status'], wp_json_encode($run['steps']));
    $item = run_item($run, $file);
    assert_same('failed', $item['status']);
    assert_contains('Gave up on Fixture Dies: it was cut off part-way 3 times. It was put back to 1.0.', $item['message']);
    assert_same('1.0', plugin_version($file));
    assert_true(plugin_active($file), 'Switched on');
    assert_true(!file_exists(ABSPATH . '.maintenance'), 'Maintenance mode is off');
    assert_contains('Join our newsletter.', http('GET', ltrim($page, '/'))['body'], 'The page works');
    assert_same(1, array_column(tool('updates_status')['held'], 'attempts', 'item')[$file] ?? null, 'It is held');

    unlink(SITE_MCP_TESTS_UPDATES . 'die-mid-update');
    $next = live_run();
    assert_same('updated', run_item($next, $file)['status'], 'Tried again the next night, it goes through');
    assert_same('2.0', plugin_version($file));
});
