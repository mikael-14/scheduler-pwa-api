<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\FacebookProvider;
use Laravel\Sanctum\PersonalAccessToken;
use App\Support\DeviceName;

class AuthController extends Controller
{
    /**
     * Email + Password Login
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        // Always one password check, even without an account (or without a password: Google /
        // Facebook ones), so the response time does not tell which emails have an account
        $passwordMatches = Hash::check($credentials['password'], $user?->password ?? self::dummyHash());

        if (! $user || $user->password === null || ! $passwordMatches) {
            event(new Failed('sanctum', $user, $credentials));

            throw ValidationException::withMessages([
                'email' => [__('The provided credentials are incorrect.')],
            ]);
        }

        // Checked after the password so this cannot be used to probe which emails exist
        if (! $user->status) {
            return response()->json([
                'message' => __('Your account is inactive.'),
                'code' => 'account_inactive',
            ], 403);
        }

        event(new Login('sanctum', $user, false));

        $avatar = $user->getFilamentAvatarUrl();
        if ($avatar) {
            $user->avatar_url = asset($avatar);
        } else {
            $user->avatar_url = null;
        }
        $token = $user->createToken(DeviceName::fromRequest($request))->plainTextToken;
        $permissionsArray = $user->permissionNamesForApps();
        return response()->json([
            'token' => $token,
            'user' => $user,
            'permissions' => $permissionsArray
        ]);
    }

    /** A hash of a random value, made once per process, to compare against when there is no account. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }

    /**
     * Email + Password Register
     *
     * The account must confirm its email (a link is emailed, see PwaVerifyEmail) and then be
     * approved by an admin before the rest of the API opens.
     */
    public function register(Request $request)
    {
        // A field people never see (hidden in the PWA's form): only bots fill it in
        if (filled($request->input('website'))) {
            throw ValidationException::withMessages(['email' => [__('The registration could not be completed.')]]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            // bcrypt only reads the first 72 bytes
            'password' => ['required', 'min:8', 'max:72', 'confirmed'],
            // The PWA sends the language the visitor was using; otherwise the app default (pt)
            'locale' => ['nullable', 'string', \Illuminate\Validation\Rule::in(collect(config('app-locales.available'))->pluck('code')->all())],
        ]);

        // New accounts start with approved_at = null: they get a token (to read their own
        // state) but every other API route stays closed until an admin approves them.
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'locale' => $data['locale'] ?? app()->getLocale(),
            // signed up in the PWA: the app only, until an admin opens the panel to them
            'panel_access' => false,
        ]);

        event(new Login('sanctum', $user, false));

        // The account exists even if the mail server is down: the PWA's verify screen can resend
        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::error('Could not send the verification email: ' . $e->getMessage());
        }

        $token = $user->createToken(DeviceName::fromRequest($request))->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->fresh(),
        ], 201);
    }


    private const SOCIAL_PROVIDERS = ['facebook', 'google'];

    /** How long the person has to finish signing in at the provider. */
    private const SOCIAL_STATE_MINUTES = 10;

    /** How long a successful callback may be repeated by the browser (see repeatedCallback). */
    private const REPEATED_CALLBACK_SECONDS = 60;

    /** How long a replaced token keeps working after a refresh. */
    private const REFRESH_GRACE_MINUTES = 5;

    /**
     * A bare Socialite driver for the API flow: stateless (no session), with the callback
     * pointing at this API. It bypasses the Filament plugin, which serves the admin panel.
     */
    private function socialDriver(string $provider)
    {
        $config = config("services.{$provider}");
        $config['redirect'] = url("/api/auth/{$provider}/callback");

        return Socialite::buildProvider(
            match ($provider) {
                'google' => GoogleProvider::class,
                'facebook' => FacebookProvider::class,
            },
            $config
        )->stateless();
    }

    private function pwaUrl(): string
    {
        return rtrim((string) config('app.pwa_url', 'http://localhost:3000'), '/');
    }

    /**
     * Step 1 of the social login: the PWA asks where to send the person.
     *
     * The flow has no session, so the OAuth `state` is a random value remembered in the cache for a few
     * minutes (with the language the PWA is using). The callback only accepts a state it issued, once:
     * without it anyone could push a victim's browser through the callback with the attacker's code
     * and sign them in as the attacker.
     */
    public function redirectToProvider(Request $request, string $provider)
    {
        if (! in_array($provider, self::SOCIAL_PROVIDERS, true)) {
            return response()->json(['error' => __('Unsupported provider')], 400);
        }

        // The PWA's own random value, kept on the device that starts the sign-in and handed back with
        // the token: the PWA only accepts a token that comes with it, so a link carrying someone
        // else's token (#token=...) cannot sign a person into the wrong account
        $nonce = (string) $request->query('nonce', '');
        if ($nonce !== '' && ! preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce)) {
            return response()->json(['error' => __('Invalid sign-in request.')], 400);
        }

        $state = Str::random(40);
        Cache::put("social_state:{$state}", ['locale' => app()->getLocale(), 'nonce' => $nonce], now()->addMinutes(self::SOCIAL_STATE_MINUTES));

        $url = $this->socialDriver($provider)->with(['state' => $state])->redirect()->getTargetUrl();

        return response()->json(['url' => $url]);
    }

    /**
     * Step 2: the provider sends the person back here. They are sent on to the PWA with a Sanctum
     * token in the URL *fragment*, which browsers never send to servers (no logs, no Referer).
     */
    public function handleProviderCallback(Request $request, string $provider)
    {
        $pwaUrl = $this->pwaUrl();

        try {
            if (! in_array($provider, self::SOCIAL_PROVIDERS, true)) {
                throw new \InvalidArgumentException('Unsupported provider');
            }

            $state = (string) $request->query('state');
            $code = (string) $request->query('code');
            $issued = $state !== '' ? Cache::pull("social_state:{$state}") : null;

            if (! is_array($issued)) {
                if ($repeat = $this->repeatedCallback($provider, $state, $code, $request)) {
                    return $repeat;
                }

                throw new \RuntimeException('Missing, expired or reused OAuth state.');
            }

            $socialiteUser = $this->socialDriver($provider)->user();

            // The browser coming back from the provider carries its own Accept-Language;
            // a new account gets the language the person was using in the PWA instead.
            app()->setLocale($issued['locale']);

            $user = User::findOrCreateFromSocialite($socialiteUser, $provider);

            if (! $user->status) {
                return redirect()->away("{$pwaUrl}/login?error=account_inactive");
            }

            event(new Login('sanctum', $user, false));

            $newToken = $user->createToken(DeviceName::fromRequest($request));

            // Chrome on Android can send this same callback again a moment later (seen when it hands
            // the page over to the installed PWA), and only that second answer reaches the person
            if ($state !== '' && $code !== '') {
                Cache::put($this->callbackKey($provider, $state), [
                    'code' => hash('sha256', $code),
                    'user_id' => $user->id,
                    'nonce' => $issued['nonce'] ?? '',
                ], now()->addSeconds(self::REPEATED_CALLBACK_SECONDS));
            }

            return redirect()->away($this->pwaCallbackUrl($newToken->plainTextToken, $issued['nonce'] ?? ''));
        } catch (\Throwable $e) {
            // Enough to tell why a sign-in failed, never the code, state or token themselves
            Log::error('PWA Social Login Error: ' . $e->getMessage(), [
                'provider' => $provider,
                'exception' => $e::class,
                // the provider refused or the person backed out (e.g. access_denied, interaction_required)
                'provider_error' => $request->query('error'),
                'provider_error_description' => $request->query('error_description'),
                'provider_error_subtype' => $request->query('error_subtype'),
                'has_code' => $request->filled('code'),
                'has_state' => $request->filled('state'),
                'device' => DeviceName::fromRequest($request),
                'user_agent' => Str::limit((string) $request->userAgent(), 300, ''),
                'referer' => Str::limit((string) $request->headers->get('referer'), 100, ''),
            ]);

            return redirect()->away("{$pwaUrl}/login?error=auth_failed");
        }
    }

    private function callbackKey(string $provider, string $state): string
    {
        return "social_done:{$provider}:{$state}";
    }

    /**
     * The same callback (same state and code) arriving again shortly after it signed someone in:
     * the browser repeated the request, and only the repeat's answer reaches the person. The
     * provider's code cannot be exchanged twice, so the account the first request found gets a
     * new token. Once per callback.
     */
    private function repeatedCallback(string $provider, string $state, string $code, Request $request)
    {
        if ($state === '' || $code === '') {
            return null;
        }

        $done = Cache::pull($this->callbackKey($provider, $state));
        if (! is_array($done) || ! hash_equals($done['code'], hash('sha256', $code))) {
            return null;
        }

        $user = User::find($done['user_id']);
        if (! $user || ! $user->status) {
            return null;
        }

        // The first request's token is left alone: the answer that reaches the person is normally this
        // one, but if a browser ever kept the first, deleting its token would sign them straight out.
        // An unused token just expires (sanctum.expiration).

        // the sign-in itself was already recorded (authentication log) by the first request
        $token = $user->createToken(DeviceName::fromRequest($request))->plainTextToken;

        Log::info('PWA Social Login: repeated callback answered', ['provider' => $provider, 'user_id' => $user->id]);

        return redirect()->away($this->pwaCallbackUrl($token, $done['nonce'] ?? ''));
    }

    /** The PWA's callback screen, with the token (and the PWA's nonce) in the fragment. */
    private function pwaCallbackUrl(string $token, string $nonce): string
    {
        // both are URL-safe as they are (a Sanctum token "id|secret"; the nonce checked on the way in)
        return "{$this->pwaUrl()}/auth/callback#token={$token}" . ($nonce !== '' ? "&nonce={$nonce}" : '');
    }

    /**
     * Swap the current token for a fresh one, so a session lasts as long as the app is used
     * (each token still expires after sanctum.expiration). The PWA calls this about once a day.
     * The old token keeps working for a few minutes: requests already on their way, or another
     * open tab that has not picked up the new token yet, are not thrown out.
     */
    public function refresh(Request $request)
    {
        $current = $request->user()->currentAccessToken();

        if (! $current instanceof PersonalAccessToken) {
            return response()->json(['message' => __('Only API tokens can be renewed.')], 400);
        }

        $token = $request->user()->createToken($current->name)->plainTextToken;

        // never extends a token: only shortens it to the grace period
        $graceEnd = now()->addMinutes(self::REFRESH_GRACE_MINUTES);
        if (! $current->expires_at || $current->expires_at->greaterThan($graceEnd)) {
            $current->forceFill(['expires_at' => $graceEnd])->save();
        }

        return response()->json([
            'token' => $token,
            'expires_in' => (int) config('sanctum.expiration') * 60,
        ]);
    }

    /**
     * Logout (revoke token)
     */
    public function logout(Request $request)
    {
        $user = $request->user();
        $user->currentAccessToken()->delete();

        // the authentication log closes this device's entry (logout time), as for the admin panel
        event(new Logout('sanctum', $user));

        return response()->json(['message' => __('Logged out')]);
    }

}
