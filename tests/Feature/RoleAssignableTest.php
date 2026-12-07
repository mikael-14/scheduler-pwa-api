<?php

namespace Tests\Feature;

use App\Filament\Actions\ApproveUserAction;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RoleResource;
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
use OwenIt\Auditing\Models\Audit;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * "Can be assigned by" (role_assigners): a role with nobody listed is open (anyone who may give
 * roles gives it); with a list it is protected: only members of the listed roles give it. The
 * association's setup: everyone is Experiente; Admin gives volunteers and approvers; user approvers
 * give volunteers only when approving; Admin and Developer only by the super admin.
 */
class RoleAssignableTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = [
        'view_any_user', 'view_user', 'create_user', 'update_any_user', 'approve_user', 'assign_role_user',
        'view_any_role', 'view_role', 'create_role', 'update_role', 'delete_role', 'view_any_schedule',
        // everything the people it manages have (UserManagement: never above yourself)
        'independent_schedule',
    ];

    private Role $novo;
    private Role $experiente;
    private Role $userApprover;    // view_any_user + approve_user only
    private Role $scheduleApprover; // approve_schedule only: Admin lacks it, and gives it anyway
    private Role $developer;
    private Role $adminRole;
    private Role $superRole;
    private User $admin;
    private User $approver;        // Experiente + Aprovador de Utilizadores
    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
        // tests run in the console, where model audits are off by default
        config(['audit.console' => true]);
        \Illuminate\Database\Eloquent\Model::clearBootedModels();

        $this->novo = $this->role('Novo', ['view_any_schedule']);
        $this->experiente = $this->role('Experiente', ['view_any_schedule', 'independent_schedule']);
        $this->userApprover = $this->role('Aprovador de Utilizadores', ['view_any_user', 'approve_user']);
        $this->scheduleApprover = $this->role('Aprovador de Agendamentos', ['approve_schedule']);
        $this->developer = $this->role('Developer', [...self::ADMIN, 'delete_user']);
        $this->adminRole = $this->role('Admin', self::ADMIN);

        $this->link($this->novo, $this->adminRole, $this->userApprover);
        $this->link($this->experiente, $this->adminRole, $this->userApprover);
        $this->link($this->userApprover, $this->adminRole);
        $this->link($this->scheduleApprover, $this->adminRole);
        // Admin and Developer: only the super admin
        $this->superRole = $this->role('super_admin', [...self::ADMIN, 'delete_user']);
        $this->link($this->developer, $this->superRole);
        $this->link($this->adminRole, $this->superRole);

        $this->admin = $this->userWith($this->adminRole);
        $this->approver = $this->userWith($this->experiente, $this->userApprover);
        $this->boss = $this->userWith($this->superRole);
    }

    private function role(string $name, array $permissions = []): Role
    {
        return $this->asSystem(function () use ($name, $permissions) {
            $role = Role::create(['name' => $name, 'guard_name' => 'web']);
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
            }

            return $role;
        });
    }

    private function link(Role $role, Role ...$assigners): void
    {
        $this->asSystem(fn() => $role->setAssigners(array_map(fn(Role $assigner) => $assigner->id, $assigners)));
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

    private function offered(User $user): array
    {
        return collect(RoleAssignment::options($user))->sort()->values()->all();
    }

    private function assertStillPending(User $user, array $roles = []): void
    {
        $this->assertNull($user->fresh()->approved_at);
        $this->assertSame($roles, $this->names($user));
    }

    public function test_what_each_one_is_offered(): void
    {
        $this->assertSame(['Aprovador de Agendamentos', 'Aprovador de Utilizadores', 'Experiente', 'Novo'], $this->offered($this->admin));
        $this->assertSame(['Experiente', 'Novo'], $this->offered($this->approver));
        $this->assertSame(Role::count(), count($this->offered($this->boss)));

        // protected without their role listed: not even who has every permission of it, nor its own members
        $this->assertSame([], $this->offered($this->userWith($this->developer)));
        $this->assertNotContains('Admin', $this->offered($this->admin));

        // open (nobody listed): offered to everyone, whatever their permissions
        $open = $this->role('Visitante', ['view_any_schedule', 'delete_user']);
        foreach ([$this->admin, $this->approver, $this->userWith($this->developer), $this->boss] as $user) {
            $this->assertContains('Visitante', $this->offered($user));
        }
        // protecting it takes it away from who is not listed
        $this->link($open, $this->adminRole);
        $this->assertContains('Visitante', $this->offered($this->admin));
        $this->assertNotContains('Visitante', $this->offered($this->approver));

        // the super admin role, even if linked straight in the database: only a super admin
        \Illuminate\Support\Facades\DB::table('role_assigners')->insert(['role_id' => Role::findByName('super_admin')->id, 'assigner_role_id' => $this->adminRole->id]);
        $this->assertNotContains('super_admin', $this->offered($this->admin));

        // a role listed for itself: its members make more of them
        $this->link($this->adminRole, $this->adminRole);
        $this->assertContains('Admin', $this->offered($this->admin));
    }

    public function test_the_list_decides_not_the_permissions(): void
    {
        // the admin lacks approve_schedule and gives it; the developer has everything and gives nothing
        $user = $this->userWith($this->experiente);
        RoleAssignment::sync($this->admin, $user, [$this->experiente->id, $this->scheduleApprover->id]);
        $this->assertSame(['Aprovador de Agendamentos', 'Experiente'], $this->names($user));

        RoleAssignment::sync($this->userWith($this->developer), $user->fresh(), [$this->experiente->id]);
        $this->assertSame(['Aprovador de Agendamentos', 'Experiente'], $this->names($user));

        // but people are still never managed above oneself: with approve_schedule now, the admin
        // (who lacks it) no longer changes that person's roles, nor edits them
        RoleAssignment::sync($this->admin, $user->fresh(), [$this->experiente->id]);
        $this->assertSame(['Aprovador de Agendamentos', 'Experiente'], $this->names($user));
        $this->assertFalse($this->admin->can('update', $user->fresh()));
    }

    public function test_approving_with_several_roles(): void
    {
        $user = $this->pending();

        Livewire::actingAs($this->admin)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user), ['roles' => [$this->experiente->id, $this->scheduleApprover->id]])
            ->assertHasNoFormErrors();

        $this->assertNotNull($user->fresh()->approved_at);
        $this->assertSame(['Aprovador de Agendamentos', 'Experiente'], $this->names($user));
    }

    public function test_a_user_approver_gives_volunteers_only_and_only_when_approving(): void
    {
        $user = $this->pending();
        $this->actingAs($this->approver);

        foreach ([$this->userApprover, $this->scheduleApprover, $this->adminRole, Role::findByName('super_admin')] as $role) {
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

        $this->assertTrue(ApproveUserAction::approve($user, [$this->novo->id]));
        $this->assertSame(['Novo'], $this->names($user));

        // no assign_role_user: never changes roles afterwards
        RoleAssignment::sync($this->approver, $user->fresh(), [$this->experiente->id]);
        $this->assertSame(['Novo'], $this->names($user));
    }

    public function test_a_super_admin_approves_with_any_role(): void
    {
        $user = $this->pending();

        Livewire::actingAs($this->boss)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user), ['roles' => [$this->adminRole->id, $this->developer->id]])
            ->assertHasNoFormErrors();

        $this->assertSame(['Admin', 'Developer'], $this->names($user));
    }

    public function test_approving_needs_approve_user(): void
    {
        $user = $this->pending();
        $assigner = $this->role('Assigner', ['view_any_user', 'assign_role_user']);
        $this->link($this->novo, $this->adminRole, $this->userApprover, $assigner);
        $this->actingAs($this->userWith($assigner));

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('approve')->table($user));
        $this->assertFalse(ApproveUserAction::approve($user, [$this->novo->id]));
        $this->assertStillPending($user);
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
        $user = $this->pending($this->userApprover, $this->experiente);

        // Aprovador de Utilizadores is not on offer for the approver, Experiente is already chosen
        Livewire::actingAs($this->approver)->test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($user))
            ->assertHasNoFormErrors();

        $this->assertNotNull($user->fresh()->approved_at);
        $this->assertSame(['Aprovador de Utilizadores', 'Experiente'], $this->names($user));
    }

    public function test_saving_a_user_keeps_the_roles_one_may_not_give(): void
    {
        // a role the admin may not give, and that adds no permission the admin lacks
        $locked = $this->role('Reserved', ['view_any_schedule']);
        $this->link($locked, $this->superRole);
        $user = $this->userWith($this->novo, $locked);

        Livewire::actingAs($this->admin)->test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertFormSet(['role' => [$this->novo->id]])
            ->assertSee(__('Other roles'))
            ->set('data.role', [$this->experiente->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['role' => [$this->experiente->id]]);
        $this->assertSame(['Experiente', 'Reserved'], $this->names($user));

        RoleAssignment::sync($this->admin, $user->fresh(), []);
        $this->assertSame(['Reserved'], $this->names($user));
    }

    public function test_a_super_admin_takes_anything_away(): void
    {
        $user = $this->userWith($this->adminRole);

        Livewire::actingAs($this->boss)->test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertFormSet(['role' => [$this->adminRole->id]])
            ->assertDontSee(__('Other roles'))
            ->set('data.role', [])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([], $this->names($user));
    }

    public function test_editing_and_creating_users_never_gives_one_not_listed(): void
    {
        $user = $this->userWith($this->novo);
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->set('data.role', [$this->novo->id, $this->adminRole->id])
            ->call('save')
            ->assertHasErrors();
        RoleAssignment::sync($this->admin, $user, [$this->novo->id, $this->adminRole->id]);
        $this->assertSame(['Novo'], $this->names($user));

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Eva', 'email' => 'eva@example.test', 'password' => 'secret-123', 'confirm_password' => 'secret-123'])
            ->set('data.role', [$this->adminRole->id])
            ->call('create')
            ->assertHasErrors();
        $this->assertNull(User::firstWhere('email', 'eva@example.test'));
    }

    public function test_who_edits_or_deletes_a_role(): void
    {
        $unlisted = $this->role('Reserved', ['view_any_schedule']);
        $this->link($unlisted, $this->superRole);
        $open = $this->role('Visitante', ['view_any_schedule']);
        $openAbove = $this->role('Visitante+', ['approve_schedule']);

        foreach (['update', 'delete'] as $ability) {
            // listed, with all its permissions
            $this->assertTrue($this->admin->can($ability, $this->novo));
            // not listed
            $this->assertFalse($this->admin->can($ability, $this->developer));
            // not listed, though the admin has all its permissions
            $this->assertFalse($this->admin->can($ability, $unlisted));
            // listed, but with a permission the admin lacks
            $this->assertFalse($this->admin->can($ability, $this->scheduleApprover));
            // open, with all its permissions / with one the admin lacks
            $this->assertTrue($this->admin->can($ability, $open));
            $this->assertFalse($this->admin->can($ability, $openAbove));
            // listed, but no update_role / delete_role
            $this->assertFalse($this->approver->can($ability, $this->novo));
            $this->assertTrue($this->boss->can($ability, $this->developer));
        }

        Livewire::actingAs($this->admin)->test(ListRoles::class)
            ->assertTableColumnExists('assigners.name')
            ->selectTableRecords([$this->developer->id, $this->novo->id])
            ->callAction(TestAction::make('delete')->table()->bulk());
        $this->assertNotNull($this->developer->fresh());
        $this->assertNull($this->novo->fresh());
    }

    public function test_a_super_admin_sets_the_list_and_the_permissions_stay(): void
    {
        $this->actingAs($this->boss);

        foreach ([[$this->adminRole->id, $this->userApprover->id], []] as $ids) {
            Livewire::test(EditRole::class, ['record' => $this->novo->getRouteKey()])
                ->assertFormFieldIsEnabled(RoleResource::ASSIGNERS)
                ->set('data.' . RoleResource::ASSIGNERS, $ids)
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertNotNotified(__('Some permissions were not saved')); // the list is not taken for permissions
            $this->assertEqualsCanonicalizing($ids, $this->novo->assigners()->pluck('id')->all());
            $this->assertSame(['view_any_schedule'], $this->novo->fresh()->permissions->pluck('name')->all());
        }

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Gestor', 'guard_name' => 'web', RoleResource::ASSIGNERS => [$this->adminRole->id]])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotNotified(__('Some permissions were not saved'));
        $this->assertSame(['Admin'], Role::findByName('Gestor')->assigners()->pluck('name')->all());

        // the super admin role may be listed: alone, only a super admin gives the role
        $this->novo->setAssigners([$this->superRole->id]);
        $this->assertSame(['super_admin'], $this->novo->assigners()->pluck('name')->all());
        $this->assertNotContains('Novo', $this->offered($this->admin));
        $this->assertNotContains('Novo', $this->offered($this->approver));
        $this->assertContains('Novo', $this->offered($this->boss));
    }

    public function test_nobody_else_sets_it_even_with_a_forged_request(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(EditRole::class, ['record' => $this->novo->getRouteKey()])
            ->assertFormFieldIsDisabled(RoleResource::ASSIGNERS)
            ->set('data.' . RoleResource::ASSIGNERS, [$this->adminRole->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing([$this->adminRole->id, $this->userApprover->id], $this->novo->assigners()->pluck('id')->all());

        // a role an admin creates starts with nobody: open, until a super admin protects it
        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Mine', 'guard_name' => 'web'])
            ->set('data.' . RoleResource::ASSIGNERS, [$this->adminRole->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame([], Role::findByName('Mine')->assigners()->pluck('id')->all());
        $this->assertContains('Mine', $this->offered($this->approver));

        $this->expectException(AuthorizationException::class);
        $this->novo->setAssigners([$this->adminRole->id]);
    }

    public function test_changes_to_the_list_are_in_the_roles_history(): void
    {
        $this->actingAs($this->boss);

        $novo = Role::findByName('Novo');
        $novo->setAssigners([$this->adminRole->id]);
        $novo->setAssigners([$this->adminRole->id]); // the same: nothing new

        $entries = Audit::query()->where('auditable_type', $novo->getMorphClass())->where('auditable_id', $novo->id)->where('event', 'assigners')->get();
        // the setup's (by the system), then the super admin's
        $this->assertCount(2, $entries);
        $this->assertSame(['', 'Admin, Aprovador de Utilizadores'], [$entries[0]->old_values['assigners'], $entries[0]->new_values['assigners']]);
        $this->assertNull($entries[0]->user_id);
        $this->assertSame(['Admin, Aprovador de Utilizadores', 'Admin'], [$entries[1]->old_values['assigners'], $entries[1]->new_values['assigners']]);
        $this->assertContains('assigners', explode(',', (string) $entries[1]->tags));
        $this->assertSame($this->boss->id, (int) $entries[1]->user_id);
    }

    public function test_deleting_a_role_removes_its_links(): void
    {
        $this->asSystem(fn() => $this->userApprover->delete());

        $this->assertSame(['Admin'], $this->novo->assigners()->pluck('name')->all());
        foreach (['role_id', 'assigner_role_id'] as $column) {
            $this->assertFalse(\Illuminate\Support\Facades\DB::table('role_assigners')->where($column, $this->userApprover->id)->exists(), $column);
        }
    }

    /** Restoring an audit fills the model and saves it, without the role's policy. */
    public function test_restoring_an_audit_does_not_edit_a_role_out_of_reach(): void
    {
        $this->actingAs($this->admin);

        try {
            $this->developer->fresh()->fill(['name' => 'Dev'])->save();
            $edited = true;
        } catch (AuthorizationException) {
            $edited = false;
        }
        $this->assertFalse($edited);
        $this->assertSame('Developer', $this->developer->fresh()->name);

        $this->novo->fresh()->fill(['name' => 'Novos'])->save();
        $this->assertSame('Novos', $this->novo->fresh()->name);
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
