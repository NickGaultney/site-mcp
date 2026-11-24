<?php
/* Live update runs for themes and translations, and WordPress's own auto-updates switched off while the run makes the updates. */

/** A classic theme's files: a page with header, nav, main and footer, or without the footer ($footer false). */
function fixture_theme($name, $version, $footer = true)
{
    $index = '<!doctype html><html><head><?php wp_head(); ?></head><body><header><nav><a href="/">Home</a></nav></header><main>'
        . '<?php while (have_posts()) { the_post(); the_title("<h1>", "</h1>"); the_content(); } ?></main>'
        . ($footer ? '<footer><p>Thanks for visiting.</p></footer>' : '') . '<?php wp_footer(); ?></body></html>';
    return ['style.css' => "/*\nTheme Name: $name\nVersion: $version\n*/\n", 'index.php' => $index];
}

/** The version of a theme on disk, read fresh. */
function theme_version($stylesheet)
{
    clearstatcache();
    return get_file_data(get_theme_root($stylesheet) . "/$stylesheet/style.css", ['Version' => 'Version'])['Version'];
}

test('a theme v2 that works is applied, and the site stays on it', function () {
    live_updates();
    publish_theme('fixture-shop', '1.0', fixture_theme('Fixture Shop', '1.0'));
    install_theme('fixture-shop', '1.0');
    publish_theme('fixture-shop', '2.0', fixture_theme('Fixture Shop', '2.0'));
    assert_same(['fixture-shop' => '2.0'], theme_updates());

    $run = live_run();

    $item = run_item($run, 'fixture-shop');
    assert_same('theme', $item['kind']);
    assert_same('updated', $item['status'], $item['message']);
    assert_same('Updated Fixture Shop from 1.0 to 2.0. The layout check passes.', $item['message']);
    assert_same('2.0', theme_version('fixture-shop'));
    wp_cache_flush();
    assert_same('fixture-shop', get_option('stylesheet'), 'Still the active theme');
    assert_contains('Thanks for visiting.', http('GET', '')['body']);
});

test('a theme v2 that drops the footer is caught by the layout check, put back and held', function () {
    publish_theme('fixture-shop', '3.0', fixture_theme('Fixture Shop', '3.0', false));
    assert_same(['fixture-shop' => '3.0'], theme_updates());

    $run = live_run();

    $item = run_item($run, 'fixture-shop');
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_contains('/ footer', array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']), 'The check names the page and the part that went');
    assert_same([], $item['recheck'], 'The site passes again once it is put back');
    assert_contains('Updated Fixture Shop from 2.0 to 3.0, but the layout check failed, so it was put back to 2.0.', $item['message']);
    assert_same('2.0', theme_version('fixture-shop'));
    wp_cache_flush();
    assert_same('fixture-shop', get_option('stylesheet'), 'Still the active theme');
    assert_contains('Thanks for visiting.', http('GET', '')['body']);
    assert_contains('fixture-shop', array_column(tool('updates_status')['held'], 'item'));
});

test('a translation update is made in the run, and one that breaks a page is put back and held', function () {
    // The site is in German: WordPress only takes a language it has a file for.
    wp_mkdir_p(WP_LANG_DIR);
    file_put_contents(WP_LANG_DIR . '/de_DE.l10n.php', "<?php return ['messages' => []];");
    update_option('WPLANG', 'de_DE');
    assert_same('de_DE', get_option('WPLANG'));
    publish_plugin('fixture-words', '1.0', "add_shortcode('fixture_words', fn () => '<p>' . __('Join our newsletter.', 'fixture-words') . '</p>');");
    install_plugin('fixture-words', '1.0');
    $page = ltrim(shortcode_page('Words', '<!-- wp:shortcode -->[fixture_words]<!-- /wp:shortcode -->'), '/');
    publish_translation('plugin', 'fixture-words', 'de_DE', '2026-11-01 10:00:00', ['Join our newsletter.' => 'Abonnieren Sie unseren Newsletter.']);
    plugin_updates();
    $id = 'plugin/fixture-words/de_DE';

    $run = live_run();

    $item = run_item($run, $id);
    assert_same(['translation', 'Fixture Words (de_DE translation)', '', '2026-11-01 10:00:00'], [$item['kind'], $item['name'], $item['from'], $item['to']]);
    assert_same('updated', $item['status'], $item['message']);
    assert_contains('Abonnieren Sie unseren Newsletter.', http('GET', $page)['body'], 'The page shows the translation');
    assert_true(!in_array($id, array_column(live_run()['items'], 'item'), true), "Once it's installed, the next run doesn't install it again");

    // The next one is broken: its PHP file fails when the page loads it.
    publish_translation('plugin', 'fixture-words', 'de_DE', '2026-11-10 10:00:00', "<?php\nthrow new Error('Broken translation');\n");
    plugin_updates();

    $run = live_run();

    $item = run_item($run, $id);
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_contains("/$page status", array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']));
    assert_contains('from 2026-11-01', $item['message']);
    assert_same(200, http('GET', $page)['status']);
    assert_contains('Abonnieren Sie unseren Newsletter.', http('GET', $page)['body'], 'The translation before it is back');
    assert_contains($id, array_column(tool('updates_status')['held'], 'item'));
});

test("the site's own theme is left out of a live run, even when an update of that name is offered", function () {
    tool('theme_create', ['theme' => 'acme-2026', 'name' => 'Acme 2026']);
    publish_theme('acme-2026', '9.0');
    assert_same('9.0', theme_updates()['acme-2026'] ?? null);

    $run = live_run();

    assert_contains('own theme', array_column($run['skipped'], 'reason', 'item')['acme-2026'] ?? '');
    assert_true(!in_array('acme-2026', array_column($run['items'], 'item'), true));
});

/** Whether WordPress's own auto-updater would update each kind of item now: [kind => bool]. */
function wordpress_would_update()
{
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    $updater = new WP_Automatic_Updater();
    $offers = [
        'plugin'      => (object) ['plugin' => 'fixture-words/fixture-words.php', 'slug' => 'fixture-words', 'new_version' => '2.0', 'autoupdate' => true],
        'site-mcp'    => (object) ['plugin' => plugin_basename(SITE_MCP_FILE), 'slug' => 'site-mcp', 'new_version' => '99.0'],
        'theme'       => (object) ['theme' => 'fixture-shop', 'new_version' => '9.0', 'autoupdate' => true],
        'core'        => (object) ['response' => 'autoupdate', 'current' => '7.1.99', 'version' => '7.1.99', 'php_version' => '7.4', 'mysql_version' => '5.5.5', 'new_files' => true],
        'translation' => (object) ['type' => 'plugin', 'slug' => 'fixture-words', 'language' => 'de_DE', 'version' => '1.0', 'autoupdate' => true],
    ];
    $contexts = ['plugin' => WP_PLUGIN_DIR, 'site-mcp' => WP_PLUGIN_DIR, 'theme' => get_theme_root(), 'core' => ABSPATH, 'translation' => WP_CONTENT_DIR];
    $out = [];
    foreach ($offers as $what => $offer) {
        $out[$what] = $updater->should_update($what === 'site-mcp' ? 'plugin' : $what, $offer, $contexts[$what]);
    }
    $out['translation after an update'] = (bool) apply_filters('async_update_translation', true, $offers['translation']);
    return $out;
}

test("WordPress's own auto-updates are off for everything the run updates while it's live, and back when it isn't", function () {
    live_updates(false);
    $own = ['plugin' => true, 'site-mcp' => true, 'theme' => true, 'core' => true, 'translation' => true, 'translation after an update' => true];
    assert_same($own, wordpress_would_update(), 'A dry run changes nothing, so WordPress keeps updating as it did');

    live_updates();
    assert_same(['plugin' => false, 'site-mcp' => true, 'theme' => false, 'core' => false, 'translation' => false, 'translation after an update' => false], wordpress_would_update(), 'Only Site MCP still updates itself');
    tool('updates_exclude', ['item' => 'fixture-words/fixture-words.php']);
    assert_same(false, wordpress_would_update()['plugin'], "An excluded plugin is held back from WordPress's own updates too");
    tool('updates_exclude', ['item' => 'fixture-words/fixture-words.php', 'exclude' => false]);

    live_updates(false);
    assert_same($own, wordpress_would_update(), 'Back on with live mode off');
});

test("WordPress's own auto-updates come back when the maintainer turns the runner off", function () {
    live_updates();
    define('SITE_MCP_AUTO_UPDATES', false); // Last in this file: a constant can't be taken back.
    assert_same(['plugin' => true, 'site-mcp' => true, 'theme' => true, 'core' => true, 'translation' => true, 'translation after an update' => true], wordpress_would_update());
});
