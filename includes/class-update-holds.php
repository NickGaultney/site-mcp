<?php
defined('ABSPATH') || exit;

/**
 * Items the nightly update run holds back after they fail: retried in each of
 * the next RETRIES runs, then left alone until the hold is cleared or a newer
 * version comes out. They're kept in their own option, apart from the run, so
 * a hold can be cleared while a run is going.
 */
class Site_MCP_Update_Holds
{
    /** Items held back after failing, by item id (autoload off). Kept apart from the run, so a tool can clear a hold while a run is going. */
    const OPTION = 'site_mcp_updates_holds';
    /** How many more runs a held item is retried in, after the one it first failed in, before it stays held until the hold is cleared. */
    const RETRIES = 3;

    /** Items held back after failing: [item id => {kind, item, name, version, since, last, attempts, message}]. Read fresh. */
    public static function holds()
    {
        wp_cache_delete(self::OPTION, 'options');
        $holds = get_option(self::OPTION, []);
        return is_array($holds) ? $holds : [];
    }

    /** Holds an item that failed, counting the run. Returns a sentence saying what happens next. */
    public static function hold(array $item, $message)
    {
        $holds = self::holds();
        $was = $holds[$item['item']] ?? [];
        if ($was && $was['version'] !== $item['to']) {
            $was = []; // A different version failed: its tries start again.
        }
        $hold = [
            'kind'     => $item['kind'],
            'item'     => $item['item'],
            'name'     => $item['name'],
            'version'  => $item['to'],
            'since'    => $was['since'] ?? time(),
            'last'     => time(),
            'attempts' => ($was['attempts'] ?? 0) + 1,
            'message'  => $message,
        ];
        $holds[$item['item']] = $hold;
        update_option(self::OPTION, $holds, false);
        return !self::held_for_good($hold)
            ? "It's held, and retried in the next run (retry {$hold['attempts']} of " . self::RETRIES . ').'
            : "It has failed {$hold['attempts']} runs in a row (the first try and " . self::RETRIES . ' retries), so it stays held until the hold is cleared.';
    }

    /** Whether a hold has used up its retries, so the item is left alone until it's cleared (or a newer version is out). */
    public static function held_for_good(array $hold)
    {
        return $hold['attempts'] > self::RETRIES;
    }

    /** Whether $version is newer than the version a hold failed at. */
    public static function newer($version, array $hold)
    {
        return version_compare((string) $version, (string) $hold['version'], '>');
    }

    /**
     * Clears an item's hold, so the next run tries it again as if it had
     * never failed. $item is the id updates_status shows (a plugin's file,
     * a theme's folder) or a plugin's folder. Returns a sentence saying what
     * changed; throws if the item isn't held. The holds are read again just
     * before writing, since a running run writes them too.
     */
    public static function clear_hold($item)
    {
        $item = trim((string) $item);
        $holds = self::holds();
        $id = isset($holds[$item]) ? $item : array_key_first(array_filter($holds, function ($hold) use ($item) {
            return $hold['kind'] === 'plugin' && dirname($hold['item']) === $item;
        }));
        if ($id === null) {
            throw new Site_MCP_Error("$item isn't held." . ($holds ? ' Held: ' . implode(', ', array_keys($holds)) . '.' : ' Nothing is.'));
        }
        $hold = $holds[$id];
        self::release($id);
        return "{$hold['name']} isn't held any more: the next run tries {$hold['version']} (or whatever is newest) again, and retries it in up to " . self::RETRIES . ' more runs before it\'s held for good.';
    }

    public static function release($id)
    {
        $holds = self::holds();
        if (isset($holds[$id])) {
            unset($holds[$id]);
            update_option(self::OPTION, $holds, false);
        }
    }

    /** The holds as reports to the hub have them, with the version each item still runs. */
    public static function held_report()
    {
        return array_map(function ($hold) {
            return ['kind' => $hold['kind'], 'item' => $hold['item'], 'name' => $hold['name'], 'version' => $hold['version'], 'since' => gmdate('Y-m-d\TH:i:s\Z', (int) $hold['since']), 'attempts' => (int) $hold['attempts'], 'message' => $hold['message']] + array_filter(['installed' => Site_MCP_Update_Kinds::installed_version($hold)]);
        }, array_values(self::holds()));
    }
}
