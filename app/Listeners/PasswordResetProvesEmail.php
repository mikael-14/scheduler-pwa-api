<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;

/**
 * A password reset link went to the account's email, so whoever used it owns that address. When it
 * was never confirmed, the Google / Facebook sign-ins linked before and the other devices go
 * (User::dropUnprovenSignIns) and the email counts as confirmed. Covers the admin panel's reset;
 * the PWA's (PasswordResetController) does the same before this runs.
 */
class PasswordResetProvesEmail
{
    public function handle(PasswordReset $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || $user->hasVerifiedEmail()) {
            return;
        }

        $user->dropUnprovenSignIns();
        $user->markEmailAsVerified();
    }
}
