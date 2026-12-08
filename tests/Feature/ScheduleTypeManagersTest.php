<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeManager;
use App\Models\User;
use App\Notifications\SchedulePendingApproval;
use App\Services\ScheduleAccess;
use App\Services\ScheduleTypeScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Schedule type managers (ScheduleTypeScope / ScheduleTypeManagers): the role says what someone
 * may do, the type's managers say where; `manage_all_schedule_type` acts on every type.
 */
class ScheduleTypeManagersTest extends TestCase
{
    use RefreshDatabase;

    private const SCHEDULES = '/api/admin/schedules';
    private const TYPES = '/api/admin/schedule-types';

    /** A team leader: books, approves, edits others' schedules and creates / edits types. */
    private const MANAGER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule',
        'approve_schedule', 'update_any_schedule', 'view_inactive_schedule',
        'view_any_schedule_type', 'view_schedule_type', 'create_schedule_type', 'update_schedule_type', 'delete_schedule_type',
    ];

    private function person(array $permissions, string $name = 'Someone'): User
    {
        static $n = 0;
        $role = Role::create(['name' => 'role-' . ++$n, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    private function manager(string $name = 'Manager'): User
    {
        return $this->person(self::MANAGER, $name);
    }

    private function admin(): User
    {
        return $this->person([...self::MANAGER, ScheduleTypeScope::MANAGE_ALL], 'Admin');
    }

    private function member(string $name = 'Member'): User
    {
        return $this->person(['view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule'], $name);
    }

    /** A type managed by these people (made by the system: no creator). */
    private function type(string $name, User ...$managers): ScheduleType
    {
        $type = ScheduleType::create(['name' => $name, 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false]);
        foreach ($managers as $manager) {
            ScheduleTypeManager::create(['schedule_type_id' => $type->id, 'user_id' => $manager->id]);
        }

        return $type;
    }

    private function pending(User $owner, ScheduleType $type, array $extra = []): Schedule
    {
        $day = now()->addDays(3)->format('Y-m-d');

        return $this->asSystem(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => ScheduleStatus::Pending,
            'start' => "$day 10:00", 'end' => "$day 12:00", ...$extra,
        ]));
    }

    public function test_whoever_creates_a_type_becomes_its_creator_and_manager(): void
    {
        $leader = $this->manager('Lea');
        Sanctum::actingAs($leader);

        $response = $this->postJson(self::TYPES, ['name' => 'Walks', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false])
            ->assertSuccessful();

        $type = ScheduleType::findOrFail($response->json('data.id'));
        $this->assertSame($leader->id, $type->created_by);
        $this->assertSame([$leader->id], ScheduleTypeScope::managerIds($type->id));
        $response->assertJsonPath('data.managers.0.id', $leader->id)
            ->assertJsonPath('data.managers.0.is_creator', true)
            ->assertJsonPath('data.managers.0.can_remove', false)
            ->assertJsonPath('data.managed', true)
            ->assertJsonPath('data.can.manage_managers', true);
    }

    public function test_a_manager_decides_only_on_the_types_they_manage(): void
    {
        $lea = $this->manager('Lea');
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen', $this->manager('Kim'));
        $owner = $this->member();
        $mine = $this->pending($owner, $walks);
        $notMine = $this->pending($owner, $kitchen);

        Sanctum::actingAs($lea);

        // the work list: only Walks
        $ids = collect($this->getJson(self::SCHEDULES . '/pending')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$mine->id], $ids);

        $this->postJson(self::SCHEDULES . "/{$notMine->id}/approve")->assertForbidden()->assertJsonPath('code', 'not_managed');
        $this->assertSame(ScheduleStatus::Pending, $notMine->fresh()->status);

        $this->postJson(self::SCHEDULES . "/{$mine->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        // what the apps are told they may do
        $this->getJson(self::SCHEDULES . "/{$notMine->id}")->assertOk()->assertJsonPath('data.can.approve', false);
    }

    public function test_a_manager_approves_their_own_schedule(): void
    {
        $lea = $this->manager('Lea');
        $walks = $this->type('Walks', $lea);
        $own = $this->pending($lea, $walks);

        Sanctum::actingAs($lea);
        $this->postJson(self::SCHEDULES . "/{$own->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_editing_others_schedules_and_their_internal_note_only_in_managed_types(): void
    {
        $lea = $this->manager('Lea');
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen');
        $owner = $this->member();
        $inWalks = $this->pending($owner, $walks, ['internal_note' => 'walks note']);
        $inKitchen = $this->pending($owner, $kitchen, ['internal_note' => 'kitchen note']);

        Sanctum::actingAs($lea);

        $this->patchJson(self::SCHEDULES . "/{$inKitchen->id}", ['description' => 'x'])->assertForbidden();
        $this->patchJson(self::SCHEDULES . "/{$inWalks->id}", ['description' => 'changed'])->assertOk();

        $this->getJson(self::SCHEDULES . "/{$inWalks->id}")->assertJsonPath('data.internal_note', 'walks note');
        $this->assertArrayNotHasKey('internal_note', $this->getJson(self::SCHEDULES . "/{$inKitchen->id}")->json('data'));

        // moving someone else's schedule to a type they do not manage
        $this->patchJson(self::SCHEDULES . "/{$inWalks->id}", ['schedule_type_id' => $kitchen->id])->assertStatus(422);
        $this->assertSame($walks->id, $inWalks->fresh()->schedule_type_id);
    }

    public function test_the_internal_note_is_written_only_on_managed_types_also_when_creating(): void
    {
        $lea = $this->manager('Lea');
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen');
        $day = now()->addDays(3)->format('Y-m-d');

        // admin panel: the field follows the type picked in the form
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $this->actingAs($lea, 'web');
        \Livewire\Livewire::test(\App\Filament\Resources\Schedules\Pages\CreateSchedule::class)
            ->fillForm(['schedule_type_id' => $walks->id])
            ->assertFormFieldVisible('internal_note')
            ->fillForm(['schedule_type_id' => $kitchen->id])
            ->assertFormFieldHidden('internal_note');

        // on save, whatever the path: dropped on a type they do not manage, kept on theirs
        $other = Schedule::create(['schedule_type_id' => $kitchen->id, 'user_id' => $lea->id, 'status' => ScheduleStatus::Pending,
            'start' => "$day 10:00", 'end' => "$day 12:00", 'internal_note' => 'not mine to write']);
        $this->assertNull($other->fresh()->internal_note);

        $mine = Schedule::create(['schedule_type_id' => $walks->id, 'user_id' => $lea->id, 'status' => ScheduleStatus::Pending,
            'start' => "$day 14:00", 'end' => "$day 16:00", 'internal_note' => 'mine']);
        $this->assertSame('mine', $mine->fresh()->internal_note);

        // an existing note of an unmanaged type keeps what it had
        $kept = $this->pending($this->member(), $kitchen, ['internal_note' => 'set by an admin']);
        $kept->update(['internal_note' => 'overwritten?']);
        $this->assertSame('set by an admin', $kept->fresh()->internal_note);
    }

    public function test_inactive_schedules_of_other_people_are_seen_only_in_managed_types(): void
    {
        $lea = $this->manager('Lea');
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen');
        $owner = $this->member();
        $rejectedWalks = $this->pending($owner, $walks, ['status' => ScheduleStatus::Rejected]);
        $rejectedKitchen = $this->pending($owner, $kitchen, ['status' => ScheduleStatus::Rejected]);

        $this->assertTrue(ScheduleAccess::canView($lea, $rejectedWalks));
        $this->assertFalse(ScheduleAccess::canView($lea, $rejectedKitchen));

        $visible = ScheduleAccess::scopeVisible(Schedule::query(), $lea)->pluck('id')->all();
        $this->assertContains($rejectedWalks->id, $visible);
        $this->assertNotContains($rejectedKitchen->id, $visible);
    }

    public function test_pending_notifications_go_to_the_types_managers_and_unmanaged_ones_to_admins(): void
    {
        $lea = $this->manager('Lea');
        $kim = $this->manager('Kim');
        $admin = $this->admin();
        $walks = $this->type('Walks', $lea);
        $orphan = $this->type('Orphan');
        $owner = $this->member();

        Notification::fake();
        Sanctum::actingAs($owner);
        $day = now()->addDays(3)->format('Y-m-d');

        $this->postJson(self::SCHEDULES, ['schedule_type_id' => $walks->id, 'start' => "$day 10:00", 'end' => "$day 12:00"])->assertSuccessful();
        Notification::assertSentTo($lea, SchedulePendingApproval::class);
        Notification::assertNotSentTo($kim, SchedulePendingApproval::class);
        Notification::assertNotSentTo($admin, SchedulePendingApproval::class);

        $this->postJson(self::SCHEDULES, ['schedule_type_id' => $orphan->id, 'start' => "$day 14:00", 'end' => "$day 16:00"])->assertSuccessful();
        Notification::assertSentToTimes($admin, SchedulePendingApproval::class, 1);
        Notification::assertSentToTimes($lea, SchedulePendingApproval::class, 1);
    }

    public function test_a_manager_who_cannot_approve_leaves_the_type_to_the_admins(): void
    {
        $viewer = $this->person(['view_any_schedule', 'create_schedule_type', 'update_schedule_type'], 'Vera');
        $admin = $this->admin();
        $type = $this->type('Walks', $viewer);
        $owner = $this->member();

        Notification::fake();
        Sanctum::actingAs($owner);
        $day = now()->addDays(3)->format('Y-m-d');
        $this->postJson(self::SCHEDULES, ['schedule_type_id' => $type->id, 'start' => "$day 10:00", 'end' => "$day 12:00"])->assertSuccessful();

        Notification::assertNotSentTo($viewer, SchedulePendingApproval::class);
        Notification::assertSentTo($admin, SchedulePendingApproval::class);
    }

    public function test_managers_change_the_list_and_only_admins_remove_the_creator(): void
    {
        $lea = $this->manager('Lea');
        $kim = $this->manager('Kim');
        $member = $this->member('Mo');
        $admin = $this->admin();

        Sanctum::actingAs($lea);
        $typeId = $this->postJson(self::TYPES, ['name' => 'Walks', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false])
            ->json('data.id');

        // who can be picked: approvers who can create types
        $candidates = collect($this->getJson(self::TYPES . "/{$typeId}/manager-candidates")->assertOk()->json('data'));
        $this->assertTrue($candidates->contains('id', $kim->id));
        $this->assertFalse($candidates->contains('id', $member->id));
        $this->assertTrue($candidates->firstWhere('id', $lea->id)['manager']);

        $this->postJson(self::TYPES . "/{$typeId}/managers", ['user_id' => $member->id])->assertStatus(422);
        $this->postJson(self::TYPES . "/{$typeId}/managers", ['user_id' => $kim->id])->assertOk()
            ->assertJsonCount(2, 'data.managers');

        // the creator stays for the other managers...
        Sanctum::actingAs($kim);
        $this->deleteJson(self::TYPES . "/{$typeId}/managers/{$lea->id}")->assertStatus(422);
        // ...but another manager can leave, and then no longer changes the list
        $this->deleteJson(self::TYPES . "/{$typeId}/managers/{$kim->id}")->assertOk()->assertJsonCount(1, 'data.managers');
        $this->postJson(self::TYPES . "/{$typeId}/managers", ['user_id' => $kim->id])->assertForbidden();

        // a manager who is not the creator is removed by the creator
        Sanctum::actingAs($lea);
        $this->postJson(self::TYPES . "/{$typeId}/managers", ['user_id' => $kim->id])->assertOk();
        $this->deleteJson(self::TYPES . "/{$typeId}/managers/{$kim->id}")->assertOk()->assertJsonCount(1, 'data.managers');

        // the admin removes the creator
        Sanctum::actingAs($admin);
        $this->deleteJson(self::TYPES . "/{$typeId}/managers/{$lea->id}")->assertOk()->assertJsonCount(0, 'data.managers');
    }

    public function test_the_admin_panel_form_keeps_the_creator_and_adds_managers(): void
    {
        $lea = $this->manager('Lea');
        $kim = $this->manager('Kim');
        $member = $this->member('Mo');
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $this->actingAs($lea, 'web');

        \Livewire\Livewire::test(\App\Filament\Resources\ScheduleTypes\Pages\CreateScheduleType::class)
            ->assertFormSet(['managers' => [$lea->id]])
            ->fillForm(['name' => 'Walks', 'color' => '#336699', 'managers' => [(string) $lea->id, (string) $kim->id]])
            ->call('create')
            ->assertHasNoFormErrors();

        $type = ScheduleType::where('name', 'Walks')->firstOrFail();
        $this->assertSame($lea->id, $type->created_by);
        $this->assertEqualsCanonicalizing([$lea->id, $kim->id], ScheduleTypeScope::managerIds($type->id));

        // Kim (not the creator) cannot drop Lea, and Mo cannot be picked
        $this->actingAs($kim, 'web');
        \Livewire\Livewire::test(\App\Filament\Resources\ScheduleTypes\Pages\EditScheduleType::class, ['record' => $type->getRouteKey()])
            ->assertFormSet(['managers' => [(string) $lea->id, (string) $kim->id]])
            ->fillForm(['managers' => [(string) $kim->id]])
            ->call('save')
            ->assertHasFormErrors(['managers']);
        $this->assertEqualsCanonicalizing([$lea->id, $kim->id], ScheduleTypeScope::managerIds($type->id));

        \Livewire\Livewire::test(\App\Filament\Resources\ScheduleTypes\Pages\EditScheduleType::class, ['record' => $type->getRouteKey()])
            ->fillForm(['managers' => [(string) $lea->id, (string) $kim->id, (string) $member->id]])
            ->call('save')
            // Filament marks every value when one is not an option
            ->assertHasFormErrors(['managers.2']);
        $this->assertEqualsCanonicalizing([$lea->id, $kim->id], ScheduleTypeScope::managerIds($type->id));

        // someone who does not manage it cannot open its edit page
        $this->actingAs($this->manager('Other'), 'web');
        $this->get(\App\Filament\Resources\ScheduleTypes\ScheduleTypeResource::getUrl('edit', ['record' => $type]))->assertForbidden();
    }

    public function test_only_managers_change_or_delete_a_type(): void
    {
        $lea = $this->manager('Lea');
        $kim = $this->manager('Kim');
        $walks = $this->type('Walks', $lea);
        $payload = ['name' => 'Renamed', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false];

        Sanctum::actingAs($kim);
        $this->putJson(self::TYPES . "/{$walks->id}", $payload)->assertForbidden();
        $this->deleteJson(self::TYPES . "/{$walks->id}")->assertForbidden();
        $this->postJson(self::TYPES . "/{$walks->id}/managers", ['user_id' => $kim->id])->assertForbidden();
        $this->getJson(self::TYPES . "/{$walks->id}")->assertOk()
            ->assertJsonPath('data.can.update', false)
            ->assertJsonPath('data.managed', false);

        Sanctum::actingAs($lea);
        $this->putJson(self::TYPES . "/{$walks->id}", $payload)->assertOk()->assertJsonPath('data.name', 'Renamed');

        Sanctum::actingAs($this->admin());
        $this->deleteJson(self::TYPES . "/{$walks->id}")->assertOk();
    }
}
