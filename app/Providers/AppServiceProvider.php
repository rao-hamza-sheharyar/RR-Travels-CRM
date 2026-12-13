<?php

namespace App\Providers;

use Laravel\Passkeys\Passkeys;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * RR_ATTENDANCE_PASSKEY_FOUNDATION_V2
         *
         * No package login or management routes are exposed.
         * Attendance will use dedicated user-bound endpoints.
         */
        Passkeys::ignoreRoutes();


        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            if (str_starts_with($email, 'qa.') && str_ends_with($email, '@rrtravels.local')) {
                return [
                    Limit::perMinute(300)->by('qa-e2e|'.$email.'|'.$request->ip()),
                    Limit::perHour(2000)->by('qa-e2e|'.$request->ip()),
                ];
            }

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perHour(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(2)->by($request->ip()),
            Limit::perHour(10)->by($request->ip()),
        ]);

        RateLimiter::for('crm-api', fn (Request $request) => [
            Limit::perMinute(120)->by((string) ($request->user()?->id ?? $request->ip())),
        ]);

        RateLimiter::for('webhooks', fn (Request $request) => [
            Limit::perMinute(300)->by($request->ip()),
        ]);
    }
}
