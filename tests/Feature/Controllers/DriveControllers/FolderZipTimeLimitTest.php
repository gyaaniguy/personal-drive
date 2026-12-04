<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;
use ZipArchive;

/**
 * A folder download must not be cut off by PHP's per-request time limit:
 * the zip is compressed while it is streamed, after "200 OK" has been sent.
 */
class FolderZipTimeLimitTest extends BaseFeatureTest
{
    private string $originalTimeLimit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalTimeLimit = (string) ini_get('max_execution_time');
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    protected function tearDown(): void
    {
        set_time_limit((int) $this->originalTimeLimit);
        parent::tearDown();
    }

    public function test_streaming_a_folder_zip_is_not_bound_by_the_request_time_limit(): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('docs/a.txt', 'aaa')],
            'path' => '',
        ])->assertSessionHas('status', true);
        $folderId = LocalFile::where('filename', 'docs')->where('is_dir', true)->firstOrFail()->id;

        // The web SAPI default (Apache / php-fpm, Docker image).
        set_time_limit(30);

        $response = $this->post('/download-files', ['_token' => csrf_token(), 'fileList' => [$folderId]]);
        $response->assertOk();
        $zipBytes = $response->streamedContent();

        $this->assertSame(
            '0',
            (string) ini_get('max_execution_time'),
            'The zip stream still runs under the 30 s time limit, so a large folder is cut off mid-download.'
        );

        $archivePath = tempnam(sys_get_temp_dir(), 'download-zip-');
        $this->assertNotFalse($archivePath);
        file_put_contents($archivePath, $zipBytes);
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($archivePath) === true);
        $this->assertSame('aaa', $archive->getFromName('docs/a.txt'));
        $archive->close();
        unlink($archivePath);
    }
}
