<?php

namespace Tests\Feature\Services;

use App\Http\Middleware\PreventSetupAccess;
use App\Models\Setting;
use App\Services\AdminConfigService;
use Illuminate\Support\Facades\File;
use Tests\Feature\BaseFeatureTest;

class StoragePathPublicFolderTest extends BaseFeatureTest
{
    private string $root;
    private string $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->before = Setting::getStoragePath();

        $this->root = sys_get_temp_dir() . '/pd_pub_' . uniqid();
        mkdir($this->root . '/public/sub', 0777, true);
        mkdir($this->root . '/public2', 0777, true);
        $this->app->usePublicPath($this->root . '/public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function post_path(string $path, string $route = 'admin-config.update')
    {
        return $this->post(route($route), ['_token' => csrf_token(), 'storage_path' => $path]);
    }

    private function assertRejected($response): void
    {
        $response->assertSessionHas('status', false);
        $response->assertSessionHas('message', 'Storage path must not be inside the public web folder');
        $this->assertSame($this->before, Setting::getStoragePath());
        $this->assertDirectoryDoesNotExist($this->root . '/public/' . CONTENT_SUBDIR);
    }

    public function test_public_folder_itself_is_rejected(): void
    {
        $this->assertRejected($this->post_path($this->root . '/public'));
    }

    public function test_public_folder_with_dotdot_is_rejected(): void
    {
        $result = app(AdminConfigService::class)->updateStoragePath($this->root . '/public2/../public');
        $this->assertSame(
            ['status' => false, 'message' => 'Storage path must not be inside the public web folder'],
            $result
        );
        $result = app(AdminConfigService::class)->updateStoragePath($this->root . '/public2/../public/new');
        $this->assertFalse($result['status']);
        $this->assertSame($this->before, Setting::getStoragePath());
    }

    public function test_subfolder_of_public_is_rejected(): void
    {
        $this->assertRejected($this->post_path($this->root . '/public/sub'));
    }

    public function test_non_existing_folder_inside_public_is_rejected(): void
    {
        $this->assertRejected($this->post_path($this->root . '/public/new/deep'));
        $this->assertDirectoryDoesNotExist($this->root . '/public/new');
    }

    public function test_symlink_into_public_is_rejected(): void
    {
        symlink($this->root . '/public', $this->root . '/link');
        $this->assertRejected($this->post_path($this->root . '/link'));
        $this->assertRejected($this->post_path($this->root . '/link/sub/x'));
    }

    public function test_setup_route_rejects_public_folder(): void
    {
        $response = $this->withoutMiddleware(PreventSetupAccess::class)
            ->post('/setup/storage', ['_token' => csrf_token(), 'storage_path' => $this->root . '/public']);
        $this->assertRejected($response);
    }

    public function test_sibling_folder_is_accepted(): void
    {
        $this->post_path($this->root . '/public2')
            ->assertSessionHas('message', 'Storage path updated successfully');
        $this->assertSame($this->root . '/public2', Setting::getStoragePath());
    }

    public function test_normal_temp_folder_is_accepted(): void
    {
        $this->post_path($this->root . '/other/data')
            ->assertSessionHas('message', 'Storage path updated successfully');
        $this->assertSame($this->root . '/other/data', Setting::getStoragePath());
    }
}
