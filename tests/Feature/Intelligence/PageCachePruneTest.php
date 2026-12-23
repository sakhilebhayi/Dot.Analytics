<?php

namespace Tests\Feature\Intelligence;

use App\Support\PageCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The page cache is a file store whose keys change with every generation, so an old page is never read again and the
 * file driver never removes it. Left alone it filled the shared host's disk (7.7 GB, December 2026). Collection prunes it.
 */
class PageCachePruneTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = storage_path('framework/testing/page-cache-'.uniqid());
        config([
            'cache.stores.pages-test' => ['driver' => 'file', 'path' => $this->path, 'lock_path' => $this->path],
            'intelligence.page_cache_store' => 'pages-test',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_expired_pages_are_removed_and_live_ones_and_the_generation_are_kept(): void
    {
        PageCache::flush();
        PageCache::store()->put('page:old-a', ['body' => 'a'], PageCache::SECONDS);
        PageCache::store()->put('page:old-b', ['body' => 'b'], PageCache::SECONDS);

        $this->travel(PageCache::SECONDS + 60)->seconds();
        PageCache::store()->put('page:fresh', ['body' => 'c'], PageCache::SECONDS);

        $this->assertSame(2, $this->expiredFiles());
        $this->assertSame(2, PageCache::prune());
        $this->assertSame(0, $this->expiredFiles());

        $this->assertSame(['body' => 'c'], PageCache::store()->get('page:fresh'));
        $this->assertSame(2, PageCache::generation());
        $this->assertCount(2, File::allFiles($this->path));
    }

    public function test_a_flush_leaves_the_old_generation_for_the_next_prune(): void
    {
        PageCache::store()->put('page:1:home', ['body' => 'old'], PageCache::SECONDS);
        PageCache::flush();

        $this->travel(PageCache::SECONDS + 1)->seconds();

        $this->assertSame(1, PageCache::prune());
        $this->assertSame(2, PageCache::generation());
    }

    public function test_the_prune_stops_when_its_time_is_used(): void
    {
        PageCache::store()->put('page:old', ['body' => 'a'], PageCache::SECONDS);
        $this->travel(PageCache::SECONDS + 1)->seconds();

        $this->assertSame(0, PageCache::prune(0.0));
        $this->assertSame(1, PageCache::prune());
    }

    public function test_a_store_that_is_not_files_is_left_alone(): void
    {
        config(['intelligence.page_cache_store' => 'array']);

        $this->assertSame(0, PageCache::prune());
    }

    public function test_collection_prunes_the_page_cache(): void
    {
        PageCache::store()->put('page:old', ['body' => 'a'], PageCache::SECONDS);
        $this->travel(PageCache::SECONDS + 1)->seconds();

        $this->artisan('intelligence:collect')->assertSuccessful();

        // Checked on disk: reading an expired key would delete its file and hide a missing prune.
        $this->assertSame(0, $this->expiredFiles());
    }

    private function expiredFiles(): int
    {
        return count(array_filter(
            File::allFiles($this->path),
            fn ($file) => (int) substr((string) file_get_contents($file->getPathname()), 0, 10) <= now()->getTimestamp(),
        ));
    }
}
