<?php

namespace Tests\Feature;

use App\Models\SocialiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as ProviderUser;
use Mockery;
use Tests\TestCase;

/** The PWA's Google / Facebook login (stateless Socialite, token handed over in the URL fragment). */
class SocialLoginApiTest extends TestCase
{
    use RefreshDatabase;

    private function fakeProvider(?ProviderUser $user = null): void
    {
        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('with')->andReturnUsing(function (array $params) use ($driver) {
            $driver->state = $params['state'] ?? null;

            return $driver;
        });
        $driver->shouldReceive('redirect')->andReturnUsing(
            fn() => redirect()->away('https://accounts.example/auth?state=' . $driver->state)
        );
        if ($user) {
            $driver->shouldReceive('user')->andReturn($user);
        }

        // swap, so a later call replaces the driver instead of stacking behind the first one
        $factory = Mockery::mock();
        $factory->shouldReceive('buildProvider')->andReturn($driver);
        Socialite::swap($factory);
    }

    private function providerUser(array $overrides = []): ProviderUser
    {
        return (new ProviderUser)->setRaw($overrides['raw'] ?? ['email_verified' => true])->map([
            'id' => $overrides['id'] ?? 'g-1',
            'name' => 'Social Person',
            'email' => $overrides['email'] ?? 'social@example.com',
            'avatar' => null,
        ]);
    }

    private function issueState(string $locale = 'pt'): string
    {
        $this->fakeProvider();
        $url = $this->withHeader('Accept-Language', $locale)->getJson('/api/auth/google/redirect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    /**
     * The PWA's nonce goes back with the token, also on a repeated callback, so the PWA can refuse a
     * #token=... link it did not start (someone else's token: a sign-in into the wrong account).
     */
    public function test_the_pwas_nonce_comes_back_with_the_token(): void
    {
        $nonce = str_repeat('aB3_-', 5);
        $this->fakeProvider();
        $url = $this->getJson('/api/auth/google/redirect?nonce=' . $nonce)->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->fakeProvider($this->providerUser());
        $callback = "/api/auth/google/callback?state={$query['state']}&code=abc";

        foreach ([$this->get($callback), $this->get($callback)] as $response) {
            $location = $response->assertRedirectContains('/auth/callback#token=')->headers->get('Location');
            parse_str(parse_url($location, PHP_URL_FRAGMENT), $fragment);
            $this->assertSame($nonce, $fragment['nonce']);
            $this->withToken($fragment['token'])->getJson('/api/user')->assertOk();
        }
    }

    public function test_without_a_nonce_the_token_comes_alone_and_a_malformed_nonce_is_refused(): void
    {
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());
        $location = $this->get("/api/auth/google/callback?state={$state}&code=abc")->headers->get('Location');
        $this->assertStringNotContainsString('nonce=', $location);

        $this->getJson('/api/auth/google/redirect?nonce=short')->assertStatus(400);
        $this->getJson('/api/auth/google/redirect?nonce=' . urlencode(str_repeat('a', 20) . '#x'))->assertStatus(400);
    }

    /**
     * Someone signs up with their own Google, then puts another person's address on the account. That
     * change now waits for the new address to confirm it (UserController); and should an account
     * carry an unconfirmed address with a Google sign-in linked anyway (Google does not vouch for
     * every address), the owner signing in with Google takes it over alone.
     */
    public function test_a_google_sign_in_linked_to_an_unconfirmed_address_is_dropped_when_its_owner_signs_in(): void
    {
        // the attacker's Google, linked to an account whose (unconfirmed) address is the victim's
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser(['id' => 'g-attacker', 'email' => 'victim@example.com', 'raw' => ['email_verified' => false]]));
        $this->get("/api/auth/google/callback?state={$state}&code=abc")->assertRedirectContains('/auth/callback#token=');
        $account = User::where('email', 'victim@example.com')->firstOrFail();
        $this->assertFalse($account->hasVerifiedEmail());

        // the real owner signs in with Google, which vouches for the address
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser(['id' => 'g-victim', 'email' => 'victim@example.com']));
        $location = $this->get("/api/auth/google/callback?state={$state}&code=def")->assertRedirectContains('/auth/callback#token=')->headers->get('Location');

        $account->refresh();
        $this->assertTrue($account->hasVerifiedEmail());
        $this->assertSame(['g-victim'], $account->socialiteUsers()->pluck('provider_id')->all());
        // only the owner's new token is left
        $this->assertSame(1, $account->tokens()->count());
        $this->withToken(explode('#token=', $location)[1])->getJson('/api/user')->assertOk();

        // the attacker's Google no longer opens it
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser(['id' => 'g-attacker', 'email' => 'attacker@example.com']));
        $this->get("/api/auth/google/callback?state={$state}&code=ghi")->assertRedirectContains('/auth/callback#token=');
        $this->assertNotSame($account->id, SocialiteUser::where('provider_id', 'g-attacker')->value('user_id'));
    }

    public function test_redirect_issues_a_state_and_rejects_unknown_providers(): void
    {
        $state = $this->issueState();
        $this->assertSame(40, strlen($state));

        $this->getJson('/api/auth/github/redirect')->assertStatus(400);
    }

    public function test_callback_without_a_valid_state_is_refused_and_creates_nothing(): void
    {
        $this->fakeProvider($this->providerUser());

        foreach (['/api/auth/google/callback', '/api/auth/google/callback?state=forged'] as $url) {
            $this->get($url)->assertRedirectContains('/login?error=auth_failed');
        }

        $this->assertSame(0, User::count());
    }

    public function test_new_social_user_gets_a_fragment_token_pending_approval_and_the_pwa_language(): void
    {
        $state = $this->issueState('en');
        $this->fakeProvider($this->providerUser());

        // the browser coming back from Google speaks Portuguese; the PWA user chose English
        $response = $this->withHeader('Accept-Language', 'pt')->get("/api/auth/google/callback?state={$state}&code=abc");

        $location = $response->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/auth/callback#token=', $location);
        $this->assertStringNotContainsString('?token=', $location);

        $user = User::where('email', 'social@example.com')->firstOrFail();
        $this->assertSame('en', $user->locale);
        $this->assertNull($user->approved_at);
        $this->assertDatabaseHas('socialite_users', ['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-1']);

        // the token works for reading the account state, which is what the PWA does next
        $token = explode('#token=', $location)[1];
        $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('user.email', 'social@example.com');
    }

    public function test_a_failed_callback_logs_why_without_the_secrets(): void
    {
        $state = $this->issueState();
        $this->fakeProvider();
        Log::spy();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/150.0 Mobile Safari/537.36')
            ->get("/api/auth/google/callback?state={$state}&error=access_denied&error_description=Denied")
            ->assertRedirectContains('/login?error=auth_failed');

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($state) {
            return str_starts_with($message, 'PWA Social Login Error: ')
                && $context['provider'] === 'google'
                && $context['provider_error'] === 'access_denied'
                && $context['provider_error_description'] === 'Denied'
                && $context['has_code'] === false
                && $context['has_state'] === true
                && $context['device'] === 'Chrome · Android'
                && ! str_contains(json_encode($context), $state);
        });
    }

    public function test_state_is_single_use(): void
    {
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/auth/callback#token=');
        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/login?error=auth_failed');
    }

    /**
     * Chrome on Android sent the same callback twice (production, 2026-12-10): the first signed in,
     * the second, the only one the person saw, failed on the used state. The repeat now signs in too.
     */
    public function test_a_repeated_callback_signs_in_once_more(): void
    {
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());
        $url = "/api/auth/google/callback?state={$state}&code=abc";

        $first = $this->get($url)->assertRedirectContains('/auth/callback#token=')->headers->get('Location');
        $second = $this->get($url)->assertRedirectContains('/auth/callback#token=')->headers->get('Location');

        $user = User::where('email', 'social@example.com')->firstOrFail();
        $this->assertNotSame($first, $second);
        // both answers work, whichever one the browser kept
        $this->assertSame(2, $user->tokens()->count());
        $this->withToken(explode('#token=', $first)[1])->getJson('/api/user')->assertOk();
        $this->assertSame(1, User::count());

        $token = explode('#token=', $second)[1];
        $this->withToken($token)->getJson('/api/user')->assertOk();

        // once only
        $this->get($url)->assertRedirectContains('/login?error=auth_failed');
    }

    public function test_a_repeat_needs_the_same_code_and_comes_within_a_minute(): void
    {
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());
        $this->get("/api/auth/google/callback?state={$state}&code=abc")->assertRedirectContains('/auth/callback#token=');

        $this->get("/api/auth/google/callback?state={$state}&code=other")->assertRedirectContains('/login?error=auth_failed');
        $this->get("/api/auth/facebook/callback?state={$state}&code=abc")->assertRedirectContains('/login?error=auth_failed');

        $this->travel(61)->seconds();
        $this->get("/api/auth/google/callback?state={$state}&code=abc")->assertRedirectContains('/login?error=auth_failed');
    }

    public function test_a_repeat_is_refused_once_the_account_is_deactivated(): void
    {
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());
        $url = "/api/auth/google/callback?state={$state}&code=abc";
        $this->get($url)->assertRedirectContains('/auth/callback#token=');

        User::where('email', 'social@example.com')->update(['status' => false]);

        $this->get($url)->assertRedirectContains('/login?error=auth_failed');
    }

    public function test_unverified_email_never_links_to_an_existing_account(): void
    {
        $existing = User::factory()->create(['email' => 'social@example.com', 'approved_at' => now(), 'status' => true]);
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser(['raw' => ['email_verified' => false]]));

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/login?error=auth_failed');
        $this->assertSame(0, SocialiteUser::where('user_id', $existing->id)->count());
    }

    public function test_inactive_accounts_are_sent_back_to_login(): void
    {
        $user = User::factory()->create(['email' => 'social@example.com', 'approved_at' => now(), 'status' => false]);
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/login?error=account_inactive');
        $this->assertSame(0, $user->tokens()->count());
    }

    /**
     * The browser can deliver the provider's callback twice at once. For a Google account seen for
     * the first time, both requests find nothing and both create; the slower one must sign in
     * to what the faster one made instead of failing. The race is replayed by letting the
     * "other request" write its rows just before this one inserts.
     */
    public function test_a_parallel_callback_creating_the_same_new_account_still_signs_in(): void
    {
        $raced = false;
        $other = null;
        User::creating(function (User $user) use (&$raced, &$other) {
            if ($raced || $user->email !== 'social@example.com') {
                return;
            }
            $raced = true;
            $other = User::factory()->create(['email' => 'social@example.com']);
            SocialiteUser::create(['user_id' => $other->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        });

        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/auth/callback#token=');
        $this->assertNotNull($other);
        $this->assertSame(1, User::where('email', 'social@example.com')->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    /** Same race when Google is linked to an account made with email + password. */
    public function test_a_parallel_callback_linking_the_same_existing_account_still_signs_in(): void
    {
        $user = User::factory()->create(['email' => 'social@example.com', 'approved_at' => now(), 'status' => true]);

        $raced = false;
        SocialiteUser::creating(function () use (&$raced, $user) {
            if ($raced) {
                return;
            }
            $raced = true;
            SocialiteUser::create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        });

        $state = $this->issueState();
        $this->fakeProvider($this->providerUser());

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/auth/callback#token=');
        $this->assertTrue($raced);
        $this->assertSame(1, SocialiteUser::where('provider_id', 'g-1')->count());
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_returning_social_user_logs_into_the_same_account(): void
    {
        $user = User::factory()->create(['email' => 'other@example.com', 'approved_at' => now(), 'status' => true]);
        SocialiteUser::create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        $state = $this->issueState();
        $this->fakeProvider($this->providerUser(['email' => 'changed@example.com']));

        $this->get("/api/auth/google/callback?state={$state}")->assertRedirectContains('/auth/callback#token=');
        $this->assertSame(1, User::count());
        $this->assertSame(1, $user->tokens()->count());
    }
}
