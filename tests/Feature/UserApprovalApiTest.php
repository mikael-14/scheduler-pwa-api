<?php

namespace Tests\Feature;

use App\Filament\Actions\ApproveUserAction;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AccountApproved;
use App\Notifications\NewUserPending;
use App\Notifications\PwaWebPushNotification;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use OwenIt\Auditing\Models\Audit;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The PWA's Users screen (UserApprovalController): who sees it, approving and rejecting new
 * accounts, the volunteer types (one per person, the other roles untouched), and telling the
 * approvers about a new account by the means each of them has on.
 */
class UserApprovalApiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = ['view_any_user', 'update_any_user', 'approve_user', 'assign_role_user', 'view_any_role', 'view_any_schedule', 'independent_schedule'];

    private Role $experiente;
    private Role $novo;
    private Role $externo;
    private Role $extra;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');

        $this->experiente = $this->role('Voluntário Experiente', ['view_any_schedule', 'independent_schedule'], true);
        $this->novo = $this->role('Voluntário Novo', ['view_any_schedule'], true);
        $this->externo = $this->role('Externo', ['view_any_schedule'], true);
        $this->extra = $this->role('Jardim', ['view_any_schedule']);
        $this->admin = $this->userWith(['name' => 'Zulmira Admin'], $this->role('Admin', self::ADMIN));
    }

    private function role(string $name, array $permissions = [], bool $type = false): Role
    {
        return $this->asSystem(function () use ($name, $permissions, $type) {
            $role = Role::create(['name' => $name, 'guard_name' => 'web', 'volunteer_type' => $type]);
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
            }

            return $role;
        });
    }

    private function userWith(array $attributes = [], Role ...$roles): User
    {
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, ...$attributes]);
        $user->assignRole($roles);

        return $user;
    }

    private function pending(string $name = 'Rita Nova', Role ...$roles): User
    {
        return $this->userWith(['approved_at' => null, 'name' => $name], ...$roles);
    }

    private function names(User $user): array
    {
        return $user->fresh()->roles->pluck('name')->sort()->values()->all();
    }

    public function test_only_view_any_user_opens_it(): void
    {
        $someone = $this->pending();
        $owned = $this->userWith([], $this->role('Own', ['view_owned_user', 'approve_user', 'assign_role_user']));
        $routes = [
            ['getJson', '/api/users'], ['getJson', "/api/users/{$someone->id}"], ['getJson', "/api/users/{$owned->id}"],
            ['postJson', "/api/users/{$someone->id}/approve"], ['postJson', "/api/users/{$someone->id}/reject"],
            ['putJson', "/api/users/{$someone->id}/volunteer-type"],
        ];

        foreach ($routes as [$method, $url]) {
            $this->{$method}($url)->assertUnauthorized();
        }
        Sanctum::actingAs($owned);
        foreach ($routes as [$method, $url]) {
            $this->{$method}($url)->assertForbidden();
        }
        $this->assertNull($someone->fresh()->approved_at);
        $this->assertTrue($someone->fresh()->status);
    }

    public function test_the_list_searches_filters_and_shows_who_is_waiting_first(): void
    {
        $rita = $this->pending('Rita Nova');
        $ana = $this->userWith(['name' => 'Ana 100%', 'email' => 'ana_x@example.test'], $this->novo, $this->extra);
        $this->userWith(['name' => 'Bruno Fora', 'approved_at' => null, 'status' => false]);
        $this->userWith(['name' => 'Carla Parada', 'status' => false], $this->externo);
        $this->userWith(['name' => 'Removed'])->delete();
        Sanctum::actingAs($this->admin);

        $list = fn(string $query = '') => $this->getJson('/api/users?' . $query)->assertOk();
        $names = fn(string $query = '') => $list($query)->json('data.*.name');

        $this->assertSame(['Rita Nova', 'Ana 100%', 'Bruno Fora', 'Carla Parada', 'Zulmira Admin'], $names());
        $this->assertSame(['Rita Nova'], $names('status=pending'));
        $this->assertSame(['Ana 100%', 'Zulmira Admin'], $names('status=approved'));
        $this->assertSame(['Bruno Fora'], $names('status=rejected'));
        $this->assertSame(['Carla Parada'], $names('status=inactive'));
        $this->assertSame(['Ana 100%'], $names('role=' . $this->novo->id));
        $this->assertSame(['Rita Nova', 'Bruno Fora', 'Zulmira Admin'], $names('role=none'));
        // only volunteer types are a filter
        $this->assertSame([], $names('role=' . $this->extra->id));
        $this->assertSame(['Ana 100%'], $names('search=ana_x'));
        $this->assertSame(['Ana 100%'], $names('search=' . urlencode('0%')));
        $this->assertSame(['Rita Nova'], $names('search=rita&status=pending'));
        $this->assertSame([], $names('search=' . urlencode('a%a')));

        $list('status=approved&per_page=1')
            ->assertJsonPath('total', 2)->assertJsonPath('next_page', 2)->assertJsonPath('pending', 1)
            ->assertJsonPath('volunteer_types.*.name', ['Externo', 'Voluntário Experiente', 'Voluntário Novo'])
            ->assertJsonPath('data.0.volunteer_types', [['id' => $this->novo->id, 'name' => 'Voluntário Novo']])
            ->assertJsonMissingPath('data.0.password');
        $list('status=approved&per_page=1&page=2')->assertJsonPath('next_page', null);

        $this->getJson("/api/users/{$rita->id}")->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can', ['approve' => true, 'reject' => true, 'change_type' => false]);
        $this->getJson("/api/users/{$ana->id}")
            ->assertJsonPath('data.other_roles', ['Jardim'])
            ->assertJsonPath('data.can', ['approve' => false, 'reject' => false, 'change_type' => true]);
        $this->getJson('/api/users/999999')->assertNotFound();
    }

    public function test_approving_gives_one_type_and_tells_the_person(): void
    {
        Notification::fake();
        // signed up, and an admin had already given them roles: the type is replaced, the rest stays
        $rita = $this->pending('Rita Nova', $this->novo, $this->extra);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/users/{$rita->id}/approve")->assertUnprocessable();
        // not a volunteer type, though the admin gives it in the panel
        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->extra->id])->assertForbidden();
        $this->assertNull($rita->fresh()->approved_at);
        Notification::assertNothingSent();

        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->experiente->id])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.volunteer_types.*.name', ['Voluntário Experiente']);
        $this->assertSame(['Jardim', 'Voluntário Experiente'], $this->names($rita));
        Notification::assertSentTo($rita, AccountApproved::class);

        // somebody else decides a moment later: told so, nothing changes
        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->novo->id])->assertConflict();
        $this->postJson("/api/users/{$rita->id}/reject")->assertConflict();
        $this->assertTrue($rita->fresh()->status);
        $this->assertSame(['Jardim', 'Voluntário Experiente'], $this->names($rita));
    }

    public function test_rejecting_deactivates_tells_nobody_and_stays(): void
    {
        Notification::fake();
        $rita = $this->pending();
        $rita->createToken('pwa');
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/users/{$rita->id}/reject")->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            // no undo in the app
            ->assertJsonPath('data.can', ['approve' => false, 'reject' => false, 'change_type' => false]);
        $this->assertFalse($rita->fresh()->status);
        $this->assertSame(0, $rita->tokens()->count());
        Notification::assertNothingSent();

        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->novo->id])->assertConflict();
        $this->putJson("/api/users/{$rita->id}/volunteer-type", ['role_id' => $this->novo->id])->assertForbidden();
        $this->assertSame([], $this->names($rita));
    }

    public function test_seeing_is_not_deciding(): void
    {
        $viewer = $this->userWith([], $this->role('Viewer', ['view_any_user']));
        $rita = $this->pending();
        $ana = $this->userWith([], $this->novo);
        Sanctum::actingAs($viewer);

        $this->getJson("/api/users/{$rita->id}")->assertOk()
            ->assertJsonPath('data.can', ['approve' => false, 'reject' => false, 'change_type' => false]);
        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->novo->id])->assertForbidden();
        $this->postJson("/api/users/{$rita->id}/reject")->assertForbidden();
        $this->putJson("/api/users/{$ana->id}/volunteer-type", ['role_id' => $this->externo->id])->assertForbidden();

        $this->assertNull($rita->fresh()->approved_at);
        $this->assertTrue($rita->fresh()->status);
        $this->assertSame(['Voluntário Novo'], $this->names($ana));
    }

    public function test_changing_the_type_keeps_every_other_role(): void
    {
        config(['audit.console' => true]);
        \Illuminate\Database\Eloquent\Model::clearBootedModels();
        $ana = $this->userWith([], $this->novo, $this->extra);
        // from before the types existed: two of them, sorted out by choosing one
        $both = $this->userWith([], $this->novo, $this->externo);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/users/{$ana->id}/volunteer-type", ['role_id' => $this->experiente->id])->assertOk()
            ->assertJsonPath('data.volunteer_types.*.name', ['Voluntário Experiente']);
        $this->assertSame(['Jardim', 'Voluntário Experiente'], $this->names($ana));

        // in the history: one entry, by the admin
        $audit = Audit::where('auditable_type', $ana->getMorphClass())->where('auditable_id', $ana->id)
            ->where('event', 'roles')->latest('id')->first();
        $this->assertSame('Jardim, Voluntário Novo', $audit->old_values['roles']);
        $this->assertSame('Jardim, Voluntário Experiente', $audit->new_values['roles']);
        $this->assertSame($this->admin->id, (int) $audit->user_id);

        $this->putJson("/api/users/{$both->id}/volunteer-type", ['role_id' => $this->externo->id])->assertOk();
        $this->assertSame(['Externo'], $this->names($both));

        // neither a role that is not a type, nor one's own, nor someone above
        $this->putJson("/api/users/{$ana->id}/volunteer-type", ['role_id' => $this->extra->id])->assertForbidden();
        $this->putJson("/api/users/{$this->admin->id}/volunteer-type", ['role_id' => $this->novo->id])->assertForbidden();
        $above = $this->userWith([], $this->novo, $this->role('Gestor', ['delete_user']));
        $this->putJson("/api/users/{$above->id}/volunteer-type", ['role_id' => $this->externo->id])->assertForbidden();
        $this->assertSame(['Gestor', 'Voluntário Novo'], $this->names($above));
    }

    public function test_can_be_assigned_by_holds_here_too(): void
    {
        $boss = $this->role('Chefe');
        $this->asSystem(fn() => $this->experiente->setAssigners([$boss->id]));
        $rita = $this->pending();
        $ana = $this->userWith([], $this->experiente);
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/users/{$rita->id}")->assertJsonPath('data.type_options.*.name', ['Externo', 'Voluntário Novo']);
        $this->postJson("/api/users/{$rita->id}/approve", ['role_id' => $this->experiente->id])->assertForbidden();
        $this->assertNull($rita->fresh()->approved_at);

        // nor taken away: theirs is one the admin may not give
        $this->getJson("/api/users/{$ana->id}")->assertJsonPath('data.can.change_type', false);
        $this->putJson("/api/users/{$ana->id}/volunteer-type", ['role_id' => $this->novo->id])->assertForbidden();
        $this->assertSame(['Voluntário Experiente'], $this->names($ana));
    }

    public function test_the_panel_allows_one_type_too(): void
    {
        $rita = $this->pending('Rita Nova', $this->novo);
        $ana = $this->userWith([], $this->novo);
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($rita), ['roles' => [$this->novo->id, $this->externo->id]])
            ->assertHasErrors();
        $this->assertFalse(ApproveUserAction::approve($rita, [$this->novo->id, $this->externo->id]));
        $this->assertNull($rita->fresh()->approved_at);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('approve')->table($rita), ['roles' => [$this->externo->id, $this->extra->id]])
            ->assertHasNoFormErrors();
        $this->assertSame(['Externo', 'Jardim'], $this->names($rita));

        Livewire::test(EditUser::class, ['record' => $ana->getRouteKey()])
            ->set('data.role', [$this->novo->id, $this->externo->id])
            ->call('save')
            ->assertHasErrors('data.role')
            ->set('data.role', [$this->externo->id, $this->extra->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Externo', 'Jardim'], $this->names($ana));
    }

    public function test_only_a_super_admin_marks_a_role_as_a_type(): void
    {
        $permissions = [...self::ADMIN, 'view_role', 'update_role', 'create_role'];
        $boss = $this->userWith([], $this->role('Developer', $permissions));
        $manager = $this->userWith([], $this->role('Manager', $permissions));

        $this->actingAs($boss);
        Livewire::test(EditRole::class, ['record' => $this->extra->getRouteKey()])
            ->set('data.volunteer_type', true)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified(__('Some permissions were not saved'));
        $this->assertTrue($this->extra->fresh()->volunteer_type);
        $this->assertSame(['view_any_schedule'], $this->extra->fresh()->permissions->pluck('name')->all());
        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Sócio', 'guard_name' => 'web', 'volunteer_type' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertTrue(Role::findByName('Sócio')->volunteer_type);

        $this->actingAs($manager);
        Livewire::test(EditRole::class, ['record' => $this->extra->getRouteKey()])
            ->assertFormFieldIsDisabled('volunteer_type')
            ->set('data.volunteer_type', false)
            ->call('save');
        $this->assertTrue($this->extra->fresh()->volunteer_type);
    }

    public function test_approvers_are_told_once_the_email_is_confirmed(): void
    {
        Notification::fake();
        $viewer = $this->userWith([], $this->role('Viewer', ['view_any_user']));
        $blind = $this->userWith([], $this->role('Blind', ['approve_user']));
        $off = $this->userWith(['status' => false], Role::findByName('Admin'));

        $this->postJson('/api/auth/register', [
            'name' => 'Nova Pessoa', 'email' => 'nova@example.test', 'password' => 'secret-123', 'password_confirmation' => 'secret-123',
        ])->assertCreated();
        Notification::assertNotSentTo($this->admin, NewUserPending::class);

        $person = User::firstWhere('email', 'nova@example.test');
        $person->markEmailAsVerified();
        $person->update(['name' => 'Nova Pessoa Silva']);

        Notification::assertSentToTimes($this->admin, NewUserPending::class, 1);
        Notification::assertNotSentTo([$viewer, $blind, $off, $person], NewUserPending::class);

        // an approved account confirming an address is nobody's decision
        User::factory()->unverified()->create(['approved_at' => now()])->markEmailAsVerified();
        Notification::assertSentToTimes($this->admin, NewUserPending::class, 1);
    }

    public function test_each_approver_is_told_by_the_means_they_have_on(): void
    {
        $person = User::factory()->unverified()->create(['name' => 'Nova Pessoa', 'email' => 'nova@example.test']);
        $notification = new NewUserPending($person);

        $channels = fn(array $settings) => $notification->via(tap($this->admin->fresh())->forceFill($settings));
        $this->assertSame(['database', 'mail'], $channels(['email_notification' => true, 'email_digest' => 'instant']));
        // waits for the summary
        $this->assertSame(['database'], $channels(['email_notification' => true, 'email_digest' => 'twice']));
        $this->assertSame(['database'], $channels(['email_notification' => false, 'email_digest' => 'instant']));

        // push: follows its own setting
        foreach ([[true, 1], [false, 0]] as [$push, $times]) {
            Notification::fake();
            $this->admin->update(['push_notification' => $push]);
            if (! $this->admin->pushSubscriptions()->exists()) {
                $this->admin->updatePushSubscription('https://push.example/1', 'key', 'auth');
            }
            $this->admin->notifications()->create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'type' => NewUserPending::class,
                'data' => $notification->toDatabase($this->admin),
            ]);
            Notification::assertSentToTimes($this->admin, PwaWebPushNotification::class, $times);
        }

        // the list opens the person's page
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.0.kind', 'new_user')
            ->assertJsonPath('data.0.path', "/users/{$person->id}")
            ->assertJsonPath('data.0.body', 'Nova Pessoa · nova@example.test');
        $this->assertStringEndsWith("/users/{$person->id}", $notification->toMail($this->admin)->actionUrl);
    }

    public function test_the_migration_marks_the_existing_types(): void
    {
        $migration = require database_path('migrations/2026_12_14_090000_add_volunteer_type_to_roles_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame(['Externo', 'Voluntário Experiente', 'Voluntário Novo'], Role::volunteerTypes()->orderBy('name')->pluck('name')->all());
    }
}
