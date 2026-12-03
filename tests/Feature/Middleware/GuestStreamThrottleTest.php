<?php

namespace Tests\Feature\Middleware;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class GuestStreamThrottleTest extends BaseFeatureTest
{
    private const THROTTLED_MESSAGE = 'Too Many requests. Please try again later';

    private LocalFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload([UploadedFile::fake()->createWithContent('note.txt', 'hello')], '');
        $this->file = LocalFile::where('filename', 'note.txt')->firstOrFail();
        $this->createShare([$this->file->id], '', -1, 'pubshare')->assertSessionHas('status', true);
    }

    public function test_guest_fetch_file_is_throttled_after_sixty_attempts(): void
    {
        $this->logout();
        $this->assertGuest();
        $url = route('drive.fetch-file', ['id' => $this->file->id, 'slug' => 'pubshare']);

        for ($i = 0; $i < 60; $i++) {
            $this->get($url)->assertOk();
        }

        $this->get($url)->assertRedirect(route('rejected', ['message' => self::THROTTLED_MESSAGE]));
    }

    public function test_guest_download_files_is_throttled_after_sixty_attempts(): void
    {
        $this->logout();
        $this->assertGuest();
        $payload = ['_token' => csrf_token(), 'slug' => 'pubshare', 'fileList' => [$this->file->id]];

        for ($i = 0; $i < 60; $i++) {
            $this->post('/download-files', $payload)->assertOk();
        }

        $this->post('/download-files', $payload)
            ->assertRedirect(route('rejected', ['message' => self::THROTTLED_MESSAGE]));
    }

    public function test_logged_in_admin_fetch_file_is_not_throttled(): void
    {
        $this->assertAuthenticated();
        $url = route('drive.fetch-file', ['id' => $this->file->id]);

        for ($i = 0; $i < 61; $i++) {
            $this->get($url)->assertOk();
        }
    }

    public function test_logged_in_admin_download_files_is_not_throttled(): void
    {
        $this->assertAuthenticated();
        $payload = ['_token' => csrf_token(), 'fileList' => [$this->file->id]];

        for ($i = 0; $i < 61; $i++) {
            $this->post('/download-files', $payload)->assertOk();
        }
    }
}
