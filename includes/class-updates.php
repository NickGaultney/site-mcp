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
 * An item that fails is held (Site_MCP_Update_Holds): retried in each of the
 * next runs, then left alone until the hold is cleared or a newer version
 * comes out.
 *
 * The run's helpers each have a class of their own: what each kind of item
 * is and how it's updated (Site_MCP_Update_Kinds), its files copied aside and
 * put back (Site_MCP_Update_Files), the checks after an update
 * (Site_MCP_Update_Check), and the crash safety (Site_MCP_Update_Guard).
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
    /** Item statuses that hold the item. */
    const HOLD_STATUSES = ['failed', 'rolled_back', 'rolled_back_db', 'rollback_failed'];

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
        add_filter('site_mcp_tick_running', function ($running) {
            return $running || (self::run()['status'] ?? '') === 'running';
        });
        add_action('rest_api_init', [__CLASS__, 'routes']);
        // While the run makes the updates, WordPress's own auto-updates would make them unchecked.
        foreach (array_keys(Site_MCP_Update_Kinds::kinds()) as $type) {
            add_filter("auto_update_$type", function ($update, $item = null) use ($type) {
                return self::makes_updates() && self::manages($type, $item) ? false : $update;
            }, PHP_INT_MAX, 2);
        }
        // wp-admin installs translations straight after a plugin, theme or core update; the run does them as items of their own.
        add_filter('async_update_translation', function ($update) {
            return self::makes_updates() ? false : $update;
        }, PHP_INT_MAX);
        // "WordPress X is out, please update": the run updates it.
        add_filter('send_core_update_notification_email', function ($notify) {
            return self::makes_updates() ? false : $notify;
        }, PHP_INT_MAX);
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
        return !($type === 'plugin' && self::is_site_mcp((string) ($item->plugin ?? '')));
    }

    /** Whether a plugin file is Site MCP's own, which the run never updates: it updates itself from its own releases. */
    public static function is_site_mcp($file)
    {
        return dirname($file) === dirname(plugin_basename(SITE_MCP_FILE));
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
            $id = isset($list[$item]) ? $item : array_key_first(array_filter($list, function ($entry) use ($item, $kind) {
                return dirname($entry['item']) === $item && (!$kind || $entry['kind'] === $kind);
            }));
            if ($id === null) {
                throw new Site_MCP_Error("$item isn't excluded." . ($list ? ' Excluded: ' . implode(', ', array_keys($list)) . '.' : ' Nothing is.'));
            }
            $name = $list[$id]['name'];
            unset($list[$id]);
            self::save_settings(['exclude' => $list]);
            return "$name is back in the nightly updates.";
        }
        [$kind, $id, $name] = self::find($item, $kind);
        if ($kind === 'plugin' && self::is_site_mcp($id)) {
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
        Site_MCP_Update_Kinds::refresh();
        $run['items'] = [];
        $run['skipped'] = [];
        $offered = [];
        foreach (Site_MCP_Update_Kinds::kinds() as $kind => $def) {
            $found = call_user_func($def['collect']);
            usort($found, function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });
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
        foreach (Site_MCP_Update_Holds::holds() as $id => $hold) {
            if (!isset($offered[$id])) {
                $message = $run['dry_run'] ? "{$hold['name']} no longer has an update waiting, so a live run would stop holding it." : "{$hold['name']} no longer has an update waiting, so it isn't held any more.";
            } elseif (Site_MCP_Update_Holds::held_for_good($hold) && Site_MCP_Update_Holds::newer($offered[$id], $hold)) {
                // The author may have fixed what broke: the new version gets its own tries.
                $message = "{$hold['name']} {$offered[$id]} is out, newer than the {$hold['version']} that failed, so " . ($run['dry_run'] ? 'a live run would stop holding it and try it again.' : "it isn't held any more and is tried again.");
            } else {
                continue;
            }
            if (!$run['dry_run']) {
                Site_MCP_Update_Holds::release($id);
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
            $broken = $run['dry_run'] ? null : array_values(array_filter($run['items'], function ($other) {
                return $other['status'] === 'rollback_failed';
            }))[0] ?? null;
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
                    [$status, $message] = ['failed', "{$item['name']} failed: " . Site_MCP_Update_Kinds::scrub($e->getMessage())];
                }
            }
            if (!$run['dry_run']) {
                self::tidy($item);
                if (in_array($status, self::HOLD_STATUSES, true)) {
                    $message .= ' ' . Site_MCP_Update_Holds::hold($item, $message);
                } elseif ($status === 'updated' && isset(Site_MCP_Update_Holds::holds()[$item['item']])) {
                    Site_MCP_Update_Holds::release($item['item']);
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
        $item['check'] = Site_MCP_Update_Check::layout_check($run);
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
            $item['undo'] = ['phase' => 'copy', 'tries' => 0, 'done' => 0, 'updates' => 0, 'dirty' => false, 'copy' => Site_MCP_Update_Files::undo_dir($run) . '/' . md5("{$item['kind']}/{$item['item']}"), 'paths' => Site_MCP_Update_Files::undo_paths($item)] + Site_MCP_Update_Files::switched_on($item);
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
            $error = Site_MCP_Update_Kinds::scrub($e->getMessage());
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
            $item['undo']['database_changes'] = Site_MCP_Update_Check::database_changes($item['undo']['database']);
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
        $fs = Site_MCP_Update_Files::filesystem();
        if ($undo['done'] === 0) {
            if ($fs->exists($undo['copy'])) {
                $fs->delete($undo['copy'], true); // Left from a copy that was cut off.
            }
            if (!wp_mkdir_p($undo['copy'])) {
                throw new Site_MCP_Error("Couldn't make a folder for the copy of {$item['name']} in " . dirname($undo['copy']) . '.');
            }
        }
        foreach (Site_MCP_Update_Files::next_paths($undo) as $i) {
            Site_MCP_Update_Files::copy_path($item, $i);
        }
        $undo['done'] = $i + 1;
        $undo['tries'] = 0;
        if ($undo['done'] < count($undo['paths'])) {
            return null;
        }
        $undo['database'] = Site_MCP_Update_Check::database();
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
            Site_MCP_Update_Check::end_maintenance();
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
            Site_MCP_Update_Kinds::upgrader_includes();
            WP_Upgrader::release_lock('core_updater'); // Left by the request that died part-way through the update, which would refuse to start again for 15 minutes.
        }
        $error = call_user_func(Site_MCP_Update_Kinds::kinds()[$item['kind']]['apply'], $item);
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
            Site_MCP_Update_Check::end_maintenance();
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
            $check['admin'] = self::try_piece($run, $item) ? Site_MCP_Update_Check::admin_check() : [['page' => '/wp-admin/', 'signal' => 'status', 'before' => 200, 'after' => 0, 'message' => 'The admin (/wp-admin/) was cut off part-way ' . self::ATTEMPTS . ' times, so it may not answer.']];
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
        foreach (Site_MCP_Update_Files::next_paths($undo) as $i) {
            Site_MCP_Update_Files::put_back_path($item, $i);
        }
        $undo['done'] = $i + 1;
        $undo['tries'] = 0;
        if ($undo['done'] < count($undo['paths'])) {
            return null;
        }
        Site_MCP_Update_Files::switch_back_on($item);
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

    /** Removes the copy set aside for a finished item. */
    private static function tidy(array &$item)
    {
        if ($item['kind'] === 'core' && !empty($item['undo']['updates'])) {
            Site_MCP_Update_Kinds::upgrader_includes();
            WP_Upgrader::release_lock('core_updater'); // Left if a request died part-way through the update.
        }
        if (isset($item['undo']['copy'])) {
            try {
                Site_MCP_Update_Files::filesystem()->delete($item['undo']['copy'], true);
            } catch (Site_MCP_Error $e) {
                // Removed with the run's folder at the end.
            }
        }
        unset($item['undo']);
    }

    /* ---------- The report ---------- */

    private static function step_report(array &$run)
    {
        $count = count(array_filter($run['items'], function ($item) {
            return $item['status'] === 'would_update';
        }));
        $flagged = count(array_filter($run['items'], function ($item) {
            return !empty($item['check']);
        }));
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
                Site_MCP_Update_Files::filesystem()->delete(Site_MCP_Update_Files::undo_dir($run), true);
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
        $time = function ($t) {
            return isset($t) ? gmdate('Y-m-d\TH:i:s\Z', (int) $t) : null;
        };
        $pick = function (array $list, array $keys) {
            return array_map(function ($item) use ($keys) {
                return array_intersect_key($item, array_flip($keys));
            }, $list);
        };
        return [
            'versions' => Site_MCP_Hub::versions(),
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
            ], function ($v) {
                return $v !== null;
            }) + [
                'items'   => array_map(function ($item) use ($pick) {
                    return array_intersect_key($item, array_flip(['kind', 'item', 'name', 'from', 'to', 'status', 'message'])) + (empty($item['check']) ? [] : ['check' => $pick($item['check'], ['page', 'signal', 'message'])]);
                }, $run['items']),
                'skipped' => $pick($run['skipped'], ['kind', 'item', 'name', 'from', 'to', 'reason']),
            ],
            'held'     => Site_MCP_Update_Holds::held_report(),
        ];
    }

    /* ---------- What's left out ---------- */

    /** Why an item is left out of the run, or null. */
    private static function skip_reason(array $item, array $run)
    {
        if ($item['kind'] === 'plugin' && self::is_site_mcp($item['item'])) {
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
        $hold = Site_MCP_Update_Holds::holds()[$item['item']] ?? null;
        if ($hold && Site_MCP_Update_Holds::held_for_good($hold) && !Site_MCP_Update_Holds::newer($item['to'], $hold)) {
            return sprintf('Held since %s: it failed %d runs in a row (the first try and %d retries), so it\'s left alone until the hold is cleared. The last time: %s', wp_date('Y-m-d', $hold['since']), $hold['attempts'], Site_MCP_Update_Holds::RETRIES, $hold['message']);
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
            'excluded' => array_map(function ($entry) {
                return ['since' => wp_date('Y-m-d H:i', $entry['since'])] + $entry;
            }, array_values(self::excluded())),
            'last_run' => self::describe(self::run()),
            'held'     => array_map(function ($hold) {
                return ['since' => wp_date('Y-m-d H:i', $hold['since']), 'last_tried' => wp_date('Y-m-d H:i', $hold['last'])] + array_diff_key($hold, ['last' => 0]);
            }, array_values(Site_MCP_Update_Holds::holds())),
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
