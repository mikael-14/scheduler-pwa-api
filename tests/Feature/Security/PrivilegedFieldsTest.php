<?php

namespace Tests\Feature\Security;

use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use Filament\Auth\Pages\Register;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 8 (admin at sign-up): signing up and editing one's profile take only a
 * fixed list of fields. Role, approval, active state, panel access, the building key and a
 * verified email never come from the client, whatever extra fields it sends.
 */
class PrivilegedFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** What an attacker adds to the request. */
    private function escalation(): array
    {
        return [
            'role' => 'admin', 'roles' => ['Developer'], 'is_admin' => true,
            'status' => true, 'approved_at' => now()->toIso8601String(), 'panel_access' => true,
            'building_key' => true, 'email_verified_at' => now()->toIso8601String(), 'id' => 1,
        ];
    }

    private function assertNotPrivileged(User $user): void
    {
        $user = $user->fresh();
        $this->assertSame([], $user->getRoleNames()->all());
        $this->assertNull($user->approved_at);
        $this->assertFalse((bool) $user->building_key);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Developer', 'guard_name' => 'web']);
    }

    public function test_the_app_sign_up_ignores_role_approval_and_verification(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Mallory', 'email' => 'mallory@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ] + $this->escalation())->assertSuccessful();

        $user = User::where('email', 'mallory@example.com')->firstOrFail();
        $this->assertNotPrivileged($user);
        $this->assertFalse((bool) $user->panel_access);
        $this->assertNull($user->email_verified_at);
    }

    public function test_the_app_profile_edit_ignores_them_too(): void
    {
        $user = User::factory()->create(['approved_at' => null, 'status' => true, 'panel_access' => false, 'email_verified_at' => null]);
        Sanctum::actingAs($user);

        $this->putJson('/api/user', ['name' => 'Renamed', 'email' => $user->email, 'locale' => 'en'] + $this->escalation())->assertOk();
        $this->patchJson('/api/user', ['name' => 'Again'] + $this->escalation())->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('Again', $fresh->name);
        $this->assertNotPrivileged($fresh);
        $this->assertFalse((bool) $fresh->panel_access);
        $this->assertNull($fresh->email_verified_at);
    }

    public function test_the_panel_sign_up_and_profile_ignore_them(): void
    {
        Filament::setCurrentPanel('admin');

        Livewire::test(Register::class)
            ->fillForm([
                'name' => 'Eve', 'email' => 'eve@example.com',
                'password' => 'password123', 'passwordConfirmation' => 'password123',
            ] + $this->escalation())
            ->call('register');
        $eve = User::where('email', 'eve@example.com')->firstOrFail();
        $this->assertNotPrivileged($eve);
        $this->assertNull($eve->email_verified_at);

        // the panel's own profile page, with the extra fields forced into its state
        $member = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->actingAs($member);
        $approvedAt = $member->approved_at->toIso8601String();
        Livewire::test(EditProfile::class)
            ->set('data.roles', ['Developer'])
            ->set('data.building_key', true)
            ->set('data.approved_at', '2000-01-01 00:00:00')
            ->set('data.status', false)
            ->call('save');

        $fresh = $member->fresh();
        $this->assertSame([], $fresh->getRoleNames()->all());
        $this->assertFalse((bool) $fresh->building_key);
        $this->assertTrue((bool) $fresh->status);
        $this->assertSame($approvedAt, $fresh->approved_at->toIso8601String());
    }
}
