<?php
defined('ABSPATH') || exit;

/* The Updates tab on Site Check (Site_MCP_Updates_Tab), and the checks behind its score: how the nightly update run is going. */

add_action('site_mcp_site_check_tabs', function () {
    Site_MCP_Site_Check::tab('updates', ['label' => 'Updates', 'order' => 50, 'section' => 'updates', 'render' => [Site_MCP_Updates_Tab::class, 'render']]);
});

Site_MCP_Updates_Tab::boot();

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('updates_off', [
        'section'  => 'updates',
        'severity' => 'warning',
        'title'    => 'Nightly updates switched on',
        'run'      => function () {
            if (Site_MCP_Updates::enabled()) {
                return null;
            }
            return [
                'title'       => 'Nightly updates are turned off for this site',
                'explanation' => "Your maintainer has turned off the nightly update run in wp-config.php (SITE_MCP_AUTO_UPDATES), so WordPress, plugins and themes only get new versions, including security fixes, when someone updates them by hand. Only your maintainer can turn it back on; ask them if you don't know why it's off.",
            ];
        },
    ]);

    Site_MCP_Audit::check('updates_held', [
        'section'  => 'updates',
        'severity' => 'warning',
        'title'    => 'Held updates',
        'run'      => function () {
            $holds = array_values(Site_MCP_Update_Holds::holds());
            if (!$holds) {
                return null;
            }
            $stuck = count(array_filter($holds, [Site_MCP_Update_Holds::class, 'held_for_good']));
            return [
                'title'       => count($holds) === 1 ? "{$holds[0]['name']}'s update is held" : count($holds) . ' updates are held',
                'explanation' => 'An update that broke a key page, or failed to install, was put back to the version before and held. A held update is retried in each of the next ' . Site_MCP_Update_Holds::RETRIES . ' runs, then left alone until the hold is cleared or a newer version comes out.'
                    . ($stuck ? ' ' . ($stuck === 1 ? 'One has' : "$stuck have") . ' failed every try, so it stays on the old version, without the new version\'s fixes, until someone looks at why.' : '')
                    . ' Each one below says what went wrong. Clear a hold on this tab once the cause is fixed.',
                'items'       => array_map(function ($hold) {
                    return ['label' => sprintf('%s %s (retried %d of %d times): %s', $hold['name'], $hold['version'], min($hold['attempts'] - 1, Site_MCP_Update_Holds::RETRIES), Site_MCP_Update_Holds::RETRIES, $hold['message'])];
                }, $holds),
            ];
        },
    ]);

    Site_MCP_Audit::check('update_rollback_failed', [
        'section'  => 'updates',
        'severity' => 'critical',
        'title'    => 'Broken updates undone',
        'applies'  => function () {
            return Site_MCP_Updates::run() !== null;
        },
        'run'      => function () {
            $failed = array_values(array_filter(Site_MCP_Updates::run()['items'], function ($item) {
                return $item['status'] === 'rollback_failed';
            }));
            if (!$failed) {
                return null;
            }
            return [
                'title'       => count($failed) === 1 ? "{$failed[0]['name']}'s update couldn't be undone" : count($failed) . " updates couldn't be undone",
                'explanation' => "In the last update run, an update broke a key page and was put back to the version before, but the page still fails the check, so part of the site may still be broken. The run left the remaining updates alone. Look at the pages named below, and tell your maintainer: the backup made at the start of the run has the whole site as it was (its RESTORE.txt says how to put it back).",
                'items'       => array_map(function ($item) {
                    return ['label' => "{$item['name']}: {$item['message']}"];
                }, $failed),
            ];
        },
    ]);

    Site_MCP_Audit::check('update_run_failed', [
        'section'  => 'updates',
        'severity' => 'warning',
        'title'    => 'Last update run finished',
        'applies'  => function () {
            return Site_MCP_Updates::run() !== null;
        },
        'run'      => function () {
            $run = Site_MCP_Updates::run();
            if ($run['status'] !== 'failed') {
                return null;
            }
            return [
                'title'       => "The last update run didn't finish",
                'explanation' => 'The nightly update run stopped before it updated anything' . (!empty($run['failed']) ? ': ' . $run['failed'] : '.') . ' Nothing was changed, and the run tries again tomorrow night. If it keeps happening, tell your maintainer.',
            ];
        },
    ]);

    Site_MCP_Audit::check('update_run_overdue', [
        'section'  => 'updates',
        'severity' => 'warning',
        'title'    => 'Nightly update run on time',
        'applies'  => function () {
            return Site_MCP_Updates::enabled() && Site_MCP_Updates::run() !== null;
        },
        'run'      => function () {
            $run = Site_MCP_Updates::run();
            $since = time() - (int) $run['started'];
            if ($run['status'] === 'running' && $since > Site_MCP_Updates::LATE) {
                return [
                    'title'       => "The update run started on " . wp_date('Y-m-d', (int) $run['started']) . " hasn't finished",
                    'explanation' => 'The nightly update run started ' . wp_date('Y-m-d H:i', (int) $run['started']) . ' and is still going, which usually means it stopped part-way and nothing is waking the site to carry it on. It picks up where it stopped when the site is next woken. If this stays, tell your maintainer.',
                ];
            }
            if ($since <= 2 * DAY_IN_SECONDS) {
                return null;
            }
            return [
                'title'       => 'The update run last ran on ' . wp_date('Y-m-d', (int) $run['started']),
                'explanation' => "The update run should run every night, but the last one started more than two days ago. WordPress only runs scheduled work when the site gets visits, or when Site MCP's hub wakes it, so a quiet site that has lost touch with the hub can miss nights. Tell your maintainer.",
            ];
        },
    ]);
});
