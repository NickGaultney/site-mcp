<?php
defined('ABSPATH') || exit;

/** The nightly update run: what it did last, and when it runs next. */
add_action('site_mcp_register_tools', function () {
    Site_MCP_Tools::add('updates_status', [
        'group'       => 'audits',
        'readonly'    => true,
        'cap'         => 'manage_options',
        'description' => 'The nightly update run: when it runs next, and what the last run did, step by step (backup, the list of updates, the layout check\'s fingerprint of each key page, each item) with times. While dry_run is true the run backs up the site and lists what it would update, but changes nothing; each item\'s check lists what the layout check would flag (page, signal, before, after), which with nothing changed is a false alarm. Items it leaves out (Site MCP itself, the site\'s own custom themes, anything without a download) are listed under skipped with the reason.',
        'run'         => function () {
            return Site_MCP_Updates::status();
        },
    ]);
});
