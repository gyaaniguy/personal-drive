<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\Favorite;
use App\Models\LocalFile;
use App\Models\Share;
use App\Services\PathService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\BaseFeatureTest;

/**
 * Deleting a folder that holds a subfolder the server cannot write to removes
 * only part of it. What is still on disk must stay listed, with its shares and
 * favorites, and the delete must not be reported as a success.
 */
class PartialFolderDeleteTest extends BaseFeatureTest
{
    private string $lockedDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root ignores directory permissions.');
        }
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->uploadMultipleFiles('', ['top/keep.txt', 'top/locked/inner.txt']);
        $this->lockedDir = app(PathService::class)->getStorageFolderPath() . '/top/locked';
        chmod($this->lockedDir, 0555);
    }

    protected function tearDown(): void
    {
        if ($this->lockedDir !== '' && is_dir($this->lockedDir)) {
            chmod($this->lockedDir, 0755);
        }
        parent::tearDown();
    }

    public function test_partly_deleted_folder_is_reported_as_not_deleted(): void
    {
        $response = $this->deleteTop();

        $this->assertFileExists($this->lockedDir . '/inner.txt');
        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', '1 could not be deleted (read-only)');
    }

    public function test_partly_deleted_folder_keeps_what_is_still_on_disk_in_the_listing(): void
    {
        $this->deleteTop();

        $this->assertFileDoesNotExist(dirname($this->lockedDir) . '/keep.txt');
        $this->assertEqualsCanonicalizing(
            ['top', 'locked', 'inner.txt'],
            LocalFile::pluck('filename')->all()
        );
        $rootListing = $this->get('/drive')->viewData('page')['props']['files'];
        $this->assertSame(['top'], collect($rootListing)->pluck('filename')->all());
    }

    public function test_partly_deleted_folder_keeps_shares_and_favorites_of_surviving_items(): void
    {
        $inner = LocalFile::where('filename', 'inner.txt')->firstOrFail();
        $locked = LocalFile::where('filename', 'locked')->firstOrFail();
        Favorite::create(['user_id' => auth()->id(), 'local_file_id' => $inner->id]);
        $share = Share::create(['slug' => 'innershare', 'password' => '', 'expiry' => 30]);
        DB::table('shared_files')->insert(['share_id' => $share->id, 'file_id' => $locked->id]);

        $this->deleteTop();

        $this->assertSame(1, Favorite::where('local_file_id', $inner->id)->count());
        $this->assertSame(1, DB::table('shared_files')->where('file_id', $locked->id)->count());
    }

    private function deleteTop()
    {
        $top = LocalFile::where('filename', 'top')->firstOrFail();

        return $this->post(route('drive.delete-files'), ['fileList' => [$top->id]]);
    }
}
