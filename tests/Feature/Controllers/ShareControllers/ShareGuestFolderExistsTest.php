<?php

namespace Tests\Feature\Controllers\ShareControllers;

use App\Models\LocalFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\BaseFeatureTest;

/**
 * The guest page says "This folder does not exist" when folderExists is
 * false. An empty shared folder exists; only a path that matches no shared
 * folder does not.
 */
class ShareGuestFolderExistsTest extends BaseFeatureTest
{
    private string $slug = 'folder-exists';

    public function test_share_root_exists(): void
    {
        $this->get('/shared/' . $this->slug)->assertOk()->assertInertia(
            fn ($page) => $page->component('Drive/ShareFilesGuestHome')->where('folderExists', true)
        );
    }

    public function test_shared_folder_and_its_subfolder_exist(): void
    {
        foreach (['foo', 'foo/bar'] as $path) {
            $this->get('/shared/' . $this->slug . '/' . $path)->assertOk()->assertInertia(
                fn ($page) => $page->where('folderExists', true)->has('files')
            );
        }
    }

    public function test_empty_shared_subfolder_exists(): void
    {
        $foo = LocalFile::where('filename', 'foo')->where('public_path', '')->firstOrFail();
        mkdir($foo->getPrivatePathNameForFile() . DIRECTORY_SEPARATOR . 'empty');

        $this->get('/shared/' . $this->slug . '/foo/empty')->assertOk()->assertInertia(
            fn ($page) => $page->where('folderExists', true)->count('files', 0)
        );
    }

    public function test_path_matching_no_shared_folder_does_not_exist(): void
    {
        foreach (['foo1', 'bar', 'foo/nope', 'foo/b.txt'] as $path) {
            $this->get('/shared/' . $this->slug . '/' . $path)->assertOk()->assertInertia(
                fn ($page) => $page->where('folderExists', false)->count('files', 0)
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->uploadMultipleFiles();
        $foo = LocalFile::where('filename', 'foo')->where('public_path', '')->firstOrFail();
        $this->createShare([$foo->id], 'password', 7, $this->slug);
        $this->logout();
        $this->postCheckPassword($this->slug, 'password');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Storage::disk('local')->deleteDirectory('');
        parent::tearDown();
    }
}
