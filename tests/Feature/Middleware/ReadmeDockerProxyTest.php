<?php

namespace Tests\Feature\Middleware;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The Readme's Docker + Caddy server setup must give each visitor their own
 * rate-limit bucket, while a directly exposed app must keep ignoring
 * X-Forwarded-For from untrusted clients.
 */
class ReadmeDockerProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (!file_exists(public_path('build/manifest.json'))) {
            if (!file_exists(public_path('build'))) {
                mkdir(public_path('build'), 0777, true);
            }
            file_put_contents(public_path('build/manifest.json'), '{}');
        }
        User::create(['username' => 'admin', 'password' => bcrypt('password'), 'is_admin' => true]);
    }

    public function test_documented_docker_caddy_setup_rate_limits_each_visitor_separately()
    {
        $compose = $this->serverCompose();
        Config::set('app.proxy_ips', $compose['services']['personal-drive']['environment']['TRUSTED_PROXIES'] ?? false);
        // Caddy on the host reaches the container from the compose network gateway.
        $this->withServerVariables([
            'REMOTE_ADDR' => $compose['networks']['default']['ipam']['config'][0]['gateway'] ?? '172.18.0.1',
        ]);

        for ($i = 1; $i <= 9; $i++) {
            $this->withHeader('X-Forwarded-For', '203.0.113.' . $i)
                ->from('/login')
                ->post('/login', ['username' => 'nouser' . $i, 'password' => 'wrongpassword'])
                ->assertRedirect('/login')
                ->assertSessionHasErrors(['username' => trans('auth.failed')]);
        }
    }

    public function test_documented_trusted_proxy_does_not_trust_forwarded_for_from_direct_clients()
    {
        $compose = $this->serverCompose();
        Config::set('app.proxy_ips', $compose['services']['personal-drive']['environment']['TRUSTED_PROXIES'] ?? false);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);

        for ($i = 1; $i <= 7; $i++) {
            $this->withHeader('X-Forwarded-For', '203.0.113.' . $i)
                ->from('/login')
                ->post('/login', ['username' => 'nouser' . $i, 'password' => 'wrongpassword'])
                ->assertSessionHasErrors(['username' => trans('auth.failed')]);
        }
        $this->withHeader('X-Forwarded-For', '203.0.113.8')
            ->from('/login')
            ->post('/login', ['username' => 'nouser8', 'password' => 'wrongpassword'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('username');
        $this->assertStringContainsString('seconds', session('errors')->first('username'));
    }

    private function serverCompose(): array
    {
        $readme = file_get_contents(base_path('Readme.md'));
        $section = substr($readme, strpos($readme, '#### Server Instructions'));
        preg_match('/```[a-z]*\n(.*?)```/s', $section, $m);

        return Yaml::parse($m[1]);
    }
}
