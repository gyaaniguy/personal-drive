<?php

namespace Tests\Feature\Controllers\DriveControllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\BaseFeatureTest;

/**
 * "Replace with uploaded" must move every staged file, including dotfiles,
 * files in dot-folders and files in VCS folders such as .git or CVS.
 */
class ReplaceHiddenFilesTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public static function stagedPaths(): array
    {
        return [
            'plain file' => ['notes.txt'],
            'dotfile' => ['.notes.txt'],
            'file in dot-folder' => ['.config/app.ini'],
            'file in .git' => ['.git/config'],
            'file in CVS' => ['CVS/Entries'],
        ];
    }

    #[DataProvider('stagedPaths')]
    public function test_overwrite_replaces_the_staged_file(string $clientPath): void
    {
        $this->upload($clientPath, 'OLD');
        $this->upload($clientPath, 'NEW-CONTENT')->assertSessionHas('message', 'Duplicates Detected');

        $this->post(route('drive.abort-replace'), ['_token' => csrf_token(), 'action' => 'overwrite'])
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: 1');

        $this->assertSame('NEW-CONTENT', Storage::disk('local')->get(CONTENT_SUBDIR . '/' . $clientPath));
    }

    private function upload(string $clientPath, string $content): TestResponse
    {
        return $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent($clientPath, $content)],
            'path' => '',
        ])->assertSessionHas('status', true);
    }
}
