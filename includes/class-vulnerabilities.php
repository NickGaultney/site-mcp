<?php
defined('ABSPATH') || exit;

/**
 * Known vulnerabilities in the site's WordPress, plugins and themes. The site
 * never downloads the vulnerability list (Wordfence Intelligence, over 100 MB):
 * it sends the hub the slugs and versions it has installed, and the hub answers
 * with the ones that have known vulnerabilities, each with its fixed version
 * and its Wordfence record. The check is in includes/audits/security-vulnerabilities.php.
 *
 * When the hub can't answer (not connected or approved yet, unreachable, or
 * without data), lookups throw, so the check says it couldn't check rather
 * than that the site is safe.
 */
class Site_MCP_Vulnerabilities
{
    /** Where the last answer's data came from, for the Security tab's credit: {source, updated, copyrights}. */
    const OPTION = 'site_mcp_vulnerabilities';

    /** The record's licences ask for this name and a link to each record. */
    const SOURCE_URL = 'https://www.wordfence.com/threat-intel/';

    /**
     * What's installed, as the hub's lookup takes it: [type, slug, version],
     * plus for the findings the item's name, whether it's in use and where to update it.
     */
    public static function installed()
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $items = [[
            'type' => 'core', 'slug' => 'wordpress', 'version' => get_bloginfo('version'),
            'name' => 'WordPress', 'active' => true, 'url' => admin_url('update-core.php'),
        ]];
        foreach (get_plugins() as $file => $plugin) {
            $dir = dirname($file);
            $items[] = [
                'type' => 'plugin', 'slug' => $dir === '.' ? basename($file, '.php') : $dir, 'version' => (string) $plugin['Version'],
                'name' => $plugin['Name'] ?: $file, 'active' => is_plugin_active($file), 'url' => admin_url('plugins.php'),
            ];
        }
        $stylesheet = get_stylesheet();
        $template = get_template();
        foreach (wp_get_themes() as $slug => $theme) {
            $items[] = [
                'type' => 'theme', 'slug' => (string) $slug, 'version' => (string) $theme->get('Version'),
                'name' => $theme->get('Name') ?: $slug, 'active' => in_array($slug, [$stylesheet, $template], true), 'url' => admin_url('themes.php'),
            ];
        }
        return array_values(array_filter($items, function ($item) {
            return $item['version'] !== '';
        }));
    }

    /**
     * Asks the hub about everything installed. Returns the installed items that
     * have known vulnerabilities, each with 'vulnerabilities' as the hub gave them.
     * Throws Site_MCP_Error when the hub can't say.
     */
    public static function lookup()
    {
        if (Site_MCP_Hub::token() === '') {
            throw new Site_MCP_Error("This site isn't connected to the hub yet, so it can't be checked against the list of known vulnerabilities. Settings → Site MCP shows the hub connection.");
        }
        Site_MCP_Health::$exempt = true; // A request to the hub; it can take a few seconds.
        $installed = self::installed();
        $body = ['items' => array_map(function ($item) {
            return array_intersect_key($item, array_flip(['type', 'slug', 'version']));
        }, $installed)];
        try {
            [$code, $data] = Site_MCP_Hub::request('POST', '/v1/status/vulnerabilities', $body);
            if ($code === 401) {
                Site_MCP_Hub::sync(); // The hub doesn't know the token: register again, then ask once more.
                [$code, $data] = Site_MCP_Hub::request('POST', '/v1/status/vulnerabilities', $body);
            }
        } catch (Site_MCP_Error $e) {
            throw new Site_MCP_Error("Couldn't ask the hub about known vulnerabilities, so this wasn't checked. " . $e->getMessage());
        }
        if ($code === 403) {
            throw new Site_MCP_Error("This site is waiting for approval on the hub, so it can't be checked against the list of known vulnerabilities yet.");
        }
        if ($code === 503) {
            throw new Site_MCP_Error("The hub can't check for known vulnerabilities at the moment, so this wasn't checked: " . ($data['error'] ?? 'its vulnerability data is unavailable') . '.');
        }
        if ($code !== 200 || !isset($data['matches']) || !is_array($data['matches'])) {
            throw new Site_MCP_Error('The hub answered the vulnerability check with an error: ' . ($data['error'] ?? "HTTP $code"));
        }

        $holders = array_values(array_filter((array) ($data['copyrights'] ?? []), 'is_array'));
        $credit = [];
        $found = [];
        foreach ($data['matches'] as $match) {
            foreach ($installed as $item) {
                if ($item['type'] === ($match['type'] ?? '') && $item['slug'] === ($match['slug'] ?? '') && $item['version'] === ($match['version'] ?? '')) {
                    $item['vulnerabilities'] = array_values(array_filter((array) ($match['vulnerabilities'] ?? []), 'is_array'));
                    foreach ($item['vulnerabilities'] as $v) {
                        foreach ((array) ($v['copyrights'] ?? []) as $i) {
                            if (isset($holders[$i]['notice'])) {
                                $credit[$holders[$i]['notice']] = array_intersect_key($holders[$i], array_flip(['holder', 'notice', 'license', 'license_url']));
                            }
                        }
                    }
                    $found[] = $item;
                    break;
                }
            }
        }
        update_option(self::OPTION, [
            'source'     => (string) ($data['source'] ?? 'Wordfence Intelligence'),
            'updated'    => (string) ($data['updated'] ?? ''),
            'copyrights' => array_values($credit),
        ], false);
        return $found;
    }

    /** The check's findings: one per vulnerable item, critical unless every one of its records is informational. */
    public static function findings()
    {
        $findings = [];
        foreach (self::lookup() as $item) {
            $vulns = $item['vulnerabilities'];
            usort($vulns, function ($a, $b) {
                return ($b['cvss_score'] ?? 0) <=> ($a['cvss_score'] ?? 0);
            });
            $serious = array_filter($vulns, function ($v) {
                return empty($v['informational']);
            });
            $count = count($vulns);
            $label = "{$item['name']} {$item['version']}";
            $findings[] = [
                'id'          => $item['type'] === 'core' ? 'vulnerable_core' : 'vulnerable_' . $item['type'] . '_' . sanitize_key($item['slug']),
                'severity'    => $serious ? 'critical' : 'info',
                'title'       => $count === 1 ? "$label has a known vulnerability" : "$label has $count known vulnerabilities",
                'explanation' => self::explanation($item, $vulns, (bool) $serious),
                'items'       => array_map(function ($v) {
                    return ['label' => self::describe($v), 'url' => (string) ($v['link'] ?? '')];
                }, $vulns),
            ];
        }
        return $findings;
    }

    /** One vulnerability in a line: its title, CVE and severity, and the fixed version. */
    private static function describe(array $v)
    {
        $about = array_filter([(string) ($v['cve'] ?? ''), trim(($v['cvss_rating'] ?? '') . ' ' . (isset($v['cvss_score']) ? $v['cvss_score'] : ''))]);
        return trim((string) ($v['title'] ?? 'A known vulnerability'))
            . ($about ? ' (' . implode(', ', $about) . ')' : '') . '. '
            . (($v['fixed_in'] ?? '') !== '' ? "Fixed in {$v['fixed_in']}." : 'No fix yet.');
    }

    private static function explanation(array $item, array $vulns, $serious)
    {
        $name = $item['name'];
        $what = $item['type'] === 'core' ? 'this version of WordPress' : "version {$item['version']} of this " . $item['type'];
        $text = $serious
            ? "Wordfence Intelligence lists a security hole in $what that attackers can use to break into the site or harm its visitors. Attackers look for sites running known-vulnerable versions automatically, so this is worth fixing today. "
            : "Wordfence Intelligence lists a minor issue in $what (marked informational, so it isn't an immediate risk). ";
        $fixes = array_filter(array_map(function ($v) {
            return (string) ($v['fixed_in'] ?? '');
        }, $vulns));
        $unfixed = count($fixes) < count($vulns);
        if ($fixes) {
            usort($fixes, 'version_compare');
            $text .= "Update $name to " . end($fixes) . ' or later' . ($item['type'] === 'core' ? ' (Dashboard → Updates).' : ($item['type'] === 'plugin' ? ' (Plugins).' : ' (Appearance → Themes).'));
            $text .= $unfixed ? ' One of them has no fixed version yet, so even then keep an eye on it.' : '';
        } else {
            $text .= $item['type'] === 'core'
                ? 'There is no fixed version yet; WordPress usually releases one within days, so check Dashboard → Updates.'
                : "There is no fixed version yet. Until there is, deactivate and delete $name, or replace it with a similar " . $item['type'] . '.';
        }
        if (!$item['active'] && $item['type'] !== 'core') {
            $text .= $item['type'] === 'theme'
                ? ' It isn\'t the active theme, so if you don\'t need it, delete it: its files can still be reached on the web.'
                : ' It isn\'t active, but its files can still be reached on the web, so update or delete it.';
        }
        return $text;
    }

    /** Where the vulnerability data came from, as its licences ask to be shown: {source, updated, copyrights: [{holder, notice, license, license_url}]}, or null before the first answer. */
    public static function credit()
    {
        $credit = get_option(self::OPTION);
        return is_array($credit) ? $credit : null;
    }

    /** The Security tab's credit for the vulnerability data: its source and each copyright holder's notice and licence, as the licences ask. */
    public static function credit_card()
    {
        $credit = self::credit();
        if (!$credit) {
            return;
        }
        $updated = strtotime($credit['updated'] ?? '');
        ?>
        <section class="smcpc-card smcpc-muted" id="smcpc-vulnerability-credit">
            <p>
                Vulnerability data: <a href="<?php echo esc_url(self::SOURCE_URL); ?>"><?php echo esc_html($credit['source'] ?: 'Wordfence Intelligence'); ?></a><?php echo $updated ? esc_html(', as of ' . wp_date('Y-m-d H:i', $updated)) : ''; ?>.
                Each finding links to its record.
            </p>
            <?php if (!empty($credit['copyrights'])) : ?>
                <ul class="smcpc-items">
                    <?php foreach ($credit['copyrights'] as $c) : ?>
                        <li>
                            <?php echo esc_html($c['notice'] ?? ''); ?>
                            <?php if (!empty($c['license_url'])) : ?>
                                · <a href="<?php echo esc_url($c['license_url']); ?>">Licence</a>
                            <?php endif; ?>
                            <?php if (!empty($c['license'])) : ?>
                                <details><summary>Licence text</summary><p><?php echo esc_html($c['license']); ?></p></details>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php
    }
}
