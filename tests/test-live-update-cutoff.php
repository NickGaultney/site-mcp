<?php
/* A live update run whose worker really dies part-way through an item: the lock is taken over, the plugin put back, and the item given up on after three tries. */

load_everywhere(__DIR__ . '/fixtures/die-mid-update.php');

/** How many times the site's worker has died part-way through an update. */
function deaths()
{
    clearstatcache();
    return is_file(SITE_MCP_TESTS_UPDATES . 'died') ? strlen(file_get_contents(SITE_MCP_TESTS_UPDATES . 'died')) : 0;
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

    run_to_items();
    assert_same('pending', Site_MCP_Updates::run()['items'][0]['status']);

    for ($try = 1; $try <= 3; $try++) {
        carry_on(); // The site's worker dies part-way through the update (after a later try has put the files back first).
        wait_until(fn () => deaths() === $try, "Try $try was cut off");
        $item = Site_MCP_Updates::run()['items'][0];
        assert_same(['started', $try], [$item['status'], $item['undo']['updates']], "Try $try was cut off");
        assert_true(file_exists(ABSPATH . '.maintenance'), "Try $try died mid-update, with maintenance mode on");
        assert_same(503, http('GET', '')['status'], 'So visitors get the maintenance page for now');

        Site_MCP_Updates::work();
        carry_on();
        assert_same($try, Site_MCP_Updates::run()['items'][0]['undo']['updates'], 'Nothing takes the run over while the dead worker\'s lock is fresh');

        minutes_pass(16);
    }
    assert_same(200, http('GET', '')['status'], 'WordPress ignores maintenance mode after ten minutes');

    carry_on(); // Takes the stuck lock over, puts the plugin back and gives up on it.
    wait_for_run();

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
