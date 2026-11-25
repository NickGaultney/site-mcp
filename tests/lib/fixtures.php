<?php
/**
 * Fixture plugins and themes, and the fake update source. A test publishes
 * versions of a fixture plugin (or theme, or of WordPress itself); WordPress's update checks (which the test site sends to the
 * fake source instead of WordPress.org) then offer the newest one, and its
 * zip downloads from the test site like a real update.
 */

/**
 * Publishes version $version of fixture plugin $slug to the fake update source.
 * $code is PHP for its main file, after the plugin header (e.g. a shortcode, a
 * fatal error, a database change). $files adds other files: [path in the
 * plugin's folder => contents]. Returns the zip's path.
 */
function publish_plugin($slug, $version, $code = '', array $files = [])
{
    $dir = SITE_MCP_TESTS_UPDATES . "plugins/$slug";
    wp_mkdir_p($dir);
    $name = ucwords(str_replace('-', ' ', $slug));
    $files = ["$slug.php" => "<?php\n/**\n * Plugin Name: $name\n * Version: $version\n */\n\n$code\n"] + $files;

    $zip = new ZipArchive();
    $path = "$dir/$version.zip";
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail("Couldn't create $path");
    }
    foreach ($files as $file => $contents) {
        $zip->addFromString("$slug/$file", $contents);
    }
    $zip->close();
    return $path;
}

/** Installs a published version straight into the plugins folder, as if it had always been there, and turns it on. */
function install_plugin($slug, $version, $activate = true)
{
    $zip = new ZipArchive();
    $path = SITE_MCP_TESTS_UPDATES . "plugins/$slug/$version.zip";
    if ($zip->open($path) !== true) {
        fail("$slug $version hasn't been published (no $path)");
    }
    $zip->extractTo(WP_PLUGIN_DIR);
    $zip->close();
    wp_clean_plugins_cache();
    if ($activate) {
        $result = activate_plugin("$slug/$slug.php");
        if (is_wp_error($result)) {
            fail("Couldn't activate $slug $version: " . $result->get_error_message());
        }
    }
}

/** Makes WordPress check for plugin updates now. Returns what it offers: [plugin file => new version]. */
function plugin_updates()
{
    wp_clean_plugins_cache();
    wp_update_plugins();
    $updates = get_site_transient('update_plugins');
    return array_map(fn ($update) => $update->new_version, (array) ($updates->response ?? []));
}

/**
 * Publishes version $version of theme $slug to the fake update source, so
 * WordPress offers it as an update to an installed theme of that folder name
 * (a fixture or a real one, such as twentytwentyfive). $files adds or
 * replaces files: [path in the theme's folder => contents]. Returns the zip's path.
 */
function publish_theme($slug, $version, array $files = [])
{
    $dir = SITE_MCP_TESTS_UPDATES . "themes/$slug";
    wp_mkdir_p($dir);
    $name = ucwords(str_replace('-', ' ', $slug));
    $files += ['style.css' => "/*\nTheme Name: $name\nVersion: $version\n*/\n", 'index.php' => "<?php\n// $name $version\n"];

    $zip = new ZipArchive();
    $path = "$dir/$version.zip";
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail("Couldn't create $path");
    }
    foreach ($files as $file => $contents) {
        $zip->addFromString("$slug/$file", $contents);
    }
    $zip->close();
    return $path;
}

/** Makes WordPress check for theme updates now. Returns what it offers: [stylesheet => new version]. */
function theme_updates()
{
    wp_clean_themes_cache();
    wp_update_themes();
    $updates = get_site_transient('update_themes');
    return array_map(fn ($update) => $update['new_version'], (array) ($updates->response ?? []));
}

/**
 * Makes the fake update source offer WordPress $version (only the offer: the
 * zip is empty, so installing it would fail). Returns the version WordPress
 * now offers, after checking.
 */
function publish_core($version)
{
    wp_mkdir_p(SITE_MCP_TESTS_UPDATES . 'core');
    file_put_contents(SITE_MCP_TESTS_UPDATES . "core/$version.zip", '');
    wp_version_check([], true);
    foreach (get_site_transient('update_core')->updates ?? [] as $offer) {
        if ($offer->response === 'upgrade') {
            return $offer->current;
        }
    }
    return null;
}

/**
 * Puts these vulnerabilities in the test hub's Wordfence feed (served by the
 * fake update source) and has the hub download it now. Each is ['type' =>
 * plugin|theme|core, 'slug', 'name', 'to' => last affected version (inclusive),
 * optional 'from' (default '*'), 'fixed' => first fixed version or null,
 * 'title', 'cve', 'score', 'rating', 'informational']. Returns their record IDs.
 */
function publish_vulnerabilities(array $vulns)
{
    $feed = [];
    $ids = [];
    $credit = [
        'message' => 'This record contains material that is subject to copyright',
        'defiant' => ['notice' => 'Copyright 2012-2026 Defiant Inc.', 'license' => "Defiant hereby grants you a perpetual licence, provided that you include a hyperlink to this vulnerability record and reproduce Defiant's copyright designation and this license.", 'license_url' => 'https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/'],
        'mitre'   => ['notice' => 'Copyright 1999-2026 The MITRE Corporation', 'license' => "CVE Usage: MITRE hereby grants you a perpetual licence, provided that you reproduce MITRE's copyright designation and this license.", 'license_url' => 'https://www.cve.org/Legal/TermsOfUse'],
    ];
    foreach (array_values($vulns) as $i => $v) {
        $id = sprintf('%08d-0000-4000-8000-%012d', $i + 1, $i + 1);
        $from = $v['from'] ?? '*';
        $fixed = $v['fixed'] ?? null;
        $feed[$id] = [
            'id'                => $id,
            'title'             => $v['title'] ?? "{$v['name']} <= {$v['to']} - Cross-Site Scripting",
            'software'          => [[
                'type' => $v['type'], 'name' => $v['name'], 'slug' => $v['slug'],
                'affected_versions' => ["$from-{$v['to']}" => ['from_version' => $from, 'from_inclusive' => true, 'to_version' => $v['to'], 'to_inclusive' => true]],
                'patched' => $fixed !== null, 'patched_versions' => $fixed !== null ? [$fixed] : [],
                'remediation' => $fixed !== null ? "Update to version $fixed, or a newer patched version" : 'No known patch available.',
            ]],
            'informational'     => $v['informational'] ?? false,
            'description'       => 'A test vulnerability.',
            'references'        => ["https://www.wordfence.com/threat-intel/vulnerabilities/id/$id?source=api-prod"],
            'cve'               => $v['cve'] ?? null,
            'cvss'              => ['vector' => 'CVSS:3.1/AV:N', 'score' => $v['score'] ?? 6.1, 'rating' => $v['rating'] ?? 'Medium'],
            'published'         => '2026-11-01 00:00:00',
            'updated'           => null,
            'copyrights'        => isset($v['cve']) ? $credit : array_diff_key($credit, ['mitre' => 1]),
        ];
        $ids[] = $id;
    }
    wp_mkdir_p(SITE_MCP_TESTS_UPDATES);
    file_put_contents(SITE_MCP_TESTS_UPDATES . 'wordfence.json', wp_json_encode($feed ?: new stdClass()));
    hub_admin('POST', '/v1/admin/vulns/refresh');
    return $ids;
}

/**
 * What WordPress.org's plugin directory says about $slug (plugins/info/1.2/,
 * answered by the fake update source), e.g. ['last_updated' => '2021-03-04
 * 5:06pm GMT'], or for a closed plugin ['error' => 'closed', 'closed' => true,
 * 'closed_date' => '2021-01-30', 'reason' => 'security-issue', ...] with
 * status 404. A slug with nothing published is "Plugin not found." (404).
 */
function publish_plugin_info($slug, array $body, $status = 200)
{
    wp_mkdir_p(SITE_MCP_TESTS_UPDATES . 'plugin-info');
    $body += $status === 200 ? ['name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'version' => '1.0'] : [];
    file_put_contents(SITE_MCP_TESTS_UPDATES . "plugin-info/$slug.json", wp_json_encode(['status' => $status, 'body' => $body]));
}

/**
 * Installs and turns on the current release of a real plugin from WordPress.org, e.g.
 * install_wordpress_org_plugin('wordpress-seo', 'wp-seo.php') for Yoast SEO. Each zip is
 * downloaded once a day into ~/.cache/site-mcp-tests/wordpress-org/ and shared by every worktree.
 */
function install_wordpress_org_plugin($slug, $main_file)
{
    $dir = dirname(SITE_MCP_TESTS_UPDATES, 2) . '/wordpress-org';
    wp_mkdir_p($dir);
    $zip_path = "$dir/$slug.zip";
    if (!is_file($zip_path) || filemtime($zip_path) < time() - DAY_IN_SECONDS) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $tmp = download_url("https://downloads.wordpress.org/plugin/$slug.latest-stable.zip", 120);
        if (is_wp_error($tmp)) {
            fail("Couldn't download $slug from WordPress.org: " . $tmp->get_error_message());
        }
        rename($tmp, $zip_path); // Atomic, so another worktree never reads half a zip.
    }
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        unlink($zip_path);
        fail("The downloaded $slug zip is damaged; run the test again.");
    }
    $zip->extractTo(WP_PLUGIN_DIR);
    $zip->close();
    wp_clean_plugins_cache();
    $result = activate_plugin("$slug/$main_file");
    if (is_wp_error($result)) {
        fail("Couldn't activate $slug: " . $result->get_error_message());
    }
}

/* ---------- The update run ---------- */

/**
 * Stops the run's requests to itself from reaching the site, as if they were
 * lost, so the test works the queue by hand. Returns the list of requests
 * stopped. release_continues() lets them through again.
 */
function hold_continues()
{
    $sent = new ArrayObject();
    $GLOBALS['held_continues'] = function ($pre, $args, $url) use ($sent) {
        if (str_contains($url, 'site-mcp/v1/updates/continue')) {
            $sent[] = $url;
            return ['headers' => [], 'body' => '', 'response' => ['code' => 202, 'message' => 'Accepted'], 'cookies' => [], 'filename' => null];
        }
        return $pre;
    };
    add_filter('pre_http_request', $GLOBALS['held_continues'], 5, 3);
    return $sent;
}

function release_continues()
{
    remove_filter('pre_http_request', $GLOBALS['held_continues'], 5);
}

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
