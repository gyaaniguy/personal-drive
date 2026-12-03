<?php

namespace Tests\Feature\Controllers\ShareControllers;

use App\Models\LocalFile;
use App\Models\Share;
use Illuminate\Http\UploadedFile;
use Tests\Feature\BaseFeatureTest;

class ShareGuestSlugPrecedenceTest extends BaseFeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();

        $this->postUpload(
            [
                UploadedFile::fake()->createWithContent('public-note.txt', 'public'),
                UploadedFile::fake()->createWithContent('vault/secret-plan.txt', 'secret'),
            ],
            ''
        );

        $publicFile = LocalFile::where('filename', 'public-note.txt')->firstOrFail();
        $vaultDir = LocalFile::where('filename', 'vault')->where('is_dir', true)->firstOrFail();

        // "pubshare" is open to anyone. "privshare" is password protected.
        $this->createShare([$publicFile->id], '', -1, 'pubshare')->assertSessionHas('status', true);
        $this->createShare([$vaultDir->id], 'secretpw', -1, 'privshare')->assertSessionHas('status', true);

        $this->logout();
        $this->assertGuest();
    }

    public function test_password_protected_share_asks_for_its_password(): void
    {
        $this->get('/shared/privshare')
            ->assertRedirect(route('shared.password', ['slug' => 'privshare']));
    }

    public function test_query_slug_does_not_replace_the_route_slug(): void
    {
        $response = $this->get('/shared/pubshare?slug=privshare');

        $response->assertOk();
        $response->assertInertia(
            fn($page) => $page
                ->component('Drive/ShareFilesGuestHome')
                ->where('slug', 'pubshare')
                ->has('files', 1)
                ->where('files.0.filename', 'public-note.txt')
        );
    }

    public function test_query_slug_does_not_list_a_folder_of_another_share(): void
    {
        $response = $this->get('/shared/pubshare?slug=privshare&path=vault');

        $response->assertOk();
        $response->assertInertia(
            fn($page) => $page
                ->component('Drive/ShareFilesGuestHome')
                ->where('slug', 'pubshare')
                ->where('files', [])
        );
    }

    public function test_query_slug_does_not_list_a_paused_share(): void
    {
        Share::where('slug', 'privshare')->update(['enabled' => false]);

        $response = $this->get('/shared/pubshare?slug=privshare&path=vault');

        $response->assertOk();
        $response->assertInertia(
            fn($page) => $page
                ->component('Drive/ShareFilesGuestHome')
                ->where('slug', 'pubshare')
                ->where('files', [])
        );
    }
}
