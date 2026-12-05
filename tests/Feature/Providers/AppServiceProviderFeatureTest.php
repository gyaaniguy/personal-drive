<?php

namespace Tests\Feature\Providers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\BaseFeatureTest;

class AppServiceProviderFeatureTest extends BaseFeatureTest
{
    use RefreshDatabase;

    public function test_shared_throttle_limit_enforced_via_route_post()
    {
        Auth::logout();
        // Send 7 allowed login POSTs; the 8th goes back to the login form with an error
        for ($i = 0; $i < 7; $i++) {
            $this->from(route('login'))->post(route('login'), ['username' => 'nouser' . $i, 'password' => 'wrong']);
        }
        $response = $this->from(route('login'))->post(route('login'), ['username' => 'nouser', 'password' => 'wrong']);
        $response->assertSessionHas('status', false);
        $response->assertSessionHasErrors('username');
        $response->assertRedirect(route('login'));

        RateLimiter::clear('login|' . '127.0.0.1');
        // Send 10 allowed requests, then confirm the per-minute cap trips
        for ($i = 0; $i < 10; $i++) {
            $this->get(route('shared.password', ['slug' => 'slug']));
        }
        $response = $this->get(route('shared.password', ['slug' => 'slug']));
        $response->assertSessionHas('status', false);
        $response->assertRedirect(route('rejected', ['message' => 'Too Many requests. Please try again later']));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }
}
