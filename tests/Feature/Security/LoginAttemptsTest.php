<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Security review, point 9 (sign-in attempts): signing in is limited per IP and per account. The
 * panel's own limit (Filament: 5 a minute) is per IP only, so guessing one admin's password from
 * many addresses was not limited; now each email takes at most 30 attempts an hour from every IP
 * together, as on POST /api/auth/login (AppServiceProvider::configureRateLimits).
 */
class LoginAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN_PAGE = \App\Filament\Pages\Auth\Login::class;

    /**
     * A sign-in attempt "from another address": Livewire's test requests all come from one IP, so
     * Filament's per-IP counter (WithRateLimiting::getRateLimitKey) is emptied first, which is what
     * a new address gets. The per-account counter is left as it is.
     */
    private function attemptFromAnotherAddress(string $email, string $password): \Livewire\Features\SupportTesting\Testable
    {
        foreach ([self::LOGIN_PAGE, \Filament\Auth\Pages\Login::class] as $component) {
            RateLimiter::clear('livewire-rate-limiter:' . sha1($component . '|authenticate|' . request()->ip()));
        }

        return Livewire::test(self::LOGIN_PAGE)
            ->fillForm(['email' => $email, 'password' => $password])
            ->call('authenticate');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
    }

    public function test_the_panel_uses_the_login_page_with_the_per_account_limit(): void
    {
        $this->assertSame(self::LOGIN_PAGE, Filament::getPanel('admin')->getLoginRouteAction());
    }

    public function test_one_account_takes_at_most_30_attempts_an_hour_from_any_number_of_addresses(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com', 'approved_at' => now(), 'status' => true]);

        // 30 wrong passwords, each from another address (the per-IP limit never kicks in)
        foreach (range(1, 30) as $i) {
            $this->attemptFromAnotherAddress('ADMIN@example.com', 'wrong-' . $i)->assertHasFormErrors(['email']);
        }

        // the 31st, now with the right password and from a new address: refused all the same
        $this->attemptFromAnotherAddress('admin@example.com', 'password')->assertNotified();
        $this->assertGuest();

        // another account is not affected
        User::factory()->create(['email' => 'other@example.com', 'approved_at' => now(), 'status' => true]);
        $this->attemptFromAnotherAddress('other@example.com', 'password')->assertHasNoFormErrors();
        $this->assertAuthenticated();

        // an hour later the account can sign in again
        auth()->logout();
        $this->travel(61)->minutes();
        $this->attemptFromAnotherAddress('admin@example.com', 'password')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_the_api_login_already_has_both_limits(): void
    {
        User::factory()->create(['email' => 'admin@example.com']);

        foreach (range(1, 30) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.1.0.$i"])
                ->postJson('/api/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong'])
                ->assertStatus(422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
            ->postJson('/api/auth/login', ['email' => 'admin@example.com', 'password' => 'password'])
            ->assertStatus(429);
    }
}
