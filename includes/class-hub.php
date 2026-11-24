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
 */
class Site_MCP_Hub
{
    const OPTION = 'site_mcp_hub';
    /** Runs once, straight after activation, so the site registers without waiting for the hourly check. */
    const HOOK = 'site_mcp_hub_sync';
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
        return self::status();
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
        if ($ran) {
            update_option(self::TICKED, time(), false);
            ignore_user_abort(true);
            $events = self::run_due_cron();
            /** Site MCP's scheduled work that should carry on whenever the hub wakes the site. */
            do_action('site_mcp_tick');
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
