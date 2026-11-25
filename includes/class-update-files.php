<?php
defined('ABSPATH') || exit;

/**
 * The files an item's update can change, for the nightly update run: which
 * they are, copied aside before the update, and put back from the copy if it
 * breaks the site, with what the update switched off switched on again. The
 * copy is kept beside the backups (outside the web root where it can be):
 * WordPress's own copy of the old version is gone when its request ends.
 */
class Site_MCP_Update_Files
{
    /** Where a run keeps the copies it sets aside: beside the backups, outside the web root where it can be. */
    public static function undo_dir(array $run)
    {
        return Site_MCP_Backup::dir() . '/undo/' . $run['id'];
    }

    /**
     * What an item's update can change, to copy aside: [[path, how, existed]],
     * where how is "dir" (the folder and everything in it), "file", or
     * "files" (the files in a folder, not its subfolders).
     */
    public static function undo_paths(array $item)
    {
        $paths = [];
        if ($item['kind'] === 'plugin') {
            $paths[] = dirname($item['item']) === '.' ? [WP_PLUGIN_DIR . '/' . $item['item'], 'file'] : [WP_PLUGIN_DIR . '/' . dirname($item['item']), 'dir'];
        } elseif ($item['kind'] === 'theme') {
            $paths[] = [get_theme_root($item['item']) . '/' . $item['item'], 'dir'];
        } elseif ($item['kind'] === 'core') {
            // WordPress's own files: not wp-config.php, and not wp-content, which its update leaves alone.
            $paths[] = [ABSPATH . 'wp-admin', 'dir'];
            $paths[] = [ABSPATH . 'wp-includes', 'dir'];
            foreach (array_merge(glob(ABSPATH . '*.php') ?: [], [ABSPATH . 'license.txt', ABSPATH . 'readme.html']) as $file) {
                if (basename($file) !== 'wp-config.php' && is_file($file)) {
                    $paths[] = [$file, 'file'];
                }
            }
        } else {
            $type = explode('/', $item['item'])[0];
            $paths[] = $type === 'core' ? [WP_LANG_DIR, 'files'] : [WP_LANG_DIR . "/{$type}s", 'files'];
        }
        return array_map(fn ($path) => [untrailingslashit(wp_normalize_path($path[0])), $path[1], file_exists($path[0])], $paths);
    }

    /** What an item's update may switch off, to switch it on again when it's put back. */
    public static function switched_on(array $item)
    {
        if ($item['kind'] === 'plugin') {
            return ['active' => is_plugin_active($item['item'])];
        }
        if ($item['kind'] === 'theme') {
            return ['stylesheet' => get_stylesheet()];
        }
        if ($item['kind'] === 'core') {
            // Its update switches off plugins it isn't compatible with, and upgrades the database.
            return ['plugins' => (array) get_option('active_plugins', []), 'db_version' => (int) get_option('db_version')];
        }
        return [];
    }

    /** WordPress's filesystem, writing directly. Throws if it would need FTP details. */
    public static function filesystem()
    {
        global $wp_filesystem;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            throw new Site_MCP_Error("WordPress can't write the site's files itself (it would ask for FTP details).");
        }
        return $wp_filesystem;
    }

    /** The paths an item's next copy or undo piece does: one folder, or a run of single files. */
    public static function next_paths(array $undo)
    {
        $out = [];
        for ($i = $undo['done']; $i < count($undo['paths']); $i++) {
            if ($out && ($undo['paths'][$i][1] !== 'file' || $undo['paths'][$out[0]][1] !== 'file')) {
                break;
            }
            $out[] = $i;
        }
        return $out;
    }

    /** Copies path $i of an item aside, into its copy folder. */
    public static function copy_path(array $item, $i)
    {
        [$path, $how, $existed] = $item['undo']['paths'][$i];
        if (!$existed) {
            return;
        }
        $copy = $item['undo']['copy'] . "/$i";
        if ($how === 'file') {
            $result = self::filesystem()->copy($path, $copy, true) ?: new WP_Error('copy', "$path could not be copied.");
        } elseif (!wp_mkdir_p($copy)) {
            $result = new WP_Error('mkdir', "$copy could not be made.");
        } else {
            $result = copy_dir($path, $copy, $how === 'files' ? self::subfolders($path) : []);
        }
        if (is_wp_error($result)) {
            throw new Site_MCP_Error("Couldn't copy {$item['name']} aside before updating it: " . $result->get_error_message());
        }
    }

    /** The names of a folder's subfolders. */
    private static function subfolders($dir)
    {
        return array_values(array_filter(scandir($dir) ?: [], fn ($name) => $name !== '.' && $name !== '..' && is_dir("$dir/$name")));
    }

    /**
     * Puts path $i of an item back from the copy, as it was: files the
     * update added are removed. Throws if it can't.
     */
    public static function put_back_path(array $item, $i)
    {
        $fs = self::filesystem();
        [$path, $how, $existed] = $item['undo']['paths'][$i];
        $copy = $item['undo']['copy'] . "/$i";
        if (!$existed) {
            if ($fs->exists($path) && !$fs->delete($path, true)) {
                throw new Site_MCP_Error("$path, which the update added, could not be removed.");
            }
            return;
        }
        if (!file_exists($copy)) {
            throw new Site_MCP_Error('the copy set aside before the update is missing.');
        }
        if ($how === 'file') {
            $result = $fs->copy($copy, $path, true) ?: new WP_Error('copy', "$path could not be copied back.");
        } else {
            // Copied over what's there, rather than deleted first, so the site isn't left without the folder.
            $result = (is_dir($path) || wp_mkdir_p($path)) ? copy_dir($copy, $path) : new WP_Error('mkdir', "$path could not be made.");
            if (!is_wp_error($result)) {
                self::prune($copy, $path, $how === 'dir');
            }
        }
        if (is_wp_error($result)) {
            throw new Site_MCP_Error($result->get_error_message());
        }
    }

    /** Removes what's in $dir but not in $copy: files, and with $deep folders too. */
    private static function prune($copy, $dir, $deep)
    {
        $fs = self::filesystem();
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "$dir/$name";
            if (is_dir($path) && !is_link($path)) {
                if (!$deep) {
                    continue;
                }
                if (is_dir("$copy/$name")) {
                    self::prune("$copy/$name", $path, true);
                    continue;
                }
            } elseif (file_exists("$copy/$name") || is_link("$copy/$name")) {
                continue;
            }
            if (!$fs->delete($path, true)) {
                throw new Site_MCP_Error("$path, which the update added, could not be removed.");
            }
        }
    }

    /** After putting an item back: switches on again what its update switched off. */
    public static function switch_back_on(array $item)
    {
        $undo = $item['undo'];
        if ($item['kind'] === 'plugin') {
            wp_clean_plugins_cache(false);
            if ($undo['active'] && !is_plugin_active($item['item'])) {
                $result = activate_plugin($item['item'], '', false, true);
                if (is_wp_error($result)) {
                    throw new Site_MCP_Error("the files are back, but it couldn't be switched on again: " . $result->get_error_message());
                }
            }
        } elseif ($item['kind'] === 'theme') {
            wp_clean_themes_cache(false);
            if (get_stylesheet() !== $undo['stylesheet']) {
                switch_theme($undo['stylesheet']); // Its update renamed the active theme's folder.
            }
        } elseif ($item['kind'] === 'core') {
            wp_clean_plugins_cache(false);
            $off = array_diff($undo['plugins'], (array) get_option('active_plugins', []));
            foreach ($off as $file) {
                $result = activate_plugin($file, '', false, true);
                if (is_wp_error($result)) {
                    throw new Site_MCP_Error("the files are back, but $file couldn't be switched on again: " . $result->get_error_message());
                }
            }
        }
    }
}
