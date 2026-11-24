<?php
defined('ABSPATH') || exit;

/**
 * The nightly update run. Every night at 3am site time (plus a random 0-60
 * minutes chosen once per site, so a fleet doesn't start at once), the site
 * makes a full backup, lists what it would update, and goes through the
 * list one item at a time.
 *
 * A run is a queue saved in the database, worked on in chunks of about 20
 * seconds. Each chunk ends by asking the site to continue straight away (a
 * request to itself that it doesn't wait for), and WP-Cron and the hub's
 * wake-ups catch it if that request never arrives. Every step and item is
 * saved as soon as it's done, so a run that is cut off part-way picks up
 * where it stopped and never repeats finished work.
 *
 * For now every run is a dry run: it backs up and reports what it would
 * update, but changes nothing.
 */
class Site_MCP_Updates
{
    const OPTION = 'site_mcp_updates';
    const RUN = 'site_mcp_updates_run';
    const LOCK = 'site_mcp_updates.lock';
    const NIGHTLY = 'site_mcp_updates_nightly';
    const WORK = 'site_mcp_updates_work';

    const TIME = '03:00';
    /** Seconds of work per request (filter: site_mcp_updates_chunk_seconds). */
    const CHUNK_SECONDS = 20;
    /** WP-Cron picks the run up after this long if the request to continue never arrives. */
    const BACKSTOP = 2 * MINUTE_IN_SECONDS;
    /** A worker that hasn't let go of the run after this long is taken to have died. */
    const LOCK_SECONDS = 15 * MINUTE_IN_SECONDS;
    /** A step or item cut off this many times is given up on, so a run can't loop forever. */
    const ATTEMPTS = 3;
    /** A nightly run woken later than this after its start time waits for the next night instead of running in the day. */
    const LATE = 6 * HOUR_IN_SECONDS;
    /** Who the activity log says made the run's entries (there's no signed-in user). */
    const FROM = 'Nightly update run';

    public static function boot()
    {
        add_action(self::NIGHTLY, [__CLASS__, 'nightly']);
        add_action(self::WORK, [__CLASS__, 'work']);
        // The hub's wake-ups carry a running run on, and come every minute while it's going.
        add_action('site_mcp_tick', [__CLASS__, 'work']);
        add_filter('site_mcp_tick_running', fn ($running) => $running || (self::run()['status'] ?? '') === 'running');
        add_action('rest_api_init', [__CLASS__, 'routes']);
        self::schedule();
    }

    public static function deactivate()
    {
        wp_unschedule_hook(self::NIGHTLY);
        wp_unschedule_hook(self::WORK);
    }

    /** The run's request to itself to carry on, authorised by the running run's key. */
    public static function routes()
    {
        register_rest_route('site-mcp/v1', '/updates/continue', [
            'methods'             => 'POST',
            'permission_callback' => function (WP_REST_Request $request) {
                $run = self::run();
                return $run && $run['status'] === 'running' && hash_equals($run['key'], (string) $request->get_param('key'));
            },
            'callback'            => function () {
                ignore_user_abort(true);
                self::work();
                return new WP_REST_Response(null, 204);
            },
        ]);
    }

    public static function dry_run()
    {
        return true;
    }

    /** Settings: the run's time of day, and this site's offset in minutes. */
    public static function settings()
    {
        $saved = get_option(self::OPTION);
        if (!is_array($saved) || !isset($saved['offset'])) {
            $saved = (is_array($saved) ? $saved : []) + ['offset' => wp_rand(0, 60)];
            update_option(self::OPTION, $saved);
        }
        return $saved + ['time' => self::TIME];
    }

    /** When the next run starts, as a timestamp: the run's time of day in the site's timezone, plus the offset. */
    public static function next_start($after = null)
    {
        $settings = self::settings();
        [$hour, $minute] = array_map('intval', explode(':', $settings['time']));
        $now = (new DateTimeImmutable('@' . ($after ?? time())))->setTimezone(wp_timezone());
        foreach ([$now, $now->modify('+1 day')] as $day) {
            $start = $day->setTime($hour, $minute)->modify('+' . (int) $settings['offset'] . ' minutes');
            if ($start > $now) {
                return $start->getTimestamp();
            }
        }
    }

    /** The time the nightly run is scheduled for in WP-Cron, or null. */
    public static function scheduled()
    {
        foreach (_get_cron_array() ?: [] as $time => $hooks) {
            if (isset($hooks[self::NIGHTLY])) {
                return (int) $time;
            }
        }
        return null;
    }

    /**
     * Keeps the nightly event at the next start time, moving it when the
     * time, offset or timezone has changed. One that's already due is left
     * for WP-Cron to run.
     */
    public static function schedule()
    {
        $at = self::scheduled();
        if ($at && $at <= time()) {
            return;
        }
        $want = self::next_start();
        if ($at !== $want) {
            wp_unschedule_hook(self::NIGHTLY);
            wp_schedule_single_event($want, self::NIGHTLY, [$want]);
        }
    }

    /** The nightly event: starts tonight's run, or carries on one still going. */
    public static function nightly($due = null)
    {
        self::schedule();
        $run = self::run();
        if ($run && $run['status'] === 'running') {
            self::work();
            return;
        }
        if ($due && time() - (int) $due > self::LATE) {
            Site_MCP_Log::add('updates_run', ['from' => self::FROM], 'error', 'Tonight\'s update run was due at ' . wp_date('H:i', (int) $due) . ", but the site wasn't woken until " . wp_date('H:i') . ', so it waits for the next night rather than run in the day.');
            return;
        }
        self::start('schedule');
    }

    /**
     * Starts a run and works its first chunk. $trigger is "schedule" or
     * "manual". Returns false if a run is already going (it carries on
     * instead).
     */
    public static function start($trigger = 'manual')
    {
        if (!self::lock()) {
            return false; // Another request is working on a run, or starting one.
        }
        try {
            $run = self::run();
            if ($run && $run['status'] === 'running') {
                return false;
            }
            $steps = [];
            foreach (array_keys(self::steps()) as $key) {
                $steps[$key] = ['status' => 'pending', 'attempts' => 0];
            }
            $run = [
                'id'       => gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(4, false)),
                'key'      => wp_generate_password(32, false),
                'trigger'  => $trigger,
                'dry_run'  => self::dry_run(),
                'status'   => 'running',
                'started'  => microtime(true),
                'steps'    => $steps,
                'items'    => [],
                'skipped'  => [],
            ];
            self::save($run);
        } finally {
            self::unlock();
        }
        self::log($run, [], 'ok', $run['dry_run'] ? 'Started a dry run: the site is backed up and the updates are listed, but nothing is changed.' : 'Started the update run.');
        Site_MCP_Hub::report(self::report($run), false);
        self::work();
        return true;
    }

    /* ---------- The queue ---------- */

    /**
     * The steps of a run, in order. Each is a callable(array &$run) that does
     * one piece of work and returns a message when the step is finished, or
     * null when there's more (a "chunked" step, like the items, which does one
     * item per call). A step that throws has failed; if it's "needed", the
     * rest of the run is skipped, apart from the report.
     */
    private static function steps()
    {
        return [
            'backup'      => ['run' => [__CLASS__, 'step_backup'], 'needed' => true],
            'plan'        => ['run' => [__CLASS__, 'step_plan'], 'needed' => true],
            'fingerprint' => ['run' => [__CLASS__, 'step_fingerprint'], 'needed' => true, 'chunked' => true],
            'items'       => ['run' => [__CLASS__, 'step_items'], 'chunked' => true],
            'report'      => ['run' => [__CLASS__, 'step_report']],
        ];
    }

    /**
     * Works on the running run for about CHUNK_SECONDS, then asks the site to
     * carry on. Only one request works on a run at a time; others return
     * straight away.
     */
    public static function work()
    {
        if (!self::lock()) {
            return;
        }
        try {
            $run = self::run();
            if (!$run || $run['status'] !== 'running') {
                return;
            }
            Site_MCP_Health::$exempt = true; // Long by design.
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (!wp_next_scheduled(self::WORK)) {
                wp_schedule_single_event(time() + self::BACKSTOP, self::WORK);
            }
            $until = microtime(true) + (float) apply_filters('site_mcp_updates_chunk_seconds', self::CHUNK_SECONDS);
            do {
                self::advance($run);
                self::lock(true);
            } while ($run['status'] === 'running' && microtime(true) < $until);
        } finally {
            self::unlock();
        }
        if ($run['status'] === 'running') {
            self::continue_soon($run);
        } else {
            wp_unschedule_hook(self::WORK);
            Site_MCP_Hub::report(self::report($run)); // The run finished in this request.
            Site_MCP_Audit::after_update_run();
        }
    }

    /** Does one piece of work: part of the first unfinished step. */
    private static function advance(array &$run)
    {
        $steps = self::steps();
        foreach ($run['steps'] as $key => $state) {
            if (in_array($state['status'], ['done', 'failed', 'skipped'], true)) {
                continue;
            }
            $step = $steps[$key];
            $chunked = !empty($step['chunked']);
            if ($state['status'] === 'pending') {
                $run['steps'][$key]['started'] = microtime(true);
            }
            $run['steps'][$key]['status'] = 'started';
            if (!$chunked && ++$run['steps'][$key]['attempts'] > self::ATTEMPTS) {
                $message = null;
                $error = 'It was cut off part-way ' . self::ATTEMPTS . ' times, so it was given up on. The server may be stopping long requests.';
            } else {
                if (!$chunked) {
                    self::save($run); // So a request that dies here counts as an attempt.
                }
                try {
                    $message = call_user_func_array($step['run'], [&$run]);
                    $error = null;
                } catch (Throwable $e) {
                    $message = null;
                    $error = $e->getMessage();
                }
            }
            if ($message === null && $error === null) {
                self::save($run);
                return;
            }
            $run['steps'][$key]['status'] = $error === null ? 'done' : 'failed';
            $run['steps'][$key]['finished'] = microtime(true);
            $run['steps'][$key]['message'] = $error ?? $message;
            if ($error !== null) {
                self::log($run, ['step' => $key], 'error', ucfirst($key) . " failed: $error");
                if (!empty($step['needed'])) {
                    $run['failed'] = ucfirst($key) . " failed, so nothing was updated: $error";
                    foreach ($run['steps'] as $other => $rest) {
                        if ($other !== 'report' && $rest['status'] === 'pending') {
                            $run['steps'][$other]['status'] = 'skipped';
                        }
                    }
                }
            }
            self::save($run);
            return;
        }
        $run['status'] = empty($run['failed']) ? 'done' : 'failed';
        $run['finished'] = microtime(true);
        self::save($run);
    }

    /** Asks the site to carry on with the run now, without waiting for the answer. WP-Cron is the backstop. */
    private static function continue_soon(array $run)
    {
        wp_remote_post(rest_url('site-mcp/v1/updates/continue'), [
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body'      => ['key' => $run['key']],
        ]);
    }

    /* ---------- Steps ---------- */

    private static function step_backup(array &$run)
    {
        $backup = Site_MCP_Backup::create('Before the nightly update run', true);
        $run['backup'] = $backup['id'];
        $message = "Backed up as {$backup['id']}.";
        self::log($run, ['step' => 'backup'], 'ok', $message . ($backup['notes'] ? ' ' . implode(' ', $backup['notes']) : ''));
        return $message;
    }

    /** Builds the list: what has an update, minus what's left out. */
    private static function step_plan(array &$run)
    {
        self::refresh();
        $run['items'] = [];
        $run['skipped'] = [];
        foreach (self::kinds() as $kind => $def) {
            $found = call_user_func($def['collect']);
            usort($found, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            foreach ($found as $item) {
                $item = ['kind' => $kind] + $item;
                $reason = self::skip_reason($item);
                if ($reason) {
                    $run['skipped'][] = $item + ['reason' => $reason];
                } else {
                    $run['items'][] = $item + ['status' => 'pending', 'attempts' => 0];
                }
            }
        }
        $count = count($run['items']);
        $message = sprintf(_n('Found %d update', 'Found %d updates', $count), $count) . ($run['skipped'] ? sprintf(', and left out %d.', count($run['skipped'])) : '.');
        self::log($run, ['step' => 'plan'], 'ok', $message);
        foreach ($run['skipped'] as $item) {
            self::log($run, ['item' => $item['item']], 'ok', "Left out {$item['name']}: {$item['reason']}");
        }
        return $message;
    }

    /**
     * The baseline for the layout check: a fingerprint of each key page, one
     * page per call, kept in $run['fingerprint'] (see Site_MCP_Fingerprint).
     * A page whose fetch was cut off ATTEMPTS times is recorded as not
     * answering.
     */
    private static function step_fingerprint(array &$run)
    {
        if (!isset($run['fingerprint'])) {
            $run['fingerprint'] = ['taken' => time(), 'pages' => [], 'todo' => Site_MCP_Fingerprint::pages(), 'tries' => [], 'assets' => []];
            return null;
        }
        $fingerprint = &$run['fingerprint'];
        foreach ($fingerprint['todo'] as $path => $why) {
            $fingerprint['tries'][$path] = ($fingerprint['tries'][$path] ?? 0) + 1;
            if ($fingerprint['tries'][$path] > self::ATTEMPTS) {
                $fingerprint['pages'][$path] = ['why' => $why, 'status' => 0];
            } else {
                self::save($run); // So a request that dies here counts as an attempt.
                $fingerprint['pages'][$path] = ['why' => $why] + Site_MCP_Fingerprint::take($path, $fingerprint['assets']);
            }
            unset($fingerprint['todo'][$path]);
            return null;
        }
        unset($fingerprint['todo'], $fingerprint['tries'], $fingerprint['assets']);
        $count = count($fingerprint['pages']);
        $message = sprintf(_n('Fingerprinted %d key page for the layout check.', 'Fingerprinted %d key pages for the layout check.', $count), $count);
        self::log($run, ['step' => 'fingerprint'], 'ok', $message);
        return $message;
    }

    /** One item per call. */
    private static function step_items(array &$run)
    {
        foreach ($run['items'] as $i => $item) {
            if (!in_array($item['status'], ['pending', 'started'], true)) {
                continue;
            }
            $item = &$run['items'][$i];
            $item['started'] = $item['started'] ?? microtime(true);
            if (++$item['attempts'] > self::ATTEMPTS) {
                [$status, $message] = ['failed', "Gave up on {$item['name']}: it was cut off part-way " . self::ATTEMPTS . ' times.'];
            } else {
                $item['status'] = 'started';
                self::save($run); // So a request that dies here counts as an attempt.
                try {
                    [$status, $message] = self::process($run, $item);
                } catch (Throwable $e) {
                    [$status, $message] = ['failed', "{$item['name']} failed: " . $e->getMessage()];
                }
            }
            $item['status'] = $status;
            $item['message'] = $message;
            $item['finished'] = microtime(true);
            self::log($run, ['item' => $item['item']], $status === 'failed' ? 'error' : 'ok', $message);
            return null;
        }
        $count = count($run['items']);
        return $count ? sprintf(_n('Went through %d item.', 'Went through %d items.', $count), $count) : 'Nothing to update.';
    }

    /**
     * Does one item. Returns [status, message]. A dry run only says what it
     * would do, and runs the layout check, so it shows what the check would
     * flag (with nothing changed, a false alarm) before updates are made for real.
     * The differences found are kept in $item['check'].
     */
    private static function process(array $run, array &$item)
    {
        $change = $item['from'] !== '' ? "from {$item['from']} to {$item['to']}" : "to {$item['to']}";
        if (!isset($run['fingerprint']['pages'])) {
            return ['would_update', "Would update {$item['name']} $change."]; // A run started before the layout check existed.
        }
        $item['check'] = Site_MCP_Fingerprint::check($run['fingerprint']);
        $check = $item['check'] ? ' The layout check would flag: ' . implode(' ', array_column($item['check'], 'message')) : ' The layout check passes.';
        return ['would_update', "Would update {$item['name']} $change.$check"];
    }

    private static function step_report(array &$run)
    {
        $count = count(array_filter($run['items'], fn ($item) => $item['status'] === 'would_update'));
        $flagged = count(array_filter($run['items'], fn ($item) => !empty($item['check'])));
        $seconds = round(microtime(true) - $run['started']);
        if (!empty($run['failed'])) {
            $message = $run['failed'];
        } elseif ($run['dry_run']) {
            $message = 'Dry run finished in ' . $seconds . ' s: ' . sprintf(_n('%d update', '%d updates', $count), $count) . ' would be made' . ($run['skipped'] ? ', ' . count($run['skipped']) . ' left out' : '') . '. Nothing was changed.'
                . ($flagged ? ' ' . sprintf(_n('The layout check would have flagged %d of them; see its message.', 'The layout check would have flagged %d of them; see their messages.', $flagged), $flagged) : '');
        } else {
            $message = "Update run finished in $seconds s.";
        }
        $run['message'] = $message;
        self::log($run, ['step' => 'report'], empty($run['failed']) ? 'ok' : 'error', $message);
        return $message;
    }

    /**
     * The run as the hub's report has it: results and versions, with no
     * secrets (the run's key) and no download addresses.
     */
    private static function report(array $run)
    {
        $time = fn ($t) => isset($t) ? gmdate('Y-m-d\TH:i:s\Z', (int) $t) : null;
        $pick = fn (array $list, array $keys) => array_map(fn ($item) => array_intersect_key($item, array_flip($keys)), $list);
        return [
            'versions' => ['site_mcp' => SITE_MCP_VERSION, 'wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION],
            'run'      => array_filter([
                'id'       => $run['id'],
                'trigger'  => $run['trigger'],
                'dry_run'  => (bool) $run['dry_run'],
                'status'   => $run['status'],
                'started'  => $time($run['started']),
                'finished' => $time($run['finished'] ?? null),
                'message'  => $run['message'] ?? null,
                'failed'   => $run['failed'] ?? null,
            ], fn ($v) => $v !== null) + [
                'items'   => $pick($run['items'], ['kind', 'item', 'name', 'from', 'to', 'status', 'message']),
                'skipped' => $pick($run['skipped'], ['kind', 'item', 'name', 'from', 'to', 'reason']),
            ],
            'held'     => [], // Items held back after breaking the site (ticket 08).
        ];
    }

    /* ---------- What can be updated ---------- */

    /**
     * Kinds of item, in the order they're updated. Each collects the items
     * that have an update: [item (its id), name, from, to, package (whether a
     * download is offered)]. Download addresses aren't kept: premium plugins
     * put licence keys in them.
     */
    private static function kinds()
    {
        return [
            'core'        => ['collect' => [__CLASS__, 'core_updates']],
            'plugin'      => ['collect' => [__CLASS__, 'plugin_updates']],
            'theme'       => ['collect' => [__CLASS__, 'theme_updates']],
            'translation' => ['collect' => [__CLASS__, 'translation_updates']],
        ];
    }

    /** Asks WordPress.org (and premium plugins' own updaters) what's new, without starting WordPress's own auto-updates. */
    private static function refresh()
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

    private static function core_updates()
    {
        foreach ((array) (get_site_transient('update_core')->updates ?? []) as $offer) {
            if (($offer->response ?? '') === 'upgrade') {
                return [['item' => 'wordpress', 'name' => 'WordPress', 'from' => get_bloginfo('version'), 'to' => (string) $offer->current, 'package' => !empty($offer->packages->full ?? $offer->download ?? '')]];
            }
        }
        return [];
    }

    private static function plugin_updates()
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

    private static function theme_updates()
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

    private static function translation_updates()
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
            $out[] = ['item' => "$update->type/$update->slug/$update->language", 'name' => "$name ($update->language translation)", 'from' => '', 'to' => (string) $update->version, 'package' => !empty($update->package)];
        }
        return $out;
    }

    /** Why an item is left out of the run, or null. */
    private static function skip_reason(array $item)
    {
        if ($item['kind'] === 'plugin' && dirname($item['item']) === dirname(plugin_basename(SITE_MCP_FILE))) {
            return 'Site MCP is never updated by this run; it has its own updates.';
        }
        if ($item['kind'] === 'plugin' && $item['item'] === Site_MCP_Features::BASENAME) {
            return "Site Features is this site's own code, so it has no updates to download.";
        }
        if ($item['kind'] === 'theme' && self::custom_theme($item['item'])) {
            return "This is the site's own theme (it has version history in Site MCP), so it's never replaced by a download.";
        }
        if (!$item['package']) {
            return 'A new version is out, but no download is offered. For a premium plugin or theme this usually means its licence has lapsed.';
        }
        return null;
    }

    /** Whether a theme is the site's own: Site MCP keeps its version history. Such themes have no update source. */
    private static function custom_theme($stylesheet)
    {
        try {
            return is_dir(Site_MCP_Code::theme($stylesheet)->git_dir());
        } catch (Site_MCP_Error $e) {
            return false;
        }
    }

    /* ---------- State ---------- */

    /** The running or last run, read fresh from the database (another request may have moved it on). */
    public static function run()
    {
        wp_cache_delete(self::RUN, 'options');
        $run = get_option(self::RUN);
        return is_array($run) ? $run : null;
    }

    private static function save(array $run)
    {
        update_option(self::RUN, $run, false);
    }

    /**
     * Takes the run's lock, or returns false if another request holds it (and
     * hasn't been stuck for LOCK_SECONDS). $renew refreshes a lock this
     * request holds, so a long run isn't mistaken for a stuck one.
     */
    private static function lock($renew = false)
    {
        global $wpdb;
        if ($renew) {
            return (bool) $wpdb->update($wpdb->options, ['option_value' => time()], ['option_name' => self::LOCK]);
        }
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, time()))) {
            return true;
        }
        $held = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", self::LOCK));
        // Take over a stuck lock only if no one else took it over first.
        return $held < time() - self::LOCK_SECONDS && $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s", time(), self::LOCK, $held));
    }

    private static function unlock()
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::LOCK]);
    }

    private static function log(array $run, array $args, $status, $message)
    {
        Site_MCP_Log::add('updates_run', ['from' => self::FROM, 'run' => $run['id']] + $args, $status, $message);
    }

    /** What updates_status shows. */
    public static function status()
    {
        self::schedule();
        $settings = self::settings();
        return [
            'dry_run'  => self::dry_run(),
            'schedule' => [
                'time'           => $settings['time'],
                'offset_minutes' => (int) $settings['offset'],
                'timezone'       => wp_timezone_string(),
                'next_run'       => self::scheduled() ? wp_date('Y-m-d H:i', self::scheduled()) : null,
            ],
            'last_run' => self::describe(self::run()),
        ];
    }

    /** A run as updates_status shows it: local times, durations, and no secrets. */
    private static function describe($run)
    {
        if (!$run) {
            return null;
        }
        $times = function (array $thing) {
            $out = [];
            foreach (['started', 'finished'] as $key) {
                if (isset($thing[$key])) {
                    $out[$key] = wp_date('Y-m-d H:i:s', (int) $thing[$key]);
                }
            }
            if (isset($thing['started'], $thing['finished'])) {
                $out['seconds'] = round($thing['finished'] - $thing['started'], 1);
            }
            return $out;
        };
        $steps = [];
        foreach ($run['steps'] as $key => $step) {
            $steps[] = ['step' => $key, 'status' => $step['status']] + $times($step) + (isset($step['message']) ? ['message' => $step['message']] : []);
        }
        $items = array_map(function ($item) use ($times) {
            return array_intersect_key($item, array_flip(['kind', 'item', 'name', 'from', 'to', 'status', 'message', 'check'])) + $times($item);
        }, $run['items']);
        $skipped = array_map(function ($item) {
            return array_intersect_key($item, array_flip(['kind', 'item', 'name', 'from', 'to', 'reason']));
        }, $run['skipped']);
        return [
            'id'      => $run['id'],
            'status'  => $run['status'],
            'dry_run' => $run['dry_run'],
            'trigger' => $run['trigger'],
        ] + $times($run) + array_filter([
            'message' => $run['message'] ?? null,
            'backup'  => $run['backup'] ?? null,
        ]) + [
            'steps'   => $steps,
            'fingerprint' => isset($run['fingerprint']['taken']) ? ['taken' => wp_date('Y-m-d H:i:s', $run['fingerprint']['taken']), 'pages' => $run['fingerprint']['pages']] : null,
            'items'   => $items,
            'skipped' => $skipped,
        ];
    }
}
