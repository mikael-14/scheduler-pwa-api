<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Models\SocialiteUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\Panel\Concerns\HasAvatars;
use Rappasoft\LaravelAuthenticationLog\Traits\AuthenticationLoggable;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\SoftDeletes;
use Filament\Models\Contracts\HasAvatar;
use Illuminate\Support\Facades\Log;
use OwenIt\Auditing\Contracts\Auditable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
// IMPORT THE SOCIALITE USER CONTRACT TO FIX THE TYPE-HINTING
use Laravel\Socialite\Contracts\User as ProviderUser;

class User extends Authenticatable implements FilamentUser, HasAvatar, Auditable, HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, AuthenticationLoggable, HasRoles, SoftDeletes, HasAvatars, \OwenIt\Auditing\Auditable, HasApiTokens, HasPushSubscriptions;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'status',
        'locale',
        'approved_at',
        'avatar_url',
        'building_key',
        // admin panel allowed; off = PWA only (canAccessPanel)
        'panel_access',
        'push_notification',
        'email_notification',
        // "all notifications": other people's schedules too (ScheduleActivity)
        'all_push_notification',
        'all_email_notification',
        // instant | twice | daily: how the emails that can wait arrive (EmailDigest)
        'email_digest',
        // reminder pushes while an important notification is unread (config/reminders.php)
        'push_reminders',
    ];

    /**
     * Every permission the user has, directly or through their roles, for apps to decide what
     * to show (the API checks each permission again). Not getPermissionNames(): that one only
     * lists permissions given directly to the user, and here they come from roles.
     *
     * @return list<string>
     */
    public function permissionNamesForApps(): array
    {
        return $this->getAllPermissions()->pluck('name')->unique()->sort()->values()->all();
    }

    /**
     * Never copied into the audit log: the audit only says the password changed, not its hash.
     *
     * @var list<string>
     */
    protected $auditExclude = [
        'password',
        'remember_token',
        'calendar_token',
    ];

    /** New accounts get every notification kind (same as the column defaults). */
    protected $attributes = [
        'push_notification' => true,
        'email_notification' => true,
        'all_push_notification' => true,
        'all_email_notification' => true,
        'email_digest' => 'twice', // DigestFrequency::DEFAULT
        'push_reminders' => true,
        'panel_access' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'push_reminded_at',
        // the secret of the calendar feed's address: only shown through CalendarController
        'calendar_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'password' => 'hashed',
            'building_key' => 'boolean',
            'panel_access' => 'boolean',
            'status' => 'boolean',
            'push_notification' => 'boolean',
            'email_notification' => 'boolean',
            'all_push_notification' => 'boolean',
            'all_email_notification' => 'boolean',
            'email_digest' => \App\Enums\DigestFrequency::class,
            'push_reminders' => 'boolean',
            'push_reminded_at' => 'datetime',
        ];
    }

    /** Notifications and mail are composed in the recipient's language. */
    public function preferredLocale(): string
    {
        return $this->locale ?: config('app.locale');
    }

    /**
     * Pushes go only to devices still reachable, not to subscriptions marked expired (App\Models\PushSubscription),
     * and only to known push services (App\Rules\PushEndpoint), also for subscriptions saved before that check.
     */
    public function routeNotificationForWebPush(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->pushSubscriptions()->live()->get()
            ->filter(fn($subscription) => \App\Rules\PushEndpoint::allows((string) $subscription->endpoint))
            ->values();
    }

    public function socialiteUsers()
    {
        return $this->hasMany(SocialiteUser::class, 'user_id', 'id');
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }

    public function scheduleUsers()
    {
        return $this->hasMany(ScheduleUser::class);
    }

    /** Deactivated or rejected (status off). Unknown (not loaded) counts as active. */
    public function isInactive(): bool
    {
        return array_key_exists('status', $this->attributes) && ! $this->status;
    }

    /**
     * `display_name`: the name, with "(Inactive)" for an inactive account, for the schedule
     * screens where people are listed as plain text (the avatar option view adds a badge).
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->name . ($this->isInactive() ? ' (' . __('Inactive') . ')' : '');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Allow active users and pending users 
        // Pending users will be redirected via middleware
        // add this method to acept only verified email addresses
        # $this->hasVerifiedEmail(); 
        // panel_access off: the account only uses the PWA (the API does not look at it)
        return (bool) $this->status && (bool) $this->panel_access;
    }
    // https://github.com/xlite-dev/filament-impersonate
    /**
     * By default, only Filament admins can impersonate other users. 
     * You can control this by adding a 'canImpersonate' method to your FilamentUser class
     */
    public function canImpersonate(): bool
    {
        return $this->can('impersonate_user') ? true : false;
    }
    /**
     * You can also control which targets can be impersonated.
     * Just add a 'canBeImpersonated' method to the user class with whatever logic you need
     */
    public function canBeImpersonated(?User $by = null): bool
    {
        // active, someone else, and never above whoever impersonates (a super admin, or someone
        // with permissions they lack): UserManagement
        $by ??= auth()->user();

        return (bool) $this->status && \App\Services\UserManagement::mayManageOther($by, $this);
    }

    public function isAdmin(): bool
    {
        return \App\Services\RoleAssignment::isSuperAdmin($this);
    }

    /**
     * Newest first (the panel's bell, the PWA's list). News from the same second, like the
     * alerts of one coverage:check run, by the day it is about, soonest first (data.sort_day).
     */
    public function notifications()
    {
        return $this->morphMany(\Illuminate\Notifications\DatabaseNotification::class, 'notifiable')
            ->latest()
            ->orderBy('data->sort_day');
    }

    /** The audits this user is the author of: what they changed (admin panel → user → Activity). */
    public function performedAudits(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(\Tapp\FilamentAuditing\Models\Audit::class, 'user');
    }

    public function getFilamentAvatarUrl(): ?string
    {
        // Return the full URL for the image or null if empty
        return $this->avatar_url ? Storage::url($this->avatar_url) : null;
    }

    protected static function booted()
    {
        // A new account (e.g. panel self-registration) starts in the language the visitor was using,
        // not in the column default
        static::creating(function (User $user) {
            if (empty($user->locale)) {
                $user->locale = app()->getLocale();
            }
        });

        // A deactivated or removed account must lose API access immediately, not at token expiry
        static::updated(function (User $user) {
            if ($user->wasChanged('status') && ! $user->status) {
                $user->tokens()->delete();
            }
        });
        static::deleted(fn(User $user) => $user->tokens()->delete());

        // A new account can be decided once its email is confirmed (Google / Facebook: at sign-up).
        // The approvers are told then, not before, so made-up addresses bother nobody.
        static::updated(function (User $user) {
            if ($user->wasChanged('email_verified_at') && $user->getOriginal('email_verified_at') === null
                && $user->approved_at === null && ! $user->isInactive()) {
                \App\Services\UserApprovers::tell($user);
            }
        });

        static::deleting(function ($user) {
            if ($user->schedules()->exists()) {
                return false; // Prevent deletion if the user has schedules
            }
            $user->socialiteUsers()->forceDelete();
        });
    }

    /**
     * Whether the provider vouches that the email belongs to the person logging in.
     * Google says so explicitly; Facebook only releases confirmed addresses.
     */
    public static function providerVerifiesEmail(ProviderUser $socialiteUser, string $provider): bool
    {
        if ($provider === 'facebook') {
            return true;
        }

        $raw = $socialiteUser instanceof \Laravel\Socialite\AbstractUser ? $socialiteUser->getRaw() : [];

        return filter_var($raw['email_verified'] ?? $raw['verified_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A social login whose provider vouches for this account's email has just proved who owns it.
     * If the email was never verified, whoever made the account with a password may not be that
     * person: someone can register with another person's address and wait for them to sign in
     * with Google ("pre-hijacking"). So that password is erased and every device signed out
     * (the owner can set a new one with "Forgot password"), then the email counts as verified.
     * The same goes for Google / Facebook sign-ins already linked to it: someone can sign up with
     * their own Google, change the email to another person's and wait. So every way in that did
     * not prove this address goes: the password, the linked sign-ins and every device's token.
     * An account whose email is already verified is left as it is.
     */
    public function claimWithVerifiedEmail(): void
    {
        if ($this->hasVerifiedEmail()) {
            return;
        }

        $this->forceFill(['password' => null, 'remember_token' => Str::random(60)]);
        // the caller links the provider that just proved the email, after this
        $this->dropUnprovenSignIns();

        $this->forceFill(['email_verified_at' => $this->freshTimestamp()])->save();
    }

    /**
     * Whoever proves an email that was never confirmed (a provider vouching for it, a password reset
     * link) is its owner, and the other ways into the account were not proved: the Google / Facebook
     * sign-ins linked to it and every device's token go. Nothing happens to a confirmed email.
     */
    public function dropUnprovenSignIns(): void
    {
        if ($this->hasVerifiedEmail()) {
            return;
        }

        $this->socialiteUsers()->forceDelete();
        $this->tokens()->delete();
    }

    /**
     * The PWA's verification email (sign-up with a password, email change): its link opens the
     * PWA, which confirms it with the API. The admin panel sends its own (Filament's).
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \App\Notifications\PwaVerifyEmail());
    }

    /**
     * Copy the provider's avatar to the public disk (used by the panel and the API social logins).
     * Best effort: a slow or broken avatar URL must not hang or fail the login.
     */
    public static function storeSocialAvatar(?string $avatarUrl): ?string
    {
        if (empty($avatarUrl)) {
            return null;
        }

        // only real web addresses (never file://, php://... or a local path)
        if (! in_array(strtolower((string) parse_url($avatarUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return null;
        }

        $temp = null;

        try {
            $avatarContents = \Illuminate\Support\Facades\Http::timeout(5)->get($avatarUrl)->throw()->body();

            // Re-drawn like an uploaded photo (AvatarImage): only a real image is ever stored,
            // shrunk, without whatever else the downloaded file carried
            $temp = tempnam(sys_get_temp_dir(), 'avatar');
            file_put_contents($temp, $avatarContents);
            $image = \App\Support\AvatarImage::fromFile($temp);

            $filename = 'avatars/' . Str::random(40) . '.' . $image['extension'];
            Storage::disk('public')->put($filename, $image['contents']);

            return $filename;
        } catch (\Throwable $e) {
            Log::error("Failed to download social avatar: " . $e->getMessage());

            return null;
        } finally {
            if ($temp && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Find or create a user from a Socialite login.
     *
     * @param ProviderUser $socialiteUser
     * @param string $provider
     * @return self
     */
    public static function findOrCreateFromSocialite(ProviderUser $socialiteUser, string $provider): self
    {
        // The browser can deliver the provider's callback twice at once. For an identity seen for the
        // first time both requests find nothing and both create the account or link; the slower one
        // hits a unique key, by when the faster one has written them: look again and use those.
        for ($attempt = 1; ; $attempt++) {
            try {
                return self::findOrCreateFromSocialiteOnce($socialiteUser, $provider);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    private static function findOrCreateFromSocialiteOnce(ProviderUser $socialiteUser, string $provider): self
    {
        // 1. Check if this exact social account provider link already exists
        $socialRelation = SocialiteUser::where('provider', $provider)
            ->where('provider_id', $socialiteUser->getId())
            ->first();

        if ($socialRelation) {
            return self::findOrFail($socialRelation->user_id);
        }

        // 2. If no direct social link exists, check if the email address exists in our system
        $email = $socialiteUser->getEmail();
        if (empty($email)) {
            throw new \DomainException('The provider did not return an email address.');
        }

        $user = self::where('email', $email)->first();

        // Never attach a social identity to an existing account on the strength of an unverified email
        if ($user && ! self::providerVerifiesEmail($socialiteUser, $provider)) {
            throw new \DomainException("Email from {$provider} is not verified; refusing to link to an existing account.");
        }

        if ($user) {
            // the provider just proved who owns the email: see claimWithVerifiedEmail
            $user->claimWithVerifiedEmail();
        } else {
            // Handle the Avatar Download (replicating your Filament logic)
            $avatarPath = self::storeSocialAvatar($socialiteUser->getAvatar());

            // 3. Create the new user record
            $user = self::create([
                'name' => $socialiteUser->getName() ?? $socialiteUser->getNickname() ?? 'User',
                'email' => $socialiteUser->getEmail(),
                'avatar_url' => $avatarPath, // FIXED: Corrected column name to match $fillable
                'locale' => app()->getLocale(),
                'status' => 1, // Ensure default status allows API access depending on your application rules
                'password' => null,
                // only the PWA's social sign-in comes here: the app only, until an admin opens the panel
                'panel_access' => false,
            ]);

            // the provider vouches for the email: nothing to verify (rarely, Google does not)
            if (self::providerVerifiesEmail($socialiteUser, $provider)) {
                $user->markEmailAsVerified();
            }
        }

        // 4. Link the social provider account to the user (handles both brand-new users 
        // and existing traditional users logging in via social for the first time)
        SocialiteUser::create([
            'user_id' => $user->id,
            'provider' => $provider,
            'provider_id' => $socialiteUser->getId(),
        ]);

        return $user;
    }

    /**
     * The audit's tags: what kind of change (approval, activation, profile, password...), and
     * "self" when the person changed their own account. See AuditTags.
     */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'user',
            in_array($this->getAuditEvent(), ['roles', 'permissions'], true) ? $this->getAuditEvent() : null,
            AuditTags::changed($this, 'approved_at') ? ($this->approved_at ? 'approved' : 'unapproved') : null,
            AuditTags::changed($this, 'status') ? 'activation' : null,
            // RejectUserAction: deactivated while still waiting for approval
            AuditTags::changed($this, 'status') && ! $this->status && ! $this->approved_at ? 'rejected' : null,
            AuditTags::changed($this, 'name', 'email', 'locale', 'avatar_url') ? 'profile' : null,
            AuditTags::changed($this, 'password') ? 'password' : null,
            AuditTags::changed($this, 'building_key') ? 'building-key' : null,
            AuditTags::changed($this, 'panel_access') ? 'panel-access' : null,
            AuditTags::changed($this, 'push_notification', 'email_notification', 'all_push_notification', 'all_email_notification', 'email_digest', 'push_reminders') ? 'notifications' : null,
            auth()->id() !== null && auth()->id() === $this->getKey() ? 'self' : null,
        ]);
    }

    /**
     * A password change says only that it changed (the hash is never copied, see $auditExclude),
     * so the entry is not empty and is kept.
     */
    public function transformAudit(array $data): array
    {
        if (AuditTags::changed($this, 'password')) {
            $data['old_values']['password_changed'] = false;
            $data['new_values']['password_changed'] = true;
        }

        return $data;
    }
}
