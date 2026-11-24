<?php
/* Checks, a fix and two tabs for test-audit-engine.php, registered the way a section's file registers them. */

function test_audit_engine_checks()
{
    remove_all_actions('site_mcp_register_audits');
    add_action('site_mcp_register_audits', 'test_audit_engine_register');
}
// Site MCP's own checks are added when it loads, so take them out after that.
did_action('plugins_loaded') ? test_audit_engine_checks() : add_action('plugins_loaded', 'test_audit_engine_checks', 20);

function test_audit_engine_register()
{
    Site_MCP_Audit::check('test_critical', [
        'section'  => 'seo',
        'severity' => 'critical',
        'title'    => 'Something critical',
        'run'      => fn () => get_option('test_fixed') ? null : [
            'title'       => 'The critical thing is broken',
            'explanation' => 'Why it matters.',
            'fix'         => 'test_fix',
        ],
    ]);
    Site_MCP_Audit::check('test_warning', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'A warning-sized thing',
        'run'      => fn () => get_option('test_warn') ? ['title' => 'The warning thing is off', 'explanation' => 'Less urgent.'] : null,
    ]);
    Site_MCP_Audit::check('test_info', [
        'section'  => 'seo',
        'severity' => 'info',
        'title'    => 'Pages could say more',
        'run'      => fn () => [
            ['id' => 'test_info_pages', 'title' => 'Some pages are short', 'explanation' => 'Add words.', 'items' => [(int) get_option('test_page'), 'A plain item', ['label' => 'Linked', 'url' => 'https://example.test/x']]],
        ],
    ]);
    Site_MCP_Audit::check('test_broken', [
        'section' => 'seo',
        'title'   => 'Needs the hub',
        'run'     => function () {
            throw new Site_MCP_Error('The hub could not be reached.');
        },
    ]);
    Site_MCP_Audit::check('test_not_here', [
        'section'  => 'seo',
        'severity' => 'critical',
        'title'    => 'Only on shops',
        'applies'  => '__return_false',
        'run'      => fn () => ['title' => 'Never shown'],
    ]);
    Site_MCP_Audit::check('test_unfixable', [
        'section' => 'llm',
        'title'   => 'Needs writing',
        'run'     => fn () => ['title' => 'Write an FAQ', 'explanation' => 'Assistants quote answers.', 'fix' => 'not_registered'],
    ]);
    Site_MCP_Audit::fix('test_fix', [
        'section' => 'seo',
        'title'   => 'Fix the critical thing',
        'apply'   => function () {
            update_option('test_fixed', 1);
            return 'Fixed the critical thing.';
        },
    ]);
}

// After the sections' own tabs (priority 10), so these replace them.
add_action('site_mcp_site_check_tabs', function () {
    Site_MCP_Site_Check::tab('seo', ['label' => 'SEO', 'order' => 20, 'section' => 'seo']);
    Site_MCP_Site_Check::tab('llm', ['label' => 'AI & LLMs', 'order' => 30, 'section' => 'llm', 'render' => function ($key) {
        echo '<p>Custom tab content for ' . esc_html($key) . '</p>';
        Site_MCP_Site_Check::findings('llm', $key);
    }]);
}, 20);
