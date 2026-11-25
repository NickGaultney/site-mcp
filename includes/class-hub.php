<?php
defined('ABSPATH') || exit;

/**
 * The hub (Site MCP's maintainer's server, the same one that collects shared
 * improvements) keeps track of every site running Site MCP: it wakes them on
 * a schedule, receives their nightly reports and emails the maintainer when
 * something is wrong.
 *
 * The site registers itself soon after Site MCP is installed, and gets a
 * token of its own. This is separate from sharing improvements: it happens
 * whether or not sharing is on, and uses a different token. The hub keeps
 * only the token's hash, and accepts the site once the maintainer approves
 * it. If the hub can't be reached, the site tries again every hour (on the
 * health check) and carries on without it meanwhile.
 *
 * Once approved, the hub wakes the site every 10 minutes (every minute while
 * a run is in progress) by calling the tick endpoint, which runs whatever
 * scheduled work is due, so it doesn't wait for a visitor. The hub sends a
 * wake key, a second secret it issues at registration and keeps so it can
 * send it. The key can only make due work run early, so it is not the token.
 * Without the hub, WP-Cron runs the same work when the site gets visits.
 *
 * Each update run reports to the hub when it starts (so the hub wakes the
 * site every minute while it runs) and when it ends, and the nightly audits
 * that follow send their summary. A run's final report and the audit summary
 * are kept until the hub has them: if the hub can't be reached, or hasn't
 * approved the site yet, the hourly check and the next run send them. A run
 * whose final report can't reach the hub emails its immediate problems (a
 * failed rollback, a database that may have changed) to the alert address
 * itself, so the hub isn't a single point of failure.
 */
class Site_MCP_Hub
{
    const OPTION = 'site_mcp_hub';
    /** Runs once, straight after activation, so the site registers without waiting for the hourly check. */
    const HOOK = 'site_mcp_hub_sync';
    /** Finished runs' reports the hub doesn't have yet, oldest first. */
    const REPORTS = 'site_mcp_hub_reports';
    /** How many unsent reports are kept. Older ones are dropped: the hub only needs the latest. */
    const KEEP_REPORTS = 5;
    /** When the site last emailed each immediate problem itself, because the hub couldn't be reached ({status:item => time}). */
    const ALERTED = 'site_mcp_hub_alerted';
    /** Item statuses the hub emails about at once, so the site emails them itself when the hub can't be reached. */
    const IMMEDIATE = ['rollback_failed' => "an update couldn't be undone", 'rolled_back_db' => 'an update was undone, but it may have changed the database'];
    /** When the last tick ran (autoload off). */
    const TICKED = 'site_mcp_tick';
    /** Ticks closer together than this run nothing. The hub wakes a site at most once a minute. */
    const TICK_GAP = 30;

    /** The hub. SITE_MCP_HUB_URL in wp-config.php points it elsewhere; otherwise it's where sharing goes. */
    public static function url()
    {
        return defined('SITE_MCP_HUB_URL') ? rtrim((string) SITE_MCP_HUB_URL, '/') : Site_MCP_Share::url();
    }

    public static function boot()
    {
        add_action(self::HOOK, [__CLASS__, 'sync']);
        add_action(Site_MCP_Health::HOOK, [__CLASS__, 'sync']);
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function activate()
    {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time(), self::HOOK);
        }
    }

    public static function deactivate()
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    private static function state()
    {
        return (array) get_option(self::OPTION, []) + ['site_id' => '', 'token' => '', 'wake_key' => '', 'approved' => false, 'reached' => 0, 'tried' => 0, 'error' => ''];
    }

    private static function save(array $state)
    {
        update_option(self::OPTION, $state, false);
    }

    /** The key the hub wakes this site with, or '' before it has one. */
    public static function wake_key()
    {
        return (string) self::state()['wake_key'];
    }

    /** This site's token for the hub ("<site id>.<key>"), or '' before it has registered. */
    public static function token()
    {
        return (string) self::state()['token'];
    }

    /**
     * For the Settings card. state is "unregistered" (not tried yet), "pending"
     * (registered, waiting for the maintainer), "connected" (approved) or
     * "unreachable" (the last try failed; error says why).
     */
    public static function status()
    {
        $s = self::state();
        $state = $s['error'] !== '' ? 'unreachable' : ($s['token'] === '' ? 'unregistered' : ($s['approved'] ? 'connected' : 'pending'));
        return ['state' => $state, 'url' => self::url(), 'site_id' => $s['site_id'], 'approved' => (bool) $s['approved'], 'reached' => (int) $s['reached'], 'tried' => (int) $s['tried'], 'error' => $s['error']];
    }

    /**
     * Registers the site if it hasn't yet (or again, if the hub no longer knows
     * its token), otherwise asks the hub whether it's approved. Never throws:
     * a failure is kept for the card, and the next hourly check tries again.
     */
    public static function sync()
    {
        $s = self::state();
        $s['tried'] = time();
        try {
            if ($s['token'] !== '') {
                [$code, $data] = self::request('GET', '/v1/status/site');
                if ($code === 401) {
                    $s['site_id'] = $s['token'] = $s['wake_key'] = '';
                    $s['approved'] = false;
                } elseif ($code !== 200) {
                    throw new Site_MCP_Error('The hub answered with an error: ' . ($data['error'] ?? "HTTP $code"));
                } else {
                    $s['approved'] = !empty($data['approved']);
                    // Sites registered before the hub woke them get their wake key here.
                    $s['wake_key'] = (string) ($data['wake_key'] ?? '') ?: $s['wake_key'];
                }
            }
            if ($s['token'] === '') {
                $s = self::register() + $s;
            }
            $s['reached'] = time();
            $s['error'] = '';
        } catch (Site_MCP_Error $e) {
            $s['error'] = $e->getMessage();
        }
        self::save($s);
        if ($s['approved']) {
            self::send_reports();
        }
        return self::status();
    }

    /** Site MCP's, WordPress's and PHP's versions, as reports give them. */
    public static function versions()
    {
        return ['site_mcp' => SITE_MCP_VERSION, 'wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION];
    }

    /**
     * Sends a report to the hub: a run's, or the nightly audits' summary. A
     * finished run's report or an audit summary ($keep) is kept until the
     * hub has it; one sent as a run starts is only worth sending now. Reports kept from before go first, so the hub gets them
     * in order. Never throws.
     */
    public static function report(array $report, $keep = true)
    {
        if ($keep) {
            $queue = self::queued();
            $queue[] = $report + ['kept' => time()];
            update_option(self::REPORTS, array_slice($queue, -self::KEEP_REPORTS), false);
        }
        [$error, $unreachable] = self::send_reports() + [null, false];
        if ($error === null && !$keep && self::token() !== '') {
            try {
                self::request('POST', '/v1/status/report', $report);
            } catch (Site_MCP_Error $e) {
                // The run's final report is the one that matters, and it's kept.
            }
        }
        if ($error !== null && $keep) {
            self::log($report, 'error', "Couldn't send " . self::what($report) . " to the hub: $error It's kept, and sent with the hourly check or the next run.");
            if ($unreachable && isset($report['run'])) {
                self::email_problems($report, $error);
            }
        }
    }

    /**
     * Emails the alert address about a run's immediate problems, for when the
     * hub (which would email the maintainer) can't be reached. Each problem is
     * emailed at most once a day, as the server health alerts are.
     */
    private static function email_problems(array $report, $error)
    {
        wp_cache_delete(self::ALERTED, 'options');
        $alerted = array_filter((array) get_option(self::ALERTED, []), function ($time) {
            return time() - (int) $time < DAY_IN_SECONDS - 5 * MINUTE_IN_SECONDS;
        });
        $new = [];
        foreach ($report['run']['items'] ?? [] as $item) {
            $key = "{$item['status']}:{$item['item']}";
            if (isset(self::IMMEDIATE[$item['status']]) && !isset($alerted[$key])) {
                $new[$key] = $item;
            }
        }
        if (!$new) {
            return;
        }
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $first = reset($new);
        $subject = "[$site] " . ucfirst(self::IMMEDIATE[$first['status']]) . (count($new) > 1 ? ' (and ' . (count($new) - 1) . ' more)' : '');
        $body = "The nightly update run on " . home_url('/') . ' found ' . (count($new) === 1 ? 'a problem' : count($new) . ' problems') . " that needs you now:\n";
        foreach ($new as $item) {
            $body .= "\n- {$item['name']}: " . self::IMMEDIATE[$item['status']] . ".\n  {$item['message']}\n";
        }
        $body .= "\nThe Site MCP hub at " . self::url() . " couldn't be reached ($error), so the site emailed you itself. Its report is kept and sent when the hub is back.\n"
            . 'Details: ' . admin_url('admin.php?page=site-mcp-check&tab=updates') . "\nYou'll hear about each problem at most once a day this way.\n";
        if (Site_MCP_Health::email([$subject, $body])) {
            update_option(self::ALERTED, array_fill_keys(array_keys($new), time()) + $alerted, false);
            self::log($report, 'ok', "The hub couldn't be reached, so the site emailed the alert address about " . implode(', ', array_column($new, 'name')) . '.');
        }
    }

    /** The kept reports, oldest first. */
    private static function queued()
    {
        wp_cache_delete(self::REPORTS, 'options');
        $queue = get_option(self::REPORTS, []);
        return is_array($queue) ? array_values($queue) : [];
    }

    /**
     * Sends the kept reports, oldest first, stopping at the first the hub
     * doesn't take. Returns [] when none are left, or [why one wasn't sent,
     * whether the hub couldn't be reached (no answer, a server error, or the
     * site couldn't register)].
     */
    private static function send_reports()
    {
        $queue = self::queued();
        while ($queue) {
            if (self::token() === '') {
                return ["This site hasn't registered with the hub yet.", self::state()['error'] !== '']; // Unreachable if the last try to register failed.
            }
            $report = $queue[0];
            $kept = (int) ($report['kept'] ?? 0);
            unset($report['kept']);
            try {
                [$code, $data] = self::request('POST', '/v1/status/report', $report);
            } catch (Site_MCP_Error $e) {
                return [$e->getMessage() . '.', true];
            }
            if ($code === 401 || $code === 403 || $code >= 500) {
                // Re-registering (401) or approval (403) comes from the hourly check.
                return ['The hub answered: ' . ($data['error'] ?? "HTTP $code") . '.', $code >= 500];
            }
            array_shift($queue);
            update_option(self::REPORTS, $queue, false);
            $what = self::what($report);
            if ($code === 200) {
                self::log($report, 'ok', "Sent $what to the hub." . ($kept && time() - $kept > MINUTE_IN_SECONDS ? ' It was kept since ' . wp_date('Y-m-d H:i', $kept) . '.' : ''));
            } else {
                self::log($report, 'error', "The hub refused $what, so it was dropped: " . ($data['error'] ?? "HTTP $code"));
            }
        }
        return [];
    }

    /** What a report is, for the activity log. */
    private static function what(array $report)
    {
        return isset($report['run']) ? "the report of update run {$report['run']['id']}" : 'the nightly audit summary';
    }

    private static function log(array $report, $status, $message)
    {
        $args = isset($report['run']) ? ['from' => Site_MCP_Updates::FROM, 'run' => $report['run']['id']] : ['from' => Site_MCP_Audit::FROM];
        Site_MCP_Log::add('hub_report', $args, $status, $message);
    }

    private static function register()
    {
        global $wp_version;
        [$code, $data] = self::request('POST', '/v1/status/register', [
            'url'      => home_url('/'),
            'name'     => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'versions' => ['site_mcp' => SITE_MCP_VERSION, 'wordpress' => $wp_version, 'php' => PHP_VERSION],
        ], false);
        if ($code !== 201 || empty($data['site_id']) || empty($data['token'])) {
            throw new Site_MCP_Error('The hub did not register this site: ' . ($data['error'] ?? "HTTP $code"));
        }
        return ['site_id' => (string) $data['site_id'], 'token' => (string) $data['token'], 'wake_key' => (string) ($data['wake_key'] ?? ''), 'approved' => !empty($data['approved'])];
    }

    public static function routes()
    {
        register_rest_route('site-mcp/v1', '/tick', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'tick'],
            'permission_callback' => function (WP_REST_Request $request) {
                $wake = (string) self::state()['wake_key'];
                $key = $request->get_param('key');
                if ($wake === '' || !is_string($key) || !hash_equals($wake, $key)) {
                    return new WP_Error('site_mcp_wake_key', 'Only the Site MCP hub can wake this site.', ['status' => 401]);
                }
                return true;
            },
        ]);
    }

    /**
     * The hub's wake-up: runs the WP-Cron events that are due (as wp-cron.php
     * would, which some hosts block), then Site MCP's own due work (the
     * site_mcp_tick action). Answers whether a run is in progress, so the hub
     * knows to come back in a minute rather than ten.
     */
    public static function tick()
    {
        $last = (int) get_option(self::TICKED, 0);
        $ran = time() - $last >= self::TICK_GAP;
        $events = 0;
        Site_MCP_Update_Guard::reached();
        if ($ran) {
            update_option(self::TICKED, time(), false);
            ignore_user_abort(true);
            if (Site_MCP_Update_Guard::left_out() !== null) {
                // An update that crashes the site was left out of this request, so only the run (to put it back) works in it: other scheduled work would run without it.
                Site_MCP_Updates::work();
            } else {
                $events = self::run_due_cron();
                /** Site MCP's scheduled work that should carry on whenever the hub wakes the site. */
                do_action('site_mcp_tick');
            }
        }
        /** Whether a run is in progress, so the hub wakes the site every minute until it's over. */
        $running = (bool) apply_filters('site_mcp_tick_running', false);
        return ['ran' => $ran, 'events' => $events, 'running' => $running];
    }

    /**
     * Runs the WP-Cron events that are due, the way wp-cron.php does, and
     * returns how many ran. Skips them while another cron run holds the lock.
     */
    private static function run_due_cron()
    {
        if (!defined('DOING_CRON')) {
            define('DOING_CRON', true);
        }
        $locked = (float) get_transient('doing_cron');
        if ($locked && $locked + WP_CRON_LOCK_TIMEOUT > microtime(true)) {
            return 0;
        }
        $lock = sprintf('%.22F', microtime(true));
        set_transient('doing_cron', $lock);
        $count = 0;
        foreach (wp_get_ready_cron_jobs() as $timestamp => $hooks) {
            foreach ($hooks as $hook => $events) {
                foreach ($events as $event) {
                    if ($event['schedule']) {
                        wp_reschedule_event($timestamp, $event['schedule'], $hook, $event['args']);
                    }
                    wp_unschedule_event($timestamp, $hook, $event['args']);
                    do_action_ref_array($hook, $event['args']);
                    $count++;
                    if (get_transient('doing_cron') !== $lock) {
                        return $count; // Another cron run took over.
                    }
                }
            }
        }
        delete_transient('doing_cron');
        return $count;
    }

    /**
     * Sends a JSON request to the hub with this site's token (unless $auth is
     * false) and returns [HTTP status, decoded JSON body]. Throws Site_MCP_Error
     * if the hub can't be reached. For reports and lookups, too.
     */
    public static function request($method, $path, ?array $body = null, $auth = true)
    {
        $args = ['method' => $method, 'timeout' => 15, 'headers' => ['Accept' => 'application/json']];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        if ($auth) {
            $args['headers']['Authorization'] = 'Bearer ' . self::token();
        }
        $response = wp_remote_request(self::url() . $path, $args);
        if (is_wp_error($response)) {
            throw new Site_MCP_Error("Couldn't reach the hub at " . self::url() . ': ' . $response->get_error_message());
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        return [(int) wp_remote_retrieve_response_code($response), is_array($data) ? $data : []];
    }
}
