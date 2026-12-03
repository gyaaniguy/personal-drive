<?php

namespace Tests\Feature\Controllers\ShareControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class ShareAfterRenameOrMoveTest extends BaseFeatureTest
{
    private LocalFile $docs;

    private LocalFile $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload(
            [
                UploadedFile::fake()->createWithContent('docs/reports/q1.txt', 'q1'),
                UploadedFile::fake()->createWithContent('archive/keep.txt', 'keep'),
            ],
            ''
        );
        $this->docs = LocalFile::where('filename', 'docs')->where('public_path', '')->firstOrFail();
        $this->reports = LocalFile::where('filename', 'reports')->where('public_path', 'docs')->firstOrFail();

        // The share holds the folder docs/reports.
        $this->createShare([$this->reports->id], '', -1, 'rep')->assertSessionHas('status', true);
    }

    public function test_guest_sees_the_share_when_nothing_was_renamed(): void
    {
        $this->logout();

        $this->assertGuestSeesTheShare();
    }

    public function test_guest_sees_the_share_after_a_parent_folder_is_renamed(): void
    {
        $this->post(
            route('drive.rename'),
            ['_token' => csrf_token(), 'id' => $this->docs->id, 'filename' => 'documents']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->assertGuestSeesTheShare();
    }

    public function test_guest_sees_the_share_after_the_shared_folder_is_moved(): void
    {
        $this->post(
            route('drive.move-files'),
            ['_token' => csrf_token(), 'fileList' => [$this->reports->id], 'path' => 'archive']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->assertGuestSeesTheShare();
    }

    public function test_guest_cannot_see_files_outside_the_share_after_move_into_sibling_folder(): void
    {
        $this->post(
            route('drive.move-files'),
            ['_token' => csrf_token(), 'fileList' => [$this->reports->id], 'path' => 'archive']
        )->assertSessionHas('status', true);
        $this->logout();

        // archive/keep.txt now sits next to the shared folder but is not shared.
        foreach (['/shared/rep', '/shared/rep/reports'] as $url) {
            $this->get($url)->assertOk()->assertInertia(
                fn($page) => $page
                    ->component('Drive/ShareFilesGuestHome')
                    ->has('files', 1)
                    ->where('files.0.filename', fn($name) => $name !== 'keep.txt')
            );
        }
        $this->assertGuestGetsNoFiles('/shared/rep/keep.txt');
        $this->assertGuestGetsNoFiles('/shared/rep/archive');
    }

    public function test_guest_cannot_see_parent_or_sibling_folders_after_rename(): void
    {
        $this->post(
            route('drive.rename'),
            ['_token' => csrf_token(), 'id' => $this->docs->id, 'filename' => 'documents']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->assertGuestGetsNoFiles('/shared/rep/archive');
        $this->assertGuestGetsNoFiles('/shared/rep/documents');
        $this->assertGuestGetsNoFiles('/shared/rep/docs');
    }

    public function test_guest_does_not_see_files_added_next_to_the_shared_folder_after_move(): void
    {
        $this->postUpload([UploadedFile::fake()->createWithContent('docs/secret.txt', 'secret')], '');
        $this->post(
            route('drive.move-files'),
            ['_token' => csrf_token(), 'fileList' => [$this->reports->id], 'path' => 'archive']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->get('/shared/rep')->assertOk()->assertInertia(
            fn($page) => $page->has('files', 1)->where('files.0.filename', 'reports')
        );
        $this->assertGuestGetsNoFiles('/shared/rep/secret.txt');
    }

    public function test_guest_sees_the_share_after_the_shared_folder_itself_is_renamed(): void
    {
        $this->post(
            route('drive.rename'),
            ['_token' => csrf_token(), 'id' => $this->reports->id, 'filename' => 'reports2']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->get('/shared/rep')->assertOk()->assertInertia(
            fn($page) => $page->has('files', 1)
                ->where('files.0.filename', 'reports2')
                ->where('files.0.public_path', '/')
        );
        $this->get('/shared/rep/reports2')->assertOk()->assertInertia(
            fn($page) => $page->has('files', 1)
                ->where('files.0.filename', 'q1.txt')
                ->where('files.0.public_path', '/reports2/')
        );
        $this->assertGuestGetsNoFiles('/shared/rep/reports');
    }

    private function assertGuestGetsNoFiles(string $url): void
    {
        $response = $this->get($url);
        if ($response->status() !== 200) {
            $this->assertNotEquals(500, $response->status());
            return;
        }
        $response->assertInertia(fn($page) => $page->has('files', 0));
    }

    private function assertGuestSeesTheShare(): void
    {
        $this->assertGuest();

        $this->get('/shared/rep')->assertOk()->assertInertia(
            fn($page) => $page
                ->component('Drive/ShareFilesGuestHome')
                ->has('files', 1)
                ->where('files.0.filename', 'reports')
                ->where('files.0.public_path', '/')
        );

        $this->get('/shared/rep/reports')->assertOk()->assertInertia(
            fn($page) => $page
                ->component('Drive/ShareFilesGuestHome')
                ->has('files', 1)
                ->where('files.0.filename', 'q1.txt')
                ->where('files.0.public_path', '/reports/')
        );
    }
}
