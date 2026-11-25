<?php
defined('ABSPATH') || exit;

/**
 * The kinds of item the nightly update run updates (WordPress itself, plugins,
 * themes and translations): what has an update waiting, and updating one with
 * WordPress's upgrader. Download addresses are never kept or logged: premium
 * plugins put licence keys in them.
 */
class Site_MCP_Update_Kinds
{
    /**
     * Kinds of item, in the order they're updated. Each collects the items
     * that have an update: [item (its id), name, from, to, package (whether a
     * download is offered)]. Download addresses aren't kept: premium plugins
     * put licence keys in them. "apply" runs WordPress's upgrader for one item
     * in a live run, callable(array $item): null, or why it couldn't.
     */
    public static function kinds()
    {
        return [
            'core'        => ['collect' => [__CLASS__, 'core_updates'], 'apply' => fn ($item) => self::upgrade_core($item['to'])],
            'plugin'      => ['collect' => [__CLASS__, 'plugin_updates'], 'apply' => fn ($item) => self::upgrade_plugin($item['item'])],
            'theme'       => ['collect' => [__CLASS__, 'theme_updates'], 'apply' => fn ($item) => self::upgrade_theme($item['item'])],
            'translation' => ['collect' => [__CLASS__, 'translation_updates'], 'apply' => fn ($item) => self::upgrade_translation($item['item'])],
        ];
    }

    /** Asks WordPress.org (and premium plugins' own updaters) what's new, without starting WordPress's own auto-updates. */
    public static function refresh()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        // In cron, checking core's version also starts WordPress's own auto-updater.
        $auto = has_action('wp_maybe_auto_update', 'wp_maybe_auto_update');
        if ($auto !== false) {
            remove_action('wp_maybe_auto_update', 'wp_maybe_auto_update', $auto);
        }
        wp_version_check([], true);
        wp_update_plugins();
        wp_update_themes();
        if ($auto !== false) {
            add_action('wp_maybe_auto_update', 'wp_maybe_auto_update', $auto);
        }
    }

    public static function core_updates()
    {
        foreach ((array) (get_site_transient('update_core')->updates ?? []) as $offer) {
            if (($offer->response ?? '') === 'upgrade') {
                return [['item' => 'wordpress', 'name' => 'WordPress', 'from' => self::wordpress_version(), 'to' => (string) $offer->current, 'package' => !empty($offer->packages->full ?? $offer->download ?? '')]];
            }
        }
        return [];
    }

    /** WordPress's version as its files say now: an update in this request doesn't change the one it started with. */
    public static function wordpress_version()
    {
        require ABSPATH . WPINC . '/version.php';
        return (string) $wp_version;
    }

    public static function plugin_updates()
    {
        $plugins = get_plugins();
        $out = [];
        foreach ((array) (get_site_transient('update_plugins')->response ?? []) as $file => $update) {
            if (isset($plugins[$file])) {
                $out[] = ['item' => $file, 'name' => $plugins[$file]['Name'], 'from' => (string) $plugins[$file]['Version'], 'to' => (string) ($update->new_version ?? ''), 'package' => !empty($update->package)];
            }
        }
        return $out;
    }

    public static function theme_updates()
    {
        $out = [];
        foreach ((array) (get_site_transient('update_themes')->response ?? []) as $stylesheet => $update) {
            $theme = wp_get_theme($stylesheet);
            if ($theme->exists()) {
                $out[] = ['item' => (string) $stylesheet, 'name' => $theme->get('Name'), 'from' => (string) $theme->get('Version'), 'to' => (string) ($update['new_version'] ?? ''), 'package' => !empty($update['package'])];
            }
        }
        return $out;
    }

    public static function translation_updates()
    {
        $plugins = get_plugins();
        $out = [];
        foreach (wp_get_translation_updates() as $update) {
            if ($update->type === 'plugin') {
                $file = array_key_first(array_filter($plugins, fn ($p, $f) => dirname($f) === $update->slug, ARRAY_FILTER_USE_BOTH));
                $name = $file ? $plugins[$file]['Name'] : $update->slug;
            } elseif ($update->type === 'theme') {
                $name = wp_get_theme($update->slug)->get('Name') ?: $update->slug;
            } else {
                $name = 'WordPress';
            }
            // A translation's version is the date it was last changed (the plugin's version stays the same).
            $installed = wp_get_installed_translations($update->type === 'core' ? 'core' : "{$update->type}s")[$update->slug][$update->language] ?? [];
            $from = preg_replace('/(\d\d:\d\d(:\d\d)?)[+-]\d{4}$/', '$1', (string) ($installed['PO-Revision-Date'] ?? ''));
            $out[] = ['item' => "$update->type/$update->slug/$update->language", 'name' => "$name ($update->language translation)", 'from' => $from, 'to' => (string) (($update->updated ?? '') ?: $update->version), 'package' => !empty($update->package)];
        }
        return $out;
    }

    /**
     * The version of a held item the site runs now, read from its files, or ''.
     * The hub looks it up in its vulnerability data, so a held plugin whose
     * old version is vulnerable gets a daily reminder.
     */
    public static function installed_version(array $hold)
    {
        switch ($hold['kind']) {
            case 'plugin':
                $file = WP_PLUGIN_DIR . '/' . $hold['item'];
                if (!is_file($file)) {
                    return '';
                }
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
                return (string) get_plugin_data($file, false, false)['Version'];
            case 'theme':
                $theme = wp_get_theme($hold['item']);
                return $theme->exists() ? (string) $theme->get('Version') : '';
            case 'core':
                return (string) get_bloginfo('version');
        }
        return '';
    }

    /**
     * Runs an upgrader without what wp-admin does straight after each update:
     * installing translations (the run does those as items of their own) and
     * asking WordPress.org about updates, which in WP-Cron also starts
     * WordPress's own auto-updater. Anything it prints is dropped.
     */
    private static function quietly(callable $upgrade)
    {
        // [hook, callback, priority, arguments], as wp-admin adds them.
        $after = [
            ['upgrader_process_complete', ['Language_Pack_Upgrader', 'async_upgrade'], 20, 1],
            ['upgrader_process_complete', 'wp_version_check', 10, 0],
            ['upgrader_process_complete', 'wp_update_plugins', 10, 0],
            ['upgrader_process_complete', 'wp_update_themes', 10, 0],
            ['wp_maybe_auto_update', 'wp_maybe_auto_update', 10, 1],
        ];
        $removed = [];
        foreach ($after as [$hook, $callback, $priority, $args]) {
            $at = has_action($hook, $callback);
            if ($at !== false) {
                remove_action($hook, $callback, $at);
                $removed[] = [$hook, $callback, $at, $args];
            }
        }
        ob_start();
        try {
            return $upgrade();
        } finally {
            ob_end_clean();
            foreach ($removed as [$hook, $callback, $priority, $args]) {
                add_action($hook, $callback, $priority, $args);
            }
        }
    }

    public static function upgrader_includes()
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    }

    /**
     * What an upgrader's skin and result say went wrong, or null if the
     * update was made. $one is the upgrader's result for this one item.
     */
    private static function upgrade_error(WP_Ajax_Upgrader_Skin $skin, $one, $what)
    {
        if (is_wp_error($skin->result)) {
            return $skin->result->get_error_code() === 'up_to_date' ? 'WordPress no longer offers the update.' : self::scrub($skin->result->get_error_message());
        }
        if ($skin->get_errors()->has_errors()) {
            return self::scrub($skin->get_error_messages());
        }
        if (is_wp_error($one)) {
            return $one->get_error_code() === 'up_to_date' ? 'WordPress no longer offers the update.' : self::scrub($one->get_error_message());
        }
        if ($one === true || $skin->result === 'up_to_date') {
            return 'WordPress no longer offers the update.';
        }
        if (!$one) {
            return "WordPress couldn't write $what.";
        }
        return null;
    }

    /**
     * Updates one plugin with WordPress's upgrader. Returns null when it's
     * done, or why it wasn't. bulk_upgrade() is what wp-admin uses: unlike
     * upgrade(), it leaves the plugin switched on outside WP-Cron.
     */
    private static function upgrade_plugin($file)
    {
        self::upgrader_includes();
        if (!isset(get_site_transient('update_plugins')->response[$file])) {
            return 'WordPress no longer offers the update.';
        }
        $skin = new WP_Ajax_Upgrader_Skin();
        $result = self::quietly(fn () => (new Plugin_Upgrader($skin))->bulk_upgrade([$file], ['clear_update_cache' => false]));
        return self::upgrade_error($skin, is_array($result) ? ($result[$file] ?? false) : $result, "the plugin's files");
    }

    private static function upgrade_theme($stylesheet)
    {
        self::upgrader_includes();
        if (!isset(get_site_transient('update_themes')->response[$stylesheet])) {
            return 'WordPress no longer offers the update.';
        }
        $skin = new WP_Ajax_Upgrader_Skin();
        $result = self::quietly(fn () => (new Theme_Upgrader($skin))->bulk_upgrade([$stylesheet], ['clear_update_cache' => false]));
        return self::upgrade_error($skin, is_array($result) ? ($result[$stylesheet] ?? false) : $result, "the theme's files");
    }

    /**
     * Updates WordPress itself to $version, major versions included. Its
     * upgrader can only undo a failed copy (and only within a version
     * branch), so the run's own copy is what puts it back.
     */
    private static function upgrade_core($version)
    {
        self::upgrader_includes();
        $offer = self::core_offer($version);
        if (!$offer) {
            // Asking again: WordPress forgets what it offered after some requests (its database upgrade, for one).
            self::quietly(fn () => wp_version_check([], true));
            $offer = self::core_offer($version);
        }
        if (!$offer) {
            return 'WordPress no longer offers the update.';
        }
        $skin = new WP_Ajax_Upgrader_Skin();
        $result = self::quietly(fn () => (new Core_Upgrader($skin))->upgrade($offer, ['attempt_rollback' => true, 'pre_check_md5' => false]));
        return self::upgrade_error($skin, $result, "WordPress's files");
    }

    /** WordPress's offer of $version, or null. */
    private static function core_offer($version)
    {
        foreach ((array) (get_site_transient('update_core')->updates ?? []) as $offer) {
            if (($offer->response ?? '') === 'upgrade' && (string) $offer->current === (string) $version) {
                return $offer;
            }
        }
        return null;
    }

    private static function upgrade_translation($id)
    {
        self::upgrader_includes();
        $update = self::translation_offer($id);
        if (!$update) {
            return 'WordPress no longer offers the update.';
        }
        $skin = new WP_Ajax_Upgrader_Skin();
        $result = self::quietly(fn () => (new Language_Pack_Upgrader($skin))->bulk_upgrade([$update], ['clear_update_cache' => false]));
        $error = self::upgrade_error($skin, is_array($result) ? ($result[0] ?? false) : $result, 'the translation files');
        if ($error === null) {
            self::installed_translation($update);
        }
        return $error;
    }

    /** WordPress's offer of translation $id (type/slug/language), or null. */
    private static function translation_offer($id)
    {
        foreach (wp_get_translation_updates() as $update) {
            if ("$update->type/$update->slug/$update->language" === $id) {
                return $update;
            }
        }
        return null;
    }

    /**
     * Takes an installed translation off WordPress's list of updates. Unlike a
     * plugin's version, nothing tells WordPress it's done until it next asks
     * WordPress.org, so the next run would install it again.
     */
    private static function installed_translation($update)
    {
        $transient = ['core' => 'update_core', 'plugin' => 'update_plugins', 'theme' => 'update_themes'][$update->type];
        $updates = get_site_transient($transient);
        if (is_object($updates) && !empty($updates->translations)) {
            $updates->translations = array_values(array_filter((array) $updates->translations, fn ($t) => !(((array) $t)['slug'] === $update->slug && ((array) $t)['language'] === $update->language)));
            set_site_transient($transient, $updates);
        }
    }

    /** Takes download addresses out of a message: premium plugins put licence keys in them. */
    public static function scrub($message)
    {
        return trim(preg_replace('#\b(?:https?|ftp)://\S+#i', '(the download address)', wp_strip_all_tags((string) $message)));
    }
}
