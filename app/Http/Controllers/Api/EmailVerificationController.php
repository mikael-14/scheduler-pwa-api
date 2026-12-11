<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use App\Notifications\EmailChangedNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Email verification for the PWA. Accounts made with a password (and anyone who changes their
 * email) must confirm it before the rest of the API opens (EnsureUserIsApproved).
 * Google / Facebook sign-ups are verified by the provider and never come here.
 */
class EmailVerificationController extends Controller
{
    /**
     * The values of the emailed link (PwaVerifyEmail): a signed, expiring URL for this account
     * and the hash of its current email, so a link for an old address no longer works.
     * With `email`, a new address to confirm (an email change): the account takes it now.
     * No sign-in needed: the signature is the proof.
     */
    public function verify(Request $request, int $id, string $hash)
    {
        $user = User::find($id);
        // a link that confirms a new address (PwaConfirmEmailChange): signed with the rest
        $newEmail = $request->query('email');

        // an email change already confirmed (the link opened twice): nothing more to do
        if ($user && is_string($newEmail) && $newEmail !== '' && $user->email === $newEmail
            && $request->hasValidRelativeSignature()) {
            return response()->json(['message' => __('Your email address is confirmed.'), 'verified' => true]);
        }

        if (! $request->hasValidRelativeSignature()
            || ! $user
            || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json([
                'message' => __('This verification link is invalid or has expired.'),
                'code' => 'invalid_link',
            ], 403);
        }

        if (is_string($newEmail) && $newEmail !== '') {
            return $this->changeEmail($user, $newEmail);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return response()->json([
            'message' => __('Your email address is confirmed.'),
            'verified' => true,
        ]);
    }

    /**
     * The new address is confirmed: the account takes it now. The old address is told, in case
     * somebody else asked for it.
     */
    private function changeEmail(User $user, string $newEmail)
    {
        // taken by another account since the link was sent (removed accounts keep their email)
        if (User::withTrashed()->where('email', $newEmail)->whereKeyNot($user->getKey())->exists()) {
            return response()->json([
                'message' => __('The email has already been taken.'),
                'code' => 'email_taken',
            ], 422);
        }

        $oldEmail = $user->email;
        $user->forceFill(['email' => $newEmail, 'email_verified_at' => $user->freshTimestamp()])->save();

        try {
            Notification::route('mail', $oldEmail)
                ->notify((new EmailChangedNotice($user->name, $newEmail))->locale($user->preferredLocale()));
        } catch (\Throwable $e) {
            Log::error('Could not warn the old email address: ' . $e->getMessage());
        }

        return response()->json([
            'message' => __('Your email address is confirmed.'),
            'verified' => true,
        ]);
    }

    /** Send the link again, to the signed-in account's current email. */
    public function resend(Request $request)
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => __('Your email address is already confirmed.'), 'verified' => true]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => __('We sent a new confirmation link to :email.', ['email' => $user->email]), 'verified' => false]);
    }
}
