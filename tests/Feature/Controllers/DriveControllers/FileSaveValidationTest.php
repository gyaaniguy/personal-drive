<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

class FileSaveValidationTest extends BaseFeatureTest
{
    private LocalFile $file;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload([UploadedFile::fake()->createWithContent('note.txt', 'original')], '');
        $this->file = LocalFile::where('filename', 'note.txt')->firstOrFail();
        $this->path = $this->file->getPrivatePathNameForFile();
    }

    public function test_empty_content_returns_json_422_and_keeps_the_file(): void
    {
        $response = $this->postSave('');

        $response->assertStatus(422)->assertExactJson([
            'status' => false,
            'message' => 'The content field is required.',
        ]);
        $response->assertSessionMissing('message');
        $this->assertSame('original', file_get_contents($this->path));
    }

    public function test_whitespace_only_content_returns_json_422_and_keeps_the_file(): void
    {
        $response = $this->postSave("\n\n");

        $response->assertStatus(422)->assertExactJson([
            'status' => false,
            'message' => 'The content field is required.',
        ]);
        $this->assertSame('original', file_get_contents($this->path));
    }

    public function test_oversized_content_returns_json_422_and_keeps_the_file(): void
    {
        $response = $this->postSave(str_repeat('x', 1000001));

        $response->assertStatus(422)->assertExactJson([
            'status' => false,
            'message' => 'The content field must not be greater than 1000000 characters.',
        ]);
        $this->assertSame('original', file_get_contents($this->path));
    }

    public function test_json_request_with_empty_content_returns_json_422(): void
    {
        $response = $this->postJson(route('drive.save-file'), ['id' => $this->file->id, 'content' => '']);

        $response->assertStatus(422)->assertExactJson([
            'status' => false,
            'message' => 'The content field is required.',
        ]);
        $this->assertSame('original', file_get_contents($this->path));
    }

    private function postSave(string $content): TestResponse
    {
        return $this->post(
            route('drive.save-file'),
            ['_token' => csrf_token(), 'id' => $this->file->id, 'content' => $content]
        );
    }
}
