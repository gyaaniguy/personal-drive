<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Http\Middleware\HandleInertiaMiddleware;
use App\Services\PathService;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

/**
 * One file that cannot be saved must not affect the other files of the same upload:
 * they are saved, shown in the drive, and the message names the file that was left out.
 */
class UploadBatchOneFileFailsTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public function test_other_files_are_saved_and_listed_when_one_file_fails(): void
    {
        $longName = $this->tooLongName();

        $this->upload([
            UploadedFile::fake()->createWithContent('a.txt', 'a'),
            UploadedFile::fake()->createWithContent($longName, 'b'),
            UploadedFile::fake()->createWithContent('z.txt', 'z'),
        ]);

        $this->assertFileExists($this->root() . '/a.txt');
        $this->assertFileExists($this->root() . '/z.txt');
        $this->assertSame(['a.txt', 'z.txt'], $this->listing());
    }

    public function test_message_names_the_file_that_failed(): void
    {
        $longName = $this->tooLongName();

        $this->upload([
            UploadedFile::fake()->createWithContent('a.txt', 'a'),
            UploadedFile::fake()->createWithContent($longName, 'b'),
            UploadedFile::fake()->createWithContent('z.txt', 'z'),
        ]);

        $this->assertTrue(session('status'));
        $this->assertStringStartsWith('Files uploaded: 2 out of 3', session('message'));
        $this->assertStringContainsString($longName, session('message'));
        $this->assertStringContainsString('Upload path is too long', session('message'));
    }

    public function test_file_saved_before_a_failure_is_not_reported_as_hidden_duplicate(): void
    {
        $this->upload([
            UploadedFile::fake()->createWithContent('a.txt', 'a'),
            UploadedFile::fake()->createWithContent($this->tooLongName(), 'b'),
        ]);

        $this->assertSame(['a.txt'], $this->listing());
    }

    /** 90 CJK characters: a legal name on Windows, longer than the 255 bytes Linux allows. */
    private function tooLongName(): string
    {
        return str_repeat("\u{6587}", 90) . '.txt';
    }

    private function root(): string
    {
        return app(PathService::class)->getStorageFolderPath();
    }

    private function upload(array $files): void
    {
        $this->from('/drive')->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => $files,
            'path' => '',
            'fileCount' => count($files),
        ])->assertStatus(302);
    }

    /** Filenames the drive page shows. */
    private function listing(): array
    {
        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaMiddleware::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->get('/drive');

        return collect($response->json('props.files'))->pluck('filename')->sort()->values()->all();
    }
}
