<?php
defined('ABSPATH') || exit;

/*
 * Security checks on the site's files: WordPress's own files compared with
 * WordPress.org's checksums, and backups, .git folders and folder listings
 * that anyone can download. Downloads are tried as a logged-out visitor
 * (Site_MCP_Hardening::fetch), so a server that already blocks them passes.
 */

class Site_MCP_Security_Files
{
    /** Items listed in one finding; the rest are counted. */
    const LIST_MAX = 25;

    /** Files in the root that sites often delete on purpose (they only say which version runs). */
    const OPTIONAL = ['readme.html', 'license.txt', 'wp-config-sample.php', 'liesmich.html', 'olvasdel.html', 'leame.html'];

    /** Up to LIST_MAX labels, then "and N more". */
    public static function listed(array $labels)
    {
        $out = array_slice($labels, 0, self::LIST_MAX);
        if (count($labels) > self::LIST_MAX) {
            $out[] = 'and ' . (count($labels) - self::LIST_MAX) . ' more';
        }
        return $out;
    }

    /** Backup and log files in the folders where people and backup plugins leave them, not recursively. */
    const BACKUP_FOLDERS = ['', 'backup', 'backups', 'wp-content', 'wp-content/backup-db', 'wp-content/backups', 'wp-content/updraft', 'wp-content/ai1wm-backups', 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro', 'wp-content/wpvividbackups', 'wp-content/uploads'];
    /** Downloads tried in one run, at most. */
    const PROBES = 30;

    /** A file or folder's address on the site, or null if it isn't inside a folder the web server serves. */
    public static function url($path)
    {
        $uploads = wp_upload_dir(null, false);
        $roots = [
            [untrailingslashit($uploads['basedir']), untrailingslashit($uploads['baseurl'])],
            [untrailingslashit(WP_PLUGIN_DIR), plugins_url()],
            [untrailingslashit(get_theme_root()), get_theme_root_uri()],
            [untrailingslashit(WP_CONTENT_DIR), content_url()],
            [untrailingslashit(ABSPATH), untrailingslashit(site_url())],
        ];
        foreach ($roots as [$dir, $url]) {
            if ($path === $dir || str_starts_with($path, $dir . '/')) {
                return $url . implode('/', array_map('rawurlencode', explode('/', substr($path, strlen($dir)))));
            }
        }
        return null;
    }

    /** The address's path, as findings list it: "/wp-content/debug.log". */
    public static function label($url)
    {
        return (string) wp_parse_url($url, PHP_URL_PATH);
    }

    /** Whether a visitor gets the file itself: a 200 whose first bytes are the file's. */
    public static function downloadable($file, $url)
    {
        $start = (string) @file_get_contents($file, false, null, 0, 256);
        $response = Site_MCP_Hardening::fetch($url, ['limit_response_size' => 1024]);
        return wp_remote_retrieve_response_code($response) === 200 && str_starts_with(wp_remote_retrieve_body($response), $start);
    }

    /** Files that look like a backup ('backup') or a log ('log'): {path: kind}. */
    public static function private_files()
    {
        $found = [];
        $dirs = array_map(function ($dir) {
            return untrailingslashit(ABSPATH . $dir);
        }, self::BACKUP_FOLDERS);
        $dirs[] = untrailingslashit(WP_CONTENT_DIR);
        $dirs[] = untrailingslashit(wp_upload_dir(null, false)['basedir']);
        $dirs = array_merge($dirs, glob(untrailingslashit(wp_upload_dir(null, false)['basedir']) . '/backwpup-*', GLOB_ONLYDIR) ?: []);
        if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && is_file(WP_DEBUG_LOG)) {
            $found[WP_DEBUG_LOG] = 'log';
        }
        foreach (array_unique($dirs) as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
                $path = "$dir/$name";
                if (($name[0] === '.' && !str_ends_with($name, '.swp')) || !is_file($path) || preg_match('/\.(php\d?|phtml)$/i', $name)) {
                    continue; // A PHP file runs instead of downloading.
                }
                if (preg_match('/(^|\.)(error_log|php_errorlog)$|\.log$/i', $name)) {
                    $found[$path] = 'log';
                } elseif (preg_match('/\.(zip|tar|tgz|gz|bz2|xz|7z|rar|sql|wpress|daf|bak|backup|old|orig|save|sav|swp|dist)$|~$/i', $name) || str_starts_with(strtolower($name), 'wp-config')) {
                    $found[$path] = 'backup';
                }
            }
        }
        ksort($found);
        return $found;
    }

    /** Folders with a .git folder (or a .git file, for a worktree) inside: {folder: path of .git}. */
    public static function git_folders()
    {
        $dirs = [untrailingslashit(ABSPATH), untrailingslashit(WP_CONTENT_DIR), untrailingslashit(wp_upload_dir(null, false)['basedir'])];
        foreach ([WP_PLUGIN_DIR, get_theme_root()] as $parent) {
            $dirs = array_merge($dirs, glob(untrailingslashit($parent) . '/*', GLOB_ONLYDIR) ?: []);
        }
        $found = [];
        foreach (array_unique($dirs) as $dir) {
            if (file_exists("$dir/.git")) {
                $found[$dir] = "$dir/.git";
            }
        }
        return $found;
    }

    /** The folders whose listing would show what's on the site: [path]. */
    public static function listable_folders()
    {
        $uploads = untrailingslashit(wp_upload_dir(null, false)['basedir']);
        $dirs = [$uploads, $uploads . '/' . gmdate('Y'), untrailingslashit(WP_CONTENT_DIR), untrailingslashit(WP_PLUGIN_DIR), untrailingslashit(get_theme_root()), ABSPATH . WPINC];
        return array_values(array_filter(array_unique($dirs), 'is_dir'));
    }

    /** Whether a page is a folder listing made by the web server (Apache, nginx, LiteSpeed, IIS). */
    public static function is_listing($html)
    {
        return (bool) preg_match('#<title>\s*(Index of|Directory listing for)\s|<h1>\s*Index of\s|\[To Parent Directory\]#i', $html);
    }

    /** WordPress's files against the checksums: [changed, missing, extra] paths relative to ABSPATH. wp-content is the site's own. */
    public static function core_differences()
    {
        $checksums = Site_MCP_Wordpress_Org::checksums();
        $changed = $missing = [];
        foreach ($checksums as $path => $md5) {
            if (str_starts_with($path, 'wp-content/')) {
                continue;
            }
            $file = ABSPATH . $path;
            if (!is_file($file)) {
                if (!in_array($path, self::OPTIONAL, true)) {
                    $missing[] = $path;
                }
            } elseif (md5_file($file) !== $md5) {
                $changed[] = $path;
            }
        }
        // PHP files that WordPress doesn't have, in its own folders and as wp-*.php in the root (as WP-CLI's checksum check looks).
        $extra = [];
        foreach (['wp-admin', 'wp-includes'] as $dir) {
            if (!is_dir(ABSPATH . $dir)) {
                continue;
            }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $dir . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen(ABSPATH . $dir) + 1));
                if (str_ends_with($path, '.php') && !isset($checksums[$path])) {
                    $extra[] = $path;
                }
            }
        }
        foreach (glob(ABSPATH . 'wp-*.php') ?: [] as $file) {
            $path = basename($file);
            if ($path !== 'wp-config.php' && !isset($checksums[$path])) {
                $extra[] = $path;
            }
        }
        sort($changed);
        sort($missing);
        sort($extra);
        return [$changed, $missing, $extra];
    }
}

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('core_files', [
        'section'  => 'security',
        'severity' => 'critical',
        'title'    => 'WordPress core files',
        'run'      => function () {
            [$changed, $missing, $extra] = Site_MCP_Security_Files::core_differences();
            $reinstall = 'Dashboard → Updates → "Reinstall version ' . get_bloginfo('version') . '" puts back WordPress\'s own files without touching plugins, themes, uploads or content.';
            $findings = [];
            if ($changed) {
                $findings[] = [
                    'id'          => 'core_files_changed',
                    'severity'    => 'critical',
                    'title'       => count($changed) === 1 ? 'A WordPress core file has been changed' : count($changed) . ' WordPress core files have been changed',
                    'explanation' => 'These files are part of WordPress itself and differ from the copy WordPress.org publishes for this version. WordPress\'s own files should never be edited, so a change is usually a sign that the site was hacked (attackers hide code in them), or that someone edited them by hand and the change will be lost at the next update. ' . $reinstall . ' If the site was hacked, also change every administrator\'s password and look for unknown administrator accounts.',
                    'items'       => Site_MCP_Security_Files::listed($changed),
                ];
            }
            if ($missing) {
                $findings[] = [
                    'id'          => 'core_files_missing',
                    'severity'    => 'warning',
                    'title'       => count($missing) === 1 ? 'A WordPress core file is missing' : count($missing) . ' WordPress core files are missing',
                    'explanation' => 'These files belong to this version of WordPress but aren\'t on the server. A failed update or a clean-up that went too far can do this, and parts of wp-admin or the site may stop working. ' . $reinstall,
                    'items'       => Site_MCP_Security_Files::listed($missing),
                ];
            }
            if ($extra) {
                $findings[] = [
                    'id'          => 'core_files_extra',
                    'severity'    => 'warning',
                    'title'       => count($extra) === 1 ? 'An unexpected PHP file is in WordPress\'s own folders' : count($extra) . ' unexpected PHP files are in WordPress\'s own folders',
                    'explanation' => 'WordPress doesn\'t include these files. Code in wp-admin, wp-includes or the root\'s wp-*.php files is a common hiding place for a hacker\'s back door, though some hosts and old updates leave files there too. Ask your host or a developer to look at each one, and delete any that nobody recognises.',
                    'items'       => Site_MCP_Security_Files::listed($extra),
                ];
            }
            return $findings;
        },
    ]);

    Site_MCP_Audit::check('exposed_backups', [
        'section'  => 'security',
        'severity' => 'critical',
        'title'    => 'Backups and logs are private',
        'run'      => function () {
            Site_MCP_Health::$exempt = true; // Tries each file.
            $open = ['backup' => [], 'log' => []];
            foreach (array_slice(Site_MCP_Security_Files::private_files(), 0, Site_MCP_Security_Files::PROBES, true) as $path => $kind) {
                $url = Site_MCP_Security_Files::url($path);
                if ($url && Site_MCP_Security_Files::downloadable($path, $url)) {
                    $open[$kind][] = ['label' => Site_MCP_Security_Files::label($url), 'url' => $url];
                }
            }
            $findings = [];
            if ($open['backup']) {
                $n = count($open['backup']);
                $findings[] = [
                    'id'          => 'exposed_backups',
                    'severity'    => 'critical',
                    'title'       => $n === 1 ? 'A backup of the site can be downloaded by anyone' : "$n backups of the site can be downloaded by anyone",
                    'explanation' => 'These files are in the website\'s folders, and the web server sends them to anyone who asks for them. Backups, database exports and copies of wp-config.php hold the database password, customers\' details and orders, and the site\'s secret keys, and attackers look for these names automatically. Delete them from the server (or move them out of the website\'s folder). Keep backups somewhere private instead, such as the backup plugin\'s remote storage. If any of them was a copy of wp-config.php or the database, also change the database password.',
                    'items'       => $open['backup'],
                ];
            }
            if ($open['log']) {
                $n = count($open['log']);
                $findings[] = [
                    'id'          => 'exposed_logs',
                    'severity'    => 'warning',
                    'title'       => $n === 1 ? 'A log file can be downloaded by anyone' : "$n log files can be downloaded by anyone",
                    'explanation' => 'Error logs record file paths, plugin details and sometimes visitors\' details, which help an attacker. Delete them, and if WordPress\'s debug log is on (WP_DEBUG_LOG in wp-config.php), turn it off or point it at a file outside the website\'s folder.',
                    'items'       => $open['log'],
                ];
            }
            return $findings;
        },
    ]);

    Site_MCP_Audit::check('exposed_git', [
        'section'  => 'security',
        'severity' => 'critical',
        'title'    => 'No .git folders on the web',
        'run'      => function () {
            $open = [];
            foreach (Site_MCP_Security_Files::git_folders() as $git) {
                // A .git folder's HEAD file, or a worktree's .git file, tells whether the rest can be fetched too.
                $file = is_dir($git) ? "$git/HEAD" : $git;
                $url = Site_MCP_Security_Files::url($file);
                if ($url && is_file($file) && Site_MCP_Security_Files::downloadable($file, $url)) {
                    $open[] = ['label' => Site_MCP_Security_Files::label(Site_MCP_Security_Files::url($git)), 'url' => $url];
                }
            }
            if (!$open) {
                return null;
            }
            $n = count($open);
            return [
                'id'          => 'exposed_git',
                'title'       => $n === 1 ? 'A .git folder can be downloaded by anyone' : "$n .git folders can be downloaded by anyone",
                'explanation' => 'A .git folder is a developer\'s version history. From it, anyone can download all of the code it tracks, every earlier version, and any passwords or keys that were ever saved in it. Deploy the code without its .git folder, or ask your host to block web access to .git folders. Site MCP\'s own version history is kept outside the website\'s folder.',
                'items'       => $open,
            ];
        },
    ]);

    Site_MCP_Audit::check('browsable_folders', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Folders don\'t list their files',
        'run'      => function () {
            $open = [];
            foreach (Site_MCP_Security_Files::listable_folders() as $dir) {
                $url = trailingslashit((string) Site_MCP_Security_Files::url($dir));
                $response = Site_MCP_Hardening::fetch($url, ['limit_response_size' => 65536]);
                if (wp_remote_retrieve_response_code($response) === 200 && Site_MCP_Security_Files::is_listing(wp_remote_retrieve_body($response))) {
                    $open[] = ['label' => Site_MCP_Security_Files::label($url), 'url' => $url];
                }
            }
            if (!$open) {
                return null;
            }
            return [
                'id'          => 'browsable_folders',
                'title'       => count($open) === 1 ? 'A folder lists its files to anyone' : count($open) . ' folders list their files to anyone',
                'explanation' => 'Opening these folders\' addresses shows a list of every file in them, so anyone can find files that were never linked, such as private downloads, exports or which plugins and versions are installed. Ask your host to turn off directory listing (Apache: "Options -Indexes" in .htaccess; nginx: "autoindex off"), or put an empty index.php in each folder.',
                'items'       => $open,
            ];
        },
    ]);
});
