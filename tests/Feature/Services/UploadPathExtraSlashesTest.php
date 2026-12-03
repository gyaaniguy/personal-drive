<?php

namespace Tests\Feature\Services;

use App\Models\LocalFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\BaseFeatureTest;

/**
 * A "path" with extra slashes ("/docs", "a//b", "docs/") names the same folder
 * as the clean form and must be stored that way.
 */
class UploadPathExtraSlashesTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public static function messyPaths(): array
    {
        return [
            'leading slash' => ['/a/b'],
            'double slash' => ['a//b'],
            'trailing slash' => ['a/b/'],
            'all of them' => ['//a///b//'],
        ];
    }

    #[DataProvider('messyPaths')]
    public function test_web_upload_stores_the_clean_path(string $path): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
            'path' => $path,
        ])->assertSessionHas('status', true);

        $this->assertCleanTree();
    }

    #[DataProvider('messyPaths')]
    public function test_api_upload_stores_the_clean_path(string $path): void
    {
        $this->actingAs(User::firstOrFail(), 'sanctum')->post(
            '/api/v1/files/upload',
            ['files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')], 'path' => $path],
            ['Accept' => 'application/json']
        )->assertOk();

        $this->assertCleanTree();
    }

    #[DataProvider('messyPaths')]
    public function test_create_folder_stores_the_clean_path(string $path): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
            'path' => 'a/b',
        ])->assertSessionHas('status', true);

        $this->post(route('drive.create-item'), [
            '_token' => csrf_token(),
            'itemName' => 'made',
            'path' => $path,
            'isFile' => false,
        ])->assertSessionHas('status', true);

        $this->assertDatabaseHas('local_files', ['filename' => 'made', 'public_path' => 'a/b', 'is_dir' => 1]);
        $this->assertSame(0, LocalFile::where('filename', '')->count());
    }

    #[DataProvider('messyPaths')]
    public function test_web_move_stores_the_clean_path(string $path): void
    {
        $this->seedFolderAndRootFile();

        $this->post(route('drive.move-files'), [
            '_token' => csrf_token(),
            'fileList' => [LocalFile::where('filename', 'm.txt')->firstOrFail()->id],
            'path' => $path,
        ])->assertSessionHas('status', true);

        $this->assertMovedIntoCleanFolder();
    }

    #[DataProvider('messyPaths')]
    public function test_api_move_stores_the_clean_path(string $path): void
    {
        $this->seedFolderAndRootFile();

        $this->actingAs(User::firstOrFail(), 'sanctum')->postJson('/api/v1/files/move', [
            'fileList' => [LocalFile::where('filename', 'm.txt')->firstOrFail()->id],
            'destination' => $path,
        ])->assertOk();

        $this->assertMovedIntoCleanFolder();
    }

    #[DataProvider('messyPaths')]
    public function test_api_listing_finds_the_folder(string $path): void
    {
        $this->seedFolderAndRootFile();

        $names = $this->actingAs(User::firstOrFail(), 'sanctum')
            ->getJson('/api/v1/files?path=' . rawurlencode($path))
            ->assertOk()
            ->json('files.*.filename');

        $this->assertSame(['n.txt'], $names);
    }

    public function test_folder_named_zero_is_kept(): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
            'path' => 'a/0',
        ])->assertSessionHas('status', true);

        $this->assertDatabaseHas('local_files', ['filename' => '0', 'public_path' => 'a', 'is_dir' => 1]);
        $this->assertDatabaseHas('local_files', ['filename' => 'n.txt', 'public_path' => 'a/0']);
    }

    public function test_deleting_the_folder_after_a_leading_slash_upload_keeps_other_files(): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('keep.txt', 'keep')],
            'path' => '',
        ])->assertSessionHas('status', true);
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
            'path' => '/Documents',
        ])->assertSessionHas('status', true);

        $folders = LocalFile::where('is_dir', 1)->get();
        $this->assertSame(['Documents'], $folders->pluck('filename')->all());
        $this->post(route('drive.delete-files'), ['_token' => csrf_token(), 'fileList' => [$folders[0]->id]])
            ->assertSessionHas('status', true);

        Storage::disk('local')->assertExists(CONTENT_SUBDIR . '/keep.txt');
        Storage::disk('local')->assertMissing(CONTENT_SUBDIR . '/Documents');
    }

    public function test_upload_with_leading_slash_lands_in_the_existing_folder(): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('old.txt', 'old')],
            'path' => 'Documents',
        ])->assertSessionHas('status', true);

        $this->actingAs(User::firstOrFail(), 'sanctum')->post(
            '/api/v1/files/upload',
            ['files' => [UploadedFile::fake()->createWithContent('new.txt', 'new')], 'path' => '/Documents'],
            ['Accept' => 'application/json']
        )->assertOk();

        $listed = $this->actingAs(User::firstOrFail(), 'sanctum')
            ->getJson('/api/v1/files?path=Documents')
            ->json('files');
        $names = collect($listed)->pluck('filename')->sort()->values()->all();

        $this->assertSame(['new.txt', 'old.txt'], $names);
        $this->assertSame(1, LocalFile::where('filename', 'Documents')->count());
        $this->assertSame(0, LocalFile::where('filename', '')->count());
    }

    private function seedFolderAndRootFile(): void
    {
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('n.txt', 'n')],
            'path' => 'a/b',
        ])->assertSessionHas('status', true);
        $this->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => [UploadedFile::fake()->createWithContent('m.txt', 'm')],
            'path' => '',
        ])->assertSessionHas('status', true);
    }

    private function assertMovedIntoCleanFolder(): void
    {
        $rows = LocalFile::orderBy('public_path')->orderBy('filename')->get()
            ->map(fn (LocalFile $file) => $file->public_path . '|' . $file->filename)
            ->all();

        $this->assertSame(['|a', 'a|b', 'a/b|m.txt', 'a/b|n.txt'], $rows);
        Storage::disk('local')->assertExists(CONTENT_SUBDIR . '/a/b/m.txt');
        Storage::disk('local')->assertMissing(CONTENT_SUBDIR . '/m.txt');
    }

    private function assertCleanTree(): void
    {
        $rows = LocalFile::orderBy('public_path')->orderBy('filename')->get()
            ->map(fn (LocalFile $file) => $file->public_path . '|' . $file->filename)
            ->all();

        $this->assertSame(['|a', 'a|b', 'a/b|n.txt'], $rows);
        Storage::disk('local')->assertExists(CONTENT_SUBDIR . '/a/b/n.txt');
    }
}
