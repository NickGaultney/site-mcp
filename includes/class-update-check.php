<?php
defined('ABSPATH') || exit;

/**
 * What the nightly update run checks after it changes an item: the key pages
 * against the run's baseline and the admin (the layout check), and what the
 * update changed in the database.
 */
class Site_MCP_Update_Check
{
    /**
     * Options left out when looking for database changes an update made: ones
     * that change on their own (transients, cron, Site MCP's own state, the
     * state of the update checker many premium plugins share) or that the
     * update and its undo change themselves. LIKE patterns.
     */
    const VOLATILE = ['\\_transient\\_%', '\\_site\\_transient\\_%', 'site\\_mcp%', 'cron', 'rewrite\\_rules', 'active\\_plugins', 'recently\\_activated', 'uninstall\\_plugins', 'recovery\\_%', '%\\_paused\\_extensions', 'auto\\_updater.lock', 'core\\_updater.lock', 'external\\_updates-%'];

    /**
     * The layout check after a change: each key page compared with the run's
     * baseline, and the admin loaded signed in as an administrator. Before a
     * live check, maintenance mode is ended (every request answers 503 while
     * it's on) and page caches are emptied.
     */
    public static function layout_check(array $run)
    {
        if (!$run['dry_run']) {
            self::end_maintenance();
            Site_MCP_Switch::purge_caches();
        }
        return array_merge(Site_MCP_Fingerprint::check($run['fingerprint']), self::admin_check());
    }

    /** Ends WordPress's maintenance mode, which an update turns on (and a request that died part-way through one leaves on). */
    public static function end_maintenance()
    {
        if (file_exists(ABSPATH . '.maintenance')) {
            @unlink(ABSPATH . '.maintenance');
        }
    }

    /** The admin's health check, signed in as an administrator (there's no signed-in user in cron or the run's own requests). */
    public static function admin_check()
    {
        $was = get_current_user_id();
        $admin = $was && user_can($was, 'manage_options') ? $was : (int) (get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID'])[0] ?? 0);
        if (!$admin) {
            return [];
        }
        wp_set_current_user($admin);
        try {
            $broken = Site_MCP_Code::theme()->health_check(['/wp-admin/']);
        } finally {
            wp_set_current_user($was);
        }
        $out = [];
        foreach ($broken as $path => $what) {
            $out[] = ['page' => $path, 'signal' => 'status', 'before' => 200, 'after' => $what, 'message' => "The admin ($path) " . ($what === 'critical error' ? 'shows a critical error' : 'answers ' . ($what ?: 'nothing')) . ' to a signed-in administrator.'];
        }
        return $out;
    }

    /**
     * What an update could change in the database, to tell afterwards whether
     * it did: each table's columns, and each option's value (hashed), leaving
     * out VOLATILE ones.
     */
    public static function database()
    {
        global $wpdb;
        $tables = [];
        $columns = $wpdb->get_results($wpdb->prepare('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME, ORDINAL_POSITION', $wpdb->esc_like($wpdb->prefix) . '%'), ARRAY_N);
        foreach ($columns ?: [] as [$table, $column, $type]) {
            $tables[$table] = ($tables[$table] ?? '') . "$column $type,";
        }
        $where = implode(' AND ', array_fill(0, count(self::VOLATILE), 'option_name NOT LIKE %s'));
        $options = $wpdb->get_results($wpdb->prepare("SELECT option_name, MD5(option_value) FROM $wpdb->options WHERE $where", self::VOLATILE), ARRAY_N);
        return ['tables' => array_map('md5', $tables), 'options' => array_column($options ?: [], 1, 0)];
    }

    /** What changed in the database since database() returned $before, in a few words each; [] if nothing. */
    public static function database_changes(array $before)
    {
        $now = self::database();
        $out = [];
        $list = function ($what, array $names) use (&$out) {
            if ($names) {
                sort($names);
                $out[] = $what . ' ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' and ' . (count($names) - 5) . ' more' : '');
            }
        };
        foreach (['tables' => 'table', 'options' => 'option'] as $key => $noun) {
            $list("new {$noun}s:", array_keys(array_diff_key($now[$key], $before[$key])));
            $list("{$noun}s changed:", array_keys(array_diff_assoc(array_intersect_key($now[$key], $before[$key]), $before[$key])));
            $list("{$noun}s removed:", array_keys(array_diff_key($before[$key], $now[$key])));
        }
        return $out;
    }
}
