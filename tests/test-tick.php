<?php
/* The hub waking the site: the tick endpoint (site-mcp/v1/tick) and its wake key. */

load_everywhere(__DIR__ . '/fixtures/tick.php');

function tick($key)
{
    return http('POST', '?rest_route=/site-mcp/v1/tick', $key === null ? [] : ['json' => ['key' => $key]]);
}

/** Has the test hub wake the site now, as its scheduler does, and returns the site's answer. */
function hub_wake()
{
    $id = hub_admin('GET', '/v1/admin/fleet')[0]['id'];
    return hub_admin('POST', "/v1/admin/fleet/$id/wake")['reply'];
}

function option_now($name)
{
    wp_cache_flush();
    return get_option($name);
}

test('before the site has registered, the tick endpoint refuses every request', function () {
    foreach ([null, '', 'guess'] as $key) {
        $response = tick($key);
        assert_same(401, $response['status'], 'key ' . var_export($key, true));
    }
});

test('once registered, it accepts only the wake key the hub issued', function () {
    run_cron('site_mcp_hub_sync');
    $id = hub_admin('GET', '/v1/admin/fleet')[0]['id'];
    hub_admin('POST', "/v1/admin/fleet/$id/approve", ['approved' => true]);

    foreach ([null, '', 'guess', Site_MCP_Hub::token()] as $key) {
        assert_same(401, tick($key)['status'], 'key ' . var_export($key, true));
    }
    assert_same(false, option_now('site_mcp_tests_tick_work'), 'nothing ran for a refused tick');

    $reply = hub_wake();
    assert_same(true, $reply['ran']);
    assert_same(false, $reply['running']);
    assert_same(1, (int) option_now('site_mcp_tests_tick_work'), "Site MCP's own scheduled work ran once");
});

test('a tick runs the WP-Cron events that are due, as cron, and leaves the rest', function () {
    delete_option('site_mcp_tick'); // As if the last tick was long ago.
    wp_schedule_single_event(time() - 60, 'site_mcp_tests_tick_probe');
    wp_schedule_single_event(time() + 3600, 'site_mcp_tests_tick_later');

    $reply = hub_wake();
    assert_same(true, $reply['ran']);
    assert_true($reply['events'] >= 1, 'counts the events it ran');
    assert_same(true, option_now('site_mcp_tests_tick_probe')['cron'] ?? null, 'the due event ran, with wp_doing_cron()');
    wp_cache_flush();
    assert_same(false, wp_next_scheduled('site_mcp_tests_tick_probe'), 'and is no longer scheduled');
    assert_true((bool) wp_next_scheduled('site_mcp_tests_tick_later'), 'the event that is not due is left');
});

test('ticks closer together than half a minute run nothing', function () {
    wp_schedule_single_event(time() - 60, 'site_mcp_tests_tick_probe');
    $before = (int) option_now('site_mcp_tests_tick_work');

    $reply = hub_wake();
    assert_same(false, $reply['ran']);
    assert_same($before, (int) option_now('site_mcp_tests_tick_work'));
    wp_cache_flush();
    assert_true((bool) wp_next_scheduled('site_mcp_tests_tick_probe'), 'the due event waits for the next tick');
});

test('the answer tells the hub when a run is in progress', function () {
    delete_option('site_mcp_tick');
    update_option('site_mcp_tests_tick_running', 1);
    assert_same(true, hub_wake()['running']);
    $id = hub_admin('GET', '/v1/admin/fleet')[0]['id'];
    assert_same(true, hub_admin('POST', "/v1/admin/fleet/$id/wake")['running'], 'even when the tick is too soon to run anything');
});

test('a site registered before wake keys gets one at its next hourly check', function () {
    $state = get_option('site_mcp_hub');
    unset($state['wake_key']);
    update_option('site_mcp_hub', $state, false);
    delete_option('site_mcp_tick');

    run_cron('site_mcp_health_check');
    assert_same(true, hub_wake()['ran']);
});

test('a tick carries a stalled update run on, and tells the hub while one is in progress', function () {
    delete_option('site_mcp_tests_tick_running');
    $continues = hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time()); // Backs up, then its request to carry on is lost.
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();
    assert_same(1, count($continues));
    assert_same('running', Site_MCP_Updates::run()['status']);

    // While another request is working on the run, a tick leaves it alone but says it's going.
    add_option(Site_MCP_Updates::LOCK, time(), '', false);
    delete_option('site_mcp_tick');
    $reply = hub_wake();
    assert_same(true, $reply['running']);
    assert_same(['done', 'pending', 'pending', 'pending', 'pending'], array_column(Site_MCP_Updates::run()['steps'], 'status'));

    delete_option(Site_MCP_Updates::LOCK);
    delete_option('site_mcp_tick');
    $reply = hub_wake();
    assert_same('done', Site_MCP_Updates::run()['status'], 'the tick carried the run on to the end');
    assert_same(false, $reply['running']);
});
