<?php
/* A critical security check for tests/test-nightly-audits.php, loaded in the site's own requests too (the tick runs the audits). */

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('test_exposed_backup', [
        'section'  => 'security',
        'severity' => 'critical',
        'title'    => 'Backups are private',
        'run'      => function () {
            if (get_option('site_mcp_tests_unreachable')) {
                throw new Site_MCP_Error('The service that checks this could not be reached.');
            }
            return get_option('site_mcp_tests_exposed') ? [
                'id'          => 'test_backup_downloadable',
                'title'       => 'A backup of the site can be downloaded by anyone',
                'explanation' => 'It holds every order, including jane@example.com.',
                'items'       => ['Order from jane@example.com'],
            ] : null;
        },
    ]);
});
