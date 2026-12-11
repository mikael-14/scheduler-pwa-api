<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\EmailChangedNotice;
use App\Notifications\PwaConfirmEmailChange;
use App\Support\AvatarImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

class UserController extends Controller
{
    /** Largest profile photo accepted, in KB (it is stored much smaller, see AvatarImage). */
    private const AVATAR_MAX_KB = AvatarImage::MAX_KB;

    public function user(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'user' => $this->present($user),
            'permissions' => $user->permissionNamesForApps(),
        ]);
    }

    /**
     * The user as the PWA sees it: the photo as a full URL, whether there is a password to
     * confirm (accounts made with Google / Facebook have none) and the linked sign-in providers.
     */
    private function present(User $user): array
    {
        $avatar = $user->getFilamentAvatarUrl();

        return array_merge($user->toArray(), [
            'avatar_url' => $avatar ? asset($avatar) : null,
            'has_password' => $user->password !== null,
            'providers' => $user->socialiteUsers()->pluck('provider')->unique()->values()->all(),
        ]);
    }

    /**
     * Upload a new profile photo (jpg, png or webp, up to 10 MB), stored shrunk to avatar size.
     * Replaces the previous one.
     */
    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:' . self::AVATAR_MAX_KB],
        ]);

        $user = $request->user();
        $previous = $user->avatar_url;

        $image = AvatarImage::fromFile($request->file('avatar')->getRealPath());
        $path = 'avatars/' . Str::random(40) . '.' . $image['extension'];
        Storage::disk('public')->put($path, $image['contents']);

        $user->update(['avatar_url' => $path]);
        $this->deleteStoredAvatar($previous);

        return response()->json(['message' => __('Profile photo updated.'), 'user' => $this->present($user->fresh())]);
    }

    /** Remove the profile photo (the initials are shown instead). */
    public function deleteAvatar(Request $request)
    {
        $user = $request->user();
        $previous = $user->avatar_url;

        $user->update(['avatar_url' => null]);
        $this->deleteStoredAvatar($previous);

        return response()->json(['message' => __('Profile photo removed.'), 'user' => $this->present($user->fresh())]);
    }

    /** Only files the app stored itself (avatars/...) are ever deleted. */
    private function deleteStoredAvatar(?string $path): void
    {
        if ($path && str_starts_with($path, 'avatars/')) {
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * Devices signed in to this account (one API token each), most recently used first.
     */
    public function sessions(Request $request)
    {
        $user = $request->user();
        $currentId = $user->currentAccessToken()->id ?? null;

        $tokens = $user->tokens()
            // tokens replaced by a renewal live a few minutes longer: they are not other devices
            ->where(fn($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()->addMinutes(10)))
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => $tokens->map(fn(PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'created_at' => $token->created_at,
                'last_used_at' => $token->last_used_at,
                'current' => $token->id === $currentId,
            ])->values(),
        ]);
    }

    /** Sign out one other device. The current one signs out with POST /auth/logout. */
    public function revokeSession(Request $request, int $id)
    {
        $user = $request->user();

        if ($id === ($user->currentAccessToken()->id ?? null)) {
            return response()->json(['message' => __('Use sign out for this device.')], 422);
        }

        $deleted = $user->tokens()->whereKey($id)->delete();

        return $deleted
            ? response()->json(['message' => __('Device signed out.')])
            : response()->json(['message' => __('Device not found.')], 404);
    }

    /** Sign out every device except this one. */
    public function revokeOtherSessions(Request $request)
    {
        $user = $request->user();
        $currentId = $user->currentAccessToken()->id ?? null;

        $count = $user->tokens()->when($currentId, fn($query) => $query->whereKeyNot($currentId))->delete();

        return response()->json(['message' => __(':count device(s) signed out.', ['count' => $count])]);
    }

    /**
     * Replace the authenticated user's profile (all of name, email, locale are required).
     */
    public function update(Request $request)
    {
        return $this->save($request, partial: false);
    }

    /**
     * Update some fields of the authenticated user's profile.
     */
    public function patch(Request $request)
    {
        return $this->save($request, partial: true);
    }

    /**
     * Always acts on the authenticated user, never on an id from the request.
     * The profile photo has its own endpoints (POST / DELETE user/avatar).
     */
    private function save(Request $request, bool $partial)
    {
        $user = $request->user();
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'email' => [$required, 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'locale' => [$required, 'string', Rule::in(collect(config('app-locales.available'))->pluck('code')->all())],
            // Notification preferences: always optional, so existing clients keep working
            'email_notification' => ['sometimes', 'boolean'],
            'push_notification' => ['sometimes', 'boolean'],
            // "All notifications": other people's schedules too
            'all_email_notification' => ['sometimes', 'boolean'],
            'all_push_notification' => ['sometimes', 'boolean'],
            // reminder pushes while an important notification is unread (config/reminders.php)
            'push_reminders' => ['sometimes', 'boolean'],
            // The emails that can wait: each right away, or in a summary twice / once a day
            'email_digest' => ['sometimes', Rule::enum(\App\Enums\DigestFrequency::class)],
            // Changing the password or the email proves knowledge of the current password
            // (social-only accounts have none)
            'current_password' => [Rule::requiredIf(fn() => ($request->filled('password') || $this->changesEmail($request, $user)) && $user->password !== null), 'nullable', 'string'],
            'password' => ['sometimes', 'nullable', 'min:8', 'max:72', 'confirmed'],
        ]);

        $emailChanged = array_key_exists('email', $data) && $data['email'] !== $user->email;
        $passwordChanged = ! empty($data['password']);

        if ($passwordChanged || $emailChanged) {
            if ($user->password !== null && ! Hash::check($data['current_password'] ?? '', $user->password)) {
                return response()->json([
                    'message' => __('The current password is incorrect.'),
                    'errors' => ['current_password' => [__('The current password is incorrect.')]],
                ], 422);
            }
        }
        if (! $passwordChanged) {
            unset($data['password']);
        }
        unset($data['current_password']);

        // A confirmed address is only replaced once the new one is confirmed too: a link goes to
        // the new address and the account takes it when the link is opened (PwaConfirmEmailChange).
        // Otherwise anyone could put an address they do not own on their account and wait for its
        // owner to sign in with Google (User::claimWithVerifiedEmail). An address never confirmed
        // (a typo at sign-up) changes at once and must be confirmed before the API opens.
        $pendingEmail = $emailChanged && $user->hasVerifiedEmail() ? $data['email'] : null;
        if ($pendingEmail !== null) {
            unset($data['email']);
        }

        $oldEmail = $user->email;
        $user->fill($data);

        if ($emailChanged && $pendingEmail === null) {
            $user->email_verified_at = null;
        }

        $user->save();

        // Other devices must sign in again after a password or email change
        if ($passwordChanged || $emailChanged) {
            $currentTokenId = $user->currentAccessToken()->id ?? null;
            $user->tokens()
                ->when($currentTokenId, fn($query) => $query->where('id', '!=', $currentTokenId))
                ->delete();
        }

        if ($pendingEmail !== null) {
            $this->sendEmailChangeLink($user, $pendingEmail);
        } elseif ($emailChanged) {
            $this->announceEmailChange($user, $oldEmail);
        }

        return response()->json([
            'message' => __('User updated successfully.'),
            'user' => $this->present($user->fresh()),
            // the new address waiting for its link to be opened (the account keeps its email till then)
            'pending_email' => $pendingEmail,
        ]);
    }

    /** The confirmation link goes to the new address. Best effort, like the other emails. */
    private function sendEmailChangeLink(User $user, string $newEmail): void
    {
        try {
            Notification::route('mail', $newEmail)
                ->notify((new PwaConfirmEmailChange($user, $newEmail))->locale($user->preferredLocale()));
        } catch (\Throwable $e) {
            Log::error('Could not send the email change link: ' . $e->getMessage());
        }
    }

    private function changesEmail(Request $request, User $user): bool
    {
        return $request->filled('email') && $request->input('email') !== $user->email;
    }

    /**
     * The old address is warned (in case someone else made the change), the new one gets a
     * confirmation link. Best effort: the change is saved even if the mail server is down.
     */
    private function announceEmailChange(User $user, string $oldEmail): void
    {
        try {
            Notification::route('mail', $oldEmail)
                ->notify((new EmailChangedNotice($user->name, $user->email))->locale($user->preferredLocale()));
        } catch (\Throwable $e) {
            Log::error('Could not warn the old email address: ' . $e->getMessage());
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::error('Could not send the verification email: ' . $e->getMessage());
        }
    }
}
