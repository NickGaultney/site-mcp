<?php
defined('ABSPATH') || exit;

/*
 * Security checks on plugins and their updates: inactive plugins, plugins
 * removed from WordPress.org's directory or not updated there for two years,
 * updates that can't be downloaded (usually a lapsed premium licence), the
 * owner's exclusions from the nightly updates, and plugins or themes updated
 * by something other than the nightly run.
 */

class Site_MCP_Security_Plugins
{
    /** A plugin not updated in WordPress.org's directory for this long counts as abandoned. */
    const ABANDONED = 2 * YEAR_IN_SECONDS;
    /** Updates made outside the nightly run, newest first: [{kind, item, name, version, time, how}] (autoload off). */
    const OUTSIDE = 'site_mcp_outside_updates';
    /** How long an outside update is reported. */
    const OUTSIDE_DAYS = 30;

    /** Installed plugins other than Site MCP and Site Features, which have their own updates: {file: header data}. */
    public static function plugins()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return array_filter(get_plugins(), function ($file) {
            return !Site_MCP_Updates::is_site_mcp($file) && dirname($file) !== dirname(Site_MCP_Features::BASENAME);
        }, ARRAY_FILTER_USE_KEY);
    }

    /** A plugin's slug: its folder, or a single-file plugin's file name. */
    public static function slug($file)
    {
        return dirname($file) === '.' ? basename($file, '.php') : dirname($file);
    }

    /**
     * The plugins to look up in WordPress.org's directory: {slug: file}. Left
     * out: plugins whose Update URI names another source, and those a premium
     * updater answers for (an update entry that isn't WordPress.org's).
     */
    public static function directory_plugins()
    {
        $updates = get_site_transient('update_plugins');
        $out = [];
        foreach (self::plugins() as $file => $plugin) {
            $uri = (string) ($plugin['UpdateURI'] ?? '');
            if ($uri !== '' && !preg_match('#^(https?://)?(w\.org|(www\.)?wordpress\.org)/#i', $uri)) {
                continue;
            }
            $entry = $updates->response[$file] ?? $updates->no_update[$file] ?? null;
            if ($entry && !str_starts_with((string) ($entry->id ?? ''), 'w.org/plugins/')) {
                continue;
            }
            $out[self::slug($file)] = $file;
        }
        return $out;
    }

    /** Who a hooked callback belongs to: "Plugin Name", "the must-use plugin x.php", "the Theme theme", or null for WordPress and Site MCP. */
    public static function owner($callback)
    {
        try {
            if (is_string($callback) && str_contains($callback, '::')) {
                $callback = explode('::', $callback, 2);
            }
            $ref = is_array($callback) ? new ReflectionMethod($callback[0], $callback[1]) : new ReflectionFunction($callback);
        } catch (Throwable $e) {
            return null;
        }
        $file = wp_normalize_path((string) $ref->getFileName());
        $in = function ($dir) use ($file) {
            return str_starts_with($file, trailingslashit(wp_normalize_path($dir)));
        };
        if ($file === '' || $in(ABSPATH . WPINC) || $in(ABSPATH . 'wp-admin') || $in(dirname(SITE_MCP_FILE))) {
            return null;
        }
        if ($in(WPMU_PLUGIN_DIR)) {
            return 'the must-use plugin ' . substr($file, strlen(trailingslashit(wp_normalize_path(WPMU_PLUGIN_DIR)))) . ' (often the host\'s)';
        }
        if ($in(WP_PLUGIN_DIR)) {
            $relative = substr($file, strlen(trailingslashit(wp_normalize_path(WP_PLUGIN_DIR))));
            foreach (get_plugins() as $plugin_file => $plugin) {
                if ($plugin_file === $relative || (dirname($plugin_file) !== '.' && str_starts_with($relative, dirname($plugin_file) . '/'))) {
                    return $plugin['Name'];
                }
            }
        }
        if ($in(get_theme_root())) {
            return 'the ' . wp_get_theme(strtok(substr($file, strlen(trailingslashit(wp_normalize_path(get_theme_root())))), '/'))->get('Name') . ' theme';
        }
        return 'code in ' . (str_starts_with($file, wp_normalize_path(ABSPATH)) ? substr($file, strlen(wp_normalize_path(ABSPATH))) : $file);
    }

    /** The owners of the callbacks on a hook, other than WordPress and Site MCP. */
    private static function hooked($hook)
    {
        $owners = [];
        foreach (($GLOBALS['wp_filter'][$hook] ?? null)->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                if ($owner = self::owner($callback['function'])) {
                    $owners[$owner] = true;
                }
            }
        }
        return array_keys($owners);
    }

    /**
     * WordPress, plugins and themes that WordPress's own background updater
     * would still update outside the nightly run, by what turns it on:
     * {source: [names]}. While the run makes the updates, Site MCP turns
     * WordPress's own updates off for everything it manages (its filters at
     * PHP_INT_MAX, Site_MCP_Updates::boot()), so what's left here is code that
     * overrides that. Site MCP's own callbacks are never named, and Site MCP
     * itself (it updates from its own releases) is left out. Excluded items
     * are left to the owner, so they aren't counted.
     */
    public static function auto_updates()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
        if ((new WP_Automatic_Updater())->is_disabled()) {
            return [];
        }
        $excluded = Site_MCP_Updates::excluded();
        $by = [];
        $add = function ($kind, $id, $name, $item, array $toggled) use ($excluded, &$by) {
            if (isset($excluded[$id]) && $excluded[$id]['kind'] === $kind) {
                return;
            }
            // As WP_Automatic_Updater::should_update() decides.
            $forced = !empty($item->autoupdate);
            $default = $forced || (wp_is_auto_update_enabled_for_type($kind) && in_array($id, $toggled, true));
            if (!apply_filters("auto_update_$kind", $default, $item)) {
                return;
            }
            if ($forced) {
                $source = 'WordPress.org (a forced security update)';
            } elseif ($default) {
                $source = 'WordPress\'s own automatic updates (turned on in ' . ($kind === 'plugin' ? 'Plugins' : 'Themes') . ')';
            } else {
                $source = implode(', ', self::hooked("auto_update_$kind")) ?: 'Code on the site that turns on automatic updates';
            }
            $by[$source][] = $name;
        };
        // Core's own choice (minor releases, the major-updates setting) is taken as yes: only whether something overrides the run matters.
        $offer = (object) ['current' => get_bloginfo('version'), 'version' => get_bloginfo('version'), 'locale' => get_locale()];
        foreach ((array) (get_site_transient('update_core')->updates ?? []) as $update) {
            $offer = in_array($update->response ?? '', ['upgrade', 'autoupdate'], true) ? $update : $offer;
        }
        if (apply_filters('auto_update_core', true, $offer)) {
            $by[implode(', ', self::hooked('auto_update_core')) ?: 'WordPress\'s own automatic updates'][] = 'WordPress';
        }
        $updates = get_site_transient('update_plugins');
        $toggled = (array) get_site_option('auto_update_plugins', []);
        foreach (self::plugins() as $file => $plugin) {
            $item = clone ($updates->response[$file] ?? $updates->no_update[$file] ?? (object) ['slug' => self::slug($file), 'new_version' => $plugin['Version']]);
            $item->plugin = $file;
            $add('plugin', $file, $plugin['Name'], $item, $toggled);
        }
        $updates = get_site_transient('update_themes');
        $toggled = (array) get_site_option('auto_update_themes', []);
        foreach (wp_get_themes() as $stylesheet => $theme) {
            $item = (object) ($updates->response[$stylesheet] ?? $updates->no_update[$stylesheet] ?? ['new_version' => $theme->get('Version')]);
            $item->theme = $stylesheet;
            $add('theme', $stylesheet, $theme->get('Name'), $item, $toggled);
        }
        return $by;
    }

    /**
     * Notes a plugin or theme update made with nobody signed in, other than by
     * the nightly run: WP-CLI (usually the host), WP-Cron (WordPress's own
     * background updates or another plugin's), or a request. A person
     * updating in wp-admin, or through Site MCP's tools, is signed in.
     */
    public static function record($upgrader, $extra)
    {
        $kind = $extra['type'] ?? '';
        if (($extra['action'] ?? '') !== 'update' || !in_array($kind, ['plugin', 'theme'], true) || get_current_user_id()) {
            return;
        }
        if ((Site_MCP_Updates::run()['status'] ?? '') === 'running') {
            return; // The nightly run's own update.
        }
        $items = $kind === 'plugin' ? ($extra['plugins'] ?? [$extra['plugin'] ?? '']) : ($extra['themes'] ?? [$extra['theme'] ?? '']);
        $how = wp_doing_cron() ? 'WP-Cron' : (defined('WP_CLI') && WP_CLI ? 'WP-CLI' : 'a request with nobody signed in');
        $list = self::outside_updates();
        foreach (array_filter((array) $items) as $item) {
            if ($kind === 'plugin') {
                $data = get_file_data(WP_PLUGIN_DIR . "/$item", ['name' => 'Plugin Name', 'version' => 'Version']);
            } else {
                $data = get_file_data(get_theme_root($item) . "/$item/style.css", ['name' => 'Theme Name', 'version' => 'Version']);
            }
            if ($data['name'] === '') {
                continue;
            }
            array_unshift($list, ['kind' => $kind, 'item' => $item, 'name' => $data['name'], 'version' => $data['version'], 'time' => time(), 'how' => $how]);
        }
        update_option(self::OUTSIDE, array_slice($list, 0, 20), false);
    }

    /** The outside updates of the last OUTSIDE_DAYS days, newest first. */
    public static function outside_updates()
    {
        $list = get_option(self::OUTSIDE, []);
        return array_values(array_filter(is_array($list) ? $list : [], function ($u) {
            return $u['time'] > time() - self::OUTSIDE_DAYS * DAY_IN_SECONDS;
        }));
    }

    /** "Fixture Old, Fixture New and 3 more". */
    public static function names(array $names)
    {
        $shown = array_slice($names, 0, 5);
        return implode(', ', $shown) . (count($names) > 5 ? ' and ' . (count($names) - 5) . ' more' : '');
    }
}

add_action('upgrader_process_complete', [Site_MCP_Security_Plugins::class, 'record'], 10, 2);

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('inactive_plugins', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Inactive plugins',
        'run'      => function () {
            $inactive = array_filter(Site_MCP_Security_Plugins::plugins(), function ($file) {
                return !is_plugin_active($file);
            }, ARRAY_FILTER_USE_KEY);
            if (!$inactive) {
                return null;
            }
            $n = count($inactive);
            return [
                'title'       => $n === 1 ? 'A plugin is installed but not active' : "$n plugins are installed but not active",
                'explanation' => 'Inactive plugins do nothing for the site, but their files are still on the server, and a security flaw in one can still be used to break in. They are also easy to forget when updating. Delete the ones you don\'t need (Plugins → Inactive → Delete), and keep only those you\'ll switch back on soon.',
                'items'       => array_values(array_map(function ($p) {
                    return ['label' => $p['Name'], 'url' => admin_url('plugins.php?plugin_status=inactive')];
                }, $inactive)),
            ];
        },
    ]);

    Site_MCP_Audit::check('abandoned_plugins', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Plugins still maintained',
        'run'      => function () {
            $files = Site_MCP_Security_Plugins::directory_plugins();
            if (!$files) {
                return null;
            }
            $plugins = Site_MCP_Security_Plugins::plugins();
            $findings = $old = [];
            foreach (Site_MCP_Wordpress_Org::plugins(array_keys($files)) as $slug => $entry) {
                $plugin = $plugins[$files[$slug]];
                if ($entry['status'] === 'closed') {
                    $security = $entry['reason'] === 'security-issue';
                    $when = $entry['closed_date'] !== '' ? ' on ' . $entry['closed_date'] : '';
                    $why = $entry['reason_text'] !== '' ? " (reason given: {$entry['reason_text']})" : '';
                    $findings[] = [
                        'id'          => 'plugin_removed_' . sanitize_key($slug),
                        'severity'    => $security ? 'critical' : 'warning',
                        'title'       => "{$plugin['Name']} was removed from the WordPress.org plugin directory" . ($security ? ' for a security issue' : ''),
                        'explanation' => "WordPress.org closed this plugin$when$why. A closed plugin gets no more updates, security fixes included"
                            . ($security ? ', and this one was closed because of a security problem that may never be fixed' : ', and plugins are often closed over a security problem')
                            . '. Replace it with a maintained plugin that does the same job, then deactivate and delete it.',
                        'items'       => [['label' => $plugin['Name'] . ' ' . $plugin['Version'] . (is_plugin_active($files[$slug]) ? '' : ' (inactive)'), 'url' => admin_url('plugins.php')]],
                    ];
                } elseif ($entry['status'] === 'listed' && !empty($entry['last_updated']) && $entry['last_updated'] < time() - Site_MCP_Security_Plugins::ABANDONED) {
                    $old[] = ['label' => "{$plugin['Name']}: last updated " . gmdate('Y-m-d', $entry['last_updated']), 'url' => "https://wordpress.org/plugins/$slug/"];
                }
            }
            if ($old) {
                $n = count($old);
                $findings[] = [
                    'id'          => 'abandoned_plugins',
                    'severity'    => 'warning',
                    'title'       => $n === 1 ? 'A plugin hasn\'t been updated in over two years' : "$n plugins haven't been updated in over two years",
                    'explanation' => 'Their authors haven\'t released anything on WordPress.org for over two years, so they may no longer be looked after: a security problem found in them now may never be fixed, and they may stop working with a future WordPress. Look for a maintained plugin that does the same job and switch to it.',
                    'items'       => $old,
                ];
            }
            return $findings;
        },
    ]);

    Site_MCP_Audit::check('updates_unavailable', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Updates can be downloaded',
        'run'      => function () {
            $stuck = [];
            $plugins = Site_MCP_Security_Plugins::plugins();
            foreach ((array) (get_site_transient('update_plugins')->response ?? []) as $file => $update) {
                if (isset($plugins[$file]) && empty($update->package) && version_compare((string) ($update->new_version ?? ''), $plugins[$file]['Version'], '>')) {
                    $stuck[] = ['label' => "{$plugins[$file]['Name']} {$plugins[$file]['Version']} → {$update->new_version}", 'name' => $plugins[$file]['Name'], 'url' => admin_url('plugins.php')];
                }
            }
            foreach ((array) (get_site_transient('update_themes')->response ?? []) as $stylesheet => $update) {
                $theme = wp_get_theme($stylesheet);
                if ($theme->exists() && empty($update['package']) && version_compare((string) ($update['new_version'] ?? ''), (string) $theme->get('Version'), '>')) {
                    $stuck[] = ['label' => "{$theme->get('Name')} {$theme->get('Version')} → {$update['new_version']}", 'name' => $theme->get('Name'), 'url' => admin_url('themes.php')];
                }
            }
            if (!$stuck) {
                return null;
            }
            return [
                'title'       => count($stuck) === 1 ? "{$stuck[0]['name']} can't download its update" : count($stuck) . ' plugins and themes can\'t download their updates',
                'explanation' => 'A newer version is out, but no download is offered, so neither the nightly updates nor wp-admin can install it, and it falls further behind, missing security fixes. For a premium plugin or theme this almost always means its licence has lapsed or its licence key isn\'t entered: renew it, or enter the key in its settings.',
                'items'       => array_map(function ($s) {
                    return ['label' => $s['label'], 'url' => $s['url']];
                }, $stuck),
            ];
        },
    ]);

    Site_MCP_Audit::check('update_exclusions', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Exclusions from the nightly updates',
        'run'      => function () {
            $findings = [];
            foreach (Site_MCP_Updates::excluded() as $id => $entry) {
                $slug = $entry['kind'] === 'plugin' ? Site_MCP_Security_Plugins::slug($id) : $id;
                $who = $entry['by'] !== '' ? " by {$entry['by']}" : '';
                $why = $entry['note'] !== '' ? " The reason given: \"{$entry['note']}\"." : '';
                $findings[] = [
                    'id'          => 'update_excluded_' . $entry['kind'] . '_' . sanitize_key($slug),
                    // The person's name stays out of the title: critical titles go to the hub, and this keeps them alike.
                    'title'       => "{$entry['name']} is excluded from the nightly updates",
                    'explanation' => 'It was excluded on ' . wp_date('Y-m-d', $entry['since']) . "$who.$why The nightly updates leave it out, so it gets no updates, security fixes included, unless someone updates it by hand. Once the reason has gone (for example a newer version fixes the conflict), remove the exclusion so it is looked after again.",
                    'items'       => [['label' => $entry['name'], 'url' => Site_MCP_Site_Check::url('updates')]],
                ];
            }
            return $findings;
        },
    ]);

    Site_MCP_Audit::check('outside_updates', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Updates only by the nightly run',
        // Only while the run makes the updates: with it off, or in a dry run, WordPress's own updates are meant to carry on.
        'applies'  => function () {
            return Site_MCP_Updates::makes_updates();
        },
        'run'      => function () {
            $findings = [];
            $auto = Site_MCP_Security_Plugins::auto_updates();
            if ($auto) {
                $findings[] = [
                    'id'          => 'outside_auto_updates',
                    'title'       => 'Something besides the nightly updates updates plugins or themes',
                    'explanation' => 'WordPress\'s own background updates are still turned on for these, so they can update at any time, without the backup, layout check and automatic rollback of Site MCP\'s nightly updates, and an update that breaks a page stays broken. Site MCP turns WordPress\'s own updates off while its nightly updates run, but the code named here turns them back on: switch off its automatic-update setting (or ask the host, for a must-use plugin), and leave updates to the nightly run.',
                    'items'       => array_map(function ($source, $names) {
                        return $source . ': ' . Site_MCP_Security_Plugins::names($names);
                    }, array_keys($auto), $auto),
                ];
            }
            $done = Site_MCP_Security_Plugins::outside_updates();
            if ($done) {
                $findings[] = [
                    'id'          => 'outside_updates',
                    'title'       => count($done) === 1 ? 'A plugin or theme was updated outside the nightly updates' : count($done) . ' updates were made outside the nightly updates',
                    'explanation' => 'These were updated with nobody signed in and not by Site MCP\'s nightly run: by WP-CLI (usually the host\'s own automatic updates), or by WP-Cron (WordPress\'s background updates or another plugin). Those updates skip the nightly run\'s backup, layout check and rollback. Ask your host to turn off their automatic plugin and theme updates for this site, since Site MCP looks after them.',
                    'items'       => array_map(function ($u) {
                        return "{$u['name']} {$u['version']} on " . wp_date('Y-m-d', $u['time']) . ", by {$u['how']}";
                    }, $done),
                ];
            }
            return $findings;
        },
    ]);
});
