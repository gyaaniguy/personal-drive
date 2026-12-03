<?php

namespace Tests\Feature\Services;

use App\Models\LocalFile;
use App\Services\LocalFileStatsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\BaseFeatureTest;

/**
 * Indexing must stream the folder tree. Holding every entry at once costs
 * about 8 KB per entry, so ~15k items exhaust PHP's default 128 MB limit.
 */
class IndexingMemoryTest extends BaseFeatureTest
{
    private const FOLDERS = 30;
    private const SUBFOLDERS = 100;
    private const MAX_GROWTH_MB = 4;

    private LocalFileStatsService $stats;
    private string $content;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->content = Storage::disk('local')->path(CONTENT_SUBDIR);
        $this->makeTree();
        $this->stats = app(LocalFileStatsService::class);
    }

    public function test_full_scan_memory_does_not_grow_with_the_tree(): void
    {
        $this->stats->generateStats();

        $extraMb = $this->peakExtraMemoryMb(fn () => $this->stats->generateStats());

        $this->assertSame(self::FOLDERS * (self::SUBFOLDERS + 1), LocalFile::count());
        $this->assertLessThan(self::MAX_GROWTH_MB, $extraMb);
    }

    public function test_upload_indexing_memory_does_not_grow_with_the_tree(): void
    {
        mkdir($this->content . '/small');
        file_put_contents($this->content . '/small/new.txt', 'x');
        file_put_contents($this->content . '/new.txt', 'x');
        $upload = [UploadedFile::fake()->createWithContent('new.txt', 'x')];
        $this->stats->generateStats('small', $upload);
        $this->stats->generateStats('', $upload);

        $smallFolderMb = $this->peakExtraMemoryMb(fn () => $this->stats->generateStats('small', $upload));
        $wholeTreeMb = $this->peakExtraMemoryMb(fn () => $this->stats->generateStats('', $upload));

        $this->assertDatabaseHas('local_files', ['filename' => 'new.txt', 'public_path' => '']);
        $this->assertDatabaseHas('local_files', ['filename' => 'new.txt', 'public_path' => 'small']);
        $this->assertLessThan(self::MAX_GROWTH_MB, $wholeTreeMb - $smallFolderMb);
    }

    private function makeTree(): void
    {
        for ($i = 0; $i < self::FOLDERS; $i++) {
            for ($j = 0; $j < self::SUBFOLDERS; $j++) {
                mkdir($this->content . '/dir' . $i . '/sub' . $j, 0777, true);
            }
        }
    }

    private function peakExtraMemoryMb(callable $work): float
    {
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $work();

        return (memory_get_peak_usage() - $before) / 1048576;
    }
}
