<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

class FetchCacheControlTest extends BaseFeatureTest
{
    use RefreshDatabase;

    private LocalFile $image;

    public function test_admin_fetch_file_is_private_and_revalidated()
    {
        $response = $this->get(route('drive.fetch-file', ['id' => $this->image->id, 'v' => 1]));

        $response->assertOk();
        $this->assertPrivateNoCache($response);
        $this->assertSame(
            file_get_contents($this->image->getPrivatePathNameForFile()),
            $this->sentBody($response)
        );
    }

    public function test_admin_fetch_thumb_is_private_and_revalidated()
    {
        $response = $this->get(route('drive.get-thumb', ['id' => $this->image->id, 'v' => 1]));

        $response->assertOk();
        $this->assertPrivateNoCache($response);
    }

    public function test_guest_share_fetch_file_and_thumb_are_private_and_revalidated()
    {
        $this->createShare([$this->image->id], '', -1, 'cacheshare')->assertSessionHas('status', true);
        $this->logout();
        $this->assertGuest();

        $file = $this->get(route('drive.fetch-file', ['id' => $this->image->id, 'slug' => 'cacheshare']));
        $file->assertOk();
        $this->assertPrivateNoCache($file);

        $thumb = $this->get(route('drive.get-thumb', ['id' => $this->image->id, 'slug' => 'cacheshare']));
        $thumb->assertOk();
        $this->assertPrivateNoCache($thumb);
    }

    public function test_video_range_request_still_returns_partial_content()
    {
        $this->postUpload([UploadedFile::fake()->createWithContent('clip.mp4', '0123456789abcdefghij')], '');
        $video = LocalFile::getByName('clip.mp4');
        $video->file_type = 'video';
        $video->save();

        $response = $this->get(route('drive.fetch-file', ['id' => $video->id]), ['Range' => 'bytes=5-9']);

        $response->assertStatus(206);
        $this->assertSame('bytes 5-9/20', $response->headers->get('Content-Range'));
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame('56789', $this->sentBody($response));
        $this->assertPrivateNoCache($response);
    }

    public function test_unchanged_file_revalidates_and_overwritten_file_is_sent_again()
    {
        $path = $this->image->getPrivatePathNameForFile();
        touch($path, time() - 60);
        clearstatcache();
        $url = route('drive.fetch-file', ['id' => $this->image->id]);

        $first = $this->get($url);
        $first->assertOk();
        $lastModified = $first->headers->get('Last-Modified');

        $this->get($url, ['If-Modified-Since' => $lastModified])->assertStatus(304);

        touch($path, time());
        clearstatcache();
        $this->get($url, ['If-Modified-Since' => $lastModified])->assertOk();
    }

    private function assertPrivateNoCache(TestResponse $response): void
    {
        $headers = $response->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'), 'Cache-Control must be private');
        $this->assertTrue($headers->hasCacheControlDirective('no-cache'), 'Cache-Control must force revalidation');
        $this->assertFalse($headers->hasCacheControlDirective('public'), 'Cache-Control must not be public');
        $this->assertFalse($headers->hasCacheControlDirective('max-age'));
        $this->assertNull($headers->get('Expires'));
        $this->assertNotNull($headers->get('Last-Modified'));
    }

    private function sentBody(TestResponse $response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->uploadImage('private.png');
        $this->image = LocalFile::getByName('private.png');
        $this->post('/gen-thumbs', ['_token' => csrf_token(), 'ids' => [$this->image->id]])
            ->assertRedirect(route('drive'));
        $this->image->refresh();
        $this->assertTrue((bool) $this->image->has_thumbnail);
    }
}
