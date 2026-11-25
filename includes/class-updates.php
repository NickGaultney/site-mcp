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
 * Until live mode is switched on (the "live" setting, or
 * SITE_MCP_UPDATES_LIVE in wp-config.php), every run is a dry run: it backs
 * up and reports what it would update, but changes nothing.
 *
 * A live run updates WordPress itself (major versions too), then plugins,
 * themes and translations, one at a time, and undoes only the one that breaks
 * the site: it copies the item's files aside, updates it with WordPress's
 * upgrader, runs the layout check, and if that fails puts the files back,
 * switches on again what the update switched off, and checks again.
 * WordPress's own copy of the old version is deleted when its request ends
 * (and it keeps none of itself or of translations), so the run keeps its own
 * (beside the backups), which also lets a worker that died part-way put
 * things back in a later request. Files are all it can undo: an update that
 * changed the database (WordPress's own database upgrade, for one) is
 * reported as "rolled back, database may have changed", and the run's backup
 * has the database as it was.
 *
 * While a live run makes the updates, WordPress's own auto-updates are off
 * for everything it manages, so nothing is updated unchecked.
 *
 * An item that fails is held: retried in each of the next HOLD_RETRIES runs,
 * then left alone until the hold is cleared or a newer version comes out.
 *
 * The site's owner (and their Claude) can exclude plugins and themes, move the
 * run to another time of day and clear holds, but not turn the run off: only
 * SITE_MCP_AUTO_UPDATES = false in wp-config.php does that, so a site can't
 * be opted out of its security fixes by accident.
 */
class Site_MCP_Updates
{
    const OPTION = 'site_mcp_updates';
    const RUN = 'site_mcp_updates_run';
    const LOCK = 'site_mcp_updates.lock';
    const NIGHTLY = 'site_mcp_updates_nightly';
    const WORK = 'site_mcp_updates_work';
    /** Items held back after failing, by item id (autoload off). Kept apart from the run, so a tool can clear a hold while a run is going. */
    const HOLDS = 'site_mcp_updates_holds';
    /** How many more runs a held item is retried in, after the one it first failed in, before it stays held until the hold is cleared. */
    const HOLD_RETRIES = 3;
    /** Item statuses that hold the item. */
    const HOLD_STATUSES = ['failed', 'rolled_back', 'rolled_back_db', 'rollback_failed'];
    /**
     * Options left out when looking for database changes an update made: ones
     * that change on their own (transients, cron, Site MCP's own state, the
     * state of the update checker many premium plugins share) or that the
     * update and its undo change themselves. LIKE patterns.
     */
    const VOLATILE = ['\\_transient\\_%', '\\_site\\_transient\\_%', 'site\\_mcp%', 'cron', 'rewrite\\_rules', 'active\\_plugins', 'recently\\_activated', 'uninstall\\_plugins', 'recovery\\_%', '%\\_paused\\_extensions', 'auto\\_updater.lock', 'core\\_updater.lock', 'external\\_updates-%'];

    const TIME = '03:00';
    /** Seconds of work per request (filter: site_mcp_updates_chunk_seconds). */
    const CHUNK_SECONDS = 20;
    /** WP-Cron picks the run up after this long if the request to continue never arrives. */
    const BACKSTOP = 2 * MINUTE_IN_SECONDS;
    /** A worker that hasn't let go of the run after this long is taken to have died. */
    const LOCK_SECONDS = 15 * MINUTE_IN_SECONDS;
    /** A step or item cut off this many times is given up on, so a run can't loop forever. */
    const ATTEMPTS = 3;
    /** A nightly run woken later than this after its start time waits for the next night instead of running in the day (unless no run has started for a day). */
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
        // While the run makes the updates, WordPress's own auto-updates would make them unchecked.
        foreach (['core', 'plugin', 'theme', 'translation'] as $type) {
            add_filter("auto_update_$type", fn ($update, $item = null) => self::makes_updates() && self::manages($type, $item) ? false : $update, PHP_INT_MAX, 2);
        }
        // wp-admin installs translations straight after a plugin, theme or core update; the run does them as items of their own.
        add_filter('async_update_translation', fn ($update) => self::makes_updates() ? false : $update, PHP_INT_MAX);
        // "WordPress X is out, please update": the run updates it.
        add_filter('send_core_update_notification_email', fn ($notify) => self::makes_updates() ? false : $notify, PHP_INT_MAX);
        self::schedule();
    }

    public static function deactivate()
    {
        wp_unschedule_hook(self::NIGHTLY);
        wp_unschedule_hook(self::WORK);
        Site_MCP_Update_Guard::disarm();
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
                Site_MCP_Update_Guard::reached();
                ignore_user_abort(true);
                self::work();
                return new WP_REST_Response(null, 204);
            },
        ]);
    }

    /**
     * Whether runs only report what they would do. SITE_MCP_UPDATES_LIVE in
     * wp-config.php decides when it's defined; otherwise the "live" setting
     * (off unless it's switched on). A run keeps the mode it started with.
     */
    public static function dry_run()
    {
        if (defined('SITE_MCP_UPDATES_LIVE')) {
            return !SITE_MCP_UPDATES_LIVE;
        }
        return empty(self::settings()['live']);
    }

    /**
     * Whether the run happens at all. Only SITE_MCP_AUTO_UPDATES = false in
     * wp-config.php turns it off: it's the maintainer's switch, so a client
     * can't opt the site out of its security fixes from the dashboard or
     * through Claude (they can exclude single plugins and themes instead).
     * The nightly audits run either way.
     */
    public static function enabled()
    {
        return !defined('SITE_MCP_AUTO_UPDATES') || (bool) SITE_MCP_AUTO_UPDATES;
    }

    /**
     * Whether the run makes the site's updates: it's on and live. WordPress's
     * own auto-updates are off for what it manages then, and come back when
     * it's turned off or is only a dry run (which changes nothing).
     */
    public static function makes_updates()
    {
        return self::enabled() && !self::dry_run();
    }

    /**
     * Whether the run updates an item WordPress's auto-updater is asking
     * about ($item is its update offer): everything but Site MCP, which
     * updates itself from its own releases. Excluded items too: an exclusion
     * means "hold this back", which WordPress updating it would undo.
     */
    private static function manages($type, $item)
    {
        return !($type === 'plugin' && dirname((string) ($item->plugin ?? '')) === dirname(plugin_basename(SITE_MCP_FILE)));
    }

    /**
     * Settings: the run's time of day, this site's offset in minutes, whether
     * live mode is on, and the plugins and themes the owner excluded
     * ({item id: {kind, item, name, since, by, note}}). Only the owner's
     * changes write it, never the worker.
     */
    public static function settings()
    {
        $saved = get_option(self::OPTION);
        if (!is_array($saved) || !isset($saved['offset'])) {
            $saved = (is_array($saved) ? $saved : []) + ['offset' => wp_rand(0, 60)];
            update_option(self::OPTION, $saved);
        }
        return $saved + ['time' => self::TIME, 'live' => false, 'exclude' => []];
    }

    private static function save_settings(array $changes)
    {
        update_option(self::OPTION, array_merge(self::settings(), $changes));
    }

    /* ---------- The owner's controls ---------- */

    /** The plugins and themes the owner keeps out of the run, by item id. */
    public static function excluded()
    {
        return (array) self::settings()['exclude'];
    }

    /**
     * Keeps a plugin or theme out of the run ($exclude true), or lets it back
     * in. $item is a plugin file ("akismet/akismet.php"), a plugin's folder,
     * or a theme's folder; $kind ("plugin" or "theme") settles a folder that
     * is both. Returns a sentence saying what changed. Throws if there's no
     * such plugin or theme.
     */
    public static function exclude($item, $exclude = true, $kind = null, $note = '')
    {
        $item = trim((string) $item);
        $list = self::excluded();
        if (!$exclude) {
            $id = isset($list[$item]) ? $item : array_key_first(array_filter($list, fn ($entry) => dirname($entry['item']) === $item && (!$kind || $entry['kind'] === $kind)));
            if ($id === null) {
                throw new Site_MCP_Error("$item isn't excluded." . ($list ? ' Excluded: ' . implode(', ', array_keys($list)) . '.' : ' Nothing is.'));
            }
            $name = $list[$id]['name'];
            unset($list[$id]);
            self::save_settings(['exclude' => $list]);
            return "$name is back in the nightly updates.";
        }
        [$kind, $id, $name] = self::find($item, $kind);
        if ($kind === 'plugin' && dirname($id) === dirname(plugin_basename(SITE_MCP_FILE))) {
            throw new Site_MCP_Error('Site MCP is never updated by the nightly run; it has its own updates.');
        }
        $user = wp_get_current_user();
        $list[$id] = ['kind' => $kind, 'item' => $id, 'name' => $name, 'since' => $list[$id]['since'] ?? time(), 'by' => $user->exists() ? $user->display_name : '', 'note' => sanitize_text_field((string) $note)];
        self::save_settings(['exclude' => $list]);
        return "$name is excluded from the nightly updates: the run leaves it out until the exclusion is removed. Its updates are up to you (or your maintainer).";
    }

    /**
     * Moves the run to another time of day ("HH:MM", site time). This site's
     * offset is still added, so a fleet set to the same time doesn't start at
     * once. The nightly audits follow. Throws for a time that isn't one.
     */
    public static function set_time($time)
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim((string) $time), $m)) {
            throw new Site_MCP_Error("Give the time as HH:MM in the site's time (24-hour), e.g. 01:30, not \"$time\".");
        }
        $time = sprintf('%02d:%s', $m[1], $m[2]);
        self::save_settings(['time' => $time]);
        self::schedule();
        Site_MCP_Audit::schedule();
        $offset = (int) self::settings()['offset'];
        if (!self::enabled()) {
            return "The nightly updates are set to start at $time site time, plus this site's $offset minutes, but they're turned off for this site in wp-config.php (SITE_MCP_AUTO_UPDATES), so they won't run until the maintainer turns them back on.";
        }
        return "The nightly updates now start at $time site time, plus this site's $offset minutes: next at " . wp_date('Y-m-d H:i', self::scheduled()) . '.';
    }

    /** An installed plugin or theme by file or folder: [kind, item id, name]. */
    private static function find($item, $kind)
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $found = [];
        if ($kind !== 'theme') {
            foreach (get_plugins() as $file => $plugin) {
                if ($file === $item || dirname($file) === $item) {
                    $found[] = ['plugin', $file, $plugin['Name']];
                }
            }
        }
        if ($kind !== 'plugin' && wp_get_theme($item)->exists()) {
            $found[] = ['theme', $item, wp_get_theme($item)->get('Name')];
        }
        if (!$found) {
            throw new Site_MCP_Error("No plugin or theme called $item is installed. Pass a plugin's file (as plugins_list shows it) or folder, or a theme's folder.");
        }
        if (count($found) > 1) {
            throw new Site_MCP_Error("$item is both a plugin and a theme here. Pass kind: \"plugin\" or \"theme\".");
        }
        return $found[0];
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
     * for WP-Cron to run. While the run is turned off there's no event (the
     * nightly audits keep their own).
     */
    public static function schedule()
    {
        $at = self::scheduled();
        if (!self::enabled()) {
            if ($at) {
                wp_unschedule_hook(self::NIGHTLY);
            }
            return;
        }
        if ($at && $at <= time()) {
            return;
        }
        $want = self::next_start();
        if ($at !== $want) {
            wp_unschedule_hook(self::NIGHTLY);
            wp_schedule_single_event($want, self::NIGHTLY, [$want]);
        }
    }

    /** The nightly event: starts tonight's run, or carries on one still going (even after the run is turned off, so it ends cleanly). */
    public static function nightly($due = null)
    {
        self::schedule();
        $run = self::run();
        if ($run && $run['status'] === 'running') {
            self::work();
            return;
        }
        if (!self::enabled()) {
            return;
        }
        if ($due && time() - (int) $due > self::LATE) {
            $late = 'Tonight\'s update run was due at ' . wp_date('H:i', (int) $due) . ", but the site wasn't woken until " . wp_date('H:i');
            if ($run && time() - (int) $run['started'] < DAY_IN_SECONDS) {
                Site_MCP_Log::add('updates_run', ['from' => self::FROM], 'error', "$late, so it waits for the next night rather than run in the day.");
                return;
            }
            // A site nobody visits at night (and that the hub doesn't wake) would otherwise never run.
            Site_MCP_Log::add('updates_run', ['from' => self::FROM], 'error', "$late. But no run has started for a day, so it runs now.");
        }
        self::start('schedule');
    }

    /**
     * Starts a run and works its first chunk. $trigger is "schedule" or
     * "manual". Returns false if a run is already going (it carries on
     * instead), or the run is turned off.
     */
    public static function start($trigger = 'manual')
    {
        if (!self::enabled()) {
            return false;
        }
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
            Site_MCP_Update_Guard::sync(self::dirty_item($run));
            // A request the item was left out of only puts that item's files back (or finishes checking it); the rest needs it loaded.
            $left = Site_MCP_Update_Guard::left_out();
            while ($left === null || self::dirty_item($run) === $left) {
                self::advance($run);
                self::lock(true);
                Site_MCP_Update_Guard::sync(self::dirty_item($run));
                if ($run['status'] !== 'running' || microtime(true) >= $until) {
                    break;
                }
            }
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

    /** The item whose files may not be the old ones (its update has started and they aren't back yet), or null. */
    private static function dirty_item(array $run)
    {
        foreach ($run['items'] ?? [] as $item) {
            if ($item['status'] === 'started' && !empty($item['undo']['dirty'])) {
                return $item['item'];
            }
        }
        return null;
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
        $offered = [];
        foreach (self::kinds() as $kind => $def) {
            $found = call_user_func($def['collect']);
            usort($found, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            foreach ($found as $item) {
                $item = ['kind' => $kind] + $item;
                $offered[$item['item']] = $item['to'];
                $reason = self::skip_reason($item, $run);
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
        // A held item with no update waiting any more (updated by hand, say) has nothing left to hold back. A dry run changes nothing, so it only says so.
        foreach (self::holds() as $id => $hold) {
            if (!isset($offered[$id])) {
                $message = $run['dry_run'] ? "{$hold['name']} no longer has an update waiting, so a live run would stop holding it." : "{$hold['name']} no longer has an update waiting, so it isn't held any more.";
            } elseif (self::held_for_good($hold) && self::newer($offered[$id], $hold)) {
                // The author may have fixed what broke: the new version gets its own tries.
                $message = "{$hold['name']} {$offered[$id]} is out, newer than the {$hold['version']} that failed, so " . ($run['dry_run'] ? 'a live run would stop holding it and try it again.' : "it isn't held any more and is tried again.");
            } else {
                continue;
            }
            if (!$run['dry_run']) {
                self::release($id);
            }
            self::log($run, ['item' => $id], 'ok', $message);
        }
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

    /**
     * One piece of an item per call. A dry run does an item in one piece; a
     * live item takes several (see live_piece()), so a request cut off
     * part-way loses only the piece it was on. A piece cut off ATTEMPTS
     * times is given up on.
     */
    private static function step_items(array &$run)
    {
        foreach ($run['items'] as $i => $item) {
            if (!in_array($item['status'], ['pending', 'started'], true)) {
                continue;
            }
            $item = &$run['items'][$i];
            $item['started'] = $item['started'] ?? microtime(true);
            $broken = $run['dry_run'] ? null : array_values(array_filter($run['items'], fn ($other) => $other['status'] === 'rollback_failed'))[0] ?? null;
            if ($broken) {
                // Every check would fail from here on, and each update would be wrongly undone.
                [$status, $message] = ['not_tried', "Not updated: the site still failed the layout check after {$broken['name']} was put back, so the run stopped updating."];
            } elseif (!$run['dry_run']) {
                $item['status'] = 'started';
                $done = self::live_piece($run, $item);
                if ($done === null) {
                    self::save($run);
                    return null;
                }
                [$status, $message] = $done;
            } elseif (++$item['attempts'] > self::ATTEMPTS) {
                [$status, $message] = ['failed', "Gave up on {$item['name']}: it was cut off part-way " . self::ATTEMPTS . ' times.'];
            } else {
                $item['status'] = 'started';
                self::save($run); // So a request that dies here counts as an attempt.
                try {
                    [$status, $message] = self::process($run, $item);
                } catch (Throwable $e) {
                    [$status, $message] = ['failed', "{$item['name']} failed: " . self::scrub($e->getMessage())];
                }
            }
            if (!$run['dry_run']) {
                self::tidy($item);
                if (in_array($status, self::HOLD_STATUSES, true)) {
                    $message .= ' ' . self::hold($item, $message);
                } elseif ($status === 'updated' && isset(self::holds()[$item['item']])) {
                    self::release($item['item']);
                    $message .= ' It was held after failing before, and isn\'t any more.';
                }
            }
            $item['status'] = $status;
            $item['message'] = $message;
            $item['finished'] = microtime(true);
            $found = !$run['dry_run'] && !empty($item['check']) ? ' The layout check found: ' . implode(' ', array_column($item['check'], 'message')) : '';
            $found .= !empty($item['recheck']) ? ' After putting it back: ' . implode(' ', array_column($item['recheck'], 'message')) : '';
            self::log($run, ['item' => $item['item']], in_array($status, self::HOLD_STATUSES, true) ? 'error' : 'ok', $message . $found);
            return null;
        }
        $count = count($run['items']);
        return $count ? sprintf(_n('Went through %d item.', 'Went through %d items.', $count), $count) : 'Nothing to update.';
    }

    /**
     * Does one item in a dry run. Returns [status, message]. It only says
     * what it would do, and runs the layout check, so it shows what the check
     * would flag (with nothing changed, a false alarm) before updates are made
     * for real. The differences found are kept in $item['check'].
     */
    private static function process(array &$run, array &$item)
    {
        $change = $item['from'] !== '' ? "from {$item['from']} to {$item['to']}" : "to {$item['to']}";
        if (!isset($run['fingerprint']['pages'])) {
            return ['would_update', "Would update {$item['name']} $change."]; // A run started before the layout check existed.
        }
        $item['check'] = self::layout_check($run);
        $check = $item['check'] ? ' The layout check would flag: ' . implode(' ', array_column($item['check'], 'message')) : ' The layout check passes.';
        return ['would_update', "Would update {$item['name']} $change.$check"];
    }

    /* ---------- Live updates, with undo for one item ---------- */

    /**
     * Does the next piece of a live item: returns null when there's more, or
     * [status, message] when the item is done. $item['undo'] keeps where it
     * got to (phase), so a request that dies part-way loses only its piece,
     * and what's needed to put the item back from a later request: the copy
     * of its files, what was switched on, and the database as it was.
     *
     * The phases: copy (the item's files aside, a folder per piece, then the
     * database snapshot), update (WordPress's upgrader), check (the layout
     * check, a page per piece, then the admin), and if the check fails or the
     * update stopped part-way, undo (the files back, a folder per piece) and
     * recheck (the layout check again). "dirty" is set from just before the
     * upgrader starts until the files are back, while they may not be the
     * old ones. A piece cut off ATTEMPTS times in a row is given up on.
     */
    private static function live_piece(array &$run, array &$item)
    {
        if (!isset($item['undo'])) {
            $item['undo'] = ['phase' => 'copy', 'tries' => 0, 'done' => 0, 'updates' => 0, 'dirty' => false, 'copy' => self::undo_dir($run) . '/' . md5("{$item['kind']}/{$item['item']}"), 'paths' => self::undo_paths($item)] + self::switched_on($item);
        }
        $undo = &$item['undo'];
        if ($undo['dirty'] && !isset($undo['hub']) && Site_MCP_Update_Guard::restored()) {
            // The site stopped answering, and the hub had recover.php put the files back: don't try it again tonight.
            $undo['hub'] = true;
            $undo['why'] = "The site stopped answering while {$item['name']} was being updated, so the hub had it put back to " . self::was($item) . '.';
            unset($undo['retry']);
            self::to_undo($item);
        }
        $phase = $undo['phase'];
        try {
            switch ($phase) {
                case 'copy':
                    return self::piece_copy($run, $item);
                case 'update':
                    return self::piece_update($run, $item);
                case 'undo':
                    return self::piece_undo($run, $item);
                default:
                    return self::piece_check($run, $item, $phase === 'recheck');
            }
        } catch (Throwable $e) {
            $error = self::scrub($e->getMessage());
            if ($phase === 'copy') {
                return ['failed', "{$item['name']} failed: $error Nothing was changed."];
            }
            if ($phase === 'undo') {
                return ['rollback_failed', (isset($undo['why']) ? "{$undo['why']} Putting {$item['name']} " . self::was($item) . ' back failed: ' : self::lead($item) . ', and putting ' . self::was($item) . ' back failed: ') . $error . ' ' . self::restore_hint($run)];
            }
            if ($phase === 'recheck') {
                return ['rollback_failed', self::lead($item) . '. It was put back to ' . self::was($item) . ", but checking the site afterwards failed: $error " . self::restore_hint($run)];
            }
            $undo['why'] = $undo['why'] ?? "{$item['name']} failed: $error";
            self::to_undo($item);
            return null;
        }
    }

    /** Moves an item on to $phase, from its first piece. */
    private static function to_phase(array &$item, $phase)
    {
        $item['undo']['phase'] = $phase;
        $item['undo']['tries'] = 0;
        $item['undo']['done'] = 0;
        unset($item['undo']['check']);
    }

    /**
     * Moves an item on to putting its files back. What its update changed in
     * the database is noted first, however it came to be put back, unless
     * it's only put back to be tried again.
     */
    private static function to_undo(array &$item)
    {
        if (empty($item['undo']['retry']) && isset($item['undo']['database'])) {
            $item['undo']['database_changes'] = self::database_changes($item['undo']['database']);
        }
        self::to_phase($item, 'undo');
    }

    /** Counts a try at an item's piece, saved, so a request that dies part-way through it counts. Returns false once it has been cut off ATTEMPTS times. */
    private static function try_piece(array &$run, array &$item)
    {
        if (++$item['undo']['tries'] > self::ATTEMPTS) {
            return false;
        }
        self::save($run);
        return true;
    }

    private static function gave_up(array $item)
    {
        return "Gave up on {$item['name']}: it was cut off part-way " . self::ATTEMPTS . ' times.';
    }

    /** Copies the item's files aside: a folder, or a run of single files, per piece. Then the database as it is. */
    private static function piece_copy(array &$run, array &$item)
    {
        $undo = &$item['undo'];
        if (!self::try_piece($run, $item)) {
            return ['failed', self::gave_up($item) . ' Nothing was changed.'];
        }
        $fs = self::filesystem();
        if ($undo['done'] === 0) {
            if ($fs->exists($undo['copy'])) {
                $fs->delete($undo['copy'], true); // Left from a copy that was cut off.
            }
            if (!wp_mkdir_p($undo['copy'])) {
                throw new Site_MCP_Error("Couldn't make a folder for the copy of {$item['name']} in " . dirname($undo['copy']) . '.');
            }
        }
        foreach (self::next_paths($undo) as $i) {
            self::copy_path($item, $i);
        }
        $undo['done'] = $i + 1;
        $undo['tries'] = 0;
        if ($undo['done'] < count($undo['paths'])) {
            return null;
        }
        $undo['database'] = self::database();
        self::to_phase($item, 'update');
        return null;
    }

    /**
     * Updates the item with WordPress's upgrader. Found dirty, a request died
     * part-way through the update: its files are put back first, and it's
     * tried again (ATTEMPTS times in all).
     */
    private static function piece_update(array &$run, array &$item)
    {
        $undo = &$item['undo'];
        if ($undo['dirty']) {
            // A request died part-way through the update. The maintenance mode it left on would block visitors for ten minutes.
            self::end_maintenance();
            if ($undo['updates'] >= self::ATTEMPTS) {
                $undo['why'] = self::gave_up($item);
            } else {
                $undo['retry'] = true;
            }
            self::to_undo($item);
            return null;
        }
        $undo['updates']++;
        $undo['dirty'] = true;
        // The crash safety first: if the request dies before the run is saved, the next one finds nothing dirty and removes it.
        $warning = Site_MCP_Update_Guard::arm($run, $item);
        self::save($run);
        if ($warning !== null) {
            self::log($run, ['item' => $item['item']], 'error', $warning);
        }
        if ($item['kind'] === 'core' && $undo['updates'] > 1) {
            self::upgrader_includes();
            WP_Upgrader::release_lock('core_updater'); // Left by the request that died part-way through the update, which would refuse to start again for 15 minutes.
        }
        $error = call_user_func(self::kinds()[$item['kind']]['apply'], $item);
        if ($error !== null) {
            $undo['why'] = "Couldn't update " . self::change($item) . ": $error";
            self::to_undo($item);
            return null;
        }
        self::to_phase($item, 'check');
        return null;
    }

    /**
     * The layout check, a key page per piece and then the admin, compared with
     * the run's baseline at the end. Maintenance mode is ended first (every
     * request answers 503 while it's on) and page caches are emptied. A page
     * whose load is cut off ATTEMPTS times counts as not answering. After the
     * update ($recheck false), a failing check puts the item back; after
     * putting it back, it says how the item ends.
     */
    private static function piece_check(array &$run, array &$item, $recheck)
    {
        $undo = &$item['undo'];
        if (!isset($undo['check'])) {
            self::end_maintenance();
            Site_MCP_Switch::purge_caches();
            $undo['check'] = ['todo' => array_keys($run['fingerprint']['pages'] ?? []), 'pages' => [], 'assets' => [], 'admin' => null];
        }
        $check = &$undo['check'];
        if ($check['todo']) {
            $path = $check['todo'][0];
            $check['pages'][$path] = self::try_piece($run, $item) ? Site_MCP_Fingerprint::take($path, $check['assets']) : ['status' => 0];
            array_shift($check['todo']);
            $undo['tries'] = 0;
            return null;
        }
        if ($check['admin'] === null) {
            $check['admin'] = self::try_piece($run, $item) ? self::admin_check() : [['page' => '/wp-admin/', 'signal' => 'status', 'before' => 200, 'after' => 0, 'message' => 'The admin (/wp-admin/) was cut off part-way ' . self::ATTEMPTS . ' times, so it may not answer.']];
            $undo['tries'] = 0;
            return null;
        }
        $found = array_merge(Site_MCP_Fingerprint::compare($run['fingerprint'] ?? ['pages' => []], ['pages' => $check['pages']]), $check['admin']);
        unset($undo['check']);
        if (!$recheck) {
            $item['check'] = $found;
            if (!$found) {
                return ['updated', 'Updated ' . self::change($item) . '. The layout check passes.'];
            }
            // It broke the site: put it back, and check again.
            self::to_undo($item);
            return null;
        }
        $item['recheck'] = $found;
        return self::verdict($run, $item);
    }

    /**
     * Puts the item's files back from the copy, a folder (or a run of single
     * files) per piece, then switches back on what its update switched off.
     * After an update that was cut off part-way, it's then tried again;
     * otherwise the site is checked again.
     */
    private static function piece_undo(array &$run, array &$item)
    {
        $undo = &$item['undo'];
        if (!self::try_piece($run, $item)) {
            return ['rollback_failed', self::lead($item) . ', and putting ' . self::was($item) . ' back was cut off part-way ' . self::ATTEMPTS . ' times, so it may be only partly back. ' . self::restore_hint($run)];
        }
        if (!is_dir($undo['copy'])) {
            throw new Site_MCP_Error('the copy set aside before the update is missing.');
        }
        foreach (self::next_paths($undo) as $i) {
            self::put_back_path($item, $i);
        }
        $undo['done'] = $i + 1;
        $undo['tries'] = 0;
        if ($undo['done'] < count($undo['paths'])) {
            return null;
        }
        self::switch_back_on($item);
        $undo['dirty'] = false;
        if (!empty($undo['retry'])) {
            unset($undo['retry']);
            self::to_phase($item, 'update');
        } else {
            self::to_phase($item, 'recheck');
        }
        return null;
    }

    /** How an item that was put back ends, from the check after putting it back. Returns [status, message]. */
    private static function verdict(array $run, array $item)
    {
        $undo = $item['undo'];
        $was = self::was($item);
        $upgraded = $item['kind'] === 'core' ? self::database_upgraded($item) : null;
        $database = $undo['database_changes'] ?? [];
        $also = $upgraded ?? ($database ? ' The update may also have changed the database (' . implode('; ', $database) . ').' : '');
        if (isset($undo['why'])) {
            $why = $undo['why'];
            if ($item['recheck']) {
                return ['rollback_failed', "$why It was put back to $was, but the site still fails the layout check, so it may still be broken.$also " . self::restore_hint($run)];
            }
            if ($upgraded) {
                return ['rolled_back_db', "$why Its files were put back to $was.$upgraded " . self::restore_hint($run)];
            }
            if ($database) {
                return ['rolled_back_db', "$why It was put back to $was. The update may have changed the database (" . implode('; ', $database) . "), which putting the files back doesn't undo. " . self::restore_hint($run)];
            }
            return ['failed', "$why It was put back to $was."];
        }
        $broke = self::lead($item);
        if ($item['recheck']) {
            return ['rollback_failed', "$broke. It was put back to $was, but the site still fails the layout check, so it may still be broken.$also " . self::restore_hint($run)];
        }
        if ($upgraded) {
            return ['rolled_back_db', "$broke, so its files were put back to $was.$upgraded " . self::restore_hint($run)];
        }
        if ($database) {
            return ['rolled_back_db', "$broke, so it was put back to $was. The update may have changed the database (" . implode('; ', $database) . "), which putting the files back doesn't undo. " . self::restore_hint($run)];
        }
        return ['rolled_back', "$broke, so it was put back to $was."];
    }

    /** "Fixture OK from 1.0 to 2.0" */
    private static function change(array $item)
    {
        return $item['name'] . ($item['from'] !== '' ? " from {$item['from']}" : '') . " to {$item['to']}";
    }

    /** The version an item is put back to, in words. */
    private static function was(array $item)
    {
        return $item['from'] !== '' ? $item['from'] : 'what it was';
    }

    /** How a message about an item being put back starts, without its full stop: why it was. */
    private static function lead(array $item)
    {
        if (isset($item['undo']['why'])) {
            return rtrim($item['undo']['why'], '.');
        }
        if (isset($item['undo']['database_changes'])) {
            return 'Updated ' . self::change($item) . ', but the layout check failed';
        }
        return 'The update of ' . self::change($item) . ' was cut off part-way';
    }

    /**
     * After WordPress itself was put back: a sentence saying its database had
     * already been upgraded for the new version, or null if it hadn't been.
     * Old files can't undo that, so the site needs restoring from the backup.
     */
    private static function database_upgraded(array $item)
    {
        global $wpdb;
        $now = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'db_version'));
        $before = (int) ($item['undo']['db_version'] ?? $now);
        if ($now === $before) {
            return null;
        }
        return " But WordPress had already upgraded its database for {$item['to']} (database version $before to $now), which putting the old files back doesn't undo, so the site needs restoring.";
    }

    private static function restore_hint(array $run)
    {
        return 'The backup made at the start of the run' . (isset($run['backup']) ? " ({$run['backup']})" : '') . ' has the site as it was; its RESTORE.txt says how to restore it by hand.';
    }

    /** Where a run keeps the copies it sets aside: beside the backups, outside the web root where it can be. */
    private static function undo_dir(array $run)
    {
        return Site_MCP_Backup::dir() . '/undo/' . $run['id'];
    }

    /**
     * What an item's update can change, to copy aside: [[path, how, existed]],
     * where how is "dir" (the folder and everything in it), "file", or
     * "files" (the files in a folder, not its subfolders).
     */
    private static function undo_paths(array $item)
    {
        $paths = [];
        if ($item['kind'] === 'plugin') {
            $paths[] = dirname($item['item']) === '.' ? [WP_PLUGIN_DIR . '/' . $item['item'], 'file'] : [WP_PLUGIN_DIR . '/' . dirname($item['item']), 'dir'];
        } elseif ($item['kind'] === 'theme') {
            $paths[] = [get_theme_root($item['item']) . '/' . $item['item'], 'dir'];
        } elseif ($item['kind'] === 'core') {
            // WordPress's own files: not wp-config.php, and not wp-content, which its update leaves alone.
            $paths[] = [ABSPATH . 'wp-admin', 'dir'];
            $paths[] = [ABSPATH . 'wp-includes', 'dir'];
            foreach (array_merge(glob(ABSPATH . '*.php') ?: [], [ABSPATH . 'license.txt', ABSPATH . 'readme.html']) as $file) {
                if (basename($file) !== 'wp-config.php' && is_file($file)) {
                    $paths[] = [$file, 'file'];
                }
            }
        } else {
            $type = explode('/', $item['item'])[0];
            $paths[] = $type === 'core' ? [WP_LANG_DIR, 'files'] : [WP_LANG_DIR . "/{$type}s", 'files'];
        }
        return array_map(fn ($path) => [untrailingslashit(wp_normalize_path($path[0])), $path[1], file_exists($path[0])], $paths);
    }

    /** What an item's update may switch off, to switch it on again when it's put back. */
    private static function switched_on(array $item)
    {
        if ($item['kind'] === 'plugin') {
            return ['active' => is_plugin_active($item['item'])];
        }
        if ($item['kind'] === 'theme') {
            return ['stylesheet' => get_stylesheet()];
        }
        if ($item['kind'] === 'core') {
            // Its update switches off plugins it isn't compatible with, and upgrades the database.
            return ['plugins' => (array) get_option('active_plugins', []), 'db_version' => (int) get_option('db_version')];
        }
        return [];
    }

    /** WordPress's filesystem, writing directly. Throws if it would need FTP details. */
    private static function filesystem()
    {
        global $wp_filesystem;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            throw new Site_MCP_Error("WordPress can't write the site's files itself (it would ask for FTP details).");
        }
        return $wp_filesystem;
    }

    /** The paths an item's next copy or undo piece does: one folder, or a run of single files. */
    private static function next_paths(array $undo)
    {
        $out = [];
        for ($i = $undo['done']; $i < count($undo['paths']); $i++) {
            if ($out && ($undo['paths'][$i][1] !== 'file' || $undo['paths'][$out[0]][1] !== 'file')) {
                break;
            }
            $out[] = $i;
        }
        return $out;
    }

    /** Copies path $i of an item aside, into its copy folder. */
    private static function copy_path(array $item, $i)
    {
        [$path, $how, $existed] = $item['undo']['paths'][$i];
        if (!$existed) {
            return;
        }
        $copy = $item['undo']['copy'] . "/$i";
        if ($how === 'file') {
            $result = self::filesystem()->copy($path, $copy, true) ?: new WP_Error('copy', "$path could not be copied.");
        } elseif (!wp_mkdir_p($copy)) {
            $result = new WP_Error('mkdir', "$copy could not be made.");
        } else {
            $result = copy_dir($path, $copy, $how === 'files' ? self::subfolders($path) : []);
        }
        if (is_wp_error($result)) {
            throw new Site_MCP_Error("Couldn't copy {$item['name']} aside before updating it: " . $result->get_error_message());
        }
    }

    /** The names of a folder's subfolders. */
    private static function subfolders($dir)
    {
        return array_values(array_filter(scandir($dir) ?: [], fn ($name) => $name !== '.' && $name !== '..' && is_dir("$dir/$name")));
    }

    /**
     * Puts path $i of an item back from the copy, as it was: files the
     * update added are removed. Throws if it can't.
     */
    private static function put_back_path(array $item, $i)
    {
        $fs = self::filesystem();
        [$path, $how, $existed] = $item['undo']['paths'][$i];
        $copy = $item['undo']['copy'] . "/$i";
        if (!$existed) {
            if ($fs->exists($path) && !$fs->delete($path, true)) {
                throw new Site_MCP_Error("$path, which the update added, could not be removed.");
            }
            return;
        }
        if (!file_exists($copy)) {
            throw new Site_MCP_Error('the copy set aside before the update is missing.');
        }
        if ($how === 'file') {
            $result = $fs->copy($copy, $path, true) ?: new WP_Error('copy', "$path could not be copied back.");
        } else {
            // Copied over what's there, rather than deleted first, so the site isn't left without the folder.
            $result = (is_dir($path) || wp_mkdir_p($path)) ? copy_dir($copy, $path) : new WP_Error('mkdir', "$path could not be made.");
            if (!is_wp_error($result)) {
                self::prune($copy, $path, $how === 'dir');
            }
        }
        if (is_wp_error($result)) {
            throw new Site_MCP_Error($result->get_error_message());
        }
    }

    /** Removes what's in $dir but not in $copy: files, and with $deep folders too. */
    private static function prune($copy, $dir, $deep)
    {
        $fs = self::filesystem();
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "$dir/$name";
            if (is_dir($path) && !is_link($path)) {
                if (!$deep) {
                    continue;
                }
                if (is_dir("$copy/$name")) {
                    self::prune("$copy/$name", $path, true);
                    continue;
                }
            } elseif (file_exists("$copy/$name") || is_link("$copy/$name")) {
                continue;
            }
            if (!$fs->delete($path, true)) {
                throw new Site_MCP_Error("$path, which the update added, could not be removed.");
            }
        }
    }

    /** After putting an item back: switches on again what its update switched off. */
    private static function switch_back_on(array $item)
    {
        $undo = $item['undo'];
        if ($item['kind'] === 'plugin') {
            wp_clean_plugins_cache(false);
            if ($undo['active'] && !is_plugin_active($item['item'])) {
                $result = activate_plugin($item['item'], '', false, true);
                if (is_wp_error($result)) {
                    throw new Site_MCP_Error("the files are back, but it couldn't be switched on again: " . $result->get_error_message());
                }
            }
        } elseif ($item['kind'] === 'theme') {
            wp_clean_themes_cache(false);
            if (get_stylesheet() !== $undo['stylesheet']) {
                switch_theme($undo['stylesheet']); // Its update renamed the active theme's folder.
            }
        } elseif ($item['kind'] === 'core') {
            wp_clean_plugins_cache(false);
            $off = array_diff($undo['plugins'], (array) get_option('active_plugins', []));
            foreach ($off as $file) {
                $result = activate_plugin($file, '', false, true);
                if (is_wp_error($result)) {
                    throw new Site_MCP_Error("the files are back, but $file couldn't be switched on again: " . $result->get_error_message());
                }
            }
        }
    }

    /** Removes the copy set aside for a finished item. */
    private static function tidy(array &$item)
    {
        if ($item['kind'] === 'core' && !empty($item['undo']['updates'])) {
            self::upgrader_includes();
            WP_Upgrader::release_lock('core_updater'); // Left if a request died part-way through the update.
        }
        if (isset($item['undo']['copy'])) {
            try {
                self::filesystem()->delete($item['undo']['copy'], true);
            } catch (Site_MCP_Error $e) {
                // Removed with the run's folder at the end.
            }
        }
        unset($item['undo']);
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

    private static function upgrader_includes()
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
    private static function scrub($message)
    {
        return trim(preg_replace('#\b(?:https?|ftp)://\S+#i', '(the download address)', wp_strip_all_tags((string) $message)));
    }

    /**
     * The layout check after a change: each key page compared with the run's
     * baseline, and the admin loaded signed in as an administrator. Before a
     * live check, maintenance mode is ended (every request answers 503 while
     * it's on) and page caches are emptied.
     */
    private static function layout_check(array $run)
    {
        if (!$run['dry_run']) {
            self::end_maintenance();
            Site_MCP_Switch::purge_caches();
        }
        return array_merge(Site_MCP_Fingerprint::check($run['fingerprint']), self::admin_check());
    }

    /** Ends WordPress's maintenance mode, which an update turns on (and a request that died part-way through one leaves on). */
    private static function end_maintenance()
    {
        if (file_exists(ABSPATH . '.maintenance')) {
            @unlink(ABSPATH . '.maintenance');
        }
    }

    /** The admin's health check, signed in as an administrator (there's no signed-in user in cron or the run's own requests). */
    private static function admin_check()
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
    private static function database()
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
    private static function database_changes(array $before)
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

    /* ---------- Holds ---------- */

    /** Items held back after failing: [item id => {kind, item, name, version, since, last, attempts, message}]. Read fresh. */
    public static function holds()
    {
        wp_cache_delete(self::HOLDS, 'options');
        $holds = get_option(self::HOLDS, []);
        return is_array($holds) ? $holds : [];
    }

    /** Holds an item that failed, counting the run. Returns a sentence saying what happens next. */
    private static function hold(array $item, $message)
    {
        $holds = self::holds();
        $was = $holds[$item['item']] ?? [];
        if ($was && $was['version'] !== $item['to']) {
            $was = []; // A different version failed: its tries start again.
        }
        $hold = [
            'kind'     => $item['kind'],
            'item'     => $item['item'],
            'name'     => $item['name'],
            'version'  => $item['to'],
            'since'    => $was['since'] ?? time(),
            'last'     => time(),
            'attempts' => ($was['attempts'] ?? 0) + 1,
            'message'  => $message,
        ];
        $holds[$item['item']] = $hold;
        update_option(self::HOLDS, $holds, false);
        return !self::held_for_good($hold)
            ? "It's held, and retried in the next run (retry {$hold['attempts']} of " . self::HOLD_RETRIES . ').'
            : "It has failed {$hold['attempts']} runs in a row (the first try and " . self::HOLD_RETRIES . ' retries), so it stays held until the hold is cleared.';
    }

    /** Whether a hold has used up its retries, so the item is left alone until it's cleared (or a newer version is out). */
    public static function held_for_good(array $hold)
    {
        return $hold['attempts'] > self::HOLD_RETRIES;
    }

    /** Whether $version is newer than the version a hold failed at. */
    private static function newer($version, array $hold)
    {
        return version_compare((string) $version, (string) $hold['version'], '>');
    }

    /**
     * Clears an item's hold, so the next run tries it again as if it had
     * never failed. $item is the id updates_status shows (a plugin's file,
     * a theme's folder) or a plugin's folder. Returns a sentence saying what
     * changed; throws if the item isn't held. The holds are read again just
     * before writing, since a running run writes them too.
     */
    public static function clear_hold($item)
    {
        $item = trim((string) $item);
        $holds = self::holds();
        $id = isset($holds[$item]) ? $item : array_key_first(array_filter($holds, fn ($hold) => $hold['kind'] === 'plugin' && dirname($hold['item']) === $item));
        if ($id === null) {
            throw new Site_MCP_Error("$item isn't held." . ($holds ? ' Held: ' . implode(', ', array_keys($holds)) . '.' : ' Nothing is.'));
        }
        $hold = $holds[$id];
        self::release($id);
        return "{$hold['name']} isn't held any more: the next run tries {$hold['version']} (or whatever is newest) again, and retries it in up to " . self::HOLD_RETRIES . ' more runs before it\'s held for good.';
    }

    private static function release($id)
    {
        $holds = self::holds();
        if (isset($holds[$id])) {
            unset($holds[$id]);
            update_option(self::HOLDS, $holds, false);
        }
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
            $counts = array_count_values(array_column($run['items'], 'status'));
            $parts = [];
            foreach (['updated' => '%d updated', 'rolled_back' => '%d rolled back', 'rolled_back_db' => '%d rolled back (database may have changed)', 'rollback_failed' => "%d couldn't be undone", 'failed' => '%d failed', 'not_tried' => '%d not tried'] as $status => $text) {
                if (!empty($counts[$status])) {
                    $parts[] = sprintf($text, $counts[$status]);
                }
            }
            if ($run['skipped']) {
                $parts[] = count($run['skipped']) . ' left out';
            }
            $message = "Update run finished in $seconds s" . ($parts ? ': ' . implode(', ', $parts) . '.' : ': nothing to update.');
            try {
                self::filesystem()->delete(self::undo_dir($run), true);
            } catch (Site_MCP_Error $e) {
                // Nothing was set aside.
            }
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
            'versions' => ['site_mcp' => SITE_MCP_VERSION, 'wordpress' => self::wordpress_version(), 'php' => PHP_VERSION],
            // Where the hub asks for the item being updated to be put back, if the site stops answering during the run.
            'recover'  => plugins_url('recover.php', SITE_MCP_FILE),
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
                'items'   => array_map(fn ($item) => array_intersect_key($item, array_flip(['kind', 'item', 'name', 'from', 'to', 'status', 'message'])) + (empty($item['check']) ? [] : ['check' => $pick($item['check'], ['page', 'signal', 'message'])]), $run['items']),
                'skipped' => $pick($run['skipped'], ['kind', 'item', 'name', 'from', 'to', 'reason']),
            ],
            'held'     => self::held_report(),
        ];
    }

    /** The holds as reports to the hub have them, with the version each item still runs. */
    public static function held_report()
    {
        return array_map(function ($hold) {
            return ['kind' => $hold['kind'], 'item' => $hold['item'], 'name' => $hold['name'], 'version' => $hold['version'], 'since' => gmdate('Y-m-d\TH:i:s\Z', (int) $hold['since']), 'attempts' => (int) $hold['attempts'], 'message' => $hold['message']] + array_filter(['installed' => self::installed_version($hold)]);
        }, array_values(self::holds()));
    }

    /**
     * The version of a held item the site runs now, read from its files, or ''.
     * The hub looks it up in its vulnerability data, so a held plugin whose
     * old version is vulnerable gets a daily reminder.
     */
    private static function installed_version(array $hold)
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

    /* ---------- What can be updated ---------- */

    /**
     * Kinds of item, in the order they're updated. Each collects the items
     * that have an update: [item (its id), name, from, to, package (whether a
     * download is offered)]. Download addresses aren't kept: premium plugins
     * put licence keys in them. "apply" runs WordPress's upgrader for one item
     * in a live run, callable(array $item): null, or why it couldn't.
     */
    private static function kinds()
    {
        return [
            'core'        => ['collect' => [__CLASS__, 'core_updates'], 'apply' => fn ($item) => self::upgrade_core($item['to'])],
            'plugin'      => ['collect' => [__CLASS__, 'plugin_updates'], 'apply' => fn ($item) => self::upgrade_plugin($item['item'])],
            'theme'       => ['collect' => [__CLASS__, 'theme_updates'], 'apply' => fn ($item) => self::upgrade_theme($item['item'])],
            'translation' => ['collect' => [__CLASS__, 'translation_updates'], 'apply' => fn ($item) => self::upgrade_translation($item['item'])],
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
                return [['item' => 'wordpress', 'name' => 'WordPress', 'from' => self::wordpress_version(), 'to' => (string) $offer->current, 'package' => !empty($offer->packages->full ?? $offer->download ?? '')]];
            }
        }
        return [];
    }

    /** WordPress's version as its files say now: an update in this request doesn't change the one it started with. */
    private static function wordpress_version()
    {
        require ABSPATH . WPINC . '/version.php';
        return (string) $wp_version;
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
            // A translation's version is the date it was last changed (the plugin's version stays the same).
            $installed = wp_get_installed_translations($update->type === 'core' ? 'core' : "{$update->type}s")[$update->slug][$update->language] ?? [];
            $from = preg_replace('/(\d\d:\d\d(:\d\d)?)[+-]\d{4}$/', '$1', (string) ($installed['PO-Revision-Date'] ?? ''));
            $out[] = ['item' => "$update->type/$update->slug/$update->language", 'name' => "$name ($update->language translation)", 'from' => $from, 'to' => (string) (($update->updated ?? '') ?: $update->version), 'package' => !empty($update->package)];
        }
        return $out;
    }

    /** Why an item is left out of the run, or null. */
    private static function skip_reason(array $item, array $run)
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
        $excluded = self::excluded()[$item['item']] ?? null;
        if ($excluded && $excluded['kind'] === $item['kind']) {
            return 'Excluded from the nightly updates on ' . wp_date('Y-m-d', $excluded['since']) . ($excluded['note'] !== '' ? " ({$excluded['note']})" : '') . ', so its updates are left to the site\'s owner until the exclusion is removed.';
        }
        if (!$item['package']) {
            return 'A new version is out, but no download is offered. For a premium plugin or theme this usually means its licence has lapsed.';
        }
        if (!$run['dry_run']) {
            if (!wp_is_file_mod_allowed('site_mcp_updates')) {
                return "This site doesn't allow WordPress to change its files (DISALLOW_FILE_MODS), so nothing is updated.";
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            if (get_filesystem_method() !== 'direct') {
                return "WordPress can't write this site's files itself (it would ask for FTP details), so nothing can be updated unattended.";
            }
        }
        $hold = self::holds()[$item['item']] ?? null;
        if ($hold && self::held_for_good($hold) && !self::newer($item['to'], $hold)) {
            return sprintf('Held since %s: it failed %d runs in a row (the first try and %d retries), so it\'s left alone until the hold is cleared. The last time: %s', wp_date('Y-m-d', $hold['since']), $hold['attempts'], self::HOLD_RETRIES, $hold['message']);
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
            'enabled'  => self::enabled(),
            'locked'   => defined('SITE_MCP_AUTO_UPDATES'),
            'dry_run'  => self::dry_run(),
            'schedule' => [
                'time'           => $settings['time'],
                'offset_minutes' => (int) $settings['offset'],
                'timezone'       => wp_timezone_string(),
                'next_run'       => self::scheduled() ? wp_date('Y-m-d H:i', self::scheduled()) : null,
            ],
            'excluded' => array_map(fn ($entry) => ['since' => wp_date('Y-m-d H:i', $entry['since'])] + $entry, array_values(self::excluded())),
            'last_run' => self::describe(self::run()),
            'held'     => array_map(fn ($hold) => ['since' => wp_date('Y-m-d H:i', $hold['since']), 'last_tried' => wp_date('Y-m-d H:i', $hold['last'])] + array_diff_key($hold, ['last' => 0]), array_values(self::holds())),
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
            return array_intersect_key($item, array_flip(['kind', 'item', 'name', 'from', 'to', 'status', 'message', 'check', 'recheck'])) + $times($item);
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
