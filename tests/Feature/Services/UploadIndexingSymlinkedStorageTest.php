<?php

namespace Tests\Feature\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

class UploadIndexingSymlinkedStorageTest extends BaseFeatureTest
{
    private string $link = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();

        // A real directory plus a symlink to it. The storage path is saved as
        // the symlink, so it differs from its realpath().
        $realDir = Storage::disk('local')->path('realstore');
        mkdir($realDir, 0777, true);
        $this->link = sys_get_temp_dir() . '/pd_storage_link_' . uniqid();
        symlink($realDir, $this->link);

        $this->get(route('admin-config', ['setupMode' => '1']));
        $this->post(route('admin-config.update'), ['_token' => csrf_token(), 'storage_path' => $this->link])
            ->assertSessionHas('status', true);
    }

    protected function tearDown(): void
    {
        if ($this->link !== '' && is_link($this->link)) {
            unlink($this->link);
        }
        parent::tearDown();
    }

    public function test_uploaded_file_is_indexed_when_storage_path_is_a_symlink(): void
    {
        $this->upload('x.txt')->assertSessionHas('status', true);

        $this->assertFileExists($this->link . '/' . CONTENT_SUBDIR . '/x.txt');
        $this->assertDatabaseHas('local_files', ['filename' => 'x.txt', 'public_path' => '', 'is_dir' => 0]);
    }

    public function test_uploaded_folder_tree_is_indexed_when_storage_path_is_a_symlink(): void
    {
        $this->upload('docs/sub/y.txt')->assertSessionHas('status', true);

        $this->assertFileExists($this->link . '/' . CONTENT_SUBDIR . '/docs/sub/y.txt');
        $this->assertDatabaseHas('local_files', ['filename' => 'docs', 'public_path' => '', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'sub', 'public_path' => 'docs', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'y.txt', 'public_path' => 'docs/sub', 'is_dir' => 0]);
    }

    private function upload(string $clientPath): TestResponse
    {
        return $this->post(
            route('drive.upload'),
            [
                '_token' => csrf_token(),
                'files' => [UploadedFile::fake()->createWithContent($clientPath, 'hello')],
                'path' => '',
            ]
        );
    }
}
