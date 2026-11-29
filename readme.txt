=== Site MCP ===
Contributors: gauws
Tags: mcp, claude, ai, oauth, block theme
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let the people you choose connect their own Claude to this site. Claude can manage content, design, the store and the theme, and build custom features, using each person's WordPress permissions and never shell access.

== Description ==

Site MCP turns WordPress into a remote MCP server. Anyone you give access to can add the site to the Claude app as a custom connector, or to Claude Code. They sign in with their own WordPress account (OAuth). There are no passwords to share and no server access to hand out.

Claude gets tools for:

* Posts, pages, any custom post type, taxonomies, comments and revisions
* The media library
* Block templates, template parts, patterns and global styles
* Fluent Cart products, prices, stock and variants, and Fluent Cart's own order, customer and coupon tools (when Fluent Cart is installed)
* Fluent Forms forms and entries (when Fluent Forms is installed)
* Abilities that other plugins register with the WordPress Abilities API
* Theme code (administrators only), with version history:
  * Every change is syntax-checked, then the site's key pages are loaded. A change that breaks a page is rolled back automatically.
  * Kept changes are saved as versions, with who made them and why.
  * Changes can be undone from Claude or from Settings → Site MCP.
* Rebuilding the site in a new theme (administrators only), for example to replace Elementor with a fast hand-written theme:
  * New themes are built beside the live one, with their own version history. Visitors see nothing until the switch.
  * Private preview links show the real site with the new theme, never cached or indexed, and can run without the plugins the switch will turn off, so they show and measure the site as it will be.
  * Elementor pages, templates and global styles can be read in detail, even after Elementor is switched off.
  * Switching theme turns plugins on and off in the same step, checks the site, undoes itself if a page breaks, and clears page caches. One click on Settings → Site MCP switches back.
  * A rebuild_site prompt walks Claude through the whole process.
* Plugins (administrators only): list, install from WordPress.org, and turn on and off, with the site checked after each change.
* Site Features (administrators only): custom functionality such as post types, a CRM, email automations or integrations. Site MCP creates a separate plugin, Site Features, the first time Claude builds one, so features keep working if the theme changes. Each feature is a folder in that plugin, with the same checks, version history and undo as the theme.

* Built-in media folders: a folder tree beside Media → Library and in every media picker, drag and drop, uploads into a folder, Folder and File size columns, and zip download of a folder. It uses FileBird's folders, so a site's existing folders carry over.
* Built-in analytics on Dashboard → Analytics: cookie-free visitors, page views, sources, campaigns, devices, time zones, and form and order conversions with the sources they came from. No IP addresses are kept, and signed-in staff and bots aren't counted. Claude can read it with the analytics_report tool.
* Both replace a plugin (FileBird, Site Kit by Google), which Site MCP switches off once, only when nothing on the site depends on what that plugin alone does, and never deletes. Each can be turned off under Built-in features on Settings → Site MCP.
* AI crawler rules in robots.txt: AI search and assistant bots (ChatGPT search, Claude, Perplexity and others) can always crawl the site, so they can cite it and send visitors. Bots that collect pages to train AI models (GPTBot, ClaudeBot, Google-Extended, Common Crawl and others) are allowed too, unless the owner blocks them under AI crawlers on Settings → Site MCP.
* Site Check, a top-level page in wp-admin: scored audits of the site's security and SEO, with each finding explained in plain language, most serious first. Findings that are safe to fix in one click have a Fix button; the others give text to hand to Claude. Claude reads the same findings with audit_get and re-checks with audit_run (the audits tool group). The audits also run every night after the update run (or 2 hours after its start time on a night with no run), one section per request, and the hub gets their summary: each section's score and its critical findings by name, never the pages or details behind them.
* Known vulnerabilities: Site Check's Security tab lists each installed version of WordPress, a plugin or a theme that has a known vulnerability as a critical finding, with the vulnerability, a link to its record and the version that fixes it. The site sends only its slugs and versions to the hub, which looks them up in its daily copy of the Wordfence Intelligence feed. If the hub can't answer, the check says it couldn't check rather than that the site is safe.
* The AI & LLMs tab on Site Check: whether AI assistants get complete business details (address, phone, opening hours, profile links) and product details (price, stock, picture), whether pages show their text without JavaScript, the state of /llms.txt and the AI crawler rules, suggested questions for an FAQ, and how many visitors arrived from ChatGPT, Perplexity, Claude and other assistants in the last 30 days. Business details are set in a form on the tab, or by Claude with the business_details_update tool.
* One-click security fixes, on the Security tab of Site Check or with the security_fix tool: turn off the theme and plugin code editors in wp-admin, hide usernames from visitors (?author= links, the REST API's user list and the users sitemap), turn off XML-RPC, and add security headers. Each is a Site MCP setting rather than a wp-config.php edit, and is listed under Fixes applied with an Undo button. Site MCP's own theme and feature tools keep working with the code editors off.
* The SEO audit reads the home page and a sample of the main pages, products and posts as search engines get them, whichever SEO plugin prints the tags: whether search engines are kept out, the sitemap and robots.txt, titles and meta descriptions (missing, shared, doubled or the wrong length), main headings, image alt text, thin pages, canonical links, share images, structured data for each kind of page, and whether http/https and www addresses redirect to one main address. A crawl of up to 300 addresses, a few at a time in the background and never during the nightly update run, finds broken internal links (with the page and link text that has them), pages slow to start loading (time to first byte) and pages made heavy by their images. The missing pages visitors hit most in the last 30 days, from the built-in analytics, are listed with the page each should redirect to.
* Search and social tags: with no SEO plugin, Site MCP prints each page's title, meta description, Open Graph tags and JSON-LD (WebSite and Organization or LocalBusiness on the home page, Article on posts, Product with offers on Fluent Cart products). With Yoast SEO or Rank Math active it prints nothing and Claude's seo_meta_update tool writes that plugin's own title, description and share image fields.
* /llms.txt, a short guide to the site for AI assistants, built from the site's name and tagline, main pages, shop categories and store address. The owner can write its introduction and choose its pages under Guide for AI assistants on Settings → Site MCP, and Claude can with the llms_txt_update tool.
* A nightly update run, a dry run unless live mode is switched on: every night at 3am site time (plus a few minutes that differ per site), the site is backed up and its WordPress, plugin, theme and translation updates are made one at a time, each checked against a fingerprint of the key pages and put back on its own if it breaks one. An item that fails is held and retried on the next three nights. Site MCP itself and the site's own themes are left out, and only the maintainer can turn the run off (`SITE_MCP_AUTO_UPDATES`). The Updates tab on Site Check and the updates_* tools show and control it; the FAQ says how it works.
* Sharing improvements (off until the owner turns it on in Settings → Site MCP): when Claude builds something other sites could reuse, such as styles for a plugin's pages or a tuned caching setup, it sends it to Site MCP's maintainer for review. The site's name and domain are replaced and secret-looking settings removed before sending. Adopted improvements come back to every site as standard guides, which Claude reads when they fit the site's plugins.

Each tool checks the signed-in person's own capabilities, and every change is recorded in an activity log.

== Installation ==

1. Upload the plugin zip under Plugins → Add New → Upload Plugin, then activate it.
2. Go to Settings → Site MCP and click **Run check** under "How to connect". It confirms that the server lets Claude connect, and explains how to fix anything it doesn't.
3. Give people access under "People with access". Administrators can approve themselves when they first connect.
4. Each person adds the URL shown on that page as a custom connector in Claude (Settings → Connectors), or runs the Claude Code command shown there, then logs in to WordPress and approves.

= Server requirements =

* PHP 8.1 or later and WordPress 6.9 or later. Plugins' abilities need the Abilities API, which is part of WordPress from 6.9.
* Theme editing and Site Features need git installed on the server, PHP's proc_open enabled, and file editing allowed (no DISALLOW_FILE_EDIT). Without them those tools are switched off, and everything else still works.
* The site must be able to load its own pages (loopback requests), so code changes can be tested before they are kept. Each change loads the home page, recent content, the admin dashboard and the REST API.

= wp-config.php options =

* `SITE_MCP_HISTORY_DIR`: where to keep version history for the theme and Site Features. By default it goes beside the WordPress folder, and inside wp-content when that location isn't writable.
* `SITE_MCP_BACKUP_DIR`: where to keep backups. By default beside the WordPress folder, and inside wp-content (with an unguessable name) when that location isn't writable.
* `SITE_MCP_GITHUB_TOKEN`: a read-only GitHub token, needed for updates only while the plugin's repository is private.
* `SITE_MCP_DISABLE_UPDATES`: turns off update checks. Otherwise new releases install themselves.
* `SITE_MCP_SHARE`: `true` or `false` turns sharing improvements on or off and locks the setting on Settings → Site MCP.
* `SITE_MCP_SHARE_URL`: where shared improvements go, instead of https://standards.gauws.com.
* `SITE_MCP_HUB_URL`: the hub the site registers with for status reporting (Settings → Site MCP, Hub connection). By default the same place as `SITE_MCP_SHARE_URL`. Once the hub approves the site, it wakes it every 10 minutes (every minute during an update run) through `site-mcp/v1/tick`, so scheduled work doesn't wait for visitors; without the hub, WP-Cron runs it.
* `SITE_MCP_AUTO_UPDATES`: `false` turns the nightly update run off for the whole site: no run is scheduled or started (a run already going finishes). The nightly audits still run. Nothing in wp-admin or in Claude's tools can turn it back on; clients can only leave out single plugins and themes. `true`, or leaving it out, keeps the run on.
* `SITE_MCP_UPDATES_LIVE`: only matters while the run is on (see `SITE_MCP_AUTO_UPDATES`). `true` makes the nightly update run update WordPress, plugins, themes and translations (checked, and put back one by one when they break the site), `false` keeps it a dry run, whatever the `live` setting says. Without it, runs are dry runs until `wp option patch insert site_mcp_updates live 1`.
* `SITE_MCP_ALERT_EMAIL`: who to email when the site strains its server, overriding the Alert email setting on Settings → Site MCP and locking it so it can't be changed from the dashboard. Several addresses can be separated by commas, and `''` turns the emails off; the checks still show on the settings page.

== Frequently Asked Questions ==

= Does anyone get shell or file access? =

No shell or server login. Claude works only through this plugin's tools, as the person who signed in. Code editing is limited to text files inside the active theme and the Site Features plugin, and only administrators can use it. Note that PHP code written there runs as the site's server user, so give each site its own server user.

= How do I disconnect someone? =

Click Revoke next to their name on Settings → Site MCP. Every app they connected stops working immediately.

= What happens to the data if I delete the plugin? =

Its tables, settings and access grants are removed. The Site Features plugin and its features keep running, backups stay in their folder, and the version history of the theme and Site Features is kept, so reinstalling Site MCP picks it up again.

= How does the nightly update run work? =

Until live mode is on (the `live` setting in the `site_mcp_updates` option, or `SITE_MCP_UPDATES_LIVE`), every run is a dry run: it backs up, lists what it would update and runs the layout check, but changes nothing.

Before the list is gone through, the key pages (home, the newest post, page and product, the 5 most-visited pages, the cart, the checkout and a page with a form) are fingerprinted: their header, nav, main and footer, counts of headings, links, images and forms, text length, stylesheets and scripts, PHP warnings, and shortcodes left showing as text. A live run then updates WordPress itself (major versions too), plugins, themes and translations one at a time: it copies the item's files aside, updates it, checks the pages and the admin, and if the check fails puts the files back, switches on again what the update switched off, and checks again. Each item is done in short pieces, so a host that stops long requests only loses one piece. If an update crashes every page, the run's own requests leave it out so the run can put it back, and if it breaks WordPress itself the hub has the site's recover.php put it back from the copy.

Only files can be put back, so an update that changed the database is reported as rolled back with the database possibly changed; the run's backup has the database as it was. An item that fails is held: retried on each of the next three nights, then left alone until the hold is cleared or a newer version comes out. While live mode is on, WordPress's own auto-updates are off for everything the run updates. The three newest nightly backups are kept on top of the usual five.

Claude can show the last run (updates_status), exclude a plugin or theme (updates_exclude), clear a hold (updates_clear_hold) and move the run to another time (updates_set_time). The Updates tab on Site Check has the same controls and its own checks. None of this emails the site's owner. Each run reports to the hub (Site MCP's maintainer's server) when it starts and finishes, never with customer data, passwords or keys; a report the hub doesn't get is kept and sent later, and if the hub can't be reached, an update that couldn't be undone or that may have changed the database is emailed to the alert address instead.

== Changelog ==

= 1.9.0 =
* Site Check, a new top-level page in wp-admin with Overview, Security, SEO, AI & LLMs and Updates tabs: scored audits with each finding explained in plain language, one-click fixes where they're safe, and text to hand to Claude for the rest. New audits tools: audit_get and audit_run. The audits also run every night.
* Security audit: WordPress, plugin and theme settings, files and server checks, and known vulnerabilities in installed versions, looked up through the hub. One-click fixes, each with an Undo: turn off the code editors, hide usernames, turn off XML-RPC, add security headers. New security_fix tool.
* SEO audit and crawl: indexing, sitemap, robots.txt, titles, descriptions, headings, alt text, canonical links, share images, structured data and redirects, plus broken links, slow pages and heavy images from a background crawl, and the missing pages visitors hit most. Search and social tags are printed when no SEO plugin does it, and seo_meta_update writes Yoast's or Rank Math's fields when one is active.
* AI and LLM discoverability: /llms.txt (llms_txt_update), AI crawler rules in robots.txt with an option to block training bots, business details for AI assistants (business_details_update), and the AI & LLMs tab, which also shows visitors who came from AI assistants.
* Nightly update run at 3am site time: a backup first, then WordPress, plugins, themes and translations updated one at a time, each checked against a fingerprint of the key pages and rolled back on its own if it breaks one. Items that fail are held and retried on the next three nights. It's a dry run until live mode is on (`SITE_MCP_UPDATES_LIVE`). It can be turned off only with `SITE_MCP_AUTO_UPDATES`. The Updates tab and the updates_* tools show and control it.
* Hub connection: the site registers with the maintainer's hub, which wakes it on a timer and receives run and audit summaries (never customer data), so the maintainer is emailed when something goes wrong. Settings → Site MCP shows the connection; `SITE_MCP_HUB_URL` points it elsewhere.

= 1.8.0 =
* Built-in media folders, replacing FileBird: a folder tree beside Media → Library (grid and list), drag files or folders to move them, a folder filter in every media picker, uploads into the chosen folder, a Folder field on each file, Folder and File size columns, and zip download of a folder. It reads and writes FileBird's own folders, so nothing is migrated and FileBird can be switched back on.
* Built-in analytics, replacing Site Kit by Google: Dashboard → Analytics and a dashboard widget show visitors, page views, pages per visit, bounce rate, top and entry pages, sources, referring sites, utm campaigns, devices, browsers, operating systems, visitor time zones, pages not found, and Fluent Forms, WooCommerce and Fluent Cart conversions credited to their sources. Cookie-free, with no IP addresses kept. New analytics_report tool.
* FileBird and Site Kit are switched off once each when the built-in feature takes over, unless the site relies on something only they do (FileBird's gallery block or per-user folders; Site Kit's AdSense, Google Ads, Tag Manager, Sign in with Google or Reader Revenue Manager). The reason shows under Built-in features on Settings → Site MCP, where either feature can be turned off.
* guide: guides can come with files (templates, stylesheets), served one at a time. New standard guides: woocommerce (WooCommerce pages styled by a classic theme) and woocommerce-emails (branded WooCommerce and account emails).

= 1.7.0 =
* Share improvements: an opt-in setting on Settings → Site MCP. When it's on, Claude can send reusable work (styles for a plugin's pages, tuned plugin settings, fixes) to Site MCP's maintainer with the new suggest_standard tool. The site's name and domain are replaced and secret-looking settings removed before sending.
* guide: Site MCP's standard guides, adopted from shared improvements. Claude is told which guides fit the site's active plugins.
* elementor_page_get marks elements hidden on some devices, and those hidden on every device so a rebuild leaves them out. elementor_overview counts the hidden ones per page.
* The rebuild playbook builds the faithful copy around measuring: computed styles and an element-by-element diff of the live site and the preview at five widths, with the new capture, diff and probe scripts in the rebuild kit.
* theme_preview_link explains how to leave a preview (?site_mcp_preview=off).

= 1.6.2 =
* Alert email setting under Server health on Settings → Site MCP. Alerts go there, or to the site's admin email until it's set, instead of a fixed address. SITE_MCP_ALERT_EMAIL still overrides it.

= 1.6.1 =
* rebuild_guide: the site rebuild playbook as a tool, so Claude can fetch it when asked to rebuild a site. Before, it was only a prompt, which Claude can't open itself and some apps don't show.

= 1.6.0 =
* Server health: heavy requests (slow, near the memory limit, over 1,000 queries, or stopped by a limit) are recorded, and an hourly check adds server load, memory, disk, database growth and runaway scheduled events. Problems are emailed to the Alert email set on Settings → Site MCP (the site's admin email until it's set) at most once a day each, with the heaviest URLs and recent Site Features changes. See it under Server health on Settings → Site MCP, or with the site_health tool.
* Updates install automatically, so new releases reach every site without clicking Update.

= 1.5.1 =
* Backups: the database, themes and plugins, saved on the server automatically before every theme switch, or on request (site_backup, or Back up now on Settings → Site MCP). The newest five are kept and can be downloaded.

= 1.5.0 =
* Rebuild a site in a new theme: theme_create, theme tools that work on any installed theme, private preview links (optionally without the plugins the switch will turn off), theme_activate and theme_switch_back.
* Elementor tools: elementor_overview and elementor_page_get read pages, templates, global colours and fonts, and generated CSS.
* Plugin tools: list, install from WordPress.org, turn on and off with automatic undo.
* The rebuild_site prompt: the step-by-step rebuild playbook.
* Theme files can include fonts and images copied from a URL.
* Settings → Site MCP shows themes in progress, preview links and the last switch, with a Switch back button.
* On classic themes, the block template and global style tools are hidden, and Claude is told how the theme is organised.

= 1.4.1 =
* Fix: creating Site Features failed on sites where WordPress had already read the plugin list during the same request.

= 1.4.0 =
* Site Features: Claude builds custom functionality in its own plugin, separate from the theme, with version history, undo and automatic rollback.
* Code changes are now also checked against the admin dashboard and the REST API, signed in as the person making them, and any admin pages or routes Claude names.
* Settings → Site MCP lists the site's features and their history, and can turn Site Features back on.
* Theme editing and Site Features explain when file editing is turned off in wp-config.php.

= 1.3.0 =
* Packaged as a standalone plugin with automatic updates from GitHub releases.
* Connection check on the settings page.
* Fluent Cart's tools can be switched on from the settings page.
* Theme editing explains why it is unavailable on servers without git.
* The health check no longer rolls back a change when a page also fails without it.

= 1.2.0 =
* Theme editing with on-server version history: diff, undo and restore.

= 1.1.0 =
* OAuth sign-in for Claude connectors.
