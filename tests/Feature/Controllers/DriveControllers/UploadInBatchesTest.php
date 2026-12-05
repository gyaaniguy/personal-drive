<?php

namespace Tests\Feature\Controllers\DriveControllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

/**
 * The browser splits a selection that is too large for one request (PHP
 * max_file_uploads, post_max_size) into several requests with one uploadId.
 * Together they must behave as one upload.
 */
class UploadInBatchesTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public function test_each_batch_reports_the_running_total_of_the_upload(): void
    {
        $this->upload(['a.txt' => 'a', 'b.txt' => 'b'], 'upload-1')
            ->assertSessionHas('message', 'Files uploaded: 2 out of 2');

        $this->upload(['c.txt' => 'c'], 'upload-1')
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', 'Files uploaded: 3 out of 3');
    }

    public function test_duplicates_staged_by_an_earlier_batch_are_replaced_too(): void
    {
        $this->upload(['a.txt' => 'old a', 'b.txt' => 'old b']);

        $this->upload(['a.txt' => 'new a', 'x.txt' => 'x'], 'upload-1');
        $this->upload(['b.txt' => 'new b', 'y.txt' => 'y'], 'upload-1')
            ->assertSessionHas('message', 'Duplicates Detected')
            ->assertSessionHas('more_info', ['replaceAbort' => true]);

        $this->replaceAbort('overwrite')
            ->assertSessionHas('status', true)
            ->assertSessionHas('message', 'New files copied: 2. Files overwritten: 2');
        $this->assertSame('new a', $this->stored('a.txt'));
        $this->assertSame('new b', $this->stored('b.txt'));
    }

    public function test_a_later_batch_without_duplicates_still_asks_about_the_earlier_ones(): void
    {
        $this->upload(['a.txt' => 'old a']);

        $this->upload(['a.txt' => 'new a'], 'upload-1');
        $this->upload(['z.txt' => 'z'], 'upload-1')
            ->assertSessionHas('message', 'Duplicates Detected')
            ->assertSessionHas('more_info', ['replaceAbort' => true]);

        $this->replaceAbort('abort')
            ->assertSessionHas('message', 'New files copied: 1. Files skipped: 1');
        $this->assertSame('old a', $this->stored('a.txt'));
    }

    public function test_another_upload_discards_the_staged_files_of_the_previous_one(): void
    {
        $this->upload(['a.txt' => 'old a', 'b.txt' => 'old b']);

        $this->upload(['a.txt' => 'new a'], 'upload-1');
        $this->upload(['b.txt' => 'new b'], 'upload-2');

        $this->replaceAbort('overwrite')
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: 1');
        $this->assertSame('old a', $this->stored('a.txt'));
        $this->assertSame('new b', $this->stored('b.txt'));
    }

    public function test_uploads_without_an_id_never_share_staged_files(): void
    {
        $this->upload(['a.txt' => 'old a', 'b.txt' => 'old b']);

        $this->upload(['a.txt' => 'new a']);
        $this->upload(['b.txt' => 'new b']);

        $this->replaceAbort('overwrite')
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: 1');
        $this->assertSame('old a', $this->stored('a.txt'));
    }

    public function test_an_answered_prompt_ends_the_upload(): void
    {
        $this->upload(['a.txt' => 'old a']);
        $this->upload(['a.txt' => 'new a'], 'upload-1');
        $this->replaceAbort('abort');

        $this->upload(['c.txt' => 'c'], 'upload-1')
            ->assertSessionHas('message', 'Files uploaded: 1 out of 1');
    }

    public function test_files_dropped_in_any_batch_are_reported_at_the_end(): void
    {
        $this->upload(['a.txt' => 'a'], 'upload-1', fileCount: 3);

        $this->upload(['b.txt' => 'b'], 'upload-1')
            ->assertSessionHas('status', false)
            ->assertSessionHas('message', fn (string $message) => str_starts_with($message, 'Files uploaded: 2 out of 4')
                && str_contains($message, 'Not received: 2 of 4 files'));
    }

    // A request the server refused (too large, connection lost) never reaches
    // the upload; only the browser knows about its files.
    public function test_the_answer_to_the_prompt_still_says_how_many_files_the_browser_could_not_send(): void
    {
        $this->upload(['a.txt' => 'old a']);
        $this->upload(['a.txt' => 'new a'], 'upload-1');

        $this->replaceAbort('overwrite', notSentCount: 3)
            ->assertSessionHas('status', false)
            ->assertSessionHas('message', 'New files copied: 0. Files overwritten: 1 (Not sent: 3 files.)');
    }

    public function test_one_file_that_was_not_sent_is_reported_in_the_singular(): void
    {
        $this->upload(['a.txt' => 'old a']);
        $this->upload(['a.txt' => 'new a'], 'upload-1');

        $this->replaceAbort('abort', notSentCount: 1)
            ->assertSessionHas('status', false)
            ->assertSessionHas('message', 'New files copied: 0. Files skipped: 1 (Not sent: 1 file.)');
    }

    public function test_a_not_sent_count_that_is_not_a_number_is_refused(): void
    {
        $this->from('/drive')->post(route('drive.abort-replace'), [
            'action' => 'abort',
            'notSentCount' => '<b>many</b>',
        ])->assertSessionHasErrors('notSentCount');
    }

    public function test_an_upload_id_that_is_not_a_plain_token_is_refused(): void
    {
        $this->upload(['a.txt' => 'a'], '../x')->assertSessionHasErrors('uploadId');
        $this->from('/drive')->post(route('drive.upload'), [
            'files' => [UploadedFile::fake()->createWithContent('b.txt', 'b')],
            'path' => '',
            'uploadId' => ['upload-1'],
        ])->assertSessionHasErrors('uploadId');
    }

    public function test_the_drive_page_tells_the_browser_the_server_upload_limits(): void
    {
        $limits = $this->get('/drive')->viewData('page')['props']['uploadLimits'];

        $this->assertSame((int) ini_get('max_file_uploads'), $limits['maxFiles']);
        $this->assertSame(ini_parse_quantity((string) ini_get('post_max_size')), $limits['maxRequestBytes']);
        $this->assertSame(ini_parse_quantity((string) ini_get('upload_max_filesize')), $limits['maxFileBytes']);
    }

    public function test_a_visitor_who_is_not_signed_in_is_not_told_the_limits(): void
    {
        $this->post(route('logout'));

        $this->assertNull($this->get(route('login'))->viewData('page')['props']['uploadLimits']);
    }

    /** @param array<string, string> $contents file name => content */
    private function upload(array $contents, ?string $uploadId = null, ?int $fileCount = null): TestResponse
    {
        $files = [];
        foreach ($contents as $name => $content) {
            $files[] = UploadedFile::fake()->createWithContent($name, $content);
        }

        return $this->from('/drive')->post(route('drive.upload'), array_filter([
            '_token' => csrf_token(),
            'files' => $files,
            'path' => '',
            'fileCount' => $fileCount ?? count($files),
            'uploadId' => $uploadId,
        ], fn ($value) => $value !== null))->assertStatus(302);
    }

    private function replaceAbort(string $action, int $notSentCount = 0): TestResponse
    {
        return $this->from('/drive')->post(route('drive.abort-replace'), [
            '_token' => csrf_token(),
            'action' => $action,
            'notSentCount' => $notSentCount,
        ])->assertStatus(302);
    }

    private function stored(string $name): string
    {
        return (string) Storage::disk('local')->get(CONTENT_SUBDIR . DS . $name);
    }
}
