<?php

namespace Tests\Feature\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class UploadIntoNewFolderPathTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    private function webUpload(string $path): void
    {
        $this->post(
            route('drive.upload'),
            [
                '_token' => csrf_token(),
                'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
                'path' => $path,
            ]
        )->assertSessionHas('status', true);
    }

    public function test_web_upload_into_a_new_folder_path_indexes_that_folder(): void
    {
        $this->webUpload('newdir');

        $this->assertDatabaseHas('local_files', ['filename' => 'n.txt', 'public_path' => 'newdir']);
        $this->assertDatabaseHas('local_files', ['filename' => 'newdir', 'public_path' => '', 'is_dir' => 1]);
    }

    public function test_api_upload_into_a_new_folder_path_indexes_that_folder(): void
    {
        $this->actingAs(User::firstOrFail(), 'sanctum')->post(
            '/api/v1/files/upload',
            ['files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')], 'path' => 'newdir'],
            ['Accept' => 'application/json']
        )->assertOk();

        $this->assertDatabaseHas('local_files', ['filename' => 'n.txt', 'public_path' => 'newdir']);
        $this->assertDatabaseHas('local_files', ['filename' => 'newdir', 'public_path' => '', 'is_dir' => 1]);
    }

    public function test_nested_new_path_indexes_every_missing_folder(): void
    {
        $this->webUpload('a/b/c');

        $this->assertDatabaseHas('local_files', ['filename' => 'n.txt', 'public_path' => 'a/b/c']);
        $this->assertDatabaseHas('local_files', ['filename' => 'a', 'public_path' => '', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'b', 'public_path' => 'a', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'c', 'public_path' => 'a/b', 'is_dir' => 1]);
    }

    public function test_existing_folder_is_not_duplicated(): void
    {
        $this->webUpload('newdir');
        $this->webUpload('newdir');

        $this->assertSame(1, \App\Models\LocalFile::where('filename', 'newdir')->where('public_path', '')->count());
    }

    public function test_no_ghost_row_when_folder_was_never_created_on_disk(): void
    {
        $this->actingAs(User::firstOrFail());
        $method = new \ReflectionMethod(\App\Services\UploadService::class, 'indexMissingFolders');
        $method->invoke(app(\App\Services\UploadService::class), 'ghost/dir');

        $this->assertSame(0, \App\Models\LocalFile::where('is_dir', 1)->count());
    }

    public function test_root_upload_adds_no_folder_rows(): void
    {
        $this->webUpload('');

        $this->assertDatabaseHas('local_files', ['filename' => 'n.txt', 'public_path' => '']);
        $this->assertSame(0, \App\Models\LocalFile::where('is_dir', 1)->count());
    }
}
