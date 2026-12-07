<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('auth-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            return [
                Limit::perMinute(10)->by($email . '|' . $request->ip()),
                Limit::perMinute(25)->by($request->ip()),
            ];
        });

        RateLimiter::for('admin-login', function (Request $request) {
            return Limit::perMinute(8)->by('admin|' . $request->ip());
        });

        RateLimiter::for('ai-heavy', function (Request $request) {
            $key = $request->user()?->id ? ('u:' . $request->user()->id) : ('ip:' . $request->ip());
            return Limit::perMinute(24)->by($key);
        });

        RateLimiter::for('doc-tools', function (Request $request) {
            $key = $request->user()?->id ? ('doc_u:' . $request->user()->id) : ('doc_ip:' . $request->ip());
            return Limit::perMinute(30)->by($key);
        });
    }
}