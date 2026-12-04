<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use App\Services\FileOperationsService;
use App\Services\PathService;
use App\Services\ThumbnailService;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

/**
 * PHP's bundled GD (the Docker image) takes the decoded bitmap from PHP's own
 * memory. A photo too large for memory_limit then ends /gen-thumbs with a
 * fatal error: a 500 page, and no file of the batch gets its thumbnail.
 * Such a photo must be skipped; the rest of the batch still gets thumbnails.
 */
class LargePhotoThumbnailBatchTest extends BaseFeatureTest
{
    private const MB = 1024 * 1024;

    private string $memoryLimit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memoryLimit = ini_get('memory_limit');
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        // Hosts with a system libgd keep bitmaps outside memory_limit; act like the bundled build.
        $this->app->bind(
            ThumbnailService::class,
            fn ($app) => new class ($app->make(PathService::class), $app->make(FileOperationsService::class)) extends ThumbnailService {
                protected function gdUsesPhpMemory(): bool
                {
                    return true;
                }
            }
        );
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        parent::tearDown();
    }

    public function test_a_photo_too_large_for_memory_does_not_break_the_rest_of_the_batch(): void
    {
        // 6000 x 4000 px decodes to 96 MB.
        $this->postUpload([
            UploadedFile::fake()->createWithContent('large.jpg', $this->jpeg(6000, 4000)),
            UploadedFile::fake()->createWithContent('small.jpg', $this->jpeg(400, 300)),
        ], '');
        $largeId = LocalFile::getByName('large.jpg')->id;
        $smallId = LocalFile::getByName('small.jpg')->id;

        $this->leaveFreeMemory(64 * self::MB);
        $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => [$largeId, $smallId]])
            ->assertRedirect(route('drive'));

        $this->assertDatabaseHas('local_files', ['id' => $smallId, 'has_thumbnail' => 1]);
        $this->assertFileExists(app(ThumbnailService::class)->getFullFileThumbnailPath(LocalFile::getById($smallId)));
        $this->assertDatabaseHas('local_files', ['id' => $largeId, 'has_thumbnail' => 0]);
    }

    public function test_a_rotated_photo_needing_two_bitmaps_is_skipped_when_only_one_fits(): void
    {
        // 4000 x 3000 px decodes to 48 MB; turning it upright makes a second copy.
        $jpeg = $this->jpeg(4000, 3000);
        $this->postUpload([
            UploadedFile::fake()->createWithContent('upright.jpg', $jpeg),
            UploadedFile::fake()->createWithContent('rotated.jpg', $this->withExifOrientation($jpeg, 6)),
        ], '');
        $uprightId = LocalFile::getByName('upright.jpg')->id;
        $rotatedId = LocalFile::getByName('rotated.jpg')->id;

        $this->leaveFreeMemory(72 * self::MB);
        $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => [$rotatedId, $uprightId]])
            ->assertRedirect(route('drive'));

        $this->assertDatabaseHas('local_files', ['id' => $uprightId, 'has_thumbnail' => 1]);
        $this->assertDatabaseHas('local_files', ['id' => $rotatedId, 'has_thumbnail' => 0]);
    }

    private function leaveFreeMemory(int $bytes): void
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + $bytes));
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);
        imagedestroy($image);

        return ob_get_clean();
    }

    /**
     * Adds a minimal EXIF block (one tag: Orientation) right after the JPEG start marker.
     */
    private function withExifOrientation(string $jpeg, int $orientation): string
    {
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }
}
