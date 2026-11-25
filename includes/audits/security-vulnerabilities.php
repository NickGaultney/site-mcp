<?php
defined('ABSPATH') || exit;

/* The security check for known vulnerabilities in WordPress, plugins and themes, from the hub's Wordfence Intelligence data (Site_MCP_Vulnerabilities). */

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('vulnerabilities', [
        'section'  => 'security',
        'severity' => 'critical',
        'title'    => 'Known vulnerabilities in WordPress, plugins and themes',
        // Throws when the hub can't answer, so the check is "couldn't check", never "passed".
        'run'      => function () {
            return Site_MCP_Vulnerabilities::findings();
        },
    ]);
});
