<?php
/* A live update split into pieces (copy, update, each page of the check, putting back, each page of the recheck), so a host that kills long requests doesn't use up an item's tries. */

load_everywhere(__DIR__ . '/fixtures/time-limit.php');

test('on a host that kills requests after 2 seconds, an item whose update and check take longer still finishes', function () {
    live_updates();
    publish_plugin('fixture-slow', '1.0', signup('slow_signup'));
    install_plugin('fixture-slow', '1.0');
    publish_plugin('fixture-slow', '2.0', signup('slow_signup'));
    $pages = [];
    foreach (['One', 'Two', 'Three', 'Four'] as $title) {
        $pages[shortcode_page("Slow $title", '<!-- wp:shortcode -->[slow_signup]<!-- /wp:shortcode -->')] = 'a test page';
    }
    add_filter('site_mcp_fingerprint_pages', fn () => $pages);
    plugin_updates();
    $file = 'fixture-slow/fixture-slow.php';
    run_to_items();

    file_put_contents(SITE_MCP_TESTS_UPDATES . 'slow-pages', '');
    file_put_contents(SITE_MCP_TESTS_UPDATES . 'time-limit', '2');
    carry_on(); // The site carries on by itself from here, one piece per request.
    $run = wait_for_run();

    assert_true(!file_exists(SITE_MCP_TESTS_UPDATES . 'killed'), 'No request was killed');
    assert_same('done', $run['status'], wp_json_encode($run['steps']));
    $item = run_item($run, $file);
    assert_same('updated', $item['status'], $item['message']);
    assert_same('Updated Fixture Slow from 1.0 to 2.0. The layout check passes.', $item['message']);
    assert_same('2.0', plugin_version($file));
});
