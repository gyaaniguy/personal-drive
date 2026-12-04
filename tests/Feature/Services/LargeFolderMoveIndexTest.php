<?php

namespace Tests\Feature\Services;

use App\Models\LocalFile;
use App\Services\FileMoveService;
use App\Services\LocalFileStatsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\BaseFeatureTest;
use Throwable;

/**
 * Moving a folder must not hold every descendant row in memory (about 40k rows
 * exhaust PHP's default 128 MB limit), and a failed move must not leave the
 * index half rewritten.
 */
class LargeFolderMoveIndexTest extends BaseFeatureTest
{
    private const FOLDERS = 30;
    private const SUBFOLDERS = 100;
    private const MAX_GROWTH_MB = 4;

    private string $content;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->content = Storage::disk('local')->path(CONTENT_SUBDIR);
    }

    public function test_folder_move_memory_does_not_grow_with_the_subtree(): void
    {
        mkdir($this->content . '/small/sub', 0777, true);
        mkdir($this->content . '/dest');
        for ($i = 0; $i < self::FOLDERS; $i++) {
            for ($j = 0; $j < self::SUBFOLDERS; $j++) {
                mkdir($this->content . '/big/dir' . $i . '/sub' . $j, 0777, true);
            }
        }
        app(LocalFileStatsService::class)->generateStats();
        $descendants = self::FOLDERS * (self::SUBFOLDERS + 1);

        $smallMb = $this->peakExtraMemoryMb(fn () => $this->moveToDest('small'));
        $bigMb = $this->peakExtraMemoryMb(fn () => $this->moveToDest('big'));

        $this->assertSame($descendants, LocalFile::getByPublicPathLikeSearch('dest/big')->count());
        $this->assertSame(0, LocalFile::getByPublicPathLikeSearch('big')->count());
        $this->assertSame(
            $descendants,
            LocalFile::where('private_path', 'like', $this->content . '/dest/big%')->count()
        );
        $this->assertDatabaseHas('local_files', ['filename' => 'big', 'public_path' => 'dest']);
        $this->assertLessThan(self::MAX_GROWTH_MB, $bigMb - $smallMb);
    }

    public function test_failed_folder_move_leaves_the_folder_listed_in_its_old_place(): void
    {
        $this->uploadMultipleFiles('', ['mydir/a.txt', 'mydir/b.txt', 'mydir/sub/c.txt', 'dest/.keep']);
        $dir = LocalFile::where('filename', 'mydir')->where('is_dir', true)->firstOrFail();
        // The index write for the folder's own row fails, after its children were rewritten.
        DB::statement(
            'CREATE TRIGGER fail_folder_row BEFORE UPDATE ON local_files'
            . " WHEN OLD.id = '" . $dir->id . "' BEGIN SELECT RAISE(ABORT, 'index write failed'); END"
        );

        $failed = false;
        try {
            app(FileMoveService::class)->moveFiles([$dir->id], '/drive/dest');
        } catch (Throwable) {
            $failed = true;
        }
        DB::statement('DROP TRIGGER fail_folder_row');

        $this->assertTrue($failed);
        $this->assertSame(0, LocalFile::getByPublicPathLikeSearch('dest/mydir')->count());
        $this->assertSame(['mydir'], $this->listedNames(''));
        $this->assertSame(['sub', 'b.txt', 'a.txt'], $this->listedNames('mydir'));
        $this->assertSame(['c.txt'], $this->listedNames('mydir/sub'));
        $this->assertSame([], array_diff($this->listedNames('dest'), ['.keep']));
    }

    private function listedNames(string $publicPath): array
    {
        return LocalFile::filesForDrive($publicPath)
            ->pluck('filename')
            ->reject(fn (string $name) => $name === 'dest')
            ->values()
            ->all();
    }

    private function moveToDest(string $folderName): bool
    {
        $folder = LocalFile::where('filename', $folderName)->where('public_path', '')->firstOrFail();

        return app(FileMoveService::class)->moveFiles([$folder->id], '/drive/dest');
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
