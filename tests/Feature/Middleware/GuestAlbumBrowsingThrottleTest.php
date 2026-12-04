<?php

namespace Tests\Feature\Middleware;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

/**
 * A share guest who browses a photo album loads one thumbnail per photo.
 * That must not use up the budget for previews and downloads.
 */
class GuestAlbumBrowsingThrottleTest extends BaseFeatureTest
{
    private const THROTTLED_MESSAGE = 'Too Many requests. Please try again later';

    /**
     * Shares a folder of $count small photos (with thumbnails) as slug "trip".
     *
     * @return list<string> photo ids
     */
    private function sharedAlbum(int $count): array
    {
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $images = [];
        for ($i = 1; $i <= $count; $i++) {
            $images[] = UploadedFile::fake()->image("album/p$i.jpg", 20, 20);
        }
        $this->postUpload($images, '');
        $ids = LocalFile::where('public_path', 'album')->orderBy('filename')->pluck('id')->all();
        foreach (array_chunk($ids, 15) as $chunk) {
            $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => $chunk, 'path' => '/drive/album']);
        }
        $this->assertSame($count, LocalFile::whereIn('id', $ids)->where('has_thumbnail', 1)->count());
        $folder = LocalFile::where('filename', 'album')->firstOrFail();
        $this->createShare([$folder->id], '', -1, 'trip')->assertSessionHas('status', true);
        $this->logout();
        $this->assertGuest();

        return $ids;
    }

    public function test_guest_can_keep_browsing_after_viewing_forty_thumbnails_and_twenty_photos(): void
    {
        $ids = $this->sharedAlbum(40);

        foreach ($ids as $id) {
            $this->get("/fetch-thumb/$id/trip")->assertOk();
        }
        foreach (array_slice($ids, 0, 20) as $id) {
            $this->get("/fetch-file/$id/trip")->assertOk();
        }

        $this->get("/fetch-thumb/{$ids[0]}/trip")->assertOk();
        $this->get("/fetch-file/{$ids[25]}/trip")->assertOk();
        $this->post('/download-files', ['_token' => csrf_token(), 'slug' => 'trip', 'fileList' => [$ids[0]]])
            ->assertOk()
            ->assertHeader('Content-Disposition');
    }

    public function test_guest_can_load_every_thumbnail_of_a_310_photo_album(): void
    {
        $ids = $this->sharedAlbum(310);

        foreach ($ids as $n => $id) {
            if ($n > 0 && $n % 60 === 0) {
                $this->travel(61)->seconds();
            }
            $this->get("/fetch-thumb/$id/trip")->assertOk();
        }

        // Thumbnails did not use up the budget for opening photos.
        $this->get("/fetch-file/{$ids[0]}/trip")->assertOk();
    }

    public function test_guest_thumbnails_are_still_rate_limited(): void
    {
        $ids = $this->sharedAlbum(1);
        $url = "/fetch-thumb/{$ids[0]}/trip";

        for ($i = 0; $i < 600; $i++) {
            $this->get($url)->assertOk();
        }

        $this->get($url)->assertRedirect(route('rejected', ['message' => self::THROTTLED_MESSAGE]));
    }
}
