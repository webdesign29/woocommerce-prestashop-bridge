<?php
/**
 * Fresh code after an update on hosts whose PHP opcache never re-reads files.
 *
 * With opcache.validate_timestamps=0 (frequent on shared PHP-FPM hosting), PHP
 * keeps running the previous version's compiled files after an update made from
 * the command line (wp-cli, unzip, rsync): only the PHP process that installed
 * the files sees them. The web then runs the old code, or a mix of old and new
 * files. On each load this module compares the running version with the
 * version written in the main file on disk, which costs one stat while nothing
 * changed. When they differ, the running code is stale: every PHP file of the
 * extension is invalidated so the next request compiles the new ones. The first
 * request on the new code invalidates once more (files cached before the update
 * by other requests) and records the version. GPL-2.0-or-later.
 *
 * Works from the version that ships this module onwards: the update that brings
 * it still needs one manual reset on such hosts (OPERATIONS.md).
 */
namespace WD29\Bridge;

final class CodeCache
{
    const OPTION = 'wd29_bridge_code';

    /** @var callable|null test seam: receives the file list */
    public static $invalidator = null;

    /** Version defined by the main file on disk, '' when unreadable. */
    public static function diskVersion(string $main): string
    {
        $text = @file_get_contents($main, false, null, 0, 16384);
        return is_string($text) && preg_match("/define\\('WD29_BRIDGE_VERSION',\\s*'([^']+)'\\)/", $text, $m) ? $m[1] : '';
    }

    /** @return string[] PHP files of the extension. */
    public static function files(string $dir): array
    {
        $out = [];
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') { $out[] = $file->getPathname(); }
            }
        } catch (\Throwable $error) {
            return $out;
        }
        sort($out);
        return $out;
    }

    /** Invalidates every PHP file of the extension; returns how many were dropped. */
    public static function invalidate(string $dir): int
    {
        $files = self::files($dir);
        if (self::$invalidator) { return (int) call_user_func(self::$invalidator, $files); }
        if (!function_exists('opcache_invalidate') || !filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) { return 0; }
        if (PHP_SAPI === 'cli' && !filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN)) { return 0; }
        $count = 0;
        foreach ($files as $file) {
            // opcache.restrict_api may refuse: nothing else to do from here (manual reset, OPERATIONS.md)
            if (@opcache_invalidate($file, true)) { $count++; }
        }
        return $count;
    }

    /**
     * Called by the main file on every load.
     * @return string 'same' | 'stale' (old code running, cache dropped) | 'updated' (new code, recorded) | 'touched'
     */
    public static function check(string $running, string $main): string
    {
        $state = get_option(self::OPTION, []);
        $state = is_array($state) ? $state : [];
        $mtime = @filemtime($main);
        $mtime = $mtime === false ? 0 : (int) $mtime;
        if (($state['v'] ?? '') === $running && (int) ($state['m'] ?? -1) === $mtime) { return 'same'; }
        $disk = self::diskVersion($main);
        if ($disk !== '' && $disk !== $running) {
            self::invalidate(dirname($main));
            return 'stale';
        }
        $updated = ($state['v'] ?? '') !== $running;
        if ($updated) { self::invalidate(dirname($main)); }
        update_option(self::OPTION, ['v' => $running, 'm' => $mtime], true);
        return $updated ? 'updated' : 'touched';
    }

    /** An update made from wp-admin runs in the web PHP: drop the old files there at once. */
    public static function afterUpgrade(string $main): void
    {
        if (self::diskVersion($main) !== (defined('WD29_BRIDGE_VERSION') ? WD29_BRIDGE_VERSION : '')) { self::invalidate(dirname($main)); }
    }
}
