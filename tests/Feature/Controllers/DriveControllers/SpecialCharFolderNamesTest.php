<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use App\Services\PathService;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\BaseFeatureTest;

/**
 * Linux and macOS allow ? " * | < > in names. Folders with such names reach the
 * drive through folder upload and through ReSync. Every folder the drive lists
 * must be usable: opened, uploaded into, created in and moved into.
 */
class SpecialCharFolderNamesTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public static function folderNames(): array
    {
        return [
            'question mark' => ['Why?'],
            'double quotes' => ['My "Best" Pics'],
            'pipe' => ['AC|DC'],
            'asterisk' => ['5*'],
            'angle brackets' => ['<draft>'],
        ];
    }

    #[DataProvider('folderNames')]
    public function test_folder_created_by_folder_upload_can_be_opened_and_used(string $folder): void
    {
        $this->upload([UploadedFile::fake()->createWithContent($folder . '/a.txt', 'a')])
            ->assertSessionHas('message', 'Files uploaded: 1 out of 1');
        $this->assertTrue(LocalFile::where('filename', $folder)->where('is_dir', 1)->exists());

        $this->assertFolderLists($folder, ['a.txt']);

        $this->upload([UploadedFile::fake()->createWithContent('c.txt', 'c')], '/drive/' . $folder)
            ->assertSessionHas('message', 'Files uploaded: 1 out of 1');
        $this->assertFileExists($this->root() . '/' . $folder . '/c.txt');

        $this->from('/drive')->post(route('drive.create-item'), [
            '_token' => csrf_token(),
            'itemName' => 'new.txt',
            'isFile' => true,
            'path' => '/drive/' . $folder,
        ])->assertSessionHas('status', true);
        $this->assertFileExists($this->root() . '/' . $folder . '/new.txt');

        $this->upload([UploadedFile::fake()->createWithContent('m.txt', 'm')]);
        $moved = LocalFile::where('filename', 'm.txt')->firstOrFail();
        $this->from('/drive')->post(route('drive.move-files'), [
            '_token' => csrf_token(),
            'fileList' => [$moved->id],
            'path' => '/drive/' . $folder,
        ])->assertSessionHas('status', true);
        $this->assertFileExists($this->root() . '/' . $folder . '/m.txt');
        $this->assertFileDoesNotExist($this->root() . '/m.txt');

        $this->assertFolderLists($folder, ['a.txt', 'c.txt', 'm.txt', 'new.txt']);
    }

    #[DataProvider('folderNames')]
    public function test_folder_added_on_disk_and_resynced_can_be_opened(string $folder): void
    {
        mkdir($this->root() . '/' . $folder . '/inner', 0755, true);
        file_put_contents($this->root() . '/' . $folder . '/inner/inside.txt', 'x');

        $this->from('/drive')->post(route('resync'))->assertSessionHas('status', true);

        $this->assertFolderLists($folder, ['inner']);
        $this->assertFolderLists($folder . '/inner', ['inside.txt']);
    }

    public function test_paths_still_reject_traversal_and_control_characters(): void
    {
        foreach (['../outside', "bad\x01name", "bad\x7fname"] as $path) {
            $this->upload([UploadedFile::fake()->createWithContent('c.txt', 'c')], '/drive/' . $path)
                ->assertSessionHasErrors(['path' => 'The path field format is invalid.']);
        }
    }

    public function test_upload_names_the_files_it_skipped_for_their_names(): void
    {
        $response = $this->upload([
            UploadedFile::fake()->createWithContent('What?.txt', 'q'),
            UploadedFile::fake()->createWithContent('ok.txt', 'q'),
            UploadedFile::fake()->createWithContent('Say "hi".txt', 'q'),
        ]);

        $this->assertFileExists($this->root() . '/ok.txt');
        $response->assertSessionHas('message', fn (string $message) => str_contains($message, 'Files uploaded: 1 out of 3')
            && str_contains($message, 'What?.txt')
            && str_contains($message, 'Say "hi".txt'));
    }

    private function root(): string
    {
        return app(PathService::class)->getStorageFolderPath();
    }

    private function upload(array $files, string $path = ''): TestResponse
    {
        return $this->from('/drive')->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => $files,
            'path' => $path,
        ]);
    }

    private function assertFolderLists(string $folderPath, array $expectedNames): void
    {
        $url = '/drive/' . implode('/', array_map('rawurlencode', explode('/', $folderPath)));

        $this->from('/drive')->get($url)->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where(
                'files',
                fn ($files) => collect($files)->pluck('filename')->sort()->values()->all() === $expectedNames
            )
        );
    }
}
