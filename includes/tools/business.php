<?php
defined('ABSPATH') || exit;

add_action('site_mcp_register_tools', function () {
    $text = function ($description) {
        return ['type' => 'string', 'description' => $description];
    };

    Site_MCP_Tools::add('business_details_update', [
        'group'       => 'audits',
        'cap'         => 'manage_options',
        'description' => 'Set the business details AI assistants and search engines read: the home page\'s Organization or LocalBusiness schema, and the contact lines in /llms.txt. Use it to fix the AI & LLMs findings about business details, after asking the owner for anything you can\'t find on the site; never invent an address, phone number or opening hours. Only the details passed change (within address, only the parts passed); an empty string or [] clears one. Returns the details now in use, including those that come from elsewhere (the site name and tagline, the site logo or icon, and the shop\'s store address). Call with no arguments to see them. With Yoast SEO or Rank Math active, that plugin prints the schema, so these details only reach /llms.txt and the note says where to set them in the plugin.',
        'properties'  => [
            'name'          => $text('The business name, if it differs from the site title.'),
            'type'          => $text('A schema.org type: Organization, OnlineStore (sells online only), LocalBusiness, or a kind of it such as Store, HobbyShop or Restaurant. Empty chooses automatically: LocalBusiness when there is an address, else Organization.'),
            'description'   => $text('A one-sentence description, if it differs from the tagline.'),
            'logo'          => ['type' => ['integer', 'string'], 'description' => 'A media library image ID or an image URL, if it differs from the site logo or icon.'],
            'telephone'     => $text('Phone number as customers dial it, best with the country code.'),
            'email'         => $text('Email address for customers.'),
            'address'       => [
                'type'        => 'object',
                'description' => 'Where customers can visit, or where the business is based.',
                'properties'  => [
                    'street'      => $text('Street address, with building number.'),
                    'locality'    => $text('Town or city.'),
                    'region'      => $text('County, state or region.'),
                    'postal_code' => $text('Postcode or ZIP code.'),
                    'country'     => $text('Two-letter country code, such as US or GB.'),
                ],
            ],
            'opening_hours' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'One line per set of days, in schema.org form: "Mo-Fr 09:00-17:00", "Sa 10:00-16:00". Days are Mo Tu We Th Fr Sa Su.'],
            'same_as'       => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Full URLs of the business\'s own profiles and listings: Instagram, Facebook, Google Business Profile, Etsy, Ravelry, Yelp and so on.'],
            'price_range'   => $text('Rough price level, such as "$$" or "£10-£50".'),
        ],
        'run'         => function ($args) {
            $changes = array_intersect_key($args, array_flip(['name', 'type', 'description', 'logo', 'telephone', 'email', 'address', 'opening_hours', 'same_as', 'price_range']));
            $business = $changes ? Site_MCP_Seo::save_business($changes) : Site_MCP_Seo::business();
            $out = ['message' => $changes ? 'Saved the business details.' : 'Nothing changed.', 'business' => $business];
            if (Site_MCP_Seo::mode() !== 'site-mcp') {
                $out['note'] = Site_MCP_Ai_Check::business_where();
            }
            return $out;
        },
    ]);
});
