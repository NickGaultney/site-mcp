<?php
defined('ABSPATH') || exit;

/**
 * The Site Check page in wp-admin: an Overview tab with every section's score,
 * then a tab per section with its findings, most severe first. Each finding
 * offers a Fix button when a one-click fix exists, or text to hand to the
 * owner's Claude. Tabs are registered on site_mcp_site_check_tabs, so each
 * section adds its own without changing this page. The page only reads
 * stored results; checks run from its buttons, audit_run or the nightly run.
 */
class Site_MCP_Site_Check
{
    const PAGE = 'site-mcp-check';
    const CAP = 'manage_options';

    private static $tabs = [];
    private static $loaded = false;

    public static function boot()
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_site_mcp_audit_run', [__CLASS__, 'run']);
        add_action('admin_post_site_mcp_audit_fix', [__CLASS__, 'fix']);
        add_action('admin_post_site_mcp_audit_undo', [__CLASS__, 'undo']);
        add_action('site_mcp_site_check_tabs', function () {
            self::tab('overview', ['label' => 'Overview', 'order' => 10, 'render' => [__CLASS__, 'overview']]);
        }, 1);
    }

    /**
     * @param string $key The tab's address (?tab=key).
     * @param array $def {
     *   label, order (Overview 10, SEO 20, AI & LLMs 30, Security 40, Updates 50),
     *   section (optional audit section it shows: its score and findings, and its tile on Overview),
     *   render (optional callable(string $key): void; default prints the section's findings,
     *           which a custom renderer can still do with self::findings($section, $key))
     * }
     */
    public static function tab($key, array $def)
    {
        self::$tabs[$key] = $def + ['order' => 100, 'section' => null, 'render' => null];
    }

    public static function tabs()
    {
        if (!self::$loaded) {
            self::$loaded = true;
            do_action('site_mcp_site_check_tabs');
            uasort(self::$tabs, function ($a, $b) {
                return $a['order'] <=> $b['order'];
            });
        }
        return self::$tabs;
    }

    public static function url($tab = 'overview', $anchor = '')
    {
        return admin_url('admin.php?page=' . self::PAGE . ($tab === 'overview' ? '' : '&tab=' . $tab)) . ($anchor ? "#$anchor" : '');
    }

    public static function menu()
    {
        $hook = add_menu_page('Site Check', 'Site Check', self::CAP, self::PAGE, [__CLASS__, 'render'], 'dashicons-shield', 3.1);
        add_action("admin_print_styles-$hook", function () {
            $dir = dirname(SITE_MCP_FILE) . '/assets/';
            wp_enqueue_style('site-mcp-site-check', plugins_url('assets/site-check.css', SITE_MCP_FILE), [], filemtime($dir . 'site-check.css'));
            wp_enqueue_script('site-mcp-site-check', plugins_url('assets/site-check.js', SITE_MCP_FILE), [], filemtime($dir . 'site-check.js'), true);
        });
    }

    /* ---------- Buttons ---------- */

    private static function guard($action)
    {
        if (!current_user_can(self::CAP)) {
            wp_die('Not allowed.');
        }
        check_admin_referer($action);
    }

    /** A message shown once at the top of the page, after a form on it is handled. */
    public static function notice($type, $text)
    {
        set_transient('site_mcp_check_notice_' . get_current_user_id(), [$type, $text], MINUTE_IN_SECONDS);
    }

    private static function back()
    {
        $tab = sanitize_key($_POST['tab'] ?? 'overview');
        wp_safe_redirect(self::url(isset(self::tabs()[$tab]) ? $tab : 'overview'));
        exit;
    }

    /** "Run checks again": one section, or every section when none is given. */
    public static function run()
    {
        self::guard('site_mcp_audit_run');
        $section = sanitize_key($_POST['section'] ?? '');
        try {
            $reports = Site_MCP_Audit::run($section === '' ? null : $section);
            $found = array_sum(array_map(function ($r) {
                return count($r['findings']);
            }, $reports));
            self::notice('ok', ($section === '' ? 'All checks ran' : Site_MCP_Audit::SECTIONS[$section] . ' checks ran') . ': ' . ($found ? sprintf(_n('%d thing to look at.', '%d things to look at.', $found), $found) : 'nothing to fix.'));
        } catch (Throwable $e) {
            self::notice('error', $e->getMessage());
        }
        self::back();
    }

    public static function fix()
    {
        self::guard('site_mcp_audit_fix');
        $id = sanitize_key($_POST['fix'] ?? '');
        try {
            $message = Site_MCP_Audit::apply_fix($id);
            Site_MCP_Log::add('audit_fix', ['fix' => $id, 'from' => 'Site Check'], 'ok', $message);
            self::notice('ok', $message);
        } catch (Throwable $e) {
            Site_MCP_Log::add('audit_fix', ['fix' => $id, 'from' => 'Site Check'], 'error', $e->getMessage());
            self::notice('error', $e->getMessage());
        }
        self::back();
    }

    public static function undo()
    {
        self::guard('site_mcp_audit_undo');
        $id = sanitize_key($_POST['fix'] ?? '');
        try {
            $message = Site_MCP_Audit::undo_fix($id);
            Site_MCP_Log::add('audit_undo', ['fix' => $id, 'from' => 'Site Check'], 'ok', $message);
            self::notice('ok', $message);
        } catch (Throwable $e) {
            Site_MCP_Log::add('audit_undo', ['fix' => $id, 'from' => 'Site Check'], 'error', $e->getMessage());
            self::notice('error', $e->getMessage());
        }
        self::back();
    }

    private static function button($action, array $fields, $label, $class = 'button')
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smcpc-inline">';
        wp_nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        echo '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
    }

    /* ---------- Page ---------- */

    public static function render()
    {
        if (!current_user_can(self::CAP)) {
            wp_die('Sorry, you are not allowed to see this page.');
        }
        $tabs = self::tabs();
        $current = sanitize_key($_GET['tab'] ?? 'overview');
        $current = isset($tabs[$current]) ? $current : 'overview';
        $notice = get_transient('site_mcp_check_notice_' . get_current_user_id());
        delete_transient('site_mcp_check_notice_' . get_current_user_id());
        ?>
        <div class="wrap smcpc">
            <div class="smcpc-head">
                <h1>Site Check</h1>
                <nav class="smcpc-tabs" aria-label="Site Check sections">
                    <?php foreach ($tabs as $key => $tab) : ?>
                        <a href="<?php echo esc_url(self::url($key)); ?>" <?php echo $key === $current ? 'aria-current="page"' : ''; ?>><?php echo esc_html($tab['label']); ?></a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <hr class="wp-header-end">
            <?php if ($notice) : ?>
                <div class="notice notice-<?php echo $notice[0] === 'ok' ? 'success' : 'error'; ?> inline"><p><?php echo esc_html($notice[1]); ?></p></div>
            <?php endif; ?>
            <?php
            $tab = $tabs[$current];
            if ($tab['render']) {
                call_user_func($tab['render'], $current);
            } elseif ($tab['section']) {
                self::findings($tab['section'], $current);
            }
            ?>
        </div>
        <?php
    }

    private static function score_class($score)
    {
        return $score === null ? '' : ($score >= 90 ? 'is-good' : ($score >= 60 ? 'is-fair' : 'is-bad'));
    }

    private static function counts_text(array $counts)
    {
        $parts = [];
        foreach (['critical' => ['%d critical', '%d critical'], 'warning' => ['%d warning', '%d warnings'], 'info' => ['%d suggestion', '%d suggestions']] as $severity => [$one, $many]) {
            if ($counts[$severity]) {
                $parts[] = sprintf($counts[$severity] === 1 ? $one : $many, $counts[$severity]);
            }
        }
        return $parts ? implode(', ', $parts) : 'Nothing to fix';
    }

    private static function severity($severity)
    {
        $labels = ['critical' => 'Critical', 'warning' => 'Warning', 'info' => 'Suggestion'];
        return '<span class="smcpc-sev smcpc-sev--' . esc_attr($severity) . '">' . esc_html($labels[$severity]) . '</span>';
    }

    /** The Overview tab: a score tile per section tab, then the most important findings from all of them. */
    public static function overview()
    {
        $tiles = [];
        $top = [];
        foreach (self::tabs() as $key => $tab) {
            if ($tab['section'] && Site_MCP_Audit::checks($tab['section'])) {
                $report = Site_MCP_Audit::report($tab['section']);
                $tiles[$key] = $report;
                foreach ($report['findings'] as $f) {
                    if ($f['severity'] !== 'info') {
                        $top[] = $f + ['tab' => $key, 'label' => $tab['label']];
                    }
                }
            }
        }
        $rank = array_flip(array_keys(Site_MCP_Audit::SEVERITIES));
        usort($top, function ($a, $b) use ($rank) {
            return $rank[$a['severity']] <=> $rank[$b['severity']];
        });
        $checked = array_filter(array_column($tiles, 'checked'));
        ?>
        <div class="smcpc-bar">
            <p><?php echo $checked ? esc_html('Last checked ' . max($checked) . '.') : 'Not checked yet.'; ?></p>
            <?php self::button('site_mcp_audit_run', ['section' => '', 'tab' => 'overview'], 'Run all checks', 'button button-primary'); ?>
        </div>
        <section class="smcpc-tiles">
            <?php foreach ($tiles as $key => $r) : ?>
                <a class="smcpc-tile" id="smcpc-tile-<?php echo esc_attr($key); ?>" href="<?php echo esc_url(self::url($key)); ?>">
                    <span class="smcpc-tile__label"><?php echo esc_html(self::tabs()[$key]['label']); ?></span>
                    <strong class="smcpc-tile__value <?php echo esc_attr(self::score_class($r['score'])); ?>"><?php echo $r['score'] === null ? '–' : (int) $r['score']; ?></strong>
                    <span class="smcpc-tile__note"><?php echo esc_html($r['checked'] ? self::counts_text($r['counts']) : 'Not checked yet'); ?></span>
                </a>
            <?php endforeach; ?>
        </section>
        <section class="smcpc-card">
            <h2>Fix these first</h2>
            <?php if (!$top) : ?>
                <p class="smcpc-empty"><?php echo $checked ? 'No critical findings or warnings.' : 'Run the checks to see what needs attention.'; ?></p>
            <?php else : ?>
                <ul class="smcpc-top">
                    <?php foreach (array_slice($top, 0, 10) as $f) : ?>
                        <li>
                            <?php echo self::severity($f['severity']); ?>
                            <a href="<?php echo esc_url(self::url($f['tab'], 'smcpc-' . $f['id'])); ?>"><?php echo esc_html($f['title']); ?></a>
                            <span class="smcpc-muted"><?php echo esc_html($f['label']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php
    }

    /** A section's score, findings and passed checks. Custom tab renderers can call it too. */
    public static function findings($section, $tab = null)
    {
        $tab = $tab ?? $section;
        $r = Site_MCP_Audit::report($section);
        $fixes = Site_MCP_Audit::fixes();
        ?>
        <div class="smcpc-bar">
            <p>
                <?php if ($r['checked']) : ?>
                    <strong class="smcpc-score <?php echo esc_attr(self::score_class($r['score'])); ?>"><?php echo $r['score'] === null ? '–' : (int) $r['score']; ?></strong>
                    <?php echo esc_html('out of 100 · ' . self::counts_text($r['counts']) . ' · Checked ' . $r['checked'] . '.'); ?>
                <?php else : ?>
                    Not checked yet.
                <?php endif; ?>
            </p>
            <?php self::button('site_mcp_audit_run', ['section' => $section, 'tab' => $tab], $r['checked'] ? 'Run checks again' : 'Run checks', 'button button-primary'); ?>
        </div>
        <?php if ($r['checked'] && !$r['findings']) : ?>
            <section class="smcpc-card"><p class="smcpc-empty">Everything checked here is fine.</p></section>
        <?php endif; ?>
        <?php foreach ($r['findings'] as $f) : ?>
            <section class="smcpc-card smcpc-finding" id="smcpc-<?php echo esc_attr($f['id']); ?>">
                <div class="smcpc-finding__head">
                    <?php echo self::severity($f['severity']); ?>
                    <h2><?php echo esc_html($f['title']); ?></h2>
                </div>
                <p><?php echo esc_html($f['explanation']); ?></p>
                <?php if ($f['items']) : ?>
                    <ul class="smcpc-items">
                        <?php foreach (array_slice($f['items'], 0, 50) as $item) : ?>
                            <li>
                                <?php if (!empty($item['url'])) : ?>
                                    <a href="<?php echo esc_url($item['url']); ?>"><?php echo esc_html($item['label']); ?></a>
                                <?php else : ?>
                                    <?php echo esc_html($item['label']); ?>
                                <?php endif; ?>
                                <?php if (!empty($item['edit'])) : ?>
                                    · <a href="<?php echo esc_url($item['edit']); ?>">Edit</a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        <?php if (count($f['items']) > 50) : ?>
                            <li class="smcpc-muted"><?php echo esc_html(sprintf('and %d more', count($f['items']) - 50)); ?></li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
                <div class="smcpc-actions">
                    <?php if (isset($f['fix']) && current_user_can($fixes[$f['fix']]['cap'])) : ?>
                        <?php self::button('site_mcp_audit_fix', ['fix' => $f['fix'], 'tab' => $tab], $fixes[$f['fix']]['title'], 'button button-primary'); ?>
                    <?php else : ?>
                        <details class="smcpc-ask">
                            <summary>Ask Claude to fix</summary>
                            <p>Copy this into a chat with your connected Claude:</p>
                            <textarea readonly rows="4"><?php echo esc_textarea(self::ask_text($section, $f)); ?></textarea>
                            <button type="button" class="button" data-smcpc-copy>Copy</button>
                        </details>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
        <?php if ($r['fixes_applied']) : ?>
            <section class="smcpc-card" id="smcpc-fixes-applied">
                <h2>Fixes applied</h2>
                <p class="smcpc-muted">One-click fixes that are on. Undo one if it gets in the way of something the site needs.</p>
                <ul class="smcpc-top smcpc-applied">
                    <?php foreach ($r['fixes_applied'] as $applied) : ?>
                        <li id="smcpc-undo-<?php echo esc_attr($applied['id']); ?>">
                            <span><?php echo esc_html($applied['title']); ?></span>
                            <?php if (current_user_can($fixes[$applied['id']]['cap'])) : ?>
                                <?php self::button('site_mcp_audit_undo', ['fix' => $applied['id'], 'tab' => $tab], 'Undo'); ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
        <?php if ($r['could_not_check']) : ?>
            <section class="smcpc-card">
                <h2>Couldn't check</h2>
                <ul class="smcpc-items">
                    <?php foreach ($r['could_not_check'] as $u) : ?>
                        <li><strong><?php echo esc_html($u['title']); ?>:</strong> <?php echo esc_html($u['reason']); ?></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
        <?php if ($r['passed']) : ?>
            <details class="smcpc-card smcpc-passed">
                <summary><?php echo esc_html(sprintf(count($r['passed']) === 1 ? '%d check passed' : '%d checks passed', count($r['passed']))); ?></summary>
                <ul class="smcpc-items">
                    <?php foreach ($r['passed'] as $title) : ?>
                        <li><?php echo esc_html($title); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
        <?php
    }

    /** What to paste into Claude for a finding without a one-click fix. */
    public static function ask_text($section, array $finding)
    {
        $items = array_map(function ($i) {
            return $i['label'] . (!empty($i['url']) ? " ({$i['url']})" : '');
        }, array_slice($finding['items'], 0, 20));
        $more = count($finding['items']) - count($items);
        return sprintf(
            'Please fix this Site Check finding on %s: "%s" (%s, id %s). %s%s Start with audit_get for the %s section, and confirm the fix with audit_run.',
            home_url('/'),
            $finding['title'],
            $finding['severity'],
            $finding['id'],
            $finding['explanation'],
            $items ? ' Affected: ' . implode('; ', $items) . ($more > 0 ? "; and $more more." : '.') : '',
            $section
        );
    }
}
