<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\OnlineExamBase::class);
    }
    public function boot(): void
    {
        Validator::extend('max_bytes', fn ($attribute, $value, $params) => is_string($value) && strlen($value) <= (int) $params[0], 'Password must fit within 72 bytes.');
        ResetPassword::createUrlUsing(fn ($user, $token) => config('school.frontend').'/reset-password#'.http_build_query(['token' => $token, 'email' => $user->email]));
        RateLimiter::for('school-login', function ($request) {
            $key = hash('sha256', strtolower(is_string($request->input('login')) ? $request->input('login') : '').'|'.$request->ip());

            return [Limit::perMinute(30)->by('ip:'.$request->ip()), Limit::perMinute(5)->by($key)];
        });
    }
}

