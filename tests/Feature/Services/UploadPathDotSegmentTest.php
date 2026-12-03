<?php

namespace Tests\Feature\Services;

use App\Models\LocalFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\BaseFeatureTest;

/**
 * A "." part in a drive path ("./docs", "docs/.", "/drive/.") names the same
 * folder as the path without it. It must never be indexed as a folder: a row
 * named "." points at its parent, so deleting it empties that parent.
 */
class UploadPathDotSegmentTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public static function dotPaths(): array
    {
        return [
            'leading dot' => ['./docs'],
            'trailing dot' => ['docs/.'],
            'dot inside drive path' => ['/drive/./docs'],
        ];
    }

    #[DataProvider('dotPaths')]
    public function test_web_upload_lands_in_the_named_folder(string $path): void
    {
        $this->webUpload('new.txt', $path);

        $this->assertNoDotRows();
        $this->assertDatabaseHas('local_files', ['filename' => 'docs', 'public_path' => '', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'new.txt', 'public_path' => 'docs']);
        Storage::disk('local')->assertExists(CONTENT_SUBDIR . '/docs/new.txt');
    }

    #[DataProvider('dotPaths')]
    public function test_api_upload_lands_in_the_named_folder(string $path): void
    {
        $this->actingAs(User::firstOrFail(), 'sanctum')->post(
            '/api/v1/files/upload',
            ['files' => [UploadedFile::fake()->createWithContent('new.txt', 'x')], 'path' => $path],
            ['Accept' => 'application/json']
        )->assertOk();

        $this->assertNoDotRows();
        $this->assertDatabaseHas('local_files', ['filename' => 'docs', 'public_path' => '', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'new.txt', 'public_path' => 'docs']);
    }

    public function test_drive_dot_path_uploads_into_the_root(): void
    {
        $this->webUpload('new.txt', '/drive/.');

        $this->assertNoDotRows();
        $this->assertDatabaseHas('local_files', ['filename' => 'new.txt', 'public_path' => '']);
        $this->assertSame(0, LocalFile::where('is_dir', 1)->count());
    }

    public function test_root_listing_after_a_dot_path_upload_shows_only_real_items(): void
    {
        $this->webUpload('keep.txt', '');
        $this->webUpload('old.txt', 'docs');
        $this->webUpload('new.txt', './docs');

        $listed = LocalFile::filesForDrive('')->pluck('filename')->sort()->values()->all();

        $this->assertSame(['docs', 'keep.txt'], $listed);
    }

    public function test_web_move_to_dot_moves_into_the_root(): void
    {
        $this->webUpload('m.txt', 'docs');

        $this->post(route('drive.move-files'), [
            '_token' => csrf_token(),
            'fileList' => [LocalFile::where('filename', 'm.txt')->firstOrFail()->id],
            'path' => '.',
        ])->assertSessionHas('status', true);

        $this->assertMovedIntoRoot();
    }

    public function test_api_move_to_dot_moves_into_the_root(): void
    {
        $this->webUpload('m.txt', 'docs');

        $this->actingAs(User::firstOrFail(), 'sanctum')->postJson('/api/v1/files/move', [
            'fileList' => [LocalFile::where('filename', 'm.txt')->firstOrFail()->id],
            'destination' => '.',
        ])->assertOk();

        $this->assertMovedIntoRoot();
    }

    private function webUpload(string $name, string $path): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent($name, 'x')],
            'path' => $path,
        ])->assertSessionHas('status', true);
    }

    private function assertNoDotRows(): void
    {
        $this->assertSame(0, LocalFile::where('filename', '.')->count());
        $this->assertSame(0, LocalFile::where('public_path', '.')->orWhere('public_path', 'like', './%')->count());
    }

    private function assertMovedIntoRoot(): void
    {
        $rows = LocalFile::orderBy('public_path')->orderBy('filename')->get()
            ->map(fn (LocalFile $file) => $file->public_path . '|' . $file->filename)
            ->all();

        $this->assertSame(['|docs', '|m.txt'], $rows);
        Storage::disk('local')->assertExists(CONTENT_SUBDIR . '/m.txt');
        Storage::disk('local')->assertMissing(CONTENT_SUBDIR . '/docs/m.txt');
    }
}
