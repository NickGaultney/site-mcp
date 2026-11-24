<?php
/* Registering with the hub for status reporting (Settings → Site MCP, "Hub connection"). */

const SETTINGS = 'wp-admin/options-general.php?page=site-mcp';

function hub_card()
{
    return page_text(admin_http('GET', SETTINGS)['body'], 'smcp-hub');
}

/** Makes the hub unreachable for this process (or reachable again), as if it were down. */
function hub_down($down = true)
{
    static $block;
    $block ??= fn ($pre, $args, $url) => str_starts_with($url, SITE_MCP_TESTS_HUB) ? new WP_Error('http_request_failed', 'Connection refused') : $pre;
    $down ? add_filter('pre_http_request', $block, 5, 3) : remove_filter('pre_http_request', $block, 5);
}

function fleet()
{
    return hub_admin('GET', '/v1/admin/fleet');
}

test("if the hub can't be reached when Site MCP is installed, the card says so", function () {
    hub_down();
    run_cron('site_mcp_hub_sync'); // Scheduled on activation.
    hub_down(false);

    assert_same([], fleet());
    $card = hub_card();
    assert_contains("Can't reach the hub", $card);
    assert_contains('Connection refused', $card);
    assert_contains('tries again every hour', $card);
});

test('the hourly check registers the site once the hub is back, pending approval', function () {
    run_cron('site_mcp_health_check');

    $fleet = fleet();
    assert_same(1, count($fleet), 'one registration');
    assert_same(home_url('/'), $fleet[0]['url']);
    assert_same('Site MCP Tests', $fleet[0]['name']);
    assert_same(false, $fleet[0]['approved']);
    assert_same(SITE_MCP_VERSION, $fleet[0]['versions']['site_mcp']);
    assert_same($GLOBALS['wp_version'], $fleet[0]['versions']['wordpress']);

    $card = hub_card();
    assert_contains('Waiting for approval', $card);
    assert_contains($fleet[0]['id'], $card);
});

test('once the maintainer approves it, Check now shows it connected', function () {
    $id = fleet()[0]['id'];
    hub_admin('POST', "/v1/admin/fleet/$id/approve", ['approved' => true]);
    assert_contains('Waiting for approval', hub_card(), 'until the site checks again');

    $response = submit_form(SETTINGS, 'smcp-hub');
    assert_same(302, $response['status']);
    assert_contains('#smcp-hub', $response['headers']['location']);

    $card = hub_card();
    assert_contains('Connected', $card);
    assert_contains($id, $card);
    assert_same(1, count(fleet()), 'no second registration');
});

test('losing the hub later keeps the registration, and the next check reconnects', function () {
    $id = fleet()[0]['id'];
    hub_down();
    run_cron('site_mcp_health_check');
    hub_down(false);
    $card = hub_card();
    assert_contains("Can't reach the hub", $card);
    assert_contains($id, $card);

    run_cron('site_mcp_health_check');
    assert_contains('Connected', hub_card());
    assert_same([$id], array_column(fleet(), 'id'), 'still the same single registration');
});

test('sharing improvements on or off makes no difference to the hub connection', function () {
    $id = fleet()[0]['id'];
    submit_form(SETTINGS, 'smcp-share', ['share' => '1']);
    $sharing = hub_admin('GET', '/v1/admin/sites');
    assert_same(1, count($sharing), 'sharing registers on its own');
    assert_true($sharing[0]['id'] !== $id, 'with a different site ID');
    run_cron('site_mcp_health_check');
    assert_contains('Connected', hub_card());

    submit_form(SETTINGS, 'smcp-share', ['share' => null]);
    assert_contains('Off. Nothing is sent.', page_text(admin_http('GET', SETTINGS)['body'], 'smcp-share'));
    run_cron('site_mcp_health_check');
    assert_contains('Connected', hub_card());
    assert_same([$id], array_column(fleet(), 'id'));
});
