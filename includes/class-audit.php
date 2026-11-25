<?php
defined('ABSPATH') || exit;

/**
 * The audit engine behind Site Check and the audits tools. Each section
 * (security, seo, llm, updates) is a set of checks registered on the
 * site_mcp_register_audits action; a check looks at one thing and returns its
 * findings, or nothing when it passes. Results and scores are stored, so the
 * Site Check page and audit_get read them instead of re-running every check
 * on each page load. One-click fixes are registered the same way, and a
 * finding names the fix that resolves it.
 * includes/audits/security.php shows how a section adds its checks and tab.
 *
 * Every section runs each night after the update run, or on its own a while
 * after the run's start time when no run started them (updates may be off),
 * and the hub gets a summary: scores and critical findings.
 */
class Site_MCP_Audit
{
    const OPTION = 'site_mcp_audit';
    const SECTIONS = ['security' => 'Security', 'seo' => 'SEO', 'llm' => 'AI & LLMs', 'updates' => 'Updates'];
    /** Most severe first. Each is also a check's weight in its section's score. */
    const SEVERITIES = ['critical' => 10, 'warning' => 3, 'info' => 1];
    /** The nightly audits' event: due as soon as an update run finishes, otherwise NIGHTLY_AFTER the run's start time. */
    const NIGHTLY = 'site_mcp_audits_nightly';
    const NIGHTLY_AFTER = 2 * HOUR_IN_SECONDS;
    /** When the nightly audits last started. */
    const LAST_NIGHTLY = 'site_mcp_audits_nightly_last';
    /** The nightly audits in progress: {started, pending: [sections], attempts: {section: n}} (autoload off). */
    const NIGHTLY_RUN = 'site_mcp_audits_nightly_run';
    const NIGHTLY_LOCK = 'site_mcp_audits_nightly.lock';
    /** Who the activity log says ran the nightly audits. */
    const FROM = 'Nightly audits';

    private static $checks = [];
    private static $fixes = [];
    private static $loaded = false;

    /**
     * @param string $id Stable ID, unique across sections. It is also the ID of the finding the check returns, unless the finding gives its own.
     * @param array $def {
     *   section (one of SECTIONS), title (what is checked, shown when it passes),
     *   severity (critical|warning|info, default warning: the score weight, and the findings' default),
     *   applies (optional callable(): bool; when false the check is left out),
     *   run (callable(): null|array: nothing when the check passes, else one finding or a list of them;
     *        a finding is {title, explanation, id?, severity?, items?, fix?}, items being post IDs,
     *        strings or {label, url?, edit?, post_id?}. Throw to report that the check couldn't run, with why.)
     * }
     */
    public static function check($id, array $def)
    {
        self::$checks[$id] = $def + ['severity' => 'warning', 'applies' => null];
    }

    /**
     * @param string $id The ID findings name in their "fix".
     * @param array $def {
     *   section, title (the button's action, e.g. "Turn off the file editors"),
     *   cap (default manage_options), apply (callable(): string, what was done),
     *   undo (optional callable(): string),
     *   applied (optional callable(): bool, whether the fix is in place; with undo, the fix is
     *            listed under "Fixes applied" with an Undo button),
     *   done (what is in place while it's applied, e.g. "XML-RPC is turned off"; default title)
     * }
     */
    public static function fix($id, array $def)
    {
        self::$fixes[$id] = $def + ['cap' => 'manage_options', 'undo' => null, 'applied' => null, 'done' => $def['title']];
    }

    /** The fixes of a section that are in place and can be undone: [{id, title}]. */
    public static function applied_fixes($section)
    {
        $applied = [];
        foreach (self::fixes() as $id => $fix) {
            if ($fix['section'] === $section && $fix['undo'] && $fix['applied'] && call_user_func($fix['applied'])) {
                $applied[] = ['id' => $id, 'title' => $fix['done']];
            }
        }
        return $applied;
    }

    public static function boot()
    {
        add_action(self::NIGHTLY, [__CLASS__, 'nightly']);
        // While the nightly audits are going, the hub wakes the site every minute to carry them on.
        add_filter('site_mcp_tick_running', function ($running) {
            return $running || self::nightly_run();
        });
        self::schedule();
    }

    public static function deactivate()
    {
        wp_unschedule_hook(self::NIGHTLY);
    }

    private static function load()
    {
        if (!self::$loaded) {
            self::$loaded = true;
            do_action('site_mcp_register_audits');
        }
    }

    /** Registered checks, optionally of one section. */
    public static function checks($section = null)
    {
        self::load();
        return $section === null ? self::$checks : array_filter(self::$checks, function ($c) use ($section) {
            return $c['section'] === $section;
        });
    }

    public static function fixes()
    {
        self::load();
        return self::$fixes;
    }

    /** Sections that have at least one check, in SECTIONS order. */
    public static function sections()
    {
        $used = array_column(self::checks(), 'section');
        return array_values(array_filter(array_keys(self::SECTIONS), function ($s) use ($used) {
            return in_array($s, $used, true);
        }));
    }

    private static function section_arg($section)
    {
        if (!isset(self::SECTIONS[$section])) {
            throw new Site_MCP_Error("There is no \"$section\" section. Use one of: " . implode(', ', array_keys(self::SECTIONS)) . '.');
        }
        return $section;
    }

    /** Stored results by section: {checked, score, results: {check id: {status, title, severity, findings, error?}}}. */
    public static function stored()
    {
        $state = get_option(self::OPTION, []);
        return is_array($state) ? $state : [];
    }

    /**
     * Runs the checks of one section, or of every section that has checks,
     * stores the results and returns the reports.
     */
    public static function run($section = null)
    {
        $sections = $section === null ? self::sections() : [self::section_arg($section)];
        $state = self::stored();
        foreach ($sections as $key) {
            // Lets a section drop what it gathered for an earlier run in this request, such as fetched pages.
            do_action('site_mcp_audit_start', $key);
            $results = [];
            foreach (self::checks($key) as $id => $check) {
                $results[$id] = self::run_check($id, $check);
            }
            $state[$key] = ['checked' => time(), 'score' => self::score($results), 'results' => $results];
        }
        update_option(self::OPTION, $state, false);
        return array_map([__CLASS__, 'report'], $sections);
    }

    /** The stored report of a section, running its checks first if they have never run. */
    public static function get($section)
    {
        $section = self::section_arg($section);
        if (!isset(self::stored()[$section]) && self::checks($section)) {
            self::run($section);
        }
        return self::report($section);
    }

    private static function run_check($id, array $check)
    {
        $out = ['title' => $check['title'], 'severity' => $check['severity']];
        try {
            if ($check['applies'] && !call_user_func($check['applies'])) {
                return $out + ['status' => 'skipped'];
            }
            $found = call_user_func($check['run']);
        } catch (Throwable $e) {
            return $out + ['status' => 'unknown', 'error' => $e instanceof Site_MCP_Error ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage()];
        }
        if (!$found) {
            return $out + ['status' => 'pass'];
        }
        $found = isset($found['title']) ? [$found] : array_values($found);
        $findings = [];
        foreach ($found as $f) {
            $finding = [
                'id'          => (string) ($f['id'] ?? $id),
                'severity'    => isset(self::SEVERITIES[$f['severity'] ?? '']) ? $f['severity'] : $check['severity'],
                'title'       => (string) $f['title'],
                'explanation' => (string) ($f['explanation'] ?? ''),
                'items'       => array_map([__CLASS__, 'item'], array_values((array) ($f['items'] ?? []))),
            ];
            if (!empty($f['fix'])) {
                $finding['fix'] = (string) $f['fix'];
            }
            $findings[] = $finding;
        }
        return $out + ['status' => 'fail', 'findings' => $findings];
    }

    /** A post ID becomes its title and links; a string becomes a label. */
    private static function item($item)
    {
        if (is_int($item) && ($post = get_post($item))) {
            return array_filter([
                'label'   => get_the_title($post) ?: '(no title)',
                'post_id' => $post->ID,
                'url'     => get_permalink($post),
                'edit'    => get_edit_post_link($post->ID, 'raw'),
            ]);
        }
        if (is_array($item)) {
            $out = array_map('strval', array_intersect_key($item, array_flip(['label', 'url', 'edit']))) + ['label' => ''];
            return $out + (empty($item['post_id']) ? [] : ['post_id' => (int) $item['post_id']]);
        }
        return ['label' => (string) $item];
    }

    /** Percentage of the checks that ran and passed, each weighted by its severity. Null when none ran. */
    private static function score(array $results)
    {
        $total = $passed = 0;
        foreach ($results as $r) {
            if (in_array($r['status'], ['pass', 'fail'], true)) {
                $weight = self::SEVERITIES[$r['severity']] ?? 1;
                $total += $weight;
                $passed += $r['status'] === 'pass' ? $weight : 0;
            }
        }
        return $total ? (int) round(100 * $passed / $total) : null;
    }

    /**
     * A section's stored results as the tools and the page show them: findings
     * most severe first (with "fix" only when that fix exists), what passed,
     * what couldn't be checked, and the fixes in place that can be undone.
     */
    public static function report($section)
    {
        $stored = self::stored()[$section] ?? null;
        $report = [
            'section' => $section,
            'label'   => self::SECTIONS[$section],
            'score'   => $stored['score'] ?? null,
            'checked' => $stored ? wp_date('Y-m-d H:i', $stored['checked']) : null,
            'counts'  => array_fill_keys(array_keys(self::SEVERITIES), 0),
        ];
        $findings = $passed = $unknown = [];
        $fixes = self::fixes();
        foreach ($stored['results'] ?? [] as $r) {
            if ($r['status'] === 'pass') {
                $passed[] = $r['title'];
            } elseif ($r['status'] === 'unknown') {
                $unknown[] = ['title' => $r['title'], 'reason' => $r['error']];
            } elseif ($r['status'] === 'fail') {
                foreach ($r['findings'] as $f) {
                    if (isset($f['fix']) && !isset($fixes[$f['fix']])) {
                        unset($f['fix']);
                    }
                    $findings[] = $f;
                    $report['counts'][$f['severity']]++;
                }
            }
        }
        $rank = array_flip(array_keys(self::SEVERITIES));
        usort($findings, function ($a, $b) use ($rank) {
            return $rank[$a['severity']] <=> $rank[$b['severity']];
        });
        return $report + ['findings' => $findings, 'passed' => $passed, 'could_not_check' => $unknown, 'fixes_applied' => self::applied_fixes($section)];
    }

    /** Applies a registered fix, then re-runs its section so the finding clears. Returns what was done. */
    public static function apply_fix($id)
    {
        return self::fix_action($id, 'apply');
    }

    public static function undo_fix($id)
    {
        return self::fix_action($id, 'undo');
    }

    private static function fix_action($id, $action)
    {
        $fix = self::fixes()[$id] ?? null;
        if (!$fix) {
            throw new Site_MCP_Error("There is no fix called \"$id\". The fix IDs are listed on findings from audit_get.");
        }
        if (!current_user_can($fix['cap'])) {
            throw new Site_MCP_Error('Your WordPress account is not allowed to do this.');
        }
        if (!$fix[$action]) {
            throw new Site_MCP_Error("The \"$id\" fix can't be undone automatically.");
        }
        $message = (string) call_user_func($fix[$action]);
        self::run($fix['section']);
        return $message;
    }

    /* ---------- Nightly ---------- */

    /**
     * Keeps the nightly audits' event at their next time: the update run's
     * start time plus NIGHTLY_AFTER, skipping a night they've already run
     * since the start time (after the run, say). One that's already due is
     * left for WP-Cron.
     */
    public static function schedule()
    {
        $at = wp_next_scheduled(self::NIGHTLY);
        if ($at && $at <= time()) {
            return;
        }
        $start = Site_MCP_Updates::next_start(time() - self::NIGHTLY_AFTER);
        if ((int) get_option(self::LAST_NIGHTLY, 0) >= $start) {
            $start = Site_MCP_Updates::next_start($start);
        }
        $want = $start + self::NIGHTLY_AFTER;
        if ($at !== $want) {
            wp_unschedule_hook(self::NIGHTLY);
            wp_schedule_single_event($want, self::NIGHTLY);
        }
    }

    /**
     * The update run has finished: the nightly audits start again from the
     * first section, due now, so the next WP-Cron run or wake-up from the hub
     * runs them.
     */
    public static function after_update_run()
    {
        delete_option(self::NIGHTLY_RUN);
        wp_unschedule_hook(self::NIGHTLY);
        wp_schedule_single_event(time(), self::NIGHTLY);
    }

    /** The nightly audits in progress, or null. */
    private static function nightly_run()
    {
        wp_cache_delete(self::NIGHTLY_RUN, 'options');
        $run = get_option(self::NIGHTLY_RUN);
        return is_array($run) ? $run : null;
    }

    /**
     * The nightly event: runs one section (some fetch many pages, so each
     * gets a request of its own) and makes the event due again for the next.
     * After the last, the summary goes to the hub, kept until the hub has it
     * like a run's report. While an update run is going they wait: the run
     * makes them due when it finishes.
     */
    public static function nightly()
    {
        if ((Site_MCP_Updates::run()['status'] ?? '') === 'running' || !self::lock()) {
            return;
        }
        try {
            $run = self::nightly_run();
            if (!$run) {
                $run = ['started' => time(), 'pending' => self::sections(), 'attempts' => []];
                update_option(self::LAST_NIGHTLY, time(), true);
            }
            $section = array_shift($run['pending']);
            if ($section !== null && ($run['attempts'][$section] = ($run['attempts'][$section] ?? 0) + 1) <= Site_MCP_Updates::ATTEMPTS) {
                update_option(self::NIGHTLY_RUN, ['pending' => array_merge([$section], $run['pending'])] + $run, false); // A request that dies here counts as an attempt.
                Site_MCP_Health::$exempt = true; // Some checks fetch pages or ask other services.
                if (function_exists('set_time_limit')) {
                    @set_time_limit(0);
                }
                self::run($section);
                wp_cache_delete('alloptions', 'options'); // The checks' requests to the site may have changed WP-Cron's events.
            }
            if ($run['pending']) {
                update_option(self::NIGHTLY_RUN, $run, false);
                wp_unschedule_hook(self::NIGHTLY);
                wp_schedule_single_event(time(), self::NIGHTLY);
                return;
            }
            delete_option(self::NIGHTLY_RUN);
        } finally {
            self::unlock();
        }
        self::schedule();
        $reports = array_map([__CLASS__, 'report'], self::sections());
        $critical = array_sum(array_map(function ($r) {
            return $r['counts']['critical'];
        }, $reports));
        $scores = implode(', ', array_map(function ($r) {
            return $r['label'] . ' ' . ($r['score'] ?? '-');
        }, $reports));
        Site_MCP_Log::add('audit_run', ['from' => self::FROM], 'ok', "Ran the nightly audits ($scores)" . ($critical ? sprintf(_n(', with %d critical finding.', ', with %d critical findings.', $critical), $critical) : '.'));
        // The holds go too, so the hub checks a held plugin for vulnerabilities even on a site whose updates are off.
        Site_MCP_Hub::report(['versions' => Site_MCP_Hub::versions(), 'audits' => self::summary(), 'held' => Site_MCP_Update_Holds::held_report()]);
    }

    /** Only one request runs the nightly audits at a time. A lock older than LOCK_SECONDS is taken to be from a request that died. */
    private static function lock()
    {
        global $wpdb;
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::NIGHTLY_LOCK, time()))) {
            return true;
        }
        $held = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", self::NIGHTLY_LOCK));
        return $held < time() - Site_MCP_Updates::LOCK_SECONDS && $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s", time(), self::NIGHTLY_LOCK, $held));
    }

    private static function unlock()
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::NIGHTLY_LOCK]);
    }

    /**
     * The audits as the hub has them: each section's score and its critical
     * findings by ID and title, with no explanations or pages, so no customer
     * data. A finding's title goes to the hub, so it must not hold any either.
     * The checks that couldn't run are listed, so the hub doesn't take what
     * they found before as fixed.
     */
    public static function summary()
    {
        $sections = [];
        $stored = self::stored();
        foreach (self::sections() as $key) {
            if (!isset($stored[$key])) {
                continue;
            }
            $critical = $unknown = [];
            foreach ($stored[$key]['results'] as $check => $r) {
                if ($r['status'] === 'unknown') {
                    $unknown[] = (string) $check;
                }
                foreach ($r['status'] === 'fail' ? $r['findings'] : [] as $f) {
                    if ($f['severity'] === 'critical') {
                        $critical[] = ['id' => $f['id'], 'check' => (string) $check, 'title' => $f['title']];
                    }
                }
            }
            $sections[] = [
                'section'  => $key,
                'score'    => $stored[$key]['score'],
                'checked'  => gmdate('Y-m-d\TH:i:s\Z', $stored[$key]['checked']),
                'critical' => $critical,
                'unknown'  => $unknown,
            ];
        }
        return ['sections' => $sections];
    }
}
