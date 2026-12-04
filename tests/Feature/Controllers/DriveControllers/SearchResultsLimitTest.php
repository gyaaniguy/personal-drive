<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\BaseFeatureTest;

/**
 * Search must show a bounded list: a term with about 40k matches exhausts
 * PHP's default 128 MB limit when every match is loaded and sent.
 */
class SearchResultsLimitTest extends BaseFeatureTest
{
    private const LIMIT = 10000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        // Shows, and so clears, the "Storage path updated" message.
        $this->get(route('drive'))->assertOk();
    }

    public function test_search_with_more_matches_than_the_limit_shows_the_limit_and_says_so(): void
    {
        $this->indexMatchingFiles(self::LIMIT + 1);

        $response = $this->get(route('drive.search', ['query' => 'IMG']));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page->component('Drive/DriveHome')
                ->count('files', self::LIMIT)
                ->where('flash.message', 'Showing the first 10000 results. Refine your search to see the rest.')
                ->where('flash.status', 'warning')
        );
    }

    public function test_search_within_the_limit_shows_every_match_without_a_notice(): void
    {
        $this->indexMatchingFiles(3);

        $response = $this->get(route('drive.search', ['query' => 'IMG']));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page->component('Drive/DriveHome')
                ->count('files', 3)
                ->where('flash.message', null)
        );
    }

    private function indexMatchingFiles(int $count): void
    {
        $dir = Storage::disk('local')->path(CONTENT_SUBDIR) . '/photos';
        mkdir($dir);
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            touch($dir . '/IMG_' . $i . '.jpg');
            $rows[] = [
                'filename' => 'IMG_' . $i . '.jpg',
                'is_dir' => 0,
                'public_path' => 'photos',
                'private_path' => $dir,
                'size' => 0,
                'user_id' => auth()->id(),
                'file_type' => 'empty',
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            LocalFile::insertRows($chunk);
        }
    }
}
