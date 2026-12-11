<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\PushEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The service worker swaps a push subscription the browser replaced, with nobody signed in. */
class PushSubscriptionRenewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/pwa/subscription/renew';

    private function payload(string $old, string $new = 'https://fcm.googleapis.com/fcm/send/new'): array
    {
        return ['old_endpoint' => $old, 'endpoint' => $new, 'keys' => ['p256dh' => 'new-key', 'auth' => 'new-auth']];
    }

    public function test_the_old_subscription_is_replaced_by_the_new_one(): void
    {
        $user = User::factory()->create(['status' => true, 'approved_at' => now()]);
        $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/old', 'key', 'auth');
        $user->updatePushSubscription('https://push.example/laptop', 'key', 'auth');

        $this->postJson(self::URL, $this->payload('https://fcm.googleapis.com/fcm/send/old'))->assertOk();

        $this->assertEqualsCanonicalizing(
            ['https://fcm.googleapis.com/fcm/send/new', 'https://push.example/laptop'],
            $user->pushSubscriptions()->pluck('endpoint')->all()
        );
        $new = $user->pushSubscriptions()->where('endpoint', 'https://fcm.googleapis.com/fcm/send/new')->first();
        $this->assertSame(['new-key', 'new-auth'], [$new->public_key, $new->auth_token]);
    }

    public function test_the_same_endpoint_only_gets_its_new_keys(): void
    {
        $user = User::factory()->create(['status' => true, 'approved_at' => now()]);
        $user->updatePushSubscription('https://push.example/phone', 'key', 'auth');

        $this->postJson(self::URL, $this->payload('https://push.example/phone', 'https://push.example/phone'))->assertOk();

        $this->assertSame(['new-key'], $user->pushSubscriptions()->pluck('public_key')->all());
    }

    public function test_an_unknown_endpoint_or_an_account_that_may_not_get_push_changes_nothing(): void
    {
        $this->postJson(self::URL, $this->payload('https://push.example/guessed'))->assertNotFound();

        $off = User::factory()->create(['status' => false, 'approved_at' => now()]);
        $off->updatePushSubscription('https://push.example/off', 'key', 'auth');
        $this->postJson(self::URL, $this->payload('https://push.example/off'))->assertNotFound();

        $this->assertSame(['https://push.example/off'], $off->pushSubscriptions()->pluck('endpoint')->all());
        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/new']);
    }

    public function test_the_service_worker_learns_its_subscription_was_dropped_and_swaps_it(): void
    {
        $user = User::factory()->create(['status' => true, 'approved_at' => now()]);
        $user->updatePushSubscription('https://push.example/phone', 'key', 'auth');
        $status = fn(string $endpoint) => $this->postJson('/api/pwa/subscription/status', ['endpoint' => $endpoint]);

        $status('https://push.example/phone')->assertOk()->assertJsonPath('expired', false);

        // the push service answered 410
        $user->pushSubscriptions()->update(['expired_at' => now()]);
        $status('https://push.example/phone')->assertOk()->assertJsonPath('expired', true);

        // the expired endpoint is still the proof for the swap
        $this->postJson(self::URL, $this->payload('https://push.example/phone'))->assertOk();
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/new'], $user->pushSubscriptions()->live()->pluck('endpoint')->all());
        $this->assertSame(1, $user->pushSubscriptions()->count());
    }

    public function test_the_status_of_an_unknown_endpoint_or_an_account_that_may_not_get_push_is_not_told(): void
    {
        $this->postJson('/api/pwa/subscription/status', ['endpoint' => 'https://push.example/guessed'])->assertNotFound();

        $off = User::factory()->create(['status' => false, 'approved_at' => now()]);
        $off->updatePushSubscription('https://push.example/off', 'key', 'auth');
        $this->postJson('/api/pwa/subscription/status', ['endpoint' => 'https://push.example/off'])->assertNotFound();
    }

    public function test_a_new_endpoint_must_be_an_address(): void
    {
        $this->postJson(self::URL, $this->payload('https://push.example/old', 'not an address'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('endpoint');
    }

    /**
     * The server POSTs every push to the endpoint: only https addresses of known push services, never
     * an internal host or another port (a way to make the server call them, or to scan them).
     */
    public function test_an_endpoint_must_be_a_known_push_service(): void
    {
        foreach ([
            'https://fcm.googleapis.com/fcm/send/abc',
            'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'https://wns2-par02p.notify.windows.com/w/?token=abc',
            'https://web.push.apple.com/abc',
        ] as $endpoint) {
            $this->assertTrue(PushEndpoint::allows($endpoint), $endpoint);
        }

        foreach ([
            'http://fcm.googleapis.com/fcm/send/abc',
            'https://fcm.googleapis.com:8443/fcm/send/abc',
            'https://user:pw@fcm.googleapis.com/x',
            'https://fcm.googleapis.com.evil.example/x',
            'https://evilfcm.googleapis.com/x',
            'https://push.services.mozilla.com/x',
            'https://127.0.0.1/x',
            'https://localhost/x',
            'https://169.254.169.254/latest',
            'file:///etc/passwd',
        ] as $endpoint) {
            $this->assertFalse(PushEndpoint::allows($endpoint), $endpoint);
        }
    }

    public function test_subscribing_or_renewing_to_another_address_is_refused_and_never_pushed_to(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $user->updatePushSubscription('https://push.example/old', 'key', 'auth');

        $this->postJson(self::URL, $this->payload('https://push.example/old', 'http://127.0.0.1:6379/'))
            ->assertUnprocessable()->assertJsonValidationErrors('endpoint');

        Sanctum::actingAs($user);
        $this->postJson('/api/pwa/subscribe', ['endpoint' => 'https://10.0.0.5/hook', 'keys' => ['p256dh' => 'k', 'auth' => 'a']])
            ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
        $this->postJson('/api/pwa/subscribe', ['endpoint' => ['array'], 'keys' => ['p256dh' => 'k', 'auth' => 'a']])
            ->assertUnprocessable();

        // saved before the check existed: kept, but never pushed to
        $user->pushSubscriptions()->create(['endpoint' => 'https://10.0.0.5/hook', 'public_key' => 'k', 'auth_token' => 'a']);
        $this->assertSame(['https://push.example/old'], $user->routeNotificationForWebPush()->pluck('endpoint')->all());
    }
}
