<?php

namespace Tests\Feature\Controllers\ShareControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

/**
 * One share can hold items picked from different folders (for example from
 * search results). Every shared folder must stay browsable for the guest.
 */
class ShareMixedFoldersTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload(
            [
                UploadedFile::fake()->createWithContent('docs/reports/q1.txt', 'q1'),
                UploadedFile::fake()->createWithContent('docs/reports/old/q0.txt', 'q0'),
                UploadedFile::fake()->createWithContent('docs/private.txt', 'private'),
                UploadedFile::fake()->createWithContent('archive/x.txt', 'x'),
                UploadedFile::fake()->createWithContent('archive/secret.txt', 'secret'),
                UploadedFile::fake()->createWithContent('work/2024/pics/p.txt', 'p'),
                UploadedFile::fake()->createWithContent('rootfile.txt', 'root'),
            ],
            ''
        );
    }

    public function test_folder_and_file_from_different_folders(): void
    {
        $this->share([$this->id('reports', 'docs'), $this->id('x.txt', 'archive')]);

        $this->assertListing('/shared/mix', ['reports', 'x.txt']);
        $this->assertListing('/shared/mix/reports', ['old', 'q1.txt']);
        $this->assertListing('/shared/mix/reports/old', ['q0.txt']);
    }

    public function test_file_listed_before_the_folder_does_not_change_the_result(): void
    {
        $this->share([$this->id('x.txt', 'archive'), $this->id('reports', 'docs')]);

        $this->assertListing('/shared/mix/reports', ['old', 'q1.txt']);
    }

    public function test_two_folders_from_different_parents_are_both_browsable(): void
    {
        $this->share([$this->id('reports', 'docs'), $this->id('pics', 'work/2024')]);

        $this->assertListing('/shared/mix', ['pics', 'reports']);
        $this->assertListing('/shared/mix/reports', ['old', 'q1.txt']);
        $this->assertListing('/shared/mix/pics', ['p.txt']);
    }

    public function test_two_folders_shared_from_one_folder_then_one_is_moved(): void
    {
        $this->postUpload([UploadedFile::fake()->createWithContent('docs/pics/p1.txt', 'p1')], '');
        $pics = $this->id('pics', 'docs');
        $this->createShare([$this->id('reports', 'docs'), $pics], '', -1, 'mix')->assertSessionHas('status', true);
        $this->post(
            route('drive.move-files'),
            ['_token' => csrf_token(), 'fileList' => [$pics], 'path' => 'archive']
        )->assertSessionHas('status', true);
        $this->logout();

        $this->assertListing('/shared/mix', ['pics', 'reports']);
        $this->assertListing('/shared/mix/reports', ['old', 'q1.txt']);
        $this->assertListing('/shared/mix/pics', ['p1.txt']);
    }

    public function test_guest_can_open_a_file_inside_each_shared_folder_but_not_next_to_it(): void
    {
        $inside = [$this->id('q0.txt', 'docs/reports/old'), $this->id('p.txt', 'work/2024/pics')];
        $outside = [$this->id('private.txt', 'docs'), $this->id('secret.txt', 'archive')];
        $this->share([$this->id('reports', 'docs'), $this->id('pics', 'work/2024'), $this->id('x.txt', 'archive')]);

        foreach ($inside as $id) {
            $this->get(route('drive.fetch-file', ['id' => $id, 'slug' => 'mix']))->assertOk();
        }
        foreach ($outside as $id) {
            $this->assertNotSame(
                200,
                $this->get(route('drive.fetch-file', ['id' => $id, 'slug' => 'mix']))->baseResponse->getStatusCode()
            );
        }
    }

    public function test_root_level_item_together_with_a_nested_folder(): void
    {
        $this->share([$this->id('rootfile.txt', ''), $this->id('reports', 'docs')]);

        $this->assertListing('/shared/mix', ['reports', 'rootfile.txt']);
        $this->assertListing('/shared/mix/reports', ['old', 'q1.txt']);
    }

    public function test_guest_listing_does_not_show_the_parent_folder_names(): void
    {
        $this->share([$this->id('reports', 'docs'), $this->id('x.txt', 'archive'), $this->id('pics', 'work/2024')]);

        $paths = collect($this->files('/shared/mix'))->pluck('public_path')->unique()->values()->all();
        $this->assertSame(['/'], $paths);

        $paths = collect($this->files('/shared/mix/reports/old'))->pluck('public_path')->all();
        $this->assertSame(['/reports/old/'], $paths);
    }

    public function test_guest_cannot_browse_by_the_real_parent_folder_names(): void
    {
        $this->share([$this->id('reports', 'docs'), $this->id('x.txt', 'archive')]);

        foreach (['docs', 'docs/reports', 'archive', 'old', 'work'] as $path) {
            $this->assertListing('/shared/mix/' . $path, []);
        }
    }

    /**
     * @param array<string> $ids
     */
    private function share(array $ids): void
    {
        $this->createShare($ids, '', -1, 'mix')->assertSessionHas('status', true);
        $this->logout();
        $this->assertGuest();
    }

    private function id(string $name, string $publicPath): string
    {
        return LocalFile::where('filename', $name)->where('public_path', $publicPath)->firstOrFail()->id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function files(string $url): array
    {
        return $this->get($url)->assertOk()->viewData('page')['props']['files'];
    }

    /**
     * @param array<string> $expectedNames
     */
    private function assertListing(string $url, array $expectedNames): void
    {
        $names = collect($this->files($url))->pluck('filename')->sort()->values()->all();

        $this->assertSame($expectedNames, $names, $url);
    }
}
