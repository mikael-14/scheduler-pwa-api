<?php

namespace Tests\Feature;

use App\Filament\Actions\RejectUserAction;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\DashboardCounters;
use App\Models\Role;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Rejecting an account waiting for approval: deactivated, still not approved, out of the
 * "Pending Users" count, signed out of the PWA, and nobody is notified.
 */
class RejectUserTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');

        $role = $this->asSystem(function () {
            $role = Role::create(['name' => 'Admin', 'guard_name' => 'web']);
            foreach (['view_any_user', 'view_user', 'update_any_user', 'approve_user', 'independent_schedule'] as $name) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
            }

            return $role;
        });

        $this->admin = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->admin->assignRole($role);
    }

    private function pending(string $name = 'Stranger'): User
    {
        return User::factory()->create(['approved_at' => null, 'status' => true, 'name' => $name]);
    }

    public function test_rejecting_deactivates_without_notifying_and_leaves_the_count(): void
    {
        Notification::fake();
        $stranger = $this->pending();
        $stranger->createToken('pwa');
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('reject')->table($stranger))
            ->assertHasNoActionErrors();

        $stranger->refresh();
        $this->assertFalse((bool) $stranger->status);
        $this->assertNull($stranger->approved_at);
        $this->assertSame(0, $stranger->tokens()->count());
        Notification::assertNothingSent();

        // no longer waiting: neither the action nor the counter show them
        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('reject')->table($stranger));
        Livewire::test(DashboardCounters::class)->assertSee(__('Nobody is waiting'));
    }

    public function test_a_rejected_account_cannot_be_approved_until_active_again(): void
    {
        $stranger = $this->pending();
        $role = $this->asSystem(fn() => Role::create(['name' => 'Novo', 'guard_name' => 'web']));
        $this->actingAs($this->admin);
        $this->assertTrue(RejectUserAction::reject($stranger));
        $stranger->refresh();

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('approve')->table($stranger));
        $this->assertFalse(\App\Filament\Actions\ApproveUserAction::approve($stranger, [$role->id]));
        $this->assertNull($stranger->fresh()->approved_at);

        // in bulk it is skipped
        Livewire::test(ListUsers::class)
            ->selectTableRecords([$stranger->id])
            ->callAction(TestAction::make('approve')->table()->bulk(), ['roles' => [$role->id]]);
        $this->assertNull($stranger->fresh()->approved_at);

        // active again: waiting, Approve is back
        $stranger->update(['status' => true]);
        Livewire::test(ListUsers::class)->assertActionVisible(TestAction::make('approve')->table($stranger));
    }

    public function test_only_accounts_still_waiting_are_rejected(): void
    {
        $approved = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('reject')->table($approved));
        $this->assertFalse(RejectUserAction::reject($approved));
        $this->assertFalse(RejectUserAction::reject($this->admin));
        $this->assertTrue((bool) $approved->fresh()->status);
    }

    public function test_it_needs_approve_user(): void
    {
        $stranger = $this->pending();
        $viewer = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $viewer->givePermissionTo(Permission::firstOrCreate(['name' => 'view_any_user', 'guard_name' => 'web']));
        $this->actingAs($viewer);

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('reject')->table($stranger));
        $this->assertFalse(RejectUserAction::reject($stranger));
        $this->assertTrue((bool) $stranger->fresh()->status);
    }

    public function test_bulk_rejects_the_waiting_ones_and_skips_the_rest(): void
    {
        $a = $this->pending('A');
        $b = $this->pending('B');
        $approved = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$a->id, $b->id, $approved->id])
            ->callAction(TestAction::make('reject')->table()->bulk());

        $this->assertFalse((bool) $a->fresh()->status);
        $this->assertFalse((bool) $b->fresh()->status);
        $this->assertTrue((bool) $approved->fresh()->status);
    }
}
