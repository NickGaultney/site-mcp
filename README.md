# Site MCP

A WordPress plugin that lets the people you choose connect their own Claude to a site. It works with the Claude app as a custom connector, and with Claude Code. Each person signs in with their own WordPress account over OAuth. Claude can then manage:

- content and media;
- templates and styles;
- Fluent Cart and Fluent Forms;
- theme code, with version history;
- custom features (post types, a CRM, automations), built in a separate Site Features plugin with the same version history;
- a full rebuild in a new theme (for example away from Elementor), previewed privately and switched over with one-click switch back. See [rebuild/](rebuild/) for the measurement and Lighthouse kit used alongside it.

Sites can also share what they improve. With sharing turned on, Claude sends reusable work (plugin page styles, tuned plugin settings, fixes) to an inbox for review, through the `suggest_standard` tool. What's adopted comes back to every site as a guide in `includes/guides/`, served by the `guide` tool. The inbox is a separate service ([site-mcp-inbox](https://standards.gauws.com)), and the `review-suggestions` skill in `.claude/skills/` walks through reviewing it.

Every action runs under that person's WordPress permissions, and nobody gets server or shell access.

The WordPress-facing documentation is in [readme.txt](readme.txt).

## Installing on a site

1. Download `site-mcp.zip` from the [latest release](../../releases/latest).
2. Install it with Plugins → Add New → Upload Plugin, then activate it.
3. Open Settings → Site MCP, run the connection check, and give people access.

Installed sites check this repository's releases and update like any other plugin. While the repository is private, each site needs `define('SITE_MCP_GITHUB_TOKEN', '...');` in wp-config.php: a fine-grained token with read-only Contents access to this repository.

## Releasing an update

1. Bump the version in three places:
   - `Version:` in `site-mcp.php`;
   - `SITE_MCP_VERSION` in `site-mcp.php`;
   - `Stable tag:` in `readme.txt`.
2. Add a changelog entry to `readme.txt`.
3. Commit, then run `./release.sh`. It checks the three versions match and the PHP syntax, builds `site-mcp.zip`, tags the commit and publishes a GitHub release with the changelog entry as its notes.

Sites see the update within about 12 hours, or straight away with "Check for updates" on the Plugins page.

## Running the tests

```
tests/run.sh                          # every tests/test-*.php
tests/run.sh tests/test-harness.php   # just one file
tests/run.sh --remove                 # delete this copy's test site and database
SITE_MCP_HUB_SRC=/path/to/site-mcp-inbox tests/run.sh   # against another hub checkout
```

It builds a throwaway WordPress site, installs Site MCP from the working copy (as `release.sh` would zip it, uncommitted changes included), runs the tests and exits non-zero if any fail. It needs WP-CLI, MariaDB, PHP with the zip extension, and Go for the hub. The first run asks for sudo once, to create a `site_mcp_tests` database user that can only touch `smt_*` databases.

- **Where it lives:** everything is under `~/.cache/site-mcp-tests/`: a shared WordPress download, and a folder, database and localhost port for each working copy, so several worktrees can run tests at once. The site is rebuilt on every run, and each test file starts from the same freshly installed copy of it.
- **What tests do:** tests drive the plugin only from outside, as an administrator: `tool('site_overview')` calls a tool and returns its result, and `http('GET', 'wp-json/...')` makes a real request to the site; `admin_http()` and `admin_post()` (a wp-admin form, with its nonce) do the same signed in, and `load_everywhere()` loads a PHP file both in the test and in the site's own requests, for example to register test checks. `mcp_tool()` calls a tool over the MCP endpoint instead, for when it must run with a plugin the test switched on, and `install_wordpress_org_plugin()` installs a real plugin such as Yoast SEO (cached for a day). Email is captured rather than sent, and `sent_mail()` lists it. Fixture plugins published with `publish_plugin()` (and themes with `publish_theme()`, and WordPress versions with `publish_core()`) are offered as updates by a fake update source. The helpers are in `tests/lib/harness.php` and `tests/lib/fixtures.php`, and `tests/test-harness.php` shows each one in use.
- **Pages and schedules:** `submit_form($page, $form_id, $fields)` submits a form as a wp-admin page shows it (its own fields and nonce), like clicking its button, `page_text($html, $id)` reads part of a page, and `run_cron('hook')` runs a scheduled event (WP-Cron is off on the test site). `tests/test-hub.php` uses them.
- **The hub:** the site talks to a real hub (site-mcp-inbox), built from `SITE_MCP_HUB_SRC` (default `~/site-mcp-inbox`, its working copy as it is, so check out a branch that matches this one) and started on its own port with an empty store for each test file. `SITE_MCP_HUB_URL` and `SITE_MCP_SHARE_URL` point at it, and `hub_admin('GET', '/v1/admin/fleet')` asks it what the `site-mcp-inbox` CLI would.
- **What it can reach:** the test site can't reach any outside host except WordPress.org's plugin directory and the test hub, and its WordPress.org update checks go to the fake source.

## Layout

- `site-mcp.php`: bootstrap and the update checker.
- `recover.php`: runs without WordPress, for the hub to call when an update broke WordPress itself: it only puts back the item the update run is on, from its copy.
- `includes/`:
  - `class-server.php`: the MCP endpoint, at `/wp-json/site-mcp/v1/mcp`.
  - `class-oauth.php`: OAuth 2.1, covering discovery, dynamic client registration, PKCE and the consent screen.
  - `class-tools.php`: the tool registry.
  - `class-admin.php`: the settings page.
  - `class-preview.php`: private preview links for inactive themes.
  - `class-update-kinds.php`, `class-update-files.php`, `class-update-check.php`, `class-update-holds.php`: the update run's helpers: one table of what's particular to each kind of item (what has an update, its upgrader, the files to copy aside, what to switch back on, how the crash safety leaves it out), the item's files copied aside and put back, the layout check, admin check and database snapshot after an update, and the holds of items that failed.
  - `class-update-guard.php`: the update run's crash safety while an item's files may not be the old ones: a note of the item, a must-use loader that leaves an update that crashes every request out of the run's own requests, and a pointer for `recover.php`.
  - `rebuild.md`: the rebuild playbook, served by the `rebuild_guide` tool and the `rebuild_site` prompt.
  - `class-code.php`: code folders with version history: the theme, and the Site Features plugin it creates.
  - `class-log.php`: the activity log.
  - `class-media-folders.php`: built-in Media Library folders (FileBird's tables), with `assets/media-folders.*`.
  - `class-analytics.php`: built-in cookie-free analytics, the Analytics dashboard and the `analytics_report` tool, with `assets/analytics.*`.
  - `class-robots.php`: AI crawler rules added to robots.txt, and the switch that blocks AI training bots.
  - `class-llms.php`: `/llms.txt`, the guide for AI assistants, built from the site and the owner's intro and page choice (the `llms_txt_update` tool is in `tools/llms.php`).
  - `class-takeover.php`: switches FileBird and Site Kit off once, when the built-in features can safely replace them.
  - `class-audit.php`: the audit engine behind Site Check: sections of registered checks, scores, stored findings and one-click fixes.
  - `class-site-check.php`: the Site Check page in wp-admin (Overview plus a tab per section), with `assets/site-check.*`.
  - `class-ai-check.php`: what the AI & LLMs checks read in the pages (business and product schema, text without JavaScript, FAQ content), and that tab's cards and Business details form (the `business_details_update` tool is in `tools/business.php`).
  - `class-seo.php`: search and social output: the title, description, Open Graph tags and JSON-LD Site MCP prints when no SEO plugin is active, Yoast's or Rank Math's own fields when one is, and what a page gives visitors (`Site_MCP_Seo::page()`, with `visit()` to load it as a logged-out visitor past page caches), which the audits read. The `seo_meta_update` tool is in `tools/seo.php`.
  - `class-vulnerabilities.php`: the installed versions of WordPress, plugins and themes looked up in the hub's copy of the Wordfence Intelligence feed, for the security audit's `vulnerabilities` check, and the feed's credit.
  - `class-wordpress-org.php`: what the security checks ask WordPress.org: core's checksums and the plugin directory's entry for each plugin, kept so a run makes few requests.
  - `class-health.php`: server health: heavy requests, the hourly check and its alert emails (`Site_MCP_Health::email()`, which the hub connection also uses for a run's immediate problems when the hub can't be reached).
  - `class-backup.php`: backups of the database, themes and plugins, with a RESTORE.txt each.
  - `class-hardening.php`: the settings behind the one-click security fixes, enforced with hooks on every request (`audits/security-fixes.php` has their checks and fixes).
  - `audits/*.php`: each section's checks, fixes and tab, registered on `site_mcp_register_audits` and `site_mcp_site_check_tabs`; the audit tools (`audit_get`, `audit_run`, `security_fix`) are in `tools/audits.php`. `audits/seo-crawl.php` also has the crawl behind the broken-link and page-speed checks, a few addresses at each WP-Cron run or hub wake-up.
  - `class-updates.php`: the nightly update run, a resumable queue (backup, the list of updates, the layout check's baseline, each item, the report), reported by `updates_status`. It's a dry run that changes nothing unless live mode is on (`SITE_MCP_UPDATES_LIVE` or the `live` setting); a live run updates WordPress, plugins, themes and translations one at a time, puts back any that break the layout check, and holds them, and switches off WordPress's own auto-updates for what it updates. `SITE_MCP_AUTO_UPDATES = false` in wp-config.php turns the run off entirely (the maintainer's switch: no setting or tool overrides it, and the nightly audits keep running). The owner's controls (exclusions, the run time, clearing a hold) are `updates_exclude`, `updates_set_time` and `updates_clear_hold` in `tools/updates.php`, and the same controls are on Site Check's Updates tab (`class-updates-tab.php`, its checks in `audits/updates.php`).
  - `class-fingerprint.php`: the layout check: a structural fingerprint of each key page, and the comparison that names the page and the part of it that changed.
  - `class-share.php`: sharing improvements with the inbox (registration, scrubbing names, domains and secrets, sending).
  - `class-hub.php`: registering with the hub for status reporting (its own token, separate from sharing), the hub connection card's status, and `Site_MCP_Hub::request()` for calls to the hub.
  - `guides/`: standard guides adopted from shared improvements, served by the `guide` tool (format in its README).
  - `tools/*.php`: the tools, one file per group.
- `rebuild/`: the rebuild kit (not in the zip).
- `tests/`: the test harness and tests, with files they load in `tests/fixtures/` (not in the zip).
- `.claude/skills/review-suggestions/`: how to review the inbox and adopt standards (not in the zip).
- `vendor/plugin-update-checker`: [YahnisElsts/plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker) v5.7, MIT licensed.
