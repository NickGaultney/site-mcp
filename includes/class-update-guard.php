<?php
defined('ABSPATH') || exit;

/**
 * Crash safety for the nightly update run. While an item's files may not be
 * the old ones (from just before WordPress's upgrader starts until they are
 * put back or the item is done), Site MCP keeps three small files:
 *
 * - a note of the item: what it is, where its copy is, and hashes of the
 *   run's key and the hub's wake key. It's beside the backups (outside the web
 *   root where it can be), and it's touched as the run works, like its lock;
 * - a must-use loader. If an update that crashes every request is in place,
 *   no request gets as far as the run, so a worker that died couldn't put it
 *   back. The loader leaves the item out of the run's own requests (its
 *   requests to carry on, and the hub's wake-ups, each checked by its key),
 *   but only once it's needed: when the worker has stopped touching the note
 *   for as long as the run's lock lasts (it died), or the last of those
 *   requests died while WordPress was loading. Visitors, the admin, WP-Cron
 *   and everyone else always get the site as it is;
 * - a pointer to the note, beside the plugins, for recover.php: when an update
 *   breaks WordPress itself, nothing WordPress loads can help, so the hub calls
 *   that script, which works without WordPress and only puts the item's files
 *   back from the copy (see recover.php).
 *
 * The files are removed once the item's files are back or it's done. This
 * file is loaded by the must-use loader too, so nothing runs when it is
 * included.
 */
class Site_MCP_Update_Guard
{
    const LOADER = 'site-mcp-updates.php';
    const POINTER = '.site-mcp-recover.php';
    /** What the note and the pointer start with, so a request for either over the web prints nothing. */
    const HEAD = "<?php exit; ?>\n";

    /** The item left out of this request, or null. */
    private static $left_out = null;

    /** The note of the item being updated. */
    public static function note()
    {
        return Site_MCP_Backup::dir() . '/undo/in-progress.php';
    }

    /** Where recover.php looks for the note: beside its own plugin folder. */
    public static function pointer()
    {
        return dirname(dirname(SITE_MCP_FILE)) . '/' . self::POINTER;
    }

    /**
     * Writes the files for an item whose update is about to start. Returns
     * null, or why they couldn't all be written (the update goes ahead
     * without them, as it did before they existed).
     */
    public static function arm(array $run, array $item)
    {
        $note = self::note();
        $wake = Site_MCP_Hub::wake_key();
        $state = [
            'run'         => hash('sha256', (string) $run['key']),
            'wake'        => $wake === '' ? '' : hash('sha256', $wake),
            'kind'        => $item['kind'],
            'item'        => $item['item'],
            'name'        => $item['name'],
            'copy'        => $item['undo']['copy'],
            'paths'       => $item['undo']['paths'],
            'maintenance' => ABSPATH . '.maintenance',
            'wait'        => Site_MCP_Updates::LOCK_SECONDS,
        ];
        foreach (['.loading', '.restored', '.lock'] as $marker) {
            @unlink($note . $marker);
        }
        $loader = "<?php\n/**\n * Plugin Name: Site MCP update safety\n * Description: Lets Site MCP's nightly update run put back an update that crashes the site. Site MCP adds this file while it updates something and removes it afterwards.\n */\n\ndefined('ABSPATH') || exit;\n\nif (is_readable(" . var_export(__FILE__, true) . ")) {\n    require_once " . var_export(__FILE__, true) . ";\n    Site_MCP_Update_Guard::early(" . var_export($note, true) . ");\n}\n";
        $failed = [];
        if (!self::write($note, wp_json_encode($state, JSON_UNESCAPED_SLASHES))) {
            $failed[] = $note;
        }
        if (!self::write(self::pointer(), $note)) {
            $failed[] = self::pointer();
        }
        if (!wp_mkdir_p(WPMU_PLUGIN_DIR) || !self::write(WPMU_PLUGIN_DIR . '/' . self::LOADER, $loader, false)) {
            $failed[] = WPMU_PLUGIN_DIR . '/' . self::LOADER;
        }
        return $failed ? "Couldn't write " . implode(', ', $failed) . ', so the update goes ahead without its crash safety.' : null;
    }

    /** Removes the files. */
    public static function disarm()
    {
        $note = self::note();
        foreach ([WPMU_PLUGIN_DIR . '/' . self::LOADER, self::pointer(), $note, "$note.loading", "$note.restored", "$note.lock"] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Keeps the files in step with the run: removed when no item's files are
     * in doubt, and touched while one is, so the note's age says when the run
     * was last worked on (recover.php and the loader wait as long as the
     * run's lock does).
     */
    public static function sync($dirty)
    {
        $note = self::note();
        if ($dirty === null) {
            if (is_file($note) || is_file(WPMU_PLUGIN_DIR . '/' . self::LOADER)) {
                self::disarm();
            }
        } elseif (is_file($note)) {
            @touch($note);
        }
    }

    /** Whether recover.php has put the item's files back (the hub called it while the site didn't answer). */
    public static function restored()
    {
        return is_file(self::note() . '.restored');
    }

    /** The item (its id) the loader left out of this request, or null. */
    public static function left_out()
    {
        return self::$left_out;
    }

    /** The run's own request got as far as the run: WordPress loaded, so the next one needn't leave the item out. */
    public static function reached()
    {
        if (self::$left_out === null) {
            $loading = self::note() . '.loading';
            if (is_file($loading)) {
                @unlink($loading);
            }
        }
    }

    /** Writes a file whole (to a temporary file first), starting with HEAD unless $head is false. */
    private static function write($file, $contents, $head = true)
    {
        $temp = $file . '.' . wp_generate_password(6, false) . '.tmp';
        if (@file_put_contents($temp, ($head ? self::HEAD : '') . $contents) === false || !@rename($temp, $file)) {
            @unlink($temp);
            return false;
        }
        return true;
    }

    /* ---------- In the must-use loader, before plugins load ---------- */

    /** Called by the must-use loader: leaves the item out of the run's own request, if it needs to be. */
    public static function early($note)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        $route = rtrim((string) (is_string($_GET['rest_route'] ?? null) ? $_GET['rest_route'] : parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)), '/');
        $continue = str_ends_with($route, '/site-mcp/v1/updates/continue');
        if (!$continue && !str_ends_with($route, '/site-mcp/v1/tick')) {
            return;
        }
        $text = is_file($note) ? (string) @file_get_contents($note) : '';
        $state = json_decode(substr($text, strlen(self::HEAD)), true);
        if (!is_array($state) || is_file("$note.restored")) {
            return;
        }
        $hash = (string) ($state[$continue ? 'run' : 'wake'] ?? '');
        $key = self::request_key();
        if ($hash === '' || $key === '' || !hash_equals($hash, hash('sha256', $key))) {
            return;
        }
        $loading = "$note.loading";
        if (time() - (int) @filemtime($note) < (int) $state['wait'] && !is_file($loading)) {
            @touch($loading); // Removed once the request gets as far as the run. If it dies first, the next one leaves the item out.
            return;
        }
        if (self::leave_out((string) $state['kind'], (string) $state['item'])) {
            self::$left_out = (string) $state['item'];
        }
    }

    /** The key a request carries: form-encoded (the run's own requests) or in a JSON body (the hub's). */
    private static function request_key()
    {
        if (isset($_POST['key']) && is_string($_POST['key'])) {
            return $_POST['key'];
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) && is_string($body['key'] ?? null) ? $body['key'] : '';
    }

    /**
     * Keeps the item from loading in this request: a plugin isn't loaded, an
     * active theme's functions.php isn't, a translation isn't. Returns whether
     * anything was left out (WordPress itself can't be).
     */
    private static function leave_out($kind, $item)
    {
        require_once __DIR__ . '/class-update-kinds.php'; // The must-use loader loads only this file.
        $leave = Site_MCP_Update_Kinds::kinds()[$kind]['leave_out'] ?? null;
        return $leave !== null && call_user_func($leave, $item);
    }

    /** Leaves a plugin out of the plugins this request loads. */
    public static function leave_out_plugin($item)
    {
        $without = function ($plugins) use ($item) {
            return array_values(array_diff((array) $plugins, [$item]));
        };
        add_filter('option_active_plugins', $without, PHP_INT_MAX);
        // Only for loading them: afterwards the setting reads as it is.
        add_action('plugins_loaded', function () use ($without) {
            return remove_filter('option_active_plugins', $without, PHP_INT_MAX);
        }, PHP_INT_MIN);
        return true;
    }

    /** Leaves the active theme (or its parent) out of this request: none is loaded. Returns false for a theme that isn't in use. */
    public static function leave_out_theme($item)
    {
        if (in_array($item, [get_option('stylesheet'), get_option('template')], true)) {
            $none = function () {
                return 'site-mcp-left-out';
            };
            add_filter('stylesheet', $none, PHP_INT_MAX);
            add_filter('template', $none, PHP_INT_MAX);
            add_action('after_setup_theme', function () use ($none) {
                remove_filter('stylesheet', $none, PHP_INT_MAX);
                remove_filter('template', $none, PHP_INT_MAX);
                if (function_exists('wp_set_template_globals')) {
                    wp_set_template_globals();
                }
            }, PHP_INT_MIN);
            return true;
        }
        return false;
    }

    /** Keeps a translation (type/slug/locale) from loading in this request. */
    public static function leave_out_translation($item)
    {
        [$type, $slug, $locale] = array_pad(explode('/', $item, 3), 3, '');
        $domains = $type === 'core' ? ['default', 'admin', 'admin-network', 'continents-cities'] : [$slug];
        add_filter('load_translation_file', function ($file, $domain, $for) use ($domains, $locale) {
            return in_array($domain, $domains, true) && $for === $locale ? '' : $file;
        }, PHP_INT_MAX, 3);
        return true;
    }
}
