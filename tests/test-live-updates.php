<?php
/* The nightly update run with live mode on: plugins updated one at a time, checked, and put back on their own when they break the site. */

/** Turns live mode on (or off) with the setting, as the maintainer would with `wp option patch`. */
function live_updates($on = true)
{
    $settings = (array) get_option('site_mcp_updates', []);
    $settings['live'] = $on;
    update_option('site_mcp_updates', $settings);
}

/** Runs tonight's update run to the end, in this process, and returns updates_status's last run. */
function live_run()
{
    hold_continues();
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 30 && Site_MCP_Updates::run()['status'] === 'running'; $i++) {
        Site_MCP_Updates::work();
    }
    release_continues();
    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status'], 'The run finished: ' . wp_json_encode($run['steps']));
    return $run;
}

/** The run's item for a plugin file. */
function run_item(array $run, $file)
{
    $items = array_column($run['items'], null, 'item');
    assert_true(isset($items[$file]), "$file is on the run's list: " . wp_json_encode(array_keys($items)));
    return $items[$file];
}

/** Activity log rows written by the update run, oldest first. */
function run_log()
{
    return array_reverse(array_values(array_filter(tool('activity_log', ['limit' => 200]), fn ($row) => $row['tool'] === 'updates_run')));
}

/** The version of a plugin on disk, read fresh. */
function plugin_version($file)
{
    clearstatcache();
    return get_file_data(WP_PLUGIN_DIR . "/$file", ['Version' => 'Version'])['Version'];
}

/** Whether a plugin is switched on, read fresh from the database. */
function plugin_active($file)
{
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('active_plugins', 'options');
    return in_array($file, (array) get_option('active_plugins', []), true);
}

/** A published page showing $content; returns its path. */
function shortcode_page($title, $content)
{
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content]);
    return wp_make_link_relative(get_permalink($id));
}

/** Code for a fixture plugin that adds shortcode $name, so a page shows whether it still works. */
function signup($name)
{
    return "add_shortcode('$name', fn () => '<p>Join our newsletter.</p>');";
}

test('the updater is a dry run until live mode is switched on', function () {
    assert_true(tool('updates_status')['dry_run'], 'Off by default');
    live_updates();
    assert_same(false, tool('updates_status')['dry_run'], 'The setting switches it on');
    live_updates(false);
    assert_true(tool('updates_status')['dry_run']);
});

test('a v2 that works is applied, and Site MCP is never updated', function () {
    publish_plugin('fixture-ok', '1.0', signup('ok_signup'));
    install_plugin('fixture-ok', '1.0');
    publish_plugin('fixture-ok', '2.0', signup('ok_signup') . "\n// Version 2.");
    $page = shortcode_page('Newsletter', '<!-- wp:shortcode -->[ok_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $mcp = md5_file(SITE_MCP_FILE);
    add_filter('site_transient_update_plugins', $offer = function ($updates) {
        // Site MCP's own update checker offers a new GitHub release like this.
        $updates->response['site-mcp/site-mcp.php'] = (object) ['slug' => 'site-mcp', 'plugin' => 'site-mcp/site-mcp.php', 'new_version' => '99.0', 'package' => 'https://github.com/NickGaultney/site-mcp/releases/download/v99.0/site-mcp.zip'];
        return $updates;
    });
    live_updates();

    $run = live_run();
    remove_filter('site_transient_update_plugins', $offer);

    assert_same(false, $run['dry_run']);
    $item = run_item($run, 'fixture-ok/fixture-ok.php');
    assert_same('updated', $item['status'], $item['message']);
    assert_same('Updated Fixture Ok from 1.0 to 2.0. The layout check passes.', $item['message']);
    assert_same([], $item['check']);
    assert_same('2.0', plugin_version('fixture-ok/fixture-ok.php'));
    assert_true(plugin_active('fixture-ok/fixture-ok.php'), 'Still switched on');
    assert_contains('Join our newsletter.', http('GET', ltrim($page, '/'))['body']);
    assert_contains('Site MCP', array_column($run['skipped'], 'reason', 'item')['site-mcp/site-mcp.php']);
    assert_same($mcp, md5_file(SITE_MCP_FILE), "Site MCP's files are untouched");
    assert_same([], tool('updates_status')['held']);
    assert_true(!file_exists(ABSPATH . '.maintenance'), 'Maintenance mode is off');
    assert_contains('1 updated', $run['message']);
});

test('a v2 that removes a shortcode is caught by the layout check, put back and held', function () {
    publish_plugin('fixture-shortcode', '1.0', signup('fixture_signup'));
    install_plugin('fixture-shortcode', '1.0');
    publish_plugin('fixture-shortcode', '2.0'); // Forgets its shortcode.
    $page = shortcode_page('Join us', '<!-- wp:shortcode -->[fixture_signup id=3]<!-- /wp:shortcode -->');
    plugin_updates();

    $run = live_run();

    $item = run_item($run, 'fixture-shortcode/fixture-shortcode.php');
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_same(["$page unrendered"], array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']), 'The check names the page and the part that changed');
    assert_same([], $item['recheck'], 'The site passes again once it is put back');
    assert_contains('Updated Fixture Shortcode from 1.0 to 2.0, but the layout check failed, so it was put back to 1.0.', $item['message']);
    assert_contains('held', $item['message']);
    assert_same('1.0', plugin_version('fixture-shortcode/fixture-shortcode.php'));
    assert_true(plugin_active('fixture-shortcode/fixture-shortcode.php'), 'Switched on again');
    assert_contains('Join our newsletter.', http('GET', ltrim($page, '/'))['body']);

    $held = array_column(tool('updates_status')['held'], null, 'item')['fixture-shortcode/fixture-shortcode.php'] ?? null;
    assert_true($held !== null, 'It is held');
    assert_same(['plugin', 'Fixture Shortcode', '2.0', 1], [$held['kind'], $held['name'], $held['version'], $held['attempts']]);
    $logged = array_column(array_filter(run_log(), fn ($row) => json_decode($row['args'], true)['run'] === $run['id']), 'message');
    assert_contains('[fixture_signup id=3]', implode("\n", $logged), 'The activity log says what the check found');
    assert_contains('1 rolled back', $run['message']);
});

test('a v2 that crashes PHP is put back and held, and the site is healthy afterwards', function () {
    publish_plugin('fixture-crash', '1.0');
    install_plugin('fixture-crash', '1.0');
    publish_plugin('fixture-crash', '2.0', 'fixture_crash_undefined_function();');
    plugin_updates();

    $run = live_run();

    $item = run_item($run, 'fixture-crash/fixture-crash.php');
    assert_same('rolled_back', $item['status'], $item['message']);
    $found = array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']);
    assert_contains('/ status', $found, 'The home page stopped answering 200: ' . wp_json_encode($found));
    assert_contains('/wp-admin/ status', $found, 'So did the admin, signed in');
    assert_same('1.0', plugin_version('fixture-crash/fixture-crash.php'));
    assert_true(plugin_active('fixture-crash/fixture-crash.php'), 'Switched on again');
    assert_same(200, http('GET', '')['status'], 'The home page works');
    assert_same(200, admin_http('GET', 'wp-admin/')['status'], 'The admin works');
    assert_true(!file_exists(ABSPATH . '.maintenance'), 'Maintenance mode is off');
    assert_contains('fixture-crash/fixture-crash.php', array_column(tool('updates_status')['held'], 'item'));
});

test('a v2 that changes the database is flagged "database may have changed" when it is put back', function () {
    publish_plugin('fixture-db', '1.0', signup('db_signup'));
    install_plugin('fixture-db', '1.0');
    // Version 2 migrates its data on the first request, and loses the shortcode.
    publish_plugin('fixture-db', '2.0', 'global $wpdb; if (get_option("fixture_db_version") !== "2") { $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}fixture_db_log (id INT)"); update_option("fixture_db_version", "2"); }');
    shortcode_page('Sign up', '<!-- wp:shortcode -->[db_signup]<!-- /wp:shortcode -->');
    plugin_updates();

    $run = live_run();

    $item = run_item($run, 'fixture-db/fixture-db.php');
    assert_same('rolled_back_db', $item['status'], $item['message']);
    assert_contains('may have changed the database', $item['message']);
    assert_contains($GLOBALS['wpdb']->prefix . 'fixture_db_log', $item['message'], 'It names the new table');
    assert_contains('fixture_db_version', $item['message'], 'and the new option');
    assert_contains($run['backup'], $item['message'], 'and points to the backup');
    assert_same('1.0', plugin_version('fixture-db/fixture-db.php'));
});
