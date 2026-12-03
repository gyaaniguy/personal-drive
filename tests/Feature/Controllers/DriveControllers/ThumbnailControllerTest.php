<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Http\Controllers\DriveControllers\FileFetchController;
use App\Models\LocalFile;
use App\Services\LocalFileStatsService;
use App\Services\ShareAuthorizationService;
use App\Services\ThumbnailService;
use App\Services\UploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\BaseFeatureTest;

class ThumbnailControllerTest extends BaseFeatureTest
{
    use RefreshDatabase;

    private $fileName = 'pic.png';

    private $videoFileName = 'vid.mp4';

    public function test_update_thumb_fail()
    {
        $response = $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [(string) Str::ulid()],
            ]
        );
        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', 'No thumbnails generated. No valid files found');
    }

    public function test_update_thumb_rejects_more_than_fifteen_files()
    {
        $response = $this->post('/gen-thumbs', [
            '_token' => csrf_token(),
            'ids' => array_map(
                fn () => (string) Str::ulid(),
                range(1, 16)
            ),
        ]);

        $response->assertSessionHasErrors('ids');
    }

    public function test_get_thumb_fail()
    {
        $response = $this->get(route('drive.get-thumb', ['id' => (string) Str::ulid()]));
        $response->assertStatus(302);
        $response->assertRedirect(
            route(
                'rejected', [
                    'message' => 'Could not find file to send',
                ]
            )
        );
    }

    public function test_get_thumb_success()
    {
        $id = LocalFile::getByName($this->fileName)->id;
        $response = $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$id],
            ]
        );
        $response->assertRedirect(route('drive'));
        $mock = Mockery::mock(
            FileFetchController::class.'[streamFile]', [
                app(LocalFileStatsService::class),
                app(ThumbnailService::class),
                app(ShareAuthorizationService::class),
            ]
        );

        $mock->shouldReceive('streamFile')
            ->once()
            ->withAnyArgs();

        $this->app->instance(FileFetchController::class, $mock);

        $this->get(route('drive.get-thumb', ['id' => $id]));
    }

    public function test_get_thumb_no_has_thumbnail()
    {
        $res = $this->post(
            '/resync', [
                '_token' => csrf_token(),
            ]
        );

        $response = $this->get(route('drive.get-thumb', ['id' => LocalFile::getByName($this->fileName)]));
        $response->assertRedirect(
            route(
                'rejected', [
                    'message' => 'Could not find thumbnail. Try Resync in settings',
                ]
            )
        );
    }

    public function test_thumbnail_follows_file_after_rename()
    {
        $file = LocalFile::getByName($this->fileName);
        $id = $file->id;

        $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$id],
            ]
        )->assertRedirect(route('drive'));

        $thumbnailService = app(ThumbnailService::class);
        $this->assertFileExists($thumbnailService->getFullFileThumbnailPath($file));

        $this->post(
            route('drive.rename'), [
                '_token' => csrf_token(),
                'id' => $id,
                'filename' => 'renamed.png',
            ]
        )->assertSessionHas('status', true);

        $renamed = LocalFile::getById($id);
        $this->assertFileExists($thumbnailService->getFullFileThumbnailPath($renamed));

        $mock = Mockery::mock(
            FileFetchController::class.'[streamFile]', [
                app(LocalFileStatsService::class),
                app(ThumbnailService::class),
                app(ShareAuthorizationService::class),
            ]
        );
        $mock->shouldReceive('streamFile')->once()->withAnyArgs();
        $this->app->instance(FileFetchController::class, $mock);

        $this->get(route('drive.get-thumb', ['id' => $id]));
    }

    public function test_get_thumb_self_heals_when_thumbnail_missing_at_id_path()
    {
        $id = LocalFile::getByName($this->fileName)->id;

        $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$id],
            ]
        )->assertRedirect(route('drive'));
        $this->assertDatabaseHas('local_files', ['id' => $id, 'has_thumbnail' => 1]);

        // Emulate an install whose thumbnail still lives at the old path-keyed
        // location: the id-keyed path has nothing on disk.
        $thumbnailPath = app(ThumbnailService::class)
            ->getFullFileThumbnailPath(LocalFile::getById($id));
        @unlink($thumbnailPath);
        $this->assertFileDoesNotExist($thumbnailPath);

        $response = $this->get(route('drive.get-thumb', ['id' => $id]));
        $response->assertRedirect(
            route('rejected', ['message' => 'Could not find thumbnail. Try Resync in settings'])
        );

        // Flag cleared so the client regenerates it without a manual Re Sync.
        $this->assertDatabaseHas('local_files', ['id' => $id, 'has_thumbnail' => 0]);
    }

    public function test_overwrite_resets_has_thumbnail_so_the_client_regenerates()
    {
        $id = LocalFile::getByName($this->fileName)->id;

        $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$id],
            ]
        )->assertRedirect(route('drive'));
        $this->assertDatabaseHas('local_files', ['id' => $id, 'has_thumbnail' => 1]);

        // Replace the file in place via the stateless API path (overwrite=1, no temp).
        app(UploadService::class)->upload(
            [UploadedFile::fake()->image($this->fileName)],
            '',
            useTempForConflicts: false,
            swallowErrors: true,
            overwrite: true,
        );

        // Same id, so the id-keyed thumbnail would otherwise show the old content
        // forever; the flag must be cleared so the client regenerates it.
        $this->assertDatabaseHas('local_files', ['id' => $id, 'has_thumbnail' => 0]);
    }

    public function test_delete_removes_the_files_thumbnail_from_disk()
    {
        $id = LocalFile::getByName($this->fileName)->id;

        $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$id],
            ]
        )->assertRedirect(route('drive'));

        $thumbnailPath = app(ThumbnailService::class)
            ->getFullFileThumbnailPath(LocalFile::getById($id));
        $this->assertFileExists($thumbnailPath);

        $this->post(
            route('drive.delete-files'), [
                '_token' => csrf_token(),
                'fileList' => [$id],
            ]
        )->assertSessionHas('status', true);

        $this->assertFileDoesNotExist($thumbnailPath);
    }

    public function test_gen_thumbs_skips_a_broken_video_and_flags_only_written_thumbnails()
    {
        $this->postUpload([
            UploadedFile::fake()->createWithContent('broken.mp4', $this->brokenVideoBytes('v1')),
            UploadedFile::fake()->image('after.png'),
        ], '');
        $picId = LocalFile::getByName($this->fileName)->id;
        $videoId = LocalFile::getByName('broken.mp4')->id;
        $afterId = LocalFile::getByName('after.png')->id;
        $this->assertDatabaseHas('local_files', ['id' => $videoId, 'file_type' => 'video']);

        $this->post(
            '/gen-thumbs', [
                '_token' => csrf_token(),
                'ids' => [$picId, $videoId, $afterId],
            ]
        )->assertRedirect(route('drive'));

        $thumbnailService = app(ThumbnailService::class);
        foreach ([$picId, $afterId] as $id) {
            $this->assertDatabaseHas('local_files', ['id' => $id, 'has_thumbnail' => 1]);
            $this->assertFileExists($thumbnailService->getFullFileThumbnailPath(LocalFile::getById($id)));
        }
        $this->assertDatabaseHas('local_files', ['id' => $videoId, 'has_thumbnail' => 0]);
    }

    public function test_replace_moves_every_file_when_a_video_thumbnail_fails()
    {
        $this->postUpload([
            UploadedFile::fake()->createWithContent('broken.mp4', $this->brokenVideoBytes('v1')),
            UploadedFile::fake()->createWithContent('z.txt', 'OLD'),
        ], '');
        // The old video had a thumbnail; the new content cannot produce one.
        $video = LocalFile::getByName('broken.mp4');
        $video->has_thumbnail = true;
        $video->save();

        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [
                UploadedFile::fake()->createWithContent('broken.mp4', $this->brokenVideoBytes('v2')),
                UploadedFile::fake()->createWithContent('z.txt', 'NEW-CONTENT'),
            ],
            'path' => '',
        ])->assertSessionHas('message', 'Duplicates Detected');

        $this->post(route('drive.abort-replace'), ['_token' => csrf_token(), 'action' => 'overwrite'])
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: 2');

        $this->assertSame($this->brokenVideoBytes('v2'), Storage::disk('local')->get(CONTENT_SUBDIR . '/broken.mp4'));
        $this->assertSame('NEW-CONTENT', Storage::disk('local')->get(CONTENT_SUBDIR . '/z.txt'));
        $this->assertDatabaseHas('local_files', ['id' => $video->id, 'has_thumbnail' => 0]);
    }

    /**
     * An MP4 header (detected as video/mp4) with no playable stream behind it.
     */
    private function brokenVideoBytes(string $tail): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64) . $tail;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->uploadImage($this->fileName);
    }
}
