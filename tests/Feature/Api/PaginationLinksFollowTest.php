<?php

namespace Tests\Feature\Api;

use App\Models\LocalFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BaseFeatureTest;

/**
 * A client that follows `links.next` until it is null must receive every item
 * of a paginated /api/v1 list exactly once.
 */
class PaginationLinksFollowTest extends BaseFeatureTest
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->token = User::first()->createToken('test-api-token', ['api'])->plainTextToken;
    }

    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token];
    }

    /**
     * Follow links.next from $url the way an API client would.
     *
     * @return array<int, string|int> ids of every item received, in order
     */
    private function idsSeenFollowingNext(string $url, string $key): array
    {
        $ids = [];
        for ($hops = 0; $url !== null && $hops < 10; $hops++) {
            $this->app['auth']->forgetGuards();
            $this->app['session']->flush();

            $response = $this->getJson($url, $this->authHeaders());
            $response->assertOk();

            array_push($ids, ...array_column($response->json($key), 'id'));
            $url = $response->json('links.next');
        }

        return $ids;
    }

    private function assertEveryItemSeenOnce(int $expected, array $ids): void
    {
        $this->assertCount($expected, $ids, 'following links.next must return every item');
        $this->assertCount($expected, array_unique($ids), 'following links.next must not repeat items');
    }

    public function test_following_next_links_returns_every_file_in_a_folder(): void
    {
        $this->uploadMultipleFiles('Docs', ['f0.txt', 'f1.txt', 'f2.txt', 'f3.txt', 'f4.txt']);

        $ids = $this->idsSeenFollowingNext('/api/v1/files?path=Docs&per_page=2', 'files');

        $this->assertEveryItemSeenOnce(5, $ids);
    }

    public function test_following_next_links_returns_every_search_match(): void
    {
        $this->uploadMultipleFiles('', ['match0.txt', 'match1.txt', 'match2.txt', 'match3.txt', 'match4.txt']);

        $ids = $this->idsSeenFollowingNext('/api/v1/search?q=match&per_page=2', 'files');

        $this->assertEveryItemSeenOnce(5, $ids);
    }

    public function test_following_next_links_returns_every_favorite(): void
    {
        $this->uploadMultipleFiles('', ['f0.txt', 'f1.txt', 'f2.txt', 'f3.txt', 'f4.txt']);
        $this->postJson(
            '/api/v1/favorites',
            ['local_file_ids' => LocalFile::pluck('id')->all()],
            $this->authHeaders()
        )->assertOk();

        $ids = $this->idsSeenFollowingNext('/api/v1/favorites?per_page=2', 'favorites');

        $this->assertEveryItemSeenOnce(5, $ids);
    }

    public function test_following_next_links_returns_every_share(): void
    {
        $this->uploadMultipleFiles('', ['f0.txt']);
        $fileId = LocalFile::where('filename', 'f0.txt')->value('id');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/shares', ['fileList' => [$fileId]], $this->authHeaders())->assertOk();
        }

        $ids = $this->idsSeenFollowingNext('/api/v1/shares?per_page=2', 'shares');

        $this->assertEveryItemSeenOnce(5, $ids);
    }

    public function test_page_links_repeat_the_request_and_change_only_the_page(): void
    {
        $this->uploadMultipleFiles('Docs', ['f0.txt', 'f1.txt', 'f2.txt', 'f3.txt', 'f4.txt']);

        $links = $this->getJson('/api/v1/files?path=Docs&per_page=2&page=2', $this->authHeaders())
            ->assertOk()
            ->json('links');

        $base = url('/api/v1/files') . '?path=Docs&per_page=2&page=';
        $this->assertSame(
            ['first' => $base . '1', 'last' => $base . '3', 'prev' => $base . '1', 'next' => $base . '3'],
            $links
        );
    }
}
