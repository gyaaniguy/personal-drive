<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BaseFeatureTest;

class LoginThrottleTest extends BaseFeatureTest
{
    use RefreshDatabase;

    public function test_correct_password_logs_in_after_three_typos(): void
    {
        $this->makeLoginUser();

        $this->get(route('login'))->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->from(route('login'))->post(route('login'), [
                'username' => 'testuser',
                'password' => 'wrongpassword',
            ])->assertRedirect(route('login'));
            $this->get(route('login'))->assertOk();
        }

        $response = $this->from(route('login'))->post(route('login'), [
            'username' => 'testuser',
            'password' => 'password123',
        ]);

        $response->assertRedirect(route('drive', absolute: false));
        $this->assertAuthenticated();
    }

    public function test_opening_the_login_page_is_not_throttled(): void
    {
        $this->makeLoginUser();

        for ($i = 0; $i < 20; $i++) {
            $this->get(route('login'))->assertOk();
        }
    }

    public function test_throttled_login_post_returns_to_login_form_with_wait_time(): void
    {
        $this->makeLoginUser();

        // Different usernames so the per-username limit in LoginRequest is not reached.
        for ($i = 0; $i < 7; $i++) {
            $this->from(route('login'))->post(route('login'), [
                'username' => 'nouser' . $i,
                'password' => 'wrongpassword',
            ])->assertRedirect(route('login'));
        }

        $response = $this->from(route('login'))->post(route('login'), [
            'username' => 'testuser',
            'password' => 'password123',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('username');
        $this->assertMatchesRegularExpression('/\d+ seconds/', session('errors')->first('username'));
        $this->assertGuest();
    }

    public function test_per_username_lockout_shows_wait_time_on_the_username_field(): void
    {
        $this->makeLoginUser();

        for ($i = 0; $i < 5; $i++) {
            $this->from(route('login'))->post(route('login'), [
                'username' => 'testuser',
                'password' => 'wrongpassword',
            ])->assertRedirect(route('login'));
        }

        $response = $this->from(route('login'))->post(route('login'), [
            'username' => 'testuser',
            'password' => 'password123',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('username');
        $this->assertMatchesRegularExpression('/\d+ seconds/', session('errors')->first('username'));
        $this->assertGuest();
    }

    private function makeLoginUser(): void
    {
        User::create([
            'username' => 'testuser',
            'is_admin' => 1,
            'password' => 'password123',
        ]);
    }
}
