<?php
defined('ABSPATH') || exit;

/** The nightly update run: what it did last, when it runs next, and what the owner can change about it. */
add_action('site_mcp_register_tools', function () {
    Site_MCP_Tools::add('updates_status', [
        'group'       => 'audits',
        'readonly'    => true,
        'cap'         => 'manage_options',
        'description' => 'The nightly update run: when it runs next, what the last run did, step by step (backup, the list of updates, the layout check\'s fingerprint of each key page, each item) with times, and which items are held. While dry_run is true the run backs up the site and lists what it would update, but changes nothing; each item\'s check lists what the layout check would flag (page, signal, before, after), which with nothing changed is a false alarm. With dry_run false, plugins are updated one at a time; an item\'s status is updated, rolled_back (the layout check failed and it was put back), rolled_back_db (put back, but its update may have changed the database), rollback_failed (put back, but the site still fails the check: it may be broken), failed, or not_tried (the run stopped after a failed rollback), with check (what the check found after the update) and recheck (after putting it back). held lists items that failed, with how many runs in a row (attempts): they are tried again until they have failed 3 runs, then left alone until the hold is cleared. Items it leaves out (Site MCP itself, the site\'s own custom themes, items the owner excluded, anything without a download, items held for good) are listed under skipped with the reason; excluded lists the owner\'s exclusions (updates_exclude). enabled is false when Site MCP\'s maintainer has turned the run off for this site in wp-config.php (locked: only they can change it); the nightly audits run either way.',
        'run'         => function () {
            return Site_MCP_Updates::status();
        },
    ]);

    Site_MCP_Tools::add('updates_exclude', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Keep a plugin or theme out of the nightly update run, for example one the owner knows conflicts with something after updating, or let it back in (exclude: false). The run lists excluded items under skipped with the reason. An item left out also misses its security fixes, so exclude only what the owner asks for, and say why in note. updates_status lists the exclusions, and the security audit shows each one as a warning until it is removed.',
        'properties'  => [
            'item'    => ['type' => 'string', 'description' => 'The plugin\'s file as plugins_list shows it ("akismet/akismet.php") or its folder ("akismet"), or the theme\'s folder ("twentytwentyfive").'],
            'exclude' => ['type' => 'boolean', 'default' => true, 'description' => 'false lets it back into the run.'],
            'kind'    => ['type' => 'string', 'enum' => ['plugin', 'theme'], 'description' => 'Only needed when a plugin and a theme have the same folder name.'],
            'note'    => ['type' => 'string', 'description' => 'Why it\'s excluded, in the owner\'s words, e.g. "Version 3 breaks the booking form".'],
        ],
        'required'    => ['item'],
        'run'         => function ($args) {
            $message = Site_MCP_Updates::exclude($args['item'], $args['exclude'] ?? true, $args['kind'] ?? null, $args['note'] ?? '');
            return ['message' => $message, 'excluded' => Site_MCP_Updates::status()['excluded']];
        },
    ]);

    Site_MCP_Tools::add('updates_clear_hold', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Clear the hold on an item that failed in the nightly update run (updates_status lists them under held, with why), so the next run tries it again, with 3 fresh retries on the nights after. Clear a hold once the cause is fixed or the owner wants it retried; an item held for good is also tried again on its own when a newer version than the one that failed comes out.',
        'properties'  => [
            'item' => ['type' => 'string', 'description' => 'The item as updates_status shows it under held: a plugin\'s file ("akismet/akismet.php"), or a theme\'s folder.'],
        ],
        'required'    => ['item'],
        'run'         => function ($args) {
            $message = Site_MCP_Update_Holds::clear_hold($args['item']);
            return ['message' => $message, 'held' => Site_MCP_Updates::status()['held']];
        },
    ]);

    Site_MCP_Tools::add('updates_set_time', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Change the time of day the nightly update run starts, in the site\'s timezone, for example to keep it away from the owner\'s busy hours. A few minutes that differ per site (offset_minutes in updates_status) are added, so sites don\'t all start at once. The nightly audits follow two hours later.',
        'properties'  => [
            'time' => ['type' => 'string', 'description' => '24-hour HH:MM in the site\'s timezone, e.g. "01:30". The default is 03:00.'],
        ],
        'required'    => ['time'],
        'run'         => function ($args) {
            $message = Site_MCP_Updates::set_time($args['time']);
            return ['message' => $message, 'schedule' => Site_MCP_Updates::status()['schedule']];
        },
    ]);
});
