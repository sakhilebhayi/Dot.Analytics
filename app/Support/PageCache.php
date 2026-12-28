<?php

namespace App\Support;

use FilesystemIterator;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * The finished public pages, kept for a few minutes. Every key carries a generation number, so changing the generation
 * retires every page at once: used whenever something is collected, and whenever an item is taken down, so a takedown
 * does not wait for the clock.
 *
 * A retired page is never read again, and the file driver only removes an expired file when it is read, so retired pages
 * stay on disk until prune() removes them. Collection prunes on every pass.
 */
final class PageCache
{
    public const SECONDS = 300;

    public static function store(): Repository
    {
        return Cache::store(config('intelligence.page_cache_store', 'pages'));
    }

    public static function enabled(): bool
    {
        return (bool) config('intelligence.page_cache', true);
    }

    public static function generation(): int
    {
        return (int) self::store()->get('page-generation', 1);
    }

    public static function flush(): void
    {
        self::store()->forever('page-generation', self::generation() + 1);
    }

    /**
     * Removes expired pages from a file store and returns how many went. Each file starts with its expiry time, so only
     * that is read. Stops once $seconds have passed, so a large backlog is cleared over several passes. Any other store
     * expires its own entries and is left alone.
     */
    public static function prune(float $seconds = 10.0): int
    {
        $store = self::store()->getStore();

        if (! $store instanceof FileStore || ! is_dir($store->getDirectory())) {
            return 0;
        }

        $started = microtime(true);
        $now = now()->getTimestamp();
        $removed = 0;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store->getDirectory(), FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (microtime(true) - $started >= $seconds) {
                break;
            }

            if (! $file->isFile()) {
                continue;
            }

            $expires = self::expiry($file->getPathname());

            if ($expires !== null && $expires <= $now && @unlink($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function expiry(string $path): ?int
    {
        try {
            $head = @file_get_contents($path, false, null, 0, 10);
        } catch (Throwable) {
            return null;
        }

        return is_string($head) && strlen($head) === 10 && ctype_digit($head) ? (int) $head : null;
    }
}
