<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Tests\Feature\BaseFeatureTest;

class FolderRenameManyItemsTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public function test_renaming_a_folder_with_more_than_100_items_moves_every_row(): void
    {
        $names = [];
        for ($i = 0; $i < 250; $i++) {
            $names[] = sprintf('big/f%03d.txt', $i);
        }
        $this->uploadMultipleFiles('', $names);
        $folder = LocalFile::where('filename', 'big')->where('is_dir', 1)->firstOrFail();

        $this->post(route('drive.rename'), [
            '_token' => csrf_token(),
            'id' => $folder->id,
            'filename' => 'big2',
        ])->assertSessionHas('status', true);

        $this->assertSame(0, LocalFile::where('public_path', 'big')->count());
        $this->assertSame(250, LocalFile::where('public_path', 'big2')->count());
        $this->assertSame(250, LocalFile::filesForDrive('big2')->count());
    }
}
