<?php
/* WordPress updates whose worker dies part-way: one that breaks every request is put back by the hub through recover.php (which runs without WordPress), and one that works is tried again, after letting go of WordPress's own update lock. */

load_everywhere(__DIR__ . '/fixtures/die-mid-update.php');

function hub_site()
{
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    assert_same(1, count($fleet), 'one registration');
    return $fleet[0];
}

/** Registers the site with the hub and has the maintainer approve it. */
function connected()
{
    if (!hub_admin('GET', '/v1/admin/fleet')) {
        run_cron('site_mcp_hub_sync');
        hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/approve', ['approved' => true]);
        run_cron('site_mcp_health_check');
    }
}

/** The hub's wake-up, sent straight to the site (with its wake key), so a long one isn't cut short by the hub's admin API. */
function tick_now()
{
    wp_cache_flush();
    delete_option('site_mcp_tick');
    return http('POST', '?rest_route=/site-mcp/v1/tick', ['json' => ['key' => get_option('site_mcp_hub')['wake_key']], 'timeout' => 120]);
}

/** Has the hub call the site's recover.php now, as it does when a site with a run going stops answering. Returns the script's answer. */
function hub_recover()
{
    return hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/recover');
}

function core_version()
{
    clearstatcache();
    require ABSPATH . WPINC . '/version.php';
    return $wp_version;
}

test('a WordPress update that breaks every request, whose worker died after installing it, is put back by the hub without WordPress', function () {
    connected();
    live_updates();
    $from = core_version();
    $settings = md5_file(ABSPATH . 'wp-settings.php');
    publish_core('7.1.99', ['wp-settings.php' => "<?php\nthrow new Error('Broken WordPress');\n", 'wp-includes/fixture-core-new.php' => "<?php\n"]);
    run_to_items();
    assert_same('idle', hub_recover()['status'], 'Safe to call when nothing is being updated (the run is only about to start on WordPress)');

    touch(SITE_MCP_TESTS_UPDATES . 'die-mid-core');
    carry_on(); // The worker dies once 7.1.99's files are in place.
    wait_until(fn () => deaths() === 1, 'The worker died');
    unlink(SITE_MCP_TESTS_UPDATES . 'die-mid-core');
    assert_same('7.1.99', core_version());
    assert_same(500, http('GET', '')['status'], 'Every request crashes');
    assert_same(500, tick_now()['status'], 'the hub\'s wake-ups too');

    $script = 'wp-content/plugins/site-mcp/recover.php';
    assert_same(405, http('GET', $script)['status'], 'The script only takes a POST');
    assert_same(401, http('POST', $script, ['json' => ['key' => 'guess']])['status'], 'and only with the wake key');
    assert_same(401, http('POST', $script, ['json' => []])['status']);
    assert_same('', http('GET', 'wp-content/plugins/.site-mcp-recover.php')['body'], 'Its pointer to the note prints nothing over the web');
    $busy = hub_recover();
    assert_same('busy', $busy['status'], 'While the run may still be working on it, the script leaves it alone: ' . wp_json_encode($busy));
    assert_same('7.1.99', core_version());

    minutes_pass(16);
    $restored = hub_recover();
    assert_same(['restored', 'wordpress', 'WordPress'], [$restored['status'], $restored['item'], $restored['name']], wp_json_encode($restored));
    assert_same($from, core_version(), 'The old WordPress is back');
    assert_same($settings, md5_file(ABSPATH . 'wp-settings.php'));
    assert_true(!file_exists(ABSPATH . WPINC . '/fixture-core-new.php'), 'The file the update added is gone');
    assert_same(200, http('GET', '')['status'], 'The site serves pages again');
    assert_same(true, hub_recover()['before'] ?? null, 'Called again, it does nothing more');

    // The run carries on: it doesn't try the update again tonight.
    assert_same(200, tick_now()['status']);
    $run = wait_for_run();
    $item = run_item($run, 'wordpress');
    assert_same('failed', $item['status'], $item['message']);
    assert_contains("The site stopped answering while WordPress was being updated, so the hub had it put back to $from. It was put back to $from.", $item['message']);
    assert_contains('wordpress', array_column(tool('updates_status')['held'], 'item'), 'It is held');
    assert_same($from, core_version());
    assert_same(200, http('GET', '')['status']);
    assert_same(false, (bool) get_option('core_updater.lock'), "WordPress's update lock is let go");
    assert_same('idle', hub_recover()['status'], 'Nothing is being updated any more');
});

test('a WordPress update whose worker died after installing it is tried again, letting go of the lock the dead worker left', function () {
    $from = core_version();
    publish_core('7.1.100', ['wp-includes/fixture-core-newer.php' => "<?php\n"]);
    run_to_items();

    touch(SITE_MCP_TESTS_UPDATES . 'die-mid-core');
    carry_on();
    wait_until(fn () => deaths() === 2, 'The worker died');
    unlink(SITE_MCP_TESTS_UPDATES . 'die-mid-core');
    wp_cache_flush();
    assert_true((bool) get_option('core_updater.lock'), 'The dead worker left WordPress\'s update lock');
    minutes_pass(16);

    assert_same(200, tick_now()['status']);
    $run = wait_for_run();
    $item = run_item($run, 'wordpress');
    assert_same('updated', $item['status'], $item['message']);
    assert_contains("Updated WordPress from $from to 7.1.100. The layout check passes.", $item['message']);
    assert_same('7.1.100', core_version());
    wp_cache_flush();
    assert_same(false, (bool) get_option('core_updater.lock'));
});
