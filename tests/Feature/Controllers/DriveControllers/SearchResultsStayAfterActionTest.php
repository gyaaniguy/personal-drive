<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Http\Middleware\HandleInertiaMiddleware;
use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

/**
 * The search results page must have an address that can be loaded again.
 * Delete and rename answer "go back to the page you came from"; when the
 * results page cannot be loaded again, the user lands on the root folder and
 * sees its files where the results were.
 */
class SearchResultsStayAfterActionTest extends BaseFeatureTest
{
    private const RESULTS = ['docs/report-a.txt', 'docs/report-b.txt', 'docs/report-c.jpg'];

    private array $inertia;

    private string $resultsUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->postUpload([
            UploadedFile::fake()->create('rootfile.txt', 1),
            UploadedFile::fake()->create('docs/report-a.txt', 1),
            UploadedFile::fake()->create('docs/report-b.txt', 1),
            UploadedFile::fake()->image('docs/report-c.jpg', 50, 50),
        ], '');
        $this->inertia = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaMiddleware::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
        ];
        $this->resultsUrl = route('drive.search', ['query' => 'report']);
    }

    public function test_search_results_page_can_be_loaded_by_its_address(): void
    {
        $response = $this->withHeaders($this->inertia)->get($this->resultsUrl);

        $response->assertOk();
        $this->assertEqualsCanonicalizing(self::RESULTS, $this->listed($response));
        $this->assertSame('/search-files?query=report', $response->json('url'));
    }

    public function test_deleting_a_search_result_keeps_the_other_results(): void
    {
        $id = LocalFile::where('filename', 'report-a.txt')->value('id');

        $response = $this->fromResultsPage('files,flash')
            ->post('/delete-files', ['fileList' => [$id]]);

        $this->assertEqualsCanonicalizing(
            ['docs/report-b.txt', 'docs/report-c.jpg'],
            $this->listed($response)
        );
    }

    public function test_renaming_a_search_result_keeps_the_results(): void
    {
        $id = LocalFile::where('filename', 'report-b.txt')->value('id');

        $response = $this->fromResultsPage('files,flash,errors')
            ->post('/rename-file', ['id' => $id, 'filename' => 'report-b2.txt']);

        $this->assertEqualsCanonicalizing(
            ['docs/report-a.txt', 'docs/report-b2.txt', 'docs/report-c.jpg'],
            $this->listed($response)
        );
    }

    /** A partial reload sent by the results page: the browser names that page as Referer. */
    private function fromResultsPage(string $only): static
    {
        return $this->withHeaders($this->inertia + [
            'X-Inertia-Partial-Component' => 'Drive/DriveHome',
            'X-Inertia-Partial-Data' => $only,
            'Referer' => $this->resultsUrl,
        ])->followingRedirects();
    }

    private function listed(TestResponse $response): array
    {
        return collect($response->json('props.files'))
            ->map(fn ($file) => trim($file['public_path'] . '/' . $file['filename'], '/'))
            ->all();
    }
}
