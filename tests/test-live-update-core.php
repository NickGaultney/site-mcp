<?php
/* Live update runs for WordPress itself: checked like any item, put back from the run's own copy, or reported as needing restore once its database upgrade has run. */

/** WordPress's version and database version on disk, read fresh. */
function wordpress_on_disk()
{
    clearstatcache();
    require ABSPATH . WPINC . '/version.php';
    return [$wp_version, $wp_db_version];
}

/** The site's database version, read fresh. */
function database_version()
{
    global $wpdb;
    return (int) $wpdb->get_var("SELECT option_value FROM $wpdb->options WHERE option_name = 'db_version'");
}

test('a WordPress update that works is applied', function () {
    live_updates();
    [$from, $db] = wordpress_on_disk();
    assert_same('7.1.99', publish_core('7.1.99', ['wp-includes/fixture-core-new.php' => "<?php\n// Added in 7.1.99.\n"]));

    $run = live_run();

    $item = run_item($run, 'wordpress');
    assert_same(['core', 'WordPress', $from, '7.1.99'], [$item['kind'], $item['name'], $item['from'], $item['to']]);
    assert_same('updated', $item['status'], $item['message']);
    assert_same("Updated WordPress from $from to 7.1.99. The layout check passes.", $item['message']);
    assert_same(['7.1.99', $db], wordpress_on_disk());
    assert_true(is_file(ABSPATH . WPINC . '/fixture-core-new.php'), 'The new version added its file');
    assert_same(200, http('GET', '')['status']);
    assert_same(200, admin_http('GET', 'wp-admin/')['status'], "The admin works, with no database update waiting");
    assert_true(!file_exists(ABSPATH . '.maintenance'), 'Maintenance mode is off');
});

test('a WordPress update that breaks pages is put back from the copy set aside', function () {
    [, $db] = wordpress_on_disk();
    $loader = md5_file(ABSPATH . WPINC . '/template-loader.php');
    publish_core('7.1.100', ['wp-includes/template-loader.php' => "<?php\nthrow new Error('Broken WordPress');\n", 'wp-includes/fixture-core-newer.php' => "<?php\n"]);

    $run = live_run();

    $item = run_item($run, 'wordpress');
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_same('Updated WordPress from 7.1.99 to 7.1.100, but the layout check failed, so it was put back to 7.1.99.', explode(' It\'s held', $item['message'])[0]);
    assert_contains('/ status', array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']));
    assert_same([], $item['recheck']);
    assert_same(['7.1.99', $db], wordpress_on_disk());
    assert_same($loader, md5_file(ABSPATH . WPINC . '/template-loader.php'), 'Its files are as they were');
    assert_true(!file_exists(ABSPATH . WPINC . '/fixture-core-newer.php'), "The file the update added is gone");
    assert_true(is_file(ABSPATH . WPINC . '/fixture-core-new.php'), 'and the ones it had before are still there');
    assert_same(200, http('GET', '')['status']);
    assert_contains('wordpress', array_column(tool('updates_status')['held'], 'item'));
});

test('a major WordPress update that upgraded the database is put back, and reported as needing restore', function () {
    [, $db] = wordpress_on_disk();
    publish_core('8.0', ['wp-includes/template-loader.php' => "<?php\nthrow new Error('Broken WordPress');\n"], $db + 1);

    $run = live_run();

    $item = run_item($run, 'wordpress');
    assert_same('rolled_back_db', $item['status'], $item['message']);
    assert_contains('Updated WordPress from 7.1.99 to 8.0, but the layout check failed, so its files were put back to 7.1.99.', $item['message']);
    assert_contains("WordPress had already upgraded its database for 8.0 (database version $db to " . ($db + 1) . ')', $item['message']);
    assert_contains('needs restoring', $item['message']);
    assert_contains($run['backup'], $item['message'], 'It points to the backup');
    assert_same(['7.1.99', $db], wordpress_on_disk(), 'The old files are back');
    assert_same($db + 1, database_version(), 'The database stays upgraded: only the backup can undo that');
    assert_same(200, http('GET', '')['status']);
    assert_contains('1 rolled back (database may have changed)', $run['message']);
});
