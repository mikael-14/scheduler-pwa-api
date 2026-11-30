<?php

namespace Tests\Feature;

use App\Filament\Actions\ApproveUserAction;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleAssignment;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Approving gives only roles within reach, and "Can be assigned" keeps a role for super admins. */
class RoleAssignableTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = [
        'view_any_user', 'view_user', 'create_user', 'update_any_user', 'approve_user', 'assign_role_user',
        'view_any_role', 'view_role', 'create_role', 'update_role', 'delete_role', 'view_any_schedule',
    ];

    private Role $novo;
    private Role $experiente;
    private Role $locked;
    private Role $developer;
    private User $admin;
    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');

        $this->novo = $this->role('Novo', ['view_any_schedule']);
        $this->experiente = $this->role('Experiente', ['view_any_schedule']);
        $this->locked = $this->role('Aprovador', ['view_any_schedule'], false); // within the admin's permissions
        $this->developer = $this->role('Developer', [...self::ADMIN, 'delete_user']); // ticked, but above the admin
        $this->admin = $this->userWith($this->role('Admin', self::ADMIN));
        $this->boss = $this->userWith($this->role('super_admin', [...self::ADMIN, 'delete_user']));
    }

    private function role(string $name, array $permissions = [], bool $assignable = true): Role
    {
        return $this->asSystem(function () use ($name, $permissions, $assignable) {
            $role = Role::create(['name' => $name, 'guard_name' => 'web', 'assignable' => $assignable]);
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
            }

            return $role;
        });
    }

    private function userWith(Role ...$roles): User
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function pending(Role ...$roles): User
    {
        $user = $this->userWith(...$roles);
        $user->update(['approved_at' => null]);

        return $user;
    }

    private function names(User $user): array
    {
        return $user->fresh()->roles->pluck('name')->sort()->values()->all();
    }

    private function assertStillPending(User $user, array $roles = []): void
    {
        $this->assertNull($user->fresh()->approved_at);
        $this->assertSame($roles, $this->names($user));
    }

    public function test_what_is_offered(): void
    {
        $names = fn(User $user) => collect(RoleAssignment::options($user))->sort()->values()->all();

        $this->assertSame(['Admin', 'Experiente', 'Novo'], $names($this->admin));
        $this->assertSame(['Admin', 'Aprovador', 'Developer', 'Experiente', 'Novo', 'super_admin'], $names($this->boss));

        // a developer makes other developers only while the role is ticked
        $dev = $this->userWith($this->developer);
        $this->assertContains('Developer', $names($dev));
        $this->developer->update(['assignable' => false]);
        $this->assertNotContains('Developer', $names($dev));
    }

    public function test_approving_with_several_roles(): void
    {
        $user = $this->pending();

        Livewire::actingAs($this->admin)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user), ['roles' => [$this->novo->id, $this->experiente->id]])
            ->assertHasNoFormErrors();

        $this->assertNotNull($user->fresh()->approved_at);
        $this->assertSame(['Experiente', 'Novo'], $this->names($user));
    }

    public function test_approving_never_gives_a_role_above_or_switched_off(): void
    {
        $user = $this->pending();
        $this->actingAs($this->admin);

        foreach ([$this->developer, $this->locked, Role::findByName('super_admin')] as $role) {
            // through the form: refused
            Livewire::test(ListUsers::class)
                ->callAction(TestAction::make('approve')->table($user), ['roles' => [$this->novo->id, $role->id]])
                ->assertHasErrors();
            $this->assertStillPending($user);

            Livewire::test(ListUsers::class)
                ->selectTableRecords([$user->id])
                ->callAction(TestAction::make('approve')->table()->bulk(), ['roles' => [$role->id]])
                ->assertHasErrors();
            $this->assertStillPending($user);

            // past the form: refused too, the good role included
            $this->assertFalse(ApproveUserAction::approve($user, [$this->novo->id, $role->id]));
            $this->assertStillPending($user);
        }

        // no role at all, or one that does not exist
        $this->assertFalse(ApproveUserAction::approve($user, []));
        $this->assertFalse(ApproveUserAction::approve($user, [999999]));
        $this->assertStillPending($user);
    }

    public function test_a_super_admin_approves_with_any_role(): void
    {
        $user = $this->pending();

        Livewire::actingAs($this->boss)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user), ['roles' => [$this->locked->id, $this->developer->id]])
            ->assertHasNoFormErrors();

        $this->assertSame(['Aprovador', 'Developer'], $this->names($user));
    }

    public function test_approve_user_is_enough_and_needed(): void
    {
        $user = $this->pending();

        $this->actingAs($this->userWith($this->role('Viewer', ['view_any_user', 'assign_role_user', 'view_any_schedule'])));
        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('approve')->table($user));
        $this->assertFalse(ApproveUserAction::approve($user, [$this->novo->id]));

        $this->actingAs($this->userWith($this->role('Approver', ['view_any_user', 'approve_user', 'view_any_schedule'])));
        $this->assertTrue(ApproveUserAction::approve($user, [$this->novo->id]));
        $this->assertSame(['Novo'], $this->names($user));
    }

    public function test_nobody_approves_themselves_or_an_account_above_them(): void
    {
        $above = $this->pending($this->developer);
        $novo = $this->pending();
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('approve')->table($above));
        $this->assertFalse(ApproveUserAction::approve($above, [$this->novo->id]));
        $this->assertFalse(ApproveUserAction::approve($this->admin, [$this->novo->id]));

        // in bulk those are skipped, the rest approved
        Livewire::test(ListUsers::class)
            ->selectTableRecords([$above->id, $novo->id])
            ->callAction(TestAction::make('approve')->table()->bulk(), ['roles' => [$this->novo->id]])
            ->assertHasNoFormErrors();

        $this->assertStillPending($above, ['Developer']);
        $this->assertSame(['Novo'], $this->names($novo));
    }

    public function test_approving_keeps_the_roles_they_already_have(): void
    {
        $user = $this->pending($this->locked, $this->experiente);

        // Aprovador is not on offer, Experiente is already chosen
        Livewire::actingAs($this->admin)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user))
            ->assertHasNoFormErrors();

        $this->assertNotNull($user->fresh()->approved_at);
        $this->assertSame(['Aprovador', 'Experiente'], $this->names($user));
    }

    public function test_saving_a_user_keeps_the_role_that_is_switched_off(): void
    {
        $user = $this->userWith($this->novo, $this->locked);

        Livewire::actingAs($this->admin)->test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertFormSet(['role' => [$this->novo->id]])
            ->assertSee(__('Other roles'))
            ->set('data.role', [$this->experiente->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['role' => [$this->experiente->id]]);
        $this->assertSame(['Aprovador', 'Experiente'], $this->names($user));

        RoleAssignment::sync($this->admin, $user->fresh(), []);
        $this->assertSame(['Aprovador'], $this->names($user));
    }

    public function test_a_super_admin_takes_it_away(): void
    {
        $user = $this->userWith($this->locked);

        Livewire::actingAs($this->boss)->test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertFormSet(['role' => [$this->locked->id]])
            ->assertDontSee(__('Other roles'))
            ->set('data.role', [])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([], $this->names($user));
    }

    public function test_editing_and_creating_users_never_gives_it(): void
    {
        $user = $this->userWith($this->novo);
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->set('data.role', [$this->novo->id, $this->locked->id])
            ->call('save')
            ->assertHasErrors();
        RoleAssignment::sync($this->admin, $user, [$this->novo->id, $this->locked->id]);
        $this->assertSame(['Novo'], $this->names($user));

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Eva', 'email' => 'eva@example.test', 'password' => 'secret-123', 'confirm_password' => 'secret-123'])
            ->set('data.role', [$this->locked->id])
            ->call('create')
            ->assertHasErrors();
        $this->assertNull(User::firstWhere('email', 'eva@example.test'));
    }

    public function test_only_a_super_admin_edits_or_deletes_it(): void
    {
        foreach (['update', 'delete'] as $ability) {
            $this->assertFalse($this->admin->can($ability, $this->locked->fresh()));
            $this->assertTrue($this->admin->can($ability, $this->novo->fresh()));
            $this->assertTrue($this->boss->can('update', $this->locked->fresh()));
        }

        Livewire::actingAs($this->admin)->test(ListRoles::class)
            ->assertTableColumnExists('assignable')
            ->selectTableRecords([$this->locked->id, $this->novo->id])
            ->callAction(TestAction::make('delete')->table()->bulk());
        $this->assertNotNull($this->locked->fresh());
        $this->assertNull($this->novo->fresh());
    }

    public function test_a_super_admin_switches_it_and_the_permissions_stay(): void
    {
        $this->actingAs($this->boss);

        foreach ([false, true] as $value) {
            Livewire::test(EditRole::class, ['record' => $this->novo->getRouteKey()])
                ->assertFormFieldIsVisible('assignable')
                ->set('data.assignable', $value)
                ->call('save')
                ->assertHasNoFormErrors();
            $this->assertSame($value, $this->novo->fresh()->assignable);
            $this->assertSame(['view_any_schedule'], $this->novo->fresh()->permissions->pluck('name')->all());
        }

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Reserved', 'guard_name' => 'web', 'assignable' => false])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertFalse(Role::findByName('Reserved')->assignable);

        // no permission was made out of the field
        $this->assertFalse(Permission::whereIn('name', ['', '1', 'assignable'])->exists());
    }

    public function test_nobody_else_switches_it_even_with_a_forged_request(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(EditRole::class, ['record' => $this->novo->getRouteKey()])
            ->assertFormFieldIsHidden('assignable')
            ->set('data.assignable', false)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($this->novo->fresh()->assignable);

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Mine', 'guard_name' => 'web'])
            ->set('data.assignable', false)
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertTrue(Role::findByName('Mine')->assignable);
    }

    /** Restoring an audit fills the model and saves it, without the role's policy. */
    public function test_restoring_an_audit_does_not_switch_it(): void
    {
        $this->actingAs($this->admin);

        foreach ([[$this->locked, true], [$this->novo, false]] as [$role, $value]) {
            try {
                $role->fresh()->fill(['assignable' => $value])->save();
                $switched = true;
            } catch (AuthorizationException) {
                $switched = false;
            }
            $this->assertFalse($switched, "an admin switched {$role->name}");
            $this->assertSame(! $value, $role->fresh()->assignable);
        }

        $this->actingAs($this->boss);
        $this->locked->fresh()->fill(['assignable' => true])->save();
        $this->assertTrue($this->locked->fresh()->assignable);
    }

    /** With no super_admin role (renamed), a role named so would make its members super admins. */
    public function test_nobody_else_names_a_role_super_admin(): void
    {
        Role::findByName('super_admin')->update(['name' => 'renamed']);
        $this->actingAs($this->admin);

        foreach (['super_admin', 'SUPER_ADMIN'] as $name) {
            Livewire::test(EditRole::class, ['record' => $this->novo->getRouteKey()])
                ->fillForm(['name' => $name])
                ->call('save')
                ->assertHasFormErrors(['name']);
            Livewire::test(CreateRole::class)
                ->fillForm(['name' => $name, 'guard_name' => 'web'])
                ->call('create')
                ->assertHasFormErrors(['name']);
        }

        $this->expectException(AuthorizationException::class);
        $this->novo->fresh()->update(['name' => 'super_admin']);
    }
}
