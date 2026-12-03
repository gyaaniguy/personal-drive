<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class AdminAccessAfterOpeningShareTest extends BaseFeatureTest
{
    private LocalFile $otherFile;
    private LocalFile $sharedFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload(
            [
                UploadedFile::fake()->createWithContent('shared.txt', 'shared'),
                UploadedFile::fake()->createWithContent('other.txt', 'other'),
            ],
            ''
        );
        $this->sharedFile = LocalFile::where('filename', 'shared.txt')->firstOrFail();
        $this->otherFile = LocalFile::where('filename', 'other.txt')->firstOrFail();

        $this->createShare([$this->sharedFile->id], '', -1, 'myshare')->assertSessionHas('status', true);
    }

    public function test_admin_can_fetch_any_file_after_opening_a_share_link(): void
    {
        $this->get('/shared/myshare')->assertOk();
        $this->assertAuthenticated();

        $this->get(route('drive.fetch-file', ['id' => $this->otherFile->id]))->assertOk();
    }

    public function test_admin_can_download_any_file_after_opening_a_share_link(): void
    {
        $this->get('/shared/myshare')->assertOk();
        $this->assertAuthenticated();

        $this->post('/download-files', ['_token' => csrf_token(), 'fileList' => [$this->otherFile->id]])
            ->assertOk()
            ->assertDownload('other.txt');
    }

    public function test_admin_thumbnail_request_is_not_checked_as_guest_after_opening_a_share_link(): void
    {
        $this->get('/shared/myshare')->assertOk();
        $this->assertAuthenticated();

        // other.txt has no thumbnail. Reaching the "no thumbnail" error proves
        // the guest share check did not reject the request first.
        $this->get(route('drive.get-thumb', ['id' => $this->otherFile->id]))
            ->assertRedirect(route('rejected', ['message' => 'Could not find thumbnail. Try Resync in settings']));
    }

    public function test_admin_without_session_share_id_can_fetch_any_file(): void
    {
        $this->assertAuthenticated();

        $this->get(route('drive.fetch-file', ['id' => $this->otherFile->id]))->assertOk();
    }

    public function test_guest_still_cannot_fetch_a_file_outside_the_share(): void
    {
        $this->logout();
        $this->assertGuest();
        $this->get('/shared/myshare')->assertOk();

        $this->get(route('drive.fetch-file', ['id' => $this->otherFile->id, 'slug' => 'myshare']))
            ->assertRedirect(route('rejected', ['message' => 'Could not find file to send']));
    }

    public function test_guest_can_still_fetch_a_file_inside_the_share(): void
    {
        $this->logout();
        $this->assertGuest();
        $this->get('/shared/myshare')->assertOk();

        $this->get(route('drive.fetch-file', ['id' => $this->sharedFile->id, 'slug' => 'myshare']))->assertOk();
    }

    public function test_guest_without_share_is_rejected(): void
    {
        $this->logout();
        $this->assertGuest();

        $this->get(route('drive.fetch-file', ['id' => $this->sharedFile->id]))->assertRedirect();
    }

    public function test_guest_still_cannot_download_a_file_outside_the_share(): void
    {
        $this->logout();
        $this->assertGuest();

        $this->post('/download-files', ['_token' => csrf_token(), 'slug' => 'myshare', 'fileList' => [$this->otherFile->id]])
            ->assertExactJson(['status' => false, 'message' => 'Error: authorization issue']);
    }
}
