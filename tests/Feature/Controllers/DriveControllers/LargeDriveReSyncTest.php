<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\Favorite;
use App\Models\LocalFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\BaseFeatureTest;

/**
 * ReSync must not hold the whole index in memory: about 100k files exhaust
 * PHP's default 128 MB limit, and that drive can then never be re-indexed.
 */
class LargeDriveReSyncTest extends BaseFeatureTest
{
    private const FOLDERS = 20;
    private const FILES_PER_FOLDER = 500;
    // Both runs share a flat ~7 MB peak (libmagic, loaded to read a file's type).
    // Only memory that grows with the number of files shows up as a difference.
    private const MAX_GROWTH_MB = 2;

    private string $content;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->content = Storage::disk('local')->path(CONTENT_SUBDIR);
    }

    public function test_resync_memory_does_not_grow_with_the_drive(): void
    {
        mkdir($this->content . '/keep');
        touch($this->content . '/keep/fav.txt');
        $this->resync('Sync successful. Found : 2 files');
        Favorite::create([
            'user_id' => auth()->id(),
            'local_file_id' => LocalFile::where('filename', 'fav.txt')->firstOrFail()->id,
        ]);

        $smallMb = $this->peakExtraMemoryMb(fn () => $this->resync('Sync successful. Found : 2 files'));

        for ($i = 0; $i < self::FOLDERS; $i++) {
            mkdir($this->content . '/photos/d' . $i, 0777, true);
            for ($j = 0; $j < self::FILES_PER_FOLDER; $j++) {
                touch($this->content . '/photos/d' . $i . '/IMG_' . $j . '.jpg');
            }
        }
        $total = 2 + 1 + self::FOLDERS * (self::FILES_PER_FOLDER + 1);

        $bigMb = $this->peakExtraMemoryMb(fn () => $this->resync('Sync successful. Found : ' . $total . ' files'));

        $this->assertSame($total, LocalFile::count());
        $this->assertSame(
            [LocalFile::where('filename', 'fav.txt')->firstOrFail()->id],
            Favorite::pluck('local_file_id')->all()
        );
        $this->assertLessThan(self::MAX_GROWTH_MB, $bigMb - $smallMb);
    }

    public function test_resync_drops_only_the_favorites_whose_file_is_gone(): void
    {
        $this->uploadMultipleFiles('', ['foo/kept.txt', 'foo/gone.txt']);
        foreach (['kept.txt', 'gone.txt', 'foo'] as $name) {
            Favorite::create([
                'user_id' => auth()->id(),
                'local_file_id' => LocalFile::where('filename', $name)->firstOrFail()->id,
            ]);
        }
        unlink($this->content . '/foo/gone.txt');

        $this->resync('Sync successful. Found : 2 files');

        $this->assertEqualsCanonicalizing(
            LocalFile::whereIn('filename', ['kept.txt', 'foo'])->pluck('id')->all(),
            Favorite::pluck('local_file_id')->all()
        );
    }

    private function resync(string $expectedMessage): void
    {
        $this->post(route('resync'), ['_token' => csrf_token()])
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', $expectedMessage);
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
