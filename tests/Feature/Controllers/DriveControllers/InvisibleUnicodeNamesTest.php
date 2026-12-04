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
 * Names with invisible Unicode format characters are ordinary names: ZWNJ is part of
 * Persian and Urdu spelling, ZWJ joins emoji, RLM and soft hyphens come from copied text.
 * The drive must move, rename and upload such files like any other file.
 */
class InvisibleUnicodeNamesTest extends BaseFeatureTest
{
    private const ZWNJ = "\u{200C}";
    private const ZWJ = "\u{200D}";
    private const RLM = "\u{200F}";
    private const SOFT_HYPHEN = "\u{00AD}";

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public static function names(): array
    {
        return [
            'ZWNJ (Persian word)' => ['نامه' . self::ZWNJ . 'ها.txt'],
            'ZWJ (emoji family)' => ['family 👨' . self::ZWJ . '👩.jpg'],
            'RLM' => ['report' . self::RLM . '.txt'],
            'soft hyphen' => ['Donau' . self::SOFT_HYPHEN . 'dampf.txt'],
        ];
    }

    #[DataProvider('names')]
    public function test_file_found_by_resync_can_be_moved(string $name): void
    {
        mkdir($this->root() . '/dest');
        $file = $this->diskFile($name);

        $this->from('/drive')->post(route('drive.move-files'), [
            '_token' => csrf_token(),
            'fileList' => [$file->id],
            'path' => '/drive/dest',
        ])->assertStatus(302)->assertSessionHas('status', true);

        $this->assertFileExists($this->root() . '/dest/' . $name);
        $this->assertFileDoesNotExist($this->root() . '/' . $name);
        $this->assertSame('dest', $file->fresh()->public_path);
    }

    #[DataProvider('names')]
    public function test_file_found_by_resync_can_be_renamed(string $name): void
    {
        $file = $this->diskFile($name);

        $this->rename($file, 'plain.txt')->assertStatus(302)->assertSessionHas('status', true);

        $this->assertFileExists($this->root() . '/plain.txt');
        $this->assertFileDoesNotExist($this->root() . '/' . $name);
        $this->assertSame('plain.txt', $file->fresh()->filename);
    }

    #[DataProvider('names')]
    public function test_file_can_be_renamed_to_such_a_name(string $name): void
    {
        $file = $this->diskFile('plain.txt');

        $this->rename($file, $name)->assertStatus(302)->assertSessionHas('status', true);

        $this->assertFileExists($this->root() . '/' . $name);
        $this->assertSame($name, $file->fresh()->filename);
    }

    #[DataProvider('names')]
    public function test_file_can_be_uploaded(string $name): void
    {
        $this->upload([UploadedFile::fake()->createWithContent($name, 'x')])
            ->assertStatus(302)
            ->assertSessionHas('message', 'Files uploaded: 1 out of 1');

        $this->assertFileExists($this->root() . '/' . $name);
        $this->assertTrue(LocalFile::where('filename', $name)->exists());
    }

    public function test_upload_batch_with_such_a_name_stores_and_lists_every_file(): void
    {
        $name = self::names()['RLM'][0];

        $this->upload([
            UploadedFile::fake()->createWithContent('a-first.txt', 'a'),
            UploadedFile::fake()->createWithContent($name, 'x'),
            UploadedFile::fake()->createWithContent('z-last.txt', 'z'),
        ])->assertStatus(302)->assertSessionHas('message', 'Files uploaded: 3 out of 3');

        $this->assertFolderLists('', ['a-first.txt', $name, 'z-last.txt']);
    }

    public function test_api_upload_accepts_such_a_name(): void
    {
        $name = self::names()['RLM'][0];
        $token = auth()->user()->createToken('t')->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])
            ->post('/api/v1/files/upload', ['files' => [UploadedFile::fake()->createWithContent($name, 'x')]])
            ->assertSuccessful();

        $this->assertFileExists($this->root() . '/' . $name);
    }

    #[DataProvider('names')]
    public function test_folder_found_by_resync_can_be_opened_and_moved_into(string $name): void
    {
        mkdir($this->root() . '/' . $name);
        file_put_contents($this->root() . '/' . $name . '/inside.txt', 'x');
        $file = $this->diskFile('plain.txt');

        $this->assertFolderLists($name, ['inside.txt']);

        $this->from('/drive')->post(route('drive.move-files'), [
            '_token' => csrf_token(),
            'fileList' => [$file->id],
            'path' => '/drive/' . $name,
        ])->assertStatus(302)->assertSessionHas('status', true);

        $this->assertFileExists($this->root() . '/' . $name . '/plain.txt');
        $this->assertFolderLists($name, ['inside.txt', 'plain.txt']);
    }

    public function test_zero_width_space_and_control_characters_are_still_rejected(): void
    {
        foreach (["zero\u{200B}width.txt", "bad\x01name.txt"] as $name) {
            $this->upload([UploadedFile::fake()->createWithContent($name, 'x')])
                ->assertSessionHas('status', false);
            $this->assertFileDoesNotExist($this->root() . '/' . $name);
        }
    }

    private function root(): string
    {
        return app(PathService::class)->getStorageFolderPath();
    }

    /** Put a file on disk (as if copied in by the owner) and index it with ReSync. */
    private function diskFile(string $name): LocalFile
    {
        file_put_contents($this->root() . '/' . $name, 'x');
        $this->from('/drive')->post(route('resync'))->assertSessionHas('status', true);

        return LocalFile::where('filename', $name)->firstOrFail();
    }

    private function rename(LocalFile $file, string $newName): TestResponse
    {
        return $this->from('/drive')->post(route('drive.rename'), [
            '_token' => csrf_token(),
            'id' => $file->id,
            'filename' => $newName,
        ]);
    }

    private function upload(array $files): TestResponse
    {
        return $this->from('/drive')->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => $files,
            'path' => '',
        ]);
    }

    private function assertFolderLists(string $folderPath, array $expectedNames): void
    {
        $url = rtrim('/drive/' . implode('/', array_map('rawurlencode', explode('/', $folderPath))), '/');
        sort($expectedNames);

        $this->from('/drive')->get($url)->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where(
                'files',
                fn ($files) => collect($files)->pluck('filename')->sort()->values()->all() === $expectedNames
            )
        );
    }
}
