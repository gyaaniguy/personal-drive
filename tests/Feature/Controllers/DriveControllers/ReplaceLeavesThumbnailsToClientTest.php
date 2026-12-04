<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use App\Services\ThumbnailService;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

/**
 * "Replace with uploaded" handles every staged file in one request, so it must
 * not build thumbnails: a large batch of photos would run past PHP's time
 * limit and stop half-done. It flags the replaced photos instead and the
 * browser asks for the thumbnails in small /gen-thumbs batches.
 */
class ReplaceLeavesThumbnailsToClientTest extends BaseFeatureTest
{
    private const PHOTOS = ['a.png', 'b.png', 'c.png'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->postUpload($this->photos(), '');
    }

    public function test_replace_builds_no_thumbnails_inside_the_request(): void
    {
        $this->replaceAllPhotos();

        $thumbnailService = app(ThumbnailService::class);
        foreach (self::PHOTOS as $name) {
            $photo = LocalFile::getByName($name);
            $this->assertFileDoesNotExist($thumbnailService->getFullFileThumbnailPath($photo));
            $this->assertDatabaseHas('local_files', ['id' => $photo->id, 'has_thumbnail' => 0]);
        }
    }

    public function test_replaced_photos_are_flagged_and_the_next_thumbnail_batch_rebuilds_them(): void
    {
        $ids = array_map(fn (string $name) => LocalFile::getByName($name)->id, self::PHOTOS);
        $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => $ids])->assertRedirect(route('drive'));
        $this->assertSame(count($ids), LocalFile::where('has_thumbnail', 1)->count());

        $this->replaceAllPhotos();

        // The old thumbnails show the old photos: flagged so the browser asks again.
        $this->assertSame(0, LocalFile::where('has_thumbnail', 1)->count());

        $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => $ids])->assertRedirect(route('drive'));
        $this->assertSame(count($ids), LocalFile::where('has_thumbnail', 1)->count());
    }

    private function replaceAllPhotos(): void
    {
        $this->post(route('drive.upload'), ['_token' => csrf_token(), 'files' => $this->photos(), 'path' => ''])
            ->assertSessionHas('message', 'Duplicates Detected');

        $this->post(route('drive.abort-replace'), ['_token' => csrf_token(), 'action' => 'overwrite'])
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: ' . count(self::PHOTOS));
    }

    /**
     * @return array<UploadedFile>
     */
    private function photos(): array
    {
        return array_map(fn (string $name) => UploadedFile::fake()->image($name, 64, 48), self::PHOTOS);
    }
}
