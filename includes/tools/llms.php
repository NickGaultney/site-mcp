<?php
defined('ABSPATH') || exit;

add_action('site_mcp_register_tools', function () {
    Site_MCP_Tools::add('llms_txt_update', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Change /llms.txt, the short markdown guide to this site that AI assistants such as ChatGPT, Claude and Perplexity read. It is built automatically from the site name, tagline, main pages, shop categories and the store address. Write the intro (a one or two sentence summary of the business first, then a few lines of detail an assistant should know: what is sold, where, delivery, who it is for). Choose the pages listed only when the owner wants to; by default the top-level pages are listed, leaving out checkout and account pages. Returns the new file. Call with no arguments to see the current file.',
        'properties'  => [
            'intro' => ['type' => 'string', 'description' => 'Plain text or markdown without headings, under ' . Site_MCP_Llms::MAX_INTRO . ' characters. The first paragraph is the summary; separate paragraphs with a blank line. An empty string goes back to the site tagline.'],
            'pages' => [
                'description' => 'The pages to list, as page IDs in the order to list them (contact pages go under Contact and policies under Optional, the rest under Pages), or "auto" to go back to choosing them automatically. The shop page and product categories are always listed.',
                'anyOf'       => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string', 'enum' => ['auto']]],
            ],
        ],
        'run'         => function ($args) {
            $changes = array_intersect_key($args, ['intro' => 1, 'pages' => 1]);
            Site_MCP_Llms::save($changes);
            return [
                'message'  => $changes ? 'Updated /llms.txt.' : 'Nothing changed.',
                'url'      => Site_MCP_Llms::url(),
                'pages'    => array_map(function ($page) {
                    return $page->ID;
                }, Site_MCP_Llms::pages()),
                'automatic_pages' => !is_array(Site_MCP_Llms::settings()['pages']),
                'llms_txt' => Site_MCP_Llms::text(),
            ];
        },
    ]);
});
