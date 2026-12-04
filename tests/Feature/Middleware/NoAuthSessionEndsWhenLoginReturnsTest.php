<?php

namespace Tests\Feature\Middleware;

use App\Models\LocalFile;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\BaseFeatureTest;

/**
 * A session that was logged in by no-auth mode (DISABLE_AUTH=true) must stop
 * working everywhere once login is turned back on, not only on the drive pages.
 */
class NoAuthSessionEndsWhenLoginReturnsTest extends BaseFeatureTest
{
    private const REFERER = ['Referer' => 'http://localhost/drive'];

    private string $fileId;

    /** Makes the next request behave like a new HTTP request that carries only its cookies. */
    private function freshRequestState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->app['session']->driver()->flush();
    }

    private function setUpDriveWithPrivateFile(): void
    {
        $this->withoutVite();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
        $this->uploadFile('', 'private.txt', 1);
        $this->fileId = LocalFile::where('filename', 'private.txt')->value('id');
        $this->logout();
        $this->freshRequestState();
    }

    /** A visitor opens the drive in no-auth mode, then the admin turns login back on. */
    private function sessionFromNoAuthMode(): string
    {
        $this->setUpDriveWithPrivateFile();

        config(['app.disable_auth' => true]);
        $this->get('/drive')->assertOk();
        $sessionId = $this->app['session']->getId();

        config(['app.disable_auth' => false]);
        $this->freshRequestState();

        return $sessionId;
    }

    private function withSessionCookie(string $sessionId): static
    {
        return $this->withCredentials()->withCookie(config('session.cookie'), $sessionId);
    }

    public function test_api_refuses_a_no_auth_mode_session_after_login_is_back_on(): void
    {
        $sessionId = $this->sessionFromNoAuthMode();

        $response = $this->withSessionCookie($sessionId)->getJson('/api/v1/files', self::REFERER);

        $response->assertStatus(401);
    }

    public function test_api_does_not_delete_for_a_no_auth_mode_session_after_login_is_back_on(): void
    {
        $sessionId = $this->sessionFromNoAuthMode();

        $response = $this->withSessionCookie($sessionId)->deleteJson('/api/v1/files/' . $this->fileId, [], self::REFERER);

        $response->assertStatus(401);
        $this->assertDatabaseHas('local_files', ['id' => $this->fileId]);
    }

    public function test_file_fetch_refuses_a_no_auth_mode_session_after_login_is_back_on(): void
    {
        $sessionId = $this->sessionFromNoAuthMode();

        $response = $this->withSessionCookie($sessionId)->get('/fetch-file/' . $this->fileId);

        $base = $response instanceof TestResponse ? $response->baseResponse : $response;
        $this->assertNotInstanceOf(BinaryFileResponse::class, $base);
        $this->assertSame(302, $base->getStatusCode());
        $this->assertStringContainsString('/rejected', (string) $base->headers->get('Location'));
    }

    public function test_file_download_refuses_a_no_auth_mode_session_after_login_is_back_on(): void
    {
        $sessionId = $this->sessionFromNoAuthMode();

        $response = $this->withSessionCookie($sessionId)->post('/download-files', ['fileList' => [$this->fileId]]);

        $base = $response instanceof TestResponse ? $response->baseResponse : $response;
        $this->assertSame(302, $base->getStatusCode());
        $this->assertStringContainsString('/rejected', (string) $base->headers->get('Location'));
    }

    public function test_no_auth_mode_session_stays_refused_on_later_requests(): void
    {
        $sessionId = $this->sessionFromNoAuthMode();

        $this->withSessionCookie($sessionId)->getJson('/api/v1/files', self::REFERER);
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->withSessionCookie($sessionId)->getJson('/api/v1/files', self::REFERER)->assertStatus(401);
    }

    public function test_api_still_accepts_a_real_login_session(): void
    {
        $this->setUpDriveWithPrivateFile();

        $this->actingAs(User::where('is_admin', true)->firstOrFail());
        $response = $this->getJson('/api/v1/files', self::REFERER);

        $response->assertOk();
        $this->assertContains('private.txt', array_column($response->json('files'), 'filename'));
    }
}
