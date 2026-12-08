<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** users.panel_access: off means the account uses only the PWA, never the admin panel. */
class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_new_accounts_have_panel_access(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($user->fresh()->panel_access);
    }

    public function test_user_without_panel_access_is_signed_out_of_the_panel(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => false]);

        $this->actingAs($user)->get('/admin')
            ->assertRedirect(filament()->getLoginUrl());

        $this->assertGuest();
    }

    /** Filament's login form refuses such accounts (the usual "credentials do not match"). */
    public function test_user_without_panel_access_is_refused_by_filament(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => false]);

        $this->assertFalse($user->canAccessPanel(filament()->getPanel('admin')));
    }

    public function test_user_without_panel_access_still_uses_the_api(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => false]);

        Sanctum::actingAs($user);

        $this->getJson('/api/user')->assertOk();
    }

    public function test_user_with_panel_access_reaches_the_panel(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => true]);

        $this->actingAs($user)->get('/admin')->assertOk();
    }

    public function test_pwa_sign_up_starts_without_panel_access(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'New Volunteer', 'email' => 'new@example.com',
            'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        ])->assertCreated();

        $this->assertFalse(User::where('email', 'new@example.com')->firstOrFail()->panel_access);
    }

    public function test_pwa_social_sign_up_starts_without_panel_access(): void
    {
        $google = (new \Laravel\Socialite\Two\User())
            ->setRaw(['email_verified' => true])
            ->map(['id' => 'g-1', 'name' => 'Social Volunteer', 'email' => 'social@example.com', 'avatar' => null]);

        $user = User::findOrCreateFromSocialite($google, 'google');

        $this->assertFalse($user->fresh()->panel_access);
    }

    public function test_pwa_social_sign_in_keeps_an_existing_accounts_panel_access(): void
    {
        $existing = User::factory()->create(['email' => 'admin@example.com', 'panel_access' => true]);
        $google = (new \Laravel\Socialite\Two\User())
            ->setRaw(['email_verified' => true])
            ->map(['id' => 'g-2', 'name' => 'Admin', 'email' => 'admin@example.com', 'avatar' => null]);

        $user = User::findOrCreateFromSocialite($google, 'google');

        $this->assertTrue($user->is($existing));
        $this->assertTrue($user->fresh()->panel_access);
    }

    public function test_the_app_cannot_change_panel_access(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => false]);

        Sanctum::actingAs($user);
        $this->patchJson('/api/user', ['panel_access' => true]);

        $this->assertFalse($user->fresh()->panel_access);
    }

    private function userManager(): User
    {
        $admin = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $role = Role::firstOrCreate(['name' => 'user-manager', 'guard_name' => 'web']);
        foreach (['view_any_user', 'view_user', 'update_any_user'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $admin->assignRole($role);

        return $admin;
    }

    public function test_the_users_table_shows_and_filters_panel_access(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->userManager());
        $appOnly = User::factory()->create(['panel_access' => false]);
        $panel = User::factory()->create(['panel_access' => true]);

        Livewire::test(ListUsers::class)
            ->assertTableColumnExists('panel_access')
            ->filterTable('panel_access', false)
            ->assertCanSeeTableRecords([$appOnly])
            ->assertCanNotSeeTableRecords([$panel]);
    }

    public function test_the_user_view_page_shows_the_account_and_notification_settings(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->userManager());
        $user = User::factory()->create(['panel_access' => false, 'locale' => 'en', 'email_verified_at' => null]);

        Livewire::test(ViewUser::class, ['record' => $user->getKey()])
            ->assertOk()
            ->assertSee(__('Admin panel'))
            ->assertSee('English')
            ->assertSee(__('Email summary'))
            ->assertSee(__('Push reminders'));
    }
}
