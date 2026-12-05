<?php

namespace Tests\Feature\Controllers\DriveControllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

/**
 * PHP keeps only the first max_file_uploads files of a request and drops the
 * rest without an error. The browser sends its true count as fileCount: when
 * fewer files arrive, every answer must say so and must not be a success,
 * including the duplicate prompt and its replace/abort answer.
 */
class UploadDroppedFilesTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public function test_upload_without_duplicates_reports_dropped_files_as_an_error(): void
    {
        $response = $this->upload(['a.txt', 'b.txt'], fileCount: 250);

        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', fn (string $message) => str_starts_with($message, 'Files uploaded: 2 out of 250')
            && str_contains($message, 'Not received: 248 of 250 files'));
    }

    public function test_duplicate_prompt_reports_dropped_files_as_an_error(): void
    {
        $this->upload(['a.txt'], fileCount: 1);

        $response = $this->upload(['a.txt', 'b.txt'], fileCount: 250);

        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', fn (string $message) => str_starts_with($message, 'Duplicates Detected')
            && str_contains($message, 'Not received: 248 of 250 files'));
        $response->assertSessionHas('more_info', ['replaceAbort' => true]);
    }

    public function test_overwrite_reports_dropped_files_as_an_error(): void
    {
        $this->upload(['a.txt'], fileCount: 1);
        $this->upload(['a.txt', 'b.txt'], fileCount: 250);

        $response = $this->replaceAbort('overwrite');

        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', 'New files copied: 1. Files overwritten: 1'
            . ' (Not received: 248 of 250 files. The server upload limit dropped them; upload them again.)');
        $response->assertSessionMissing('dropped_files_num');
    }

    public function test_abort_reports_dropped_files_as_an_error(): void
    {
        $this->upload(['a.txt'], fileCount: 1);
        $this->upload(['a.txt', 'b.txt'], fileCount: 250);

        $response = $this->replaceAbort('abort');

        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', 'New files copied: 1. Files skipped: 1'
            . ' (Not received: 248 of 250 files. The server upload limit dropped them; upload them again.)');
    }

    public function test_complete_duplicate_upload_is_still_a_success(): void
    {
        $this->upload(['a.txt'], fileCount: 1);

        $this->upload(['a.txt', 'b.txt'], fileCount: 2)
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', 'Duplicates Detected');

        $this->replaceAbort('overwrite')
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', 'New files copied: 1. Files overwritten: 1');
    }

    public function test_dropped_count_of_an_earlier_upload_does_not_leak_into_the_next_prompt(): void
    {
        $this->upload(['a.txt'], fileCount: 1);
        $this->upload(['a.txt'], fileCount: 5);
        $this->upload(['a.txt'], fileCount: 1);

        $this->replaceAbort('abort')
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', 'New files copied: 0. Files skipped: 1');
    }

    /** @param array<string> $names */
    private function upload(array $names, int $fileCount): TestResponse
    {
        $files = array_map(fn (string $name) => UploadedFile::fake()->createWithContent($name, $name), $names);

        return $this->from('/drive')->post(route('drive.upload'), [
            '_token' => csrf_token(),
            'files' => $files,
            'path' => '',
            'fileCount' => $fileCount,
        ])->assertStatus(302);
    }

    private function replaceAbort(string $action): TestResponse
    {
        return $this->from('/drive')->post(route('drive.abort-replace'), [
            '_token' => csrf_token(),
            'action' => $action,
        ])->assertStatus(302);
    }
}
