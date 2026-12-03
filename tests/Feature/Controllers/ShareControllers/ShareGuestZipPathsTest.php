<?php

namespace Tests\Feature\Controllers\ShareControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;
use ZipArchive;

class ShareGuestZipPathsTest extends BaseFeatureTest
{
    private const FOLDER = 'clients/acme-lawsuit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload(
            [
                UploadedFile::fake()->createWithContent(self::FOLDER . '/a.txt', 'aaa'),
                UploadedFile::fake()->createWithContent(self::FOLDER . '/b.txt', 'bbb'),
                UploadedFile::fake()->createWithContent(self::FOLDER . '/x/readme.txt', 'x readme'),
                UploadedFile::fake()->createWithContent(self::FOLDER . '/y/readme.txt', 'y readme'),
            ],
            ''
        );
    }

    public function test_guest_zip_does_not_contain_parent_folder_names(): void
    {
        $fileIds = $this->idsOf(['a.txt', 'b.txt'], self::FOLDER);
        $this->createShare($fileIds, '', -1, 'two')->assertSessionHas('status', true);
        $this->logout();
        $this->assertGuest();

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'slug' => 'two', 'fileList' => $fileIds]);

        $response->assertOk();
        $this->assertSame(['a.txt', 'b.txt'], $this->zipEntryNames($response));
    }

    public function test_guest_zip_keeps_folders_below_the_common_folder(): void
    {
        $folder = LocalFile::where('filename', 'acme-lawsuit')->where('is_dir', true)->firstOrFail();
        $this->createShare([$folder->id], '', -1, 'folder')->assertSessionHas('status', true);
        $fileIds = [
            ...$this->idsOf(['readme.txt'], self::FOLDER . '/x'),
            ...$this->idsOf(['readme.txt'], self::FOLDER . '/y'),
        ];
        $this->logout();
        $this->assertGuest();

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'slug' => 'folder', 'fileList' => $fileIds]);

        $response->assertOk();
        $this->assertSame(['x/readme.txt', 'y/readme.txt'], $this->zipEntryNames($response));
    }

    public function test_admin_zip_keeps_full_paths(): void
    {
        $fileIds = $this->idsOf(['a.txt', 'b.txt'], self::FOLDER);

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'fileList' => $fileIds]);

        $response->assertOk();
        $this->assertSame(
            [self::FOLDER . '/a.txt', self::FOLDER . '/b.txt'],
            $this->zipEntryNames($response)
        );
    }

    public function test_admin_zip_keeps_full_paths_for_same_named_files(): void
    {
        $fileIds = [
            ...$this->idsOf(['readme.txt'], self::FOLDER . '/x'),
            ...$this->idsOf(['readme.txt'], self::FOLDER . '/y'),
        ];

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'fileList' => $fileIds]);

        $response->assertOk();
        $this->assertSame(
            [self::FOLDER . '/x/readme.txt', self::FOLDER . '/y/readme.txt'],
            $this->zipEntryNames($response)
        );
    }

    public function test_guest_zip_with_selected_folder_and_file_hides_parent_folders(): void
    {
        $root = LocalFile::where('filename', 'acme-lawsuit')->where('is_dir', true)->firstOrFail();
        $this->createShare([$root->id], '', -1, 'mixed')->assertSessionHas('status', true);
        $folderX = LocalFile::where('filename', 'x')->where('public_path', self::FOLDER)->where('is_dir', true)->firstOrFail();
        $fileIds = [$folderX->id, ...$this->idsOf(['a.txt'], self::FOLDER)];
        $this->logout();
        $this->assertGuest();

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'slug' => 'mixed', 'fileList' => $fileIds]);

        $response->assertOk();
        $this->assertSame(['a.txt', 'x/readme.txt'], $this->zipEntryNames($response));
    }

    /**
     * @param array<string> $filenames
     * @return array<string>
     */
    private function idsOf(array $filenames, string $publicPath): array
    {
        $ids = LocalFile::whereIn('filename', $filenames)
            ->where('public_path', $publicPath)
            ->pluck('id')
            ->all();
        $this->assertCount(count($filenames), $ids);

        return $ids;
    }

    /**
     * @return array<string>
     */
    private function zipEntryNames(TestResponse $response): array
    {
        $archivePath = tempnam(sys_get_temp_dir(), 'download-zip-');
        $this->assertNotFalse($archivePath);
        file_put_contents($archivePath, $response->streamedContent());

        $archive = new ZipArchive();
        $this->assertTrue($archive->open($archivePath) === true);
        $names = [];
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $names[] = $archive->getNameIndex($index);
        }
        $archive->close();
        unlink($archivePath);
        sort($names);

        return $names;
    }
}
