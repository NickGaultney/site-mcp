<?php
defined('ABSPATH') || exit;

add_action('site_mcp_register_tools', function () {
    $section = [
        'type'        => 'string',
        'enum'        => array_keys(Site_MCP_Audit::SECTIONS),
        'description' => 'security, seo, llm (AI & LLMs) or updates. Leave out for every section.',
    ];
    $reports = function ($reports, $args) {
        return isset($args['section']) && $args['section'] !== '' ? $reports[0] : ['sections' => $reports];
    };

    Site_MCP_Tools::add('audit_get', [
        'group'       => 'audits',
        'readonly'    => true,
        'cap'         => 'manage_options',
        'description' => 'The Site Check audit as last run (nightly, or on request): for each section a score out of 100, when it was checked, and the findings, most severe first. Each finding has a stable id, a severity (critical, warning or info), a plain-language title and explanation, the affected items (posts link to their page and editor), and a "fix" ID when it can be fixed in one step. Also lists what passed and what couldn\'t be checked. Call it at the start of any SEO, security or update request and fix critical findings first.',
        'properties'  => ['section' => $section],
        'run'         => function ($args) use ($reports) {
            $sections = isset($args['section']) && $args['section'] !== '' ? [$args['section']] : Site_MCP_Audit::sections();
            return $reports(array_map([Site_MCP_Audit::class, 'get'], $sections), $args);
        },
    ]);

    Site_MCP_Tools::add('audit_run', [
        'group'       => 'audits',
        'readonly'    => true,
        'cap'         => 'manage_options',
        'description' => 'Run the Site Check audit now and return the new results, in the same form as audit_get. Use it after fixing something, to confirm the finding has gone. Changes nothing on the site.',
        'properties'  => ['section' => $section],
        'run'         => function ($args) use ($reports) {
            return $reports(Site_MCP_Audit::run(isset($args['section']) && $args['section'] !== '' ? $args['section'] : null), $args);
        },
    ]);

    Site_MCP_Tools::add('security_fix', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Apply a one-click fix named in a Site Check finding\'s "fix" (from audit_get), or undo one with undo: true. The fixes: disable_file_editing (turns off the theme and plugin code editors in wp-admin; Site MCP\'s theme and feature tools keep working), block_user_enumeration (stops logged-out visitors finding usernames through ?author= links, the REST API\'s user list and the users sitemap), disable_xmlrpc (xmlrpc.php refuses every request; Jetpack needs it) and security_headers (adds headers that stop browsers guessing file types, other sites framing pages, and full addresses leaking to other sites). Each is a Site MCP setting, so it can be undone; audit_get lists the ones that are on under fixes_applied. The section is checked again afterwards, and the result says what was done.',
        'properties'  => [
            'fix'  => ['type' => 'string', 'description' => 'The fix ID.'],
            'undo' => ['type' => 'boolean', 'description' => 'True to undo the fix instead.'],
        ],
        'required'    => ['fix'],
        'run'         => function ($args) {
            $undo = !empty($args['undo']);
            $message = $undo ? Site_MCP_Audit::undo_fix($args['fix']) : Site_MCP_Audit::apply_fix($args['fix']);
            return ['message' => $message, 'fix' => $args['fix'], 'undone' => $undo];
        },
    ]);
});
