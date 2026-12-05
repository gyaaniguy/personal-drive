<?php

namespace Tests\Feature\Controllers\DriveControllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\Feature\BaseFeatureTest;

/**
 * The browser sends an upload outside Inertia's router, so that another action
 * in the folder cannot abort it (resources/js/lib/uploadRequest.js). It reads
 * the result from the upload request itself: sent with the headers of an
 * Inertia partial reload, the redirect back to the folder must answer with the
 * folder's page object, holding the flash message and the validation errors.
 */
class UploadResultPageObjectTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        // Pins Inertia's asset version. By default it is a hash of the build
        // manifest, which other tests remove and restore while this one runs.
        config(['app.asset_url' => 'http://assets.test']);
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        // Shows, and so clears, the "Storage path updated" message.
        $this->get(route('drive'))->assertOk();
    }

    public function test_a_stored_upload_answers_with_its_flash_message(): void
    {
        $response = $this->uploadFromFolderPage([UploadedFile::fake()->create('report.pdf', 10)]);

        $response->assertOk()->assertHeader('X-Inertia', 'true');
        $response->assertJsonPath('component', 'Drive/DriveHome');
        $response->assertJsonPath('props.flash.message', 'Files uploaded: 1 out of 1');
        $response->assertJsonPath('props.flash.status', true);
        $response->assertJsonMissingPath('props.files');
    }

    public function test_a_duplicate_upload_answers_with_the_replace_prompt_flag(): void
    {
        $this->uploadFromFolderPage([UploadedFile::fake()->create('report.pdf', 10)]);

        $response = $this->uploadFromFolderPage([UploadedFile::fake()->create('report.pdf', 20)]);

        $response->assertOk()->assertHeader('X-Inertia', 'true');
        $response->assertJsonPath('props.flash.message', 'Duplicates Detected');
        $response->assertJsonPath('props.flash.more_info.replaceAbort', true);
    }

    public function test_a_duplicate_upload_with_dropped_files_keeps_the_replace_prompt_flag(): void
    {
        $this->uploadFromFolderPage([UploadedFile::fake()->create('report.pdf', 10)]);

        $response = $this->uploadFromFolderPage([UploadedFile::fake()->create('report.pdf', 20)], fileCount: 3);

        $response->assertOk()->assertHeader('X-Inertia', 'true');
        $response->assertJsonPath('props.flash.status', false);
        $response->assertJsonPath('props.flash.more_info.replaceAbort', true);
    }

    public function test_a_rejected_upload_answers_with_its_validation_errors(): void
    {
        $response = $this->uploadFromFolderPage([]);

        $response->assertOk()->assertHeader('X-Inertia', 'true');
        $response->assertJsonPath('props.errors.files', 'The files field is required.');
        $response->assertJsonPath('props.flash.status', false);
    }

    private function uploadFromFolderPage(array $files, ?int $fileCount = null): TestResponse
    {
        return $this->followingRedirects()
            ->from(route('drive'))
            ->withHeaders([
                'Accept' => 'text/html, application/xhtml+xml',
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Inertia' => 'true',
                'X-Inertia-Version' => Inertia::getVersion(),
                'X-Inertia-Partial-Component' => 'Drive/DriveHome',
                'X-Inertia-Partial-Data' => 'flash,errors',
            ])
            ->post(route('drive.upload'), [
                '_token' => csrf_token(),
                'files' => $files,
                'path' => '',
                'fileCount' => $fileCount ?? count($files),
            ]);
    }
}
