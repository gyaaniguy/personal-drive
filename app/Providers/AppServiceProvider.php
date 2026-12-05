<?php

namespace App\Providers;

use App\Exceptions\PersonalDriveExceptions\ThrottleException;
use App\Models\Setting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use PDOException;
use PragmaRX\Google2FAQRCode\Google2FA;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Google2FA::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        URL::forceScheme('http');

        if (config('app.env') === 'production' && !config('app.disable_https')) {
            URL::forceScheme('https');
        }
        try {
            if (!$this->app->runningUnitTests() && !Schema::hasTable('sessions')) {
                config(['session.driver' => 'file']);
            }
        } catch (QueryException | PDOException $e) {
            if (
                str_contains($e->getMessage(), 'readonly database')
                || str_contains(
                    $e->getMessage(),
                    'open database'
                )
            ) {
                http_response_code(500);
                echo 'Database error: check permissions on database.sqlite';
                exit;
            }
        }
        RateLimiter::for(
            'login',
            function (Request $request) {
                return Limit::perMinute(7)
                    ->by($request->ip())
                    ->response(
                        function (Request $request, array $headers) {
                            $seconds = (int) ($headers['Retry-After'] ?? 60);

                            throw ValidationException::withMessages([
                                'username' => trans('auth.throttle', [
                                    'seconds' => $seconds,
                                    'minutes' => ceil($seconds / 60),
                                ]),
                            ]);
                        }
                    );
            }
        );

        RateLimiter::for(
            'shared',
            function (Request $request) {
                return [
                    Limit::perMinute(10)
                        ->by($request->ip())
                        ->response(
                            function () {
                                throw ThrottleException::tooMany();
                            }
                        ),
                    Limit::perHour(20)
                        ->by($request->ip())
                        ->response(
                            function () {
                                throw ThrottleException::tooMany();
                            }
                        ),
                ];
            }
        );

        RateLimiter::for(
            'two-factor',
            function (Request $request) {
                return Limit::perMinute(5)
                    ->by($request->ip())
                    ->response(
                        function () {
                            throw ThrottleException::tooMany();
                        }
                    );
            }
        );

        RateLimiter::for(
            'guest',
            function (Request $request) {
                // This limit protects public share links. A logged-in user
                // is not a guest and must not be slowed down by it.
                if ($request->user()) {
                    return Limit::none();
                }

                return [
                    Limit::perMinute(60)
                        ->by($request->ip())
                        ->response(
                            function () {
                                throw ThrottleException::tooMany();
                            }
                        ),
                    Limit::perHour(300)
                        ->by($request->ip())
                        ->response(
                            function () {
                                throw ThrottleException::tooMany();
                            }
                        ),
                ];
            }
        );
        RateLimiter::for(
            'guest-thumb',
            function (Request $request) {
                if ($request->user()) {
                    return Limit::none();
                }

                // An album view loads one thumbnail per photo. They are small,
                // so they get their own budget and do not use up the 'guest'
                // one for previews and downloads.
                return Limit::perMinute(600)
                    ->by($request->ip())
                    ->response(
                        function () {
                            throw ThrottleException::tooMany();
                        }
                    );
            }
        );
        RateLimiter::for(
            'api',
            function (Request $request) {
                return Limit::perMinute(100)
                    ->by($request->user()?->id ?: $request->ip())
                    ->response(function () {
                        throw ThrottleException::tooMany();
                    });
            }
        );
    }
}
