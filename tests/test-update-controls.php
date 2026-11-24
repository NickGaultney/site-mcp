<?php
/* What clients and their Claude can change about the nightly update run: exclusions, the run time, and holds. */

/** Runs tonight's run (a dry run unless live mode is on) to the end and returns updates_status's last run. */
function run_tonight()
{
    return live_run();
}

/** The reason an item was left out of a run, or null if it wasn't. */
function skip_reason_of(array $run, $item)
{
    return array_column($run['skipped'], 'reason', 'item')[$item] ?? null;
}

/** Activity log rows for one tool, newest first. */
function tool_log($name)
{
    return array_values(array_filter(tool('activity_log', ['limit' => 200]), fn ($row) => $row['tool'] === $name));
}

/** Minutes after midnight of a "Y-m-d H:i" site-local time from updates_status. */
function minutes_of($text)
{
    $time = new DateTimeImmutable($text, wp_timezone());
    return (int) $time->format('H') * 60 + (int) $time->format('i');
}

test('the run time can be changed, and the per-site offset still applies', function () {
    $offset = tool('updates_status')['schedule']['offset_minutes'];
    $time = wp_date('H:i', time() + 6 * HOUR_IN_SECONDS); // Hours away, so tonight's audits haven't started.

    $result = tool('updates_set_time', ['time' => $time]);
    assert_same($time, $result['schedule']['time']);
    $status = tool('updates_status');
    assert_same([$time, $offset], [$status['schedule']['time'], $status['schedule']['offset_minutes']]);
    $next = $status['schedule']['next_run'];
    assert_same((minutes_of($time) + $offset) % (24 * 60), minutes_of($next), "Next run at $next is $time plus $offset minutes");
    $at = (new DateTimeImmutable($next, wp_timezone()))->getTimestamp();
    assert_same($at, wp_next_scheduled('site_mcp_updates_nightly', [$at]), 'WP-Cron has the run at the new time');
    assert_same($at + 2 * HOUR_IN_SECONDS, wp_next_scheduled('site_mcp_audits_nightly'), 'The nightly audits follow two hours later');
    assert_contains($time, tool_log('updates_set_time')[0]['args']);

    assert_same('07:05', tool('updates_set_time', ['time' => '7:05'])['schedule']['time']);
    assert_contains('HH:MM', tool_error('updates_set_time', ['time' => '25:00']));
    assert_contains('HH:MM', tool_error('updates_set_time', ['time' => 'midnight']));
    assert_same('07:05', tool('updates_status')['schedule']['time'], 'A bad time changes nothing');
});

test('an excluded plugin is left out of the run until the exclusion is removed', function () {
    publish_plugin('fixture-conflict', '1.0');
    install_plugin('fixture-conflict', '1.0');
    publish_plugin('fixture-conflict', '2.0');
    plugin_updates();
    $file = 'fixture-conflict/fixture-conflict.php';

    $result = tool('updates_exclude', ['item' => 'fixture-conflict', 'note' => 'Clashes with our booking form']);
    assert_contains('Fixture Conflict', $result['message']);
    $excluded = array_column(tool('updates_status')['excluded'], null, 'item');
    assert_same(['plugin', 'Fixture Conflict', 'Clashes with our booking form'], [$excluded[$file]['kind'], $excluded[$file]['name'], $excluded[$file]['note']]);
    assert_contains('Clashes with our booking form', tool_log('updates_exclude')[0]['args'] ?? '', 'The change is in the activity log');

    $run = run_tonight();
    assert_true(!in_array($file, array_column($run['items'], 'item'), true), 'Not on the list');
    assert_contains('Excluded from the nightly updates', (string) skip_reason_of($run, $file));
    assert_contains('Clashes with our booking form', (string) skip_reason_of($run, $file));

    tool('updates_exclude', ['item' => $file, 'exclude' => false]);
    assert_same([], tool('updates_status')['excluded']);
    $run = run_tonight();
    assert_same('would_update', run_item($run, $file)['status'], 'Back on the list');
});

test('a theme can be excluded too, and an item that is not installed is refused', function () {
    publish_theme('twentytwentyfive', '99.0');
    theme_updates();
    tool('updates_exclude', ['item' => 'twentytwentyfive']);
    $run = run_tonight();
    assert_contains('Excluded from the nightly updates', (string) skip_reason_of($run, 'twentytwentyfive'));

    assert_contains('No plugin or theme called fixture-nowhere', tool_error('updates_exclude', ['item' => 'fixture-nowhere']));
    assert_contains('never updated by the nightly run', tool_error('updates_exclude', ['item' => 'site-mcp']));
    assert_contains("isn't excluded", tool_error('updates_exclude', ['item' => 'fixture-nowhere', 'exclude' => false]));
    tool('updates_exclude', ['item' => 'twentytwentyfive', 'exclude' => false]);
    assert_same('would_update', run_item(run_tonight(), 'twentytwentyfive')['status']);
});

/** The hold of an item, as updates_status shows it, or null. */
function hold_of($file)
{
    return array_column(tool('updates_status')['held'], null, 'item')[$file] ?? null;
}

test('a hold cleared with updates_clear_hold is tried again in the next run', function () {
    live_updates();
    foreach (['fixture-stuck' => 'stuck_signup', 'fixture-newer' => 'newer_signup'] as $slug => $shortcode) {
        publish_plugin($slug, '1.0', signup($shortcode));
        install_plugin($slug, '1.0');
        publish_plugin($slug, '2.0'); // Drops the shortcode, so the layout check fails.
    }
    // One page with both, since the layout check looks at the newest page.
    shortcode_page('Signups', '<!-- wp:shortcode -->[stuck_signup]<!-- /wp:shortcode --><!-- wp:shortcode -->[newer_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-stuck/fixture-stuck.php';
    foreach ([1, 2, 3] as $night) {
        assert_same('rolled_back', run_item(run_tonight(), $file)['status'], "Night $night");
    }
    assert_same(3, hold_of($file)['attempts'], 'Held for good');
    assert_contains('Held since', (string) skip_reason_of(run_tonight(), $file));

    $result = tool('updates_clear_hold', ['item' => $file]);
    assert_contains('Fixture Stuck', $result['message']);
    assert_same(null, hold_of($file));
    assert_true(hold_of('fixture-newer/fixture-newer.php') !== null, 'Other holds stay');
    assert_contains($file, tool_log('updates_clear_hold')[0]['args'], 'The change is in the activity log');

    $item = run_item(run_tonight(), $file);
    assert_same('rolled_back', $item['status'], 'Tried again');
    assert_contains('it has failed 1 of 3 tries', $item['message'], 'Its tries start again');
    assert_contains("isn't held", tool_error('updates_clear_hold', ['item' => 'fixture-ok/fixture-ok.php']));
});

test('an item held for good is tried again when a newer version than the one that failed comes out', function () {
    $file = 'fixture-newer/fixture-newer.php';
    assert_same(['2.0', 3], [hold_of($file)['version'], hold_of($file)['attempts']], 'Held for good after failing at 2.0');

    publish_plugin('fixture-newer', '2.1'); // Still broken.
    plugin_updates();
    $run = run_tonight();

    $item = run_item($run, $file);
    assert_same(['rolled_back', '2.1'], [$item['status'], $item['to']], 'Tried at 2.1');
    assert_contains('it has failed 1 of 3 tries', $item['message'], 'Its tries start again for the new version');
    assert_same(['2.1', 1], [hold_of($file)['version'], hold_of($file)['attempts']]);
    assert_contains('Fixture Newer 2.1 is out', implode("\n", array_column(run_log(), 'message')));
});

test("clearing a hold keeps holds the run wrote in the meantime", function () {
    global $wpdb;
    $file = 'fixture-newer/fixture-newer.php';
    $holds = get_option('site_mcp_updates_holds'); // Read here, so this process has its own copy.
    assert_true(isset($holds[$file]));
    // Meanwhile the run, in another request, holds another plugin.
    $theirs = $holds + ['fixture-other/fixture-other.php' => ['kind' => 'plugin', 'item' => 'fixture-other/fixture-other.php', 'name' => 'Fixture Other', 'version' => '2.0', 'since' => time(), 'last' => time(), 'attempts' => 1, 'message' => 'Broke the home page.']];
    $wpdb->update($wpdb->options, ['option_value' => serialize($theirs)], ['option_name' => 'site_mcp_updates_holds']);

    tool('updates_clear_hold', ['item' => $file]);

    $held = array_column(tool('updates_status')['held'], 'item');
    assert_true(!in_array($file, $held, true), 'Cleared');
    assert_contains('fixture-other/fixture-other.php', $held, "The run's new hold is kept");
    live_updates(false);
});

test('the run time can be changed on Settings → Site MCP', function () {
    $page = admin_http('GET', 'wp-admin/options-general.php?page=site-mcp')['body'];
    assert_contains('name="updates_time"', $page);

    $response = admin_post('site_mcp_updates_time', ['updates_time' => '01:15']);
    assert_same(302, $response['status']);
    wp_cache_flush();
    assert_same('01:15', tool('updates_status')['schedule']['time']);
});
