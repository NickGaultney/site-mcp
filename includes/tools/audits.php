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
});
