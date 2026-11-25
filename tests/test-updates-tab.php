<?php
/* The Updates tab on Site Check: the last run, holds, exclusions and the run time, and the "updates" audit section behind its score. */

const UPDATES_TAB = 'wp-admin/admin.php?page=site-mcp-check&tab=updates';

/** The Updates tab as the signed-in administrator sees it. */
function updates_tab()
{
    $page = admin_http('GET', UPDATES_TAB);
    assert_same(200, $page['status']);
    return $page['body'];
}

test('the Updates tab shows when the run is next, before it has ever run', function () {
    $status = tool('updates_status');
    $page = updates_tab();
    assert_contains('aria-current="page">Updates</a>', $page);
    $schedule = page_text($page, 'smcpc-updates-schedule');
    assert_contains('On', $schedule);
    assert_contains('Every night at 03:00 site time (' . $status['schedule']['timezone'] . "), plus this site's {$status['schedule']['offset_minutes']} minutes: next at {$status['schedule']['next_run']}.", $schedule);
    assert_contains('dry run', $schedule, 'Says the runs change nothing yet');
    assert_contains('No update run yet.', page_text($page, 'smcpc-updates-last-run'));
    assert_contains('Nothing is held.', page_text($page, 'smcpc-updates-held'));
    assert_contains('Nothing is excluded.', page_text($page, 'smcpc-updates-excluded'));
});

/** A live run that updates fixture-ok, puts fixture-shortcode back (its v2 forgets its shortcode) so it's held, and leaves out fixture-kept, which is excluded. */
function run_with_a_rollback()
{
    live_updates();
    publish_plugin('fixture-ok', '1.0');
    install_plugin('fixture-ok', '1.0');
    publish_plugin('fixture-ok', '2.0');
    publish_plugin('fixture-shortcode', '1.0', signup('fixture_signup'));
    install_plugin('fixture-shortcode', '1.0');
    publish_plugin('fixture-shortcode', '2.0');
    publish_plugin('fixture-kept', '1.0');
    install_plugin('fixture-kept', '1.0');
    publish_plugin('fixture-kept', '2.0');
    tool('updates_exclude', ['item' => 'fixture-kept', 'note' => 'Clashes with the booking form']);
    shortcode_page('Join us', '<!-- wp:shortcode -->[fixture_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $run = live_run();
    live_updates(false);
    return $run;
}

test('the tab shows the last run item by item, and what is held and why, as updates_status has them', function () {
    run_with_a_rollback();
    $status = tool('updates_status');
    $run = $status['last_run'];
    $page = updates_tab();

    $last = page_text($page, 'smcpc-updates-last-run');
    assert_contains("Nightly run, started {$run['started']}, finished {$run['finished']}", $last);
    assert_contains($run['message'], $last, "The run's summary");
    assert_contains('Fixture Ok 1.0 → 2.0 Updated', $last);
    $put_back = run_item($run, 'fixture-shortcode/fixture-shortcode.php');
    assert_contains('Fixture Shortcode 1.0 → 2.0 Put back', $last);
    assert_contains($put_back['message'], $last, 'Why it was put back');
    assert_same(1, count($run['skipped']));
    assert_contains('1 update left out Fixture Kept 1.0 → 2.0 ' . $run['skipped'][0]['reason'], $last, 'What was left out, and why');

    $hold = $status['held'][0];
    $held = page_text($page, 'smcpc-updates-held');
    assert_contains("Fixture Shortcode 2.0 Retried 0 of 3 times Held since {$hold['since']}, last tried {$hold['last_tried']}. {$hold['message']}", $held);
    assert_contains('Clear hold', $held);
});

/** An item's exclusion as updates_status shows it, or null. */
function excluded_entry($item)
{
    return array_column(tool('updates_status')['excluded'], null, 'item')[$item] ?? null;
}

/** The items updates_status lists as held. */
function held_items()
{
    return array_column(tool('updates_status')['held'], 'item');
}

/** The newest activity log row. */
function last_logged()
{
    return tool('activity_log', ['limit' => 1])[0];
}

test('a plugin or theme can be excluded from the tab with a note, and let back in', function () {
    publish_plugin('fixture-conflict', '1.0');
    install_plugin('fixture-conflict', '1.0');
    assert_contains('Fixture Conflict', page_text(updates_tab(), 'smcpc-exclude-item'), 'Installed plugins can be chosen');
    assert_true(!str_contains(page_text(updates_tab(), 'smcpc-exclude-item'), 'Site MCP'), "Site MCP isn't offered");

    $response = submit_form(UPDATES_TAB, 'smcpc-updates-exclude', ['item' => 'plugin:fixture-conflict/fixture-conflict.php', 'note' => 'Clashes with our booking form']);
    assert_same(302, $response['status']);
    assert_contains('tab=updates', $response['headers']['location']);
    wp_cache_flush();
    $entry = excluded_entry('fixture-conflict/fixture-conflict.php');
    assert_same(['plugin', 'Clashes with our booking form', wp_get_current_user()->display_name], [$entry['kind'], $entry['note'], $entry['by']]);
    $logged = last_logged();
    assert_same(['updates_exclude', 'ok'], [$logged['tool'], $logged['status']]);
    assert_contains('Site Check', $logged['args'], 'The activity log says it came from the page');

    $page = updates_tab();
    assert_contains('is excluded from the nightly updates', $page, 'The change is confirmed');
    assert_contains("Fixture Conflict Plugin Excluded since {$entry['since']} by {$entry['by']}. Clashes with our booking form", page_text($page, 'smcpc-updates-excluded'));
    assert_true(!str_contains(page_text($page, 'smcpc-exclude-item'), 'Fixture Conflict'), "What's excluded isn't offered again");

    submit_form(UPDATES_TAB, 'smcpc-excluded-fixture-conflictfixture-conflictphp');
    wp_cache_flush();
    assert_same(null, excluded_entry('fixture-conflict/fixture-conflict.php'), 'Removed');
    assert_contains('is back in the nightly updates', updates_tab());

    submit_form(UPDATES_TAB, 'smcpc-updates-exclude', ['item' => 'theme:twentytwentyfive']);
    wp_cache_flush();
    assert_same('theme', excluded_entry('twentytwentyfive')['kind'] ?? null, 'Themes too');
});

test('the run time can be changed from the tab, and a time that is not one is refused', function () {
    $response = submit_form(UPDATES_TAB, 'smcpc-updates-time', ['updates_time' => '01:15']);
    assert_same(302, $response['status']);
    wp_cache_flush();
    $schedule = tool('updates_status')['schedule'];
    assert_same('01:15', $schedule['time']);
    $page = updates_tab();
    assert_contains('The nightly updates now start at 01:15 site time', $page);
    assert_contains("Every night at 01:15 site time ({$schedule['timezone']}), plus this site's {$schedule['offset_minutes']} minutes: next at {$schedule['next_run']}.", page_text($page, 'smcpc-updates-schedule'));
    assert_contains('value="01:15"', $page);
    assert_same(['updates_set_time', 'ok'], [last_logged()['tool'], last_logged()['status']]);

    submit_form(UPDATES_TAB, 'smcpc-updates-time', ['updates_time' => '25:00']);
    assert_contains('Give the time as HH:MM', updates_tab(), 'The error is shown');
    wp_cache_flush();
    assert_same('01:15', tool('updates_status')['schedule']['time'], 'Nothing changed');
});

test('a hold can be cleared from the tab', function () {
    assert_true(held_items() === ['fixture-shortcode/fixture-shortcode.php'], 'Held by the earlier run: ' . wp_json_encode(held_items()));
    $response = submit_form(UPDATES_TAB, 'smcpc-held-fixture-shortcodefixture-shortcodephp');
    assert_same(302, $response['status']);
    wp_cache_flush();
    assert_same([], held_items());
    $page = updates_tab();
    assert_contains("Fixture Shortcode isn&#039;t held any more", $page);
    assert_contains('Nothing is held.', page_text($page, 'smcpc-updates-held'));
    assert_same(['updates_clear_hold', 'ok'], [last_logged()['tool'], last_logged()['status']]);
});

test('nothing done on the tab, nor the run behind it, emails anyone', function () {
    assert_same([], sent_mail());
});
