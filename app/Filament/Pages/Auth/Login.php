<?php

namespace App\Filament\Pages\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The admin panel's sign-in, with a limit per account on top of Filament's own per IP (5 a
 * minute): each email takes at most MAX_PER_EMAIL attempts an hour from every address together,
 * so one admin's password cannot be guessed from many addresses. The same numbers as the app's
 * POST /api/auth/login (AppServiceProvider::configureRateLimits). Nothing else changes.
 */
class Login extends BaseLogin
{
    public const MAX_PER_EMAIL = 30;

    private const DECAY_SECONDS = 3600;

    public function authenticate(): ?LoginResponse
    {
        $key = 'panel-login:email:' . sha1(Str::lower(trim((string) ($this->data['email'] ?? ''))));

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_EMAIL)) {
            $this->getRateLimitedNotification(
                new TooManyRequestsException(static::class, 'authenticate', request()->ip(), RateLimiter::availableIn($key))
            )?->send();

            return null;
        }

        // every attempt counts, as on the API: a right password does not reset an attacker's count
        RateLimiter::hit($key, self::DECAY_SECONDS);

        return parent::authenticate();
    }
}
