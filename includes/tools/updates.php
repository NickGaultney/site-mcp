<?php
defined('ABSPATH') || exit;

/** The nightly update run: what it did last, and when it runs next. */
add_action('site_mcp_register_tools', function () {
    Site_MCP_Tools::add('updates_status', [
        'group'       => 'audits',
        'readonly'    => true,
        'cap'         => 'manage_options',
        'description' => 'The nightly update run: when it runs next, what the last run did, step by step (backup, the list of updates, the layout check\'s fingerprint of each key page, each item) with times, and which items are held. While dry_run is true the run backs up the site and lists what it would update, but changes nothing; each item\'s check lists what the layout check would flag (page, signal, before, after), which with nothing changed is a false alarm. With dry_run false, plugins are updated one at a time; an item\'s status is updated, rolled_back (the layout check failed and it was put back), rolled_back_db (put back, but its update may have changed the database), rollback_failed (put back, but the site still fails the check: it may be broken), failed, or not_tried (the run stopped after a failed rollback), with check (what the check found after the update) and recheck (after putting it back). held lists items that failed, with how many runs in a row (attempts): they are tried again until they have failed 3 runs, then left alone until the hold is cleared. Items it leaves out (Site MCP itself, the site\'s own custom themes, anything without a download, items held for good) are listed under skipped with the reason.',
        'run'         => function () {
            return Site_MCP_Updates::status();
        },
    ]);
});
