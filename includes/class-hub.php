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
 * Each update run reports to the hub when it starts (so the hub wakes the
 * site every minute while it runs) and when it ends. A run's final report
 * is kept until the hub has it: if the hub can't be reached, or hasn't
 * approved the site yet, the hourly check and the next run send it.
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

    /** The hub. SITE_MCP_HUB_URL in wp-config.php points it elsewhere; otherwise it's where sharing goes. */
    public static function url()
    {
        return defined('SITE_MCP_HUB_URL') ? rtrim((string) SITE_MCP_HUB_URL, '/') : Site_MCP_Share::url();
    }

    public static function boot()
    {
        add_action(self::HOOK, [__CLASS__, 'sync']);
        add_action(Site_MCP_Health::HOOK, [__CLASS__, 'sync']);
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
        return (array) get_option(self::OPTION, []) + ['site_id' => '', 'token' => '', 'approved' => false, 'reached' => 0, 'tried' => 0, 'error' => ''];
    }

    private static function save(array $state)
    {
        update_option(self::OPTION, $state, false);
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
                    $s['site_id'] = $s['token'] = '';
                    $s['approved'] = false;
                } elseif ($code !== 200) {
                    throw new Site_MCP_Error('The hub answered with an error: ' . ($data['error'] ?? "HTTP $code"));
                } else {
                    $s['approved'] = !empty($data['approved']);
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

    /**
     * Sends a run's report to the hub. A finished run's report ($keep) is
     * kept until the hub has it; one sent as a run starts is only worth
     * sending now. Reports kept from before go first, so the hub gets them
     * in order. Never throws.
     */
    public static function report(array $report, $keep = true)
    {
        if ($keep) {
            $queue = self::queued();
            $queue[] = $report + ['kept' => time()];
            update_option(self::REPORTS, array_slice($queue, -self::KEEP_REPORTS), false);
        }
        $error = self::send_reports();
        if ($error === null && !$keep && self::token() !== '') {
            try {
                self::request('POST', '/v1/status/report', $report);
            } catch (Site_MCP_Error $e) {
                // The run's final report is the one that matters, and it's kept.
            }
        }
        if ($error !== null && $keep) {
            self::log($report, 'error', "Couldn't send the report of update run {$report['run']['id']} to the hub: $error It's kept, and sent with the hourly check or the next run.");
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
     * doesn't take. Returns null when none are left, or why one wasn't sent.
     */
    private static function send_reports()
    {
        $queue = self::queued();
        while ($queue) {
            if (self::token() === '') {
                return "This site hasn't registered with the hub yet.";
            }
            $report = $queue[0];
            $kept = (int) ($report['kept'] ?? 0);
            unset($report['kept']);
            try {
                [$code, $data] = self::request('POST', '/v1/status/report', $report);
            } catch (Site_MCP_Error $e) {
                return $e->getMessage() . '.';
            }
            if ($code === 401 || $code === 403 || $code >= 500) {
                // Re-registering (401) or approval (403) comes from the hourly check.
                return 'The hub answered: ' . ($data['error'] ?? "HTTP $code") . '.';
            }
            array_shift($queue);
            update_option(self::REPORTS, $queue, false);
            $run = $report['run']['id'];
            if ($code === 200) {
                self::log($report, 'ok', "Sent the report of update run $run to the hub." . ($kept && time() - $kept > MINUTE_IN_SECONDS ? ' It was kept since ' . wp_date('Y-m-d H:i', $kept) . '.' : ''));
            } else {
                self::log($report, 'error', "The hub refused the report of update run $run, so it was dropped: " . ($data['error'] ?? "HTTP $code"));
            }
        }
        return null;
    }

    private static function log(array $report, $status, $message)
    {
        Site_MCP_Log::add('hub_report', ['from' => Site_MCP_Updates::FROM, 'run' => $report['run']['id']], $status, $message);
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
        return ['site_id' => (string) $data['site_id'], 'token' => (string) $data['token'], 'approved' => !empty($data['approved'])];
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
