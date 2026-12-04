<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;
use ZipArchive;

/**
 * One entry inside a folder that cannot be read (dangling symlink, no read
 * permission) must not block the download of the rest of the folder.
 */
class FolderDownloadSkipsUnreadableEntriesTest extends BaseFeatureTest
{
    private LocalFile $folder;

    private string $folderPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [
                UploadedFile::fake()->createWithContent('proj/a.txt', 'A'),
                UploadedFile::fake()->createWithContent('proj/sub/b.txt', 'B'),
            ],
            'path' => '',
        ])->assertSessionHas('status', true);
        $this->folder = LocalFile::where('filename', 'proj')->where('public_path', '')->firstOrFail();
        $this->folderPath = $this->folder->getPrivatePathNameForFile();
    }

    protected function tearDown(): void
    {
        // Give permissions back so the fake disk can be deleted.
        @chmod($this->folderPath . '/locked.txt', 0644);
        @chmod($this->folderPath . '/sub', 0755);
        parent::tearDown();
    }

    public function test_dangling_symlink_is_left_out_of_the_folder_zip(): void
    {
        symlink('/nonexistent/target', $this->folderPath . '/broken-link');

        $this->assertSame(
            ['proj/a.txt' => 'A', 'proj/sub/b.txt' => 'B'],
            $this->zipContents($this->downloadFolder())
        );
    }

    public function test_unreadable_file_is_left_out_of_the_folder_zip(): void
    {
        $this->skipWhenRoot();
        file_put_contents($this->folderPath . '/locked.txt', 'secret');
        chmod($this->folderPath . '/locked.txt', 0000);

        $this->assertSame(
            ['proj/a.txt' => 'A', 'proj/sub/b.txt' => 'B'],
            $this->zipContents($this->downloadFolder())
        );
    }

    public function test_unreadable_subfolder_is_left_out_of_the_folder_zip(): void
    {
        $this->skipWhenRoot();
        chmod($this->folderPath . '/sub', 0000);

        $this->assertSame(
            ['proj/a.txt' => 'A'],
            $this->zipContents($this->downloadFolder())
        );
    }

    private function skipWhenRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod 000 does not stop root; run as a normal user.');
        }
    }

    private function downloadFolder(): TestResponse
    {
        return $this->post('/download-files', ['_token' => csrf_token(), 'fileList' => [$this->folder->id]]);
    }

    /**
     * @return array<string, string> entry name => content, sorted by name
     */
    private function zipContents(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertSame(
            'application/zip',
            $response->headers->get('Content-Type'),
            'The folder download failed: ' . $response->getContent()
        );

        $archivePath = tempnam(sys_get_temp_dir(), 'download-zip-');
        $this->assertNotFalse($archivePath);
        file_put_contents($archivePath, $response->streamedContent());
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($archivePath) === true);

        $contents = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = (string) $archive->getNameIndex($i);
            $contents[$name] = (string) $archive->getFromIndex($i);
        }
        $archive->close();
        unlink($archivePath);
        ksort($contents);

        return $contents;
    }
}
