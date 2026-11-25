<?php
defined('ABSPATH') || exit;

/**
 * The Updates tab on Site Check: when the nightly update run is next and
 * whether it's on, what the last run did item by item, what is held and why,
 * and the plugins and themes the owner keeps out of it. The owner can change
 * the run's time, add and remove exclusions and clear holds here, the same
 * as their Claude can with the updates_* tools. Whether the run happens at
 * all is only set in wp-config.php, so there's no switch for it. Its checks
 * (the "updates" audit section) are registered in includes/audits/updates.php.
 */
class Site_MCP_Updates_Tab
{
    /** How each item status of a run reads on the tab. */
    const STATUSES = [
        'updated'         => 'Updated',
        'rolled_back'     => 'Put back',
        'rolled_back_db'  => 'Put back, database may have changed',
        'rollback_failed' => "Couldn't be undone",
        'failed'          => 'Failed',
        'not_tried'       => 'Not tried',
        'would_update'    => 'Would update',
        'pending'         => 'Waiting',
        'started'         => 'In progress',
    ];

    public static function boot()
    {
        add_action('admin_post_site_mcp_updates_time', [__CLASS__, 'set_time']);
        add_action('admin_post_site_mcp_updates_exclude', [__CLASS__, 'exclude']);
        add_action('admin_post_site_mcp_updates_clear_hold', [__CLASS__, 'clear_hold']);
    }

    /* ---------- Forms ---------- */

    /** The run time. */
    public static function set_time()
    {
        $time = sanitize_text_field(wp_unslash($_POST['updates_time'] ?? ''));
        self::handle('site_mcp_updates_time', 'updates_set_time', ['time' => $time], function () use ($time) {
            return Site_MCP_Updates::set_time($time);
        });
    }

    /** Adding an exclusion (item "kind:item id" from the list) or removing one (exclude 0, with item and kind). */
    public static function exclude()
    {
        $item = sanitize_text_field(wp_unslash($_POST['item'] ?? ''));
        $kind = sanitize_key($_POST['kind'] ?? '') ?: null;
        if (preg_match('/^(plugin|theme):(.+)$/', $item, $m)) {
            [, $kind, $item] = $m;
        }
        $exclude = !empty($_POST['exclude']);
        $note = sanitize_text_field(wp_unslash($_POST['note'] ?? ''));
        self::handle('site_mcp_updates_exclude', 'updates_exclude', array_filter(['item' => $item, 'exclude' => $exclude, 'kind' => $kind, 'note' => $note], function ($v) {
            return $v !== null && $v !== '';
        }), function () use ($item, $exclude, $kind, $note) {
            return Site_MCP_Updates::exclude($item, $exclude, $kind, $note);
        });
    }

    public static function clear_hold()
    {
        $item = sanitize_text_field(wp_unslash($_POST['item'] ?? ''));
        self::handle('site_mcp_updates_clear_hold', 'updates_clear_hold', ['item' => $item], function () use ($item) {
            return Site_MCP_Update_Holds::clear_hold($item);
        });
    }

    /**
     * Runs one of the tab's forms: checks the nonce, makes the change, logs it
     * as the matching tool would be (from Site Check), runs the Updates checks
     * again so the score follows, and goes back to the tab with what changed.
     */
    private static function handle($action, $tool, array $args, callable $change)
    {
        if (!current_user_can(Site_MCP_Site_Check::CAP)) {
            wp_die('Not allowed.');
        }
        check_admin_referer($action);
        $args['from'] = 'Site Check';
        try {
            $message = $change();
            Site_MCP_Log::add($tool, $args, 'ok', $message);
            Site_MCP_Audit::run('updates');
            Site_MCP_Site_Check::notice('ok', $message);
        } catch (Site_MCP_Error $e) {
            Site_MCP_Log::add($tool, $args, 'error', $e->getMessage());
            Site_MCP_Site_Check::notice('error', $e->getMessage());
        }
        wp_safe_redirect(Site_MCP_Site_Check::url('updates'));
        exit;
    }

    /* ---------- The tab ---------- */

    public static function render($key)
    {
        $status = Site_MCP_Updates::status();
        Site_MCP_Site_Check::findings('updates', $key);
        self::schedule_card($status);
        self::last_run_card($status);
        self::held_card($status);
        self::excluded_card($status);
    }

    private static function pill($ok, $text)
    {
        return '<span class="smcpc-pill smcpc-pill--' . ($ok ? 'ok' : 'bad') . '">' . esc_html($text) . '</span>';
    }

    private static function schedule_card(array $status)
    {
        $schedule = $status['schedule'];
        ?>
        <section class="smcpc-card" id="smcpc-updates-schedule">
            <h2>Nightly updates <?php echo self::pill($status['enabled'], $status['enabled'] ? 'On' : 'Off'); ?></h2>
            <p>Every night the site backs itself up, then updates WordPress, its plugins, themes and translations one at a time, checking the key pages after each and putting back any update that breaks them. An update that's put back is held and tried again the next nights.</p>
            <p>
                <?php if ($status['enabled']) : ?>
                    <?php echo esc_html('Every night at ' . $schedule['time'] . ' site time (' . $schedule['timezone'] . "), plus this site's " . $schedule['offset_minutes'] . ' minutes' . ($schedule['next_run'] ? ': next at ' . $schedule['next_run'] : '') . '.'); ?>
                    <?php if ($status['dry_run']) : ?>
                        <?php echo esc_html('For now each run is a dry run: it backs up the site and lists the updates it would make, but changes nothing.'); ?>
                    <?php endif; ?>
                <?php else : ?>
                    Turned off for this site in wp-config.php (SITE_MCP_AUTO_UPDATES) by your maintainer, so plugins, themes and WordPress aren't updated unless someone does it by hand. Only they can turn it back on. The nightly checks on this page still run.
                <?php endif; ?>
                <?php if ($status['enabled'] && $status['locked']) : ?>
                    <span class="smcpc-muted">Your maintainer keeps it on for this site in wp-config.php.</span>
                <?php endif; ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="smcpc-form smcpc-row" id="smcpc-updates-time">
                <?php wp_nonce_field('site_mcp_updates_time'); ?>
                <input type="hidden" name="action" value="site_mcp_updates_time">
                <p class="smcpc-field">
                    <label for="smcpc-updates-time-field">Run time</label>
                    <input id="smcpc-updates-time-field" type="time" name="updates_time" value="<?php echo esc_attr($schedule['time']); ?>" required>
                </p>
                <button type="submit" class="button">Save time</button>
            </form>
            <p class="smcpc-muted">Pick a quiet time of day for the site; a few minutes are added so sites don't all update at once. The nightly checks follow two hours later.</p>
        </section>
        <?php
    }

    private static function last_run_card(array $status)
    {
        $run = $status['last_run'];
        ?>
        <section class="smcpc-card" id="smcpc-updates-last-run">
            <h2>Last run</h2>
            <?php if (!$run) : ?>
                <p class="smcpc-empty">No update run yet.<?php echo $status['schedule']['next_run'] ? esc_html(' The first is at ' . $status['schedule']['next_run'] . '.') : ''; ?></p>
            <?php else : ?>
                <p>
                    <?php echo esc_html(self::run_line($run)); ?>
                    <?php if (!empty($run['message'])) : ?>
                        <br><strong><?php echo esc_html($run['message']); ?></strong>
                    <?php endif; ?>
                </p>
                <?php if ($run['items']) : ?>
                    <ul class="smcpc-updates">
                        <?php foreach ($run['items'] as $item) : ?>
                            <li class="smcpc-update smcpc-update--<?php echo esc_attr($item['status']); ?>">
                                <div class="smcpc-update__head">
                                    <strong><?php echo esc_html($item['name']); ?></strong>
                                    <span class="smcpc-muted"><?php echo esc_html(self::versions($item)); ?></span>
                                    <span class="smcpc-status"><?php echo esc_html(self::STATUSES[$item['status']] ?? $item['status']); ?></span>
                                </div>
                                <?php if (!in_array($item['status'], ['updated', 'would_update', 'pending'], true) && !empty($item['message'])) : ?>
                                    <p class="smcpc-muted"><?php echo esc_html($item['message']); ?></p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php elseif ($run['status'] === 'done') : ?>
                    <p class="smcpc-empty">Everything was up to date.</p>
                <?php endif; ?>
                <?php if ($run['skipped']) : ?>
                    <details class="smcpc-left-out" id="smcpc-updates-skipped">
                        <summary><?php echo esc_html(sprintf(count($run['skipped']) === 1 ? '%d update left out' : '%d updates left out', count($run['skipped']))); ?></summary>
                        <ul class="smcpc-updates">
                            <?php foreach ($run['skipped'] as $item) : ?>
                                <li class="smcpc-update">
                                    <div class="smcpc-update__head">
                                        <strong><?php echo esc_html($item['name']); ?></strong>
                                        <span class="smcpc-muted"><?php echo esc_html(self::versions($item)); ?></span>
                                    </div>
                                    <p class="smcpc-muted"><?php echo esc_html($item['reason']); ?></p>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    /** When a run started and finished, how it was started, and whether it was a dry run. */
    private static function run_line(array $run)
    {
        $line = ($run['trigger'] === 'schedule' ? 'Nightly run' : 'Run started by hand') . ($run['dry_run'] ? ' (a dry run: nothing was changed)' : '') . ', started ' . $run['started'];
        if ($run['status'] === 'running') {
            return "$line, still going.";
        }
        return $line . (isset($run['finished']) ? ', finished ' . $run['finished'] . (isset($run['seconds']) ? ' (' . round($run['seconds']) . ' s)' : '') : '') . ($run['status'] === 'failed' ? ". It didn't finish." : '.');
    }

    private static function versions(array $item)
    {
        return trim(($item['from'] ?? '') !== '' ? "{$item['from']} → {$item['to']}" : (string) ($item['to'] ?? ''));
    }

    private static function held_card(array $status)
    {
        ?>
        <section class="smcpc-card" id="smcpc-updates-held">
            <h2>Held</h2>
            <p class="smcpc-muted">An update that broke the site and was put back is held: it's retried in each of the next <?php echo (int) Site_MCP_Update_Holds::RETRIES; ?> runs, then left alone until the hold is cleared or a newer version comes out. Clear a hold once the cause is fixed, to have it tried again tonight.</p>
            <?php if (!$status['held']) : ?>
                <p class="smcpc-empty">Nothing is held.</p>
            <?php else : ?>
                <ul class="smcpc-updates">
                    <?php foreach ($status['held'] as $hold) : ?>
                        <li class="smcpc-update" id="smcpc-held-<?php echo esc_attr(sanitize_html_class($hold['item'])); ?>">
                            <div class="smcpc-update__head">
                                <strong><?php echo esc_html($hold['name']); ?></strong>
                                <span class="smcpc-muted"><?php echo esc_html($hold['version']); ?></span>
                                <span class="smcpc-status"><?php echo esc_html(sprintf('Retried %d of %d times', min($hold['attempts'] - 1, Site_MCP_Update_Holds::RETRIES), Site_MCP_Update_Holds::RETRIES)); ?></span>
                            </div>
                            <p class="smcpc-muted"><?php echo esc_html('Held since ' . $hold['since'] . ', last tried ' . $hold['last_tried'] . '. ' . $hold['message']); ?></p>
                            <?php self::button('site_mcp_updates_clear_hold', ['item' => $hold['item']], 'Clear hold'); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function excluded_card(array $status)
    {
        $choices = self::choices($status);
        ?>
        <section class="smcpc-card" id="smcpc-updates-excluded">
            <h2>Excluded</h2>
            <p class="smcpc-muted">Plugins and themes the nightly run leaves alone, for example one you know conflicts with something after it updates. An excluded item also misses its security fixes, so update it by hand or remove the exclusion when you can. Your maintainer sees each exclusion as a warning.</p>
            <?php if (!$status['excluded']) : ?>
                <p class="smcpc-empty">Nothing is excluded.</p>
            <?php else : ?>
                <ul class="smcpc-updates">
                    <?php foreach ($status['excluded'] as $entry) : ?>
                        <li class="smcpc-update" id="smcpc-excluded-<?php echo esc_attr(sanitize_html_class($entry['item'])); ?>">
                            <div class="smcpc-update__head">
                                <strong><?php echo esc_html($entry['name']); ?></strong>
                                <span class="smcpc-muted"><?php echo esc_html(ucfirst($entry['kind'])); ?></span>
                            </div>
                            <p class="smcpc-muted"><?php echo esc_html('Excluded since ' . $entry['since'] . ($entry['by'] !== '' ? ' by ' . $entry['by'] : '') . '.' . ($entry['note'] !== '' ? ' ' . $entry['note'] : '')); ?></p>
                            <?php self::button('site_mcp_updates_exclude', ['item' => $entry['item'], 'kind' => $entry['kind'], 'exclude' => '0'], 'Remove exclusion'); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($choices) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="smcpc-form smcpc-row" id="smcpc-updates-exclude">
                    <?php wp_nonce_field('site_mcp_updates_exclude'); ?>
                    <input type="hidden" name="action" value="site_mcp_updates_exclude">
                    <input type="hidden" name="exclude" value="1">
                    <p class="smcpc-field">
                        <label for="smcpc-exclude-item">Plugin or theme</label>
                        <select id="smcpc-exclude-item" name="item" required>
                            <option value="">Choose…</option>
                            <?php foreach ($choices as $group => $options) : ?>
                                <optgroup label="<?php echo esc_attr($group); ?>">
                                    <?php foreach ($options as $value => $label) : ?>
                                        <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </p>
                    <p class="smcpc-field smcpc-field--wide">
                        <label for="smcpc-exclude-note">Why (optional)</label>
                        <input id="smcpc-exclude-note" type="text" name="note" maxlength="200" placeholder="Version 3 breaks the booking form">
                    </p>
                    <button type="submit" class="button">Exclude</button>
                </form>
            <?php endif; ?>
        </section>
        <?php
    }

    /** The plugins and themes that can be excluded, as {group: {"kind:item": name}}: everything installed except Site MCP and what's already excluded. */
    private static function choices(array $status)
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $taken = array_flip(array_map(function ($e) {
            return "{$e['kind']}:{$e['item']}";
        }, $status['excluded']));
        $choices = ['Plugins' => [], 'Themes' => []];
        foreach (get_plugins() as $file => $plugin) {
            if (!Site_MCP_Updates::is_site_mcp($file) && dirname($file) !== dirname(Site_MCP_Features::BASENAME) && !isset($taken["plugin:$file"])) {
                $choices['Plugins']["plugin:$file"] = $plugin['Name'];
            }
        }
        foreach (wp_get_themes() as $stylesheet => $theme) {
            if (!isset($taken["theme:$stylesheet"])) {
                $choices['Themes']["theme:$stylesheet"] = $theme->get('Name');
            }
        }
        return array_filter(array_map(function ($options) {
            natcasesort($options);
            return $options;
        }, $choices));
    }

    private static function button($action, array $fields, $label)
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smcpc-inline">';
        wp_nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        echo '<button type="submit" class="button">' . esc_html($label) . '</button></form>';
    }
}
