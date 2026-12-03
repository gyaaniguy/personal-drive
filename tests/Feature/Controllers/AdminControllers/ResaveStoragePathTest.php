<?php

namespace Tests\Feature\Controllers\AdminControllers;

use App\Models\Favorite;
use App\Models\LocalFile;
use App\Models\Setting;
use App\Models\SharedFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class ResaveStoragePathTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    private function seedFavoriteAndShare(): void
    {
        $this->postUpload([UploadedFile::fake()->createWithContent('a.txt', 'aaa')], '');
        $file = LocalFile::where('filename', 'a.txt')->firstOrFail();
        $this->createShare([$file->id], '', -1, 'keep')->assertSessionHas('status', true);
        $this->post(route('drive.favorites.store'), ['_token' => csrf_token(), 'local_file_ids' => [$file->id]]);
        $this->assertSame(1, Favorite::count());
        $this->assertSame(1, SharedFile::count());
    }

    public function test_saving_the_same_storage_path_keeps_favorites_and_shared_files(): void
    {
        $this->seedFavoriteAndShare();

        $this->post(
            route('admin-config.update'),
            ['_token' => csrf_token(), 'storage_path' => Setting::getStoragePath()]
        )->assertSessionHas('message', 'Storage path updated successfully');

        $this->assertSame(1, Favorite::count(), 'Favorites were deleted.');
        $this->assertSame(1, SharedFile::count(), 'The share lost its files.');
    }

    public function test_saving_the_same_storage_path_with_trailing_slash_keeps_favorites(): void
    {
        $this->seedFavoriteAndShare();

        $this->post(
            route('admin-config.update'),
            ['_token' => csrf_token(), 'storage_path' => Setting::getStoragePath() . '/']
        )->assertSessionHas('message', 'Storage path updated successfully');

        $this->assertSame(1, Favorite::count());
        $this->assertSame(1, SharedFile::count());
    }

    public function test_changing_the_storage_path_still_rebuilds_the_index(): void
    {
        $this->seedFavoriteAndShare();
        $new = sys_get_temp_dir() . '/pd_resave_' . uniqid();
        mkdir($new);

        $this->post(
            route('admin-config.update'),
            ['_token' => csrf_token(), 'storage_path' => $new]
        )->assertSessionHas('message', 'Storage path updated successfully');

        $this->assertSame(0, Favorite::count());
        $this->assertSame(0, LocalFile::where('filename', 'a.txt')->count());
        @rmdir($new . '/' . CONTENT_SUBDIR);
        @rmdir($new . '/' . THUMBS_SUBDIR);
        @rmdir($new);
    }
}
