<?php
defined('ABSPATH') || exit;

/**
 * What the security audit asks WordPress.org: the checksums of this version
 * of WordPress, and what the plugin directory knows about each plugin
 * (listed and when it was last updated, closed, or never there). Answers are
 * kept, so a run makes few requests, and a lookup that fails uses the last
 * answer or says it couldn't check, never that everything is fine.
 */
class Site_MCP_Wordpress_Org
{
    /** {version, locale, checksums: {path: md5}}: one version's checksums never change (autoload off). */
    const CHECKSUMS = 'site_mcp_core_checksums';
    /** {slug: {status: listed|closed|missing, checked, last_updated?, closed_date?, reason?, reason_text?}} (autoload off). */
    const DIRECTORY = 'site_mcp_plugin_directory';
    /** How long a plugin directory answer is kept. */
    const DIRECTORY_TTL = WEEK_IN_SECONDS;
    /** A run stops starting new plugin lookups after this many seconds; the rest wait for the next run. */
    const DIRECTORY_BUDGET = 20;

    /** The locale WordPress was downloaded in (what wp_version_check sends). */
    private static function locale()
    {
        global $wp_local_package;
        return isset($wp_local_package) ? (string) $wp_local_package : 'en_US';
    }

    /**
     * {path relative to ABSPATH: md5} for the running version of WordPress.
     * Throws Site_MCP_Error when WordPress.org can't say.
     */
    public static function checksums()
    {
        $version = get_bloginfo('version');
        $locale = self::locale();
        $kept = get_option(self::CHECKSUMS);
        if (is_array($kept) && ($kept['version'] ?? '') === $version && ($kept['locale'] ?? '') === $locale && !empty($kept['checksums'])) {
            return $kept['checksums'];
        }
        $checksums = self::fetch_checksums($version, $locale);
        if ($checksums === null && $locale !== 'en_US') {
            $checksums = self::fetch_checksums($version, 'en_US'); // WordPress.org has no list for some locales.
        }
        if ($checksums === null) {
            throw new Site_MCP_Error("WordPress.org has no checksums for WordPress $version, so its files can't be compared. Development and beta versions have none.");
        }
        update_option(self::CHECKSUMS, ['version' => $version, 'locale' => $locale, 'checksums' => $checksums], false);
        return $checksums;
    }

    /** null when WordPress.org has no list for that version and locale; throws when it can't be reached. */
    private static function fetch_checksums($version, $locale)
    {
        $response = wp_remote_get('https://api.wordpress.org/core/checksums/1.0/?' . http_build_query(['version' => $version, 'locale' => $locale]), ['timeout' => 15]);
        $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            $why = is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response);
            throw new Site_MCP_Error("Couldn't get WordPress's checksums from WordPress.org ($why), so its files weren't compared this time.");
        }
        $sums = $body['checksums'] ?? false;
        if (is_array($sums) && isset($sums[$version]) && is_array($sums[$version])) {
            $sums = $sums[$version]; // Asked without a locale, the list is by version.
        }
        return is_array($sums) && $sums ? $sums : null;
    }

    /**
     * What the plugin directory says about each of these slugs:
     * {slug: {status: listed|closed|missing, last_updated?, closed_date?, reason?, reason_text?}}.
     * Answers younger than DIRECTORY_TTL are reused. A slug WordPress.org
     * couldn't be asked about keeps its last answer, or is left out.
     * Throws when none of the slugs could be looked up at all.
     */
    public static function plugins(array $slugs)
    {
        $kept = get_option(self::DIRECTORY, []);
        $kept = is_array($kept) ? $kept : [];
        $started = microtime(true);
        $failed = [];
        $changed = false;
        foreach ($slugs as $slug) {
            if (isset($kept[$slug]) && $kept[$slug]['checked'] > time() - self::DIRECTORY_TTL) {
                continue;
            }
            if (microtime(true) - $started > self::DIRECTORY_BUDGET) {
                break;
            }
            Site_MCP_Health::$exempt = true; // Requests to WordPress.org.
            $answer = self::fetch_plugin($slug);
            if (is_string($answer)) {
                $failed[$slug] = $answer;
                continue;
            }
            $kept[$slug] = $answer + ['checked' => time()];
            $changed = true;
        }
        if ($changed) {
            update_option(self::DIRECTORY, $kept, false);
        }
        $known = array_intersect_key($kept, array_flip($slugs));
        if (!$known && $failed) {
            throw new Site_MCP_Error("Couldn't ask WordPress.org's plugin directory about the plugins (" . reset($failed) . '), so this was not checked.');
        }
        return $known;
    }

    /** One plugin's directory answer, or a string saying why there's none. */
    private static function fetch_plugin($slug)
    {
        $fields = array_fill_keys(['sections', 'versions', 'reviews', 'screenshots', 'contributors', 'banners', 'icons', 'ratings', 'tags', 'donate_link', 'compatibility', 'downloaded', 'description', 'short_description'], 0);
        $url = 'https://api.wordpress.org/plugins/info/1.2/?' . http_build_query(['action' => 'plugin_information', 'request' => ['slug' => $slug, 'fields' => $fields + ['last_updated' => 1]]]);
        // Called directly rather than through plugins_api(), which turns a closed plugin's answer into a bare error.
        $response = wp_remote_get($url, ['timeout' => 10]);
        if (is_wp_error($response)) {
            return $response->get_error_message();
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !in_array($code, [200, 404], true)) {
            return "HTTP $code";
        }
        if (!empty($body['closed']) || ($body['error'] ?? '') === 'closed') {
            return [
                'status'      => 'closed',
                'closed_date' => (string) ($body['closed_date'] ?? ''),
                'reason'      => (string) ($body['reason'] ?? ''),
                'reason_text' => (string) ($body['reason_text'] ?? ''),
            ];
        }
        if (isset($body['error'])) {
            return ['status' => 'missing']; // "Plugin not found.": never in the directory, e.g. premium or custom.
        }
        $updated = strtotime((string) ($body['last_updated'] ?? ''));
        return ['status' => 'listed', 'last_updated' => $updated ?: null];
    }
}
