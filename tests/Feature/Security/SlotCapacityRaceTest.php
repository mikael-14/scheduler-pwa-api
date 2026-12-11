<?php

namespace Tests\Feature\Security;

use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use App\Services\ScheduleAccess;
use App\Services\ScheduleParticipation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 7 (the same thing used twice: here, the places on a shift). A slot
 * takes at most `capacity` people. Joining checks it again inside the transaction, with the slot
 * locked: two people taking its last place at once do not both get it, even when both passed
 * the earlier check (ScheduleAccess::canJoin) before either was saved.
 */
class SlotCapacityRaceTest extends TestCase
{
    use RefreshDatabase;

    private ScheduleTypeSlot $slot;

    private Schedule $schedule;

    private function volunteer(): User
    {
        $role = Role::firstOrCreate(['name' => 'Volunteer', 'guard_name' => 'web']);
        foreach (['view_any_schedule', 'view_schedule', 'create_schedule', 'participate_schedule'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $user->assignRole($role);

        return $user;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->volunteer();
        $type = $this->asSystem(fn() => ScheduleType::create(['name' => 'Shifts', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false, 'uses_slots' => true]));
        $start = now()->addDays(2)->setTime(9, 0);
        $this->slot = ScheduleTypeSlot::create(['schedule_type_id' => $type->id, 'start' => $start, 'end' => $start->copy()->addHours(2), 'capacity' => 2]);
        // the owner takes 1 of the 2 places
        $this->schedule = \App\Services\ScheduleSlots::take($owner, $this->slot);
    }

    public function test_two_people_who_both_saw_a_free_place_do_not_both_get_it(): void
    {
        $a = $this->volunteer();
        $b = $this->volunteer();

        // both look at the same moment: one place left, both may join
        $this->assertTrue(ScheduleAccess::canJoin($a, $this->schedule->fresh('schedule_users')));
        $this->assertTrue(ScheduleAccess::canJoin($b, $this->schedule->fresh('schedule_users')));

        ScheduleParticipation::join($a, $this->schedule);

        try {
            ScheduleParticipation::join($b, $this->schedule);
            $this->fail('the second person also got the last place');
        } catch (ValidationException $e) {
            $this->assertSame(__('This slot is full.'), collect($e->errors())->flatten()->first());
        }

        $this->assertSame(2, $this->slot->fresh()->peopleCount());
        $this->assertFalse($this->schedule->schedule_users()->where('user_id', $b->id)->exists());
    }

    public function test_the_api_answers_422_to_whoever_comes_second(): void
    {
        $a = $this->volunteer();
        $b = $this->volunteer();

        Sanctum::actingAs($a);
        $this->postJson("/api/admin/schedules/{$this->schedule->id}/participation")->assertOk();

        Sanctum::actingAs($b);
        $this->postJson("/api/admin/schedules/{$this->schedule->id}/participation")->assertStatus(422);

        $this->assertSame(2, $this->slot->fresh()->peopleCount());
    }

    public function test_a_slot_without_a_maximum_takes_everyone(): void
    {
        $this->slot->update(['capacity' => null]);

        foreach (range(1, 5) as $i) {
            ScheduleParticipation::join($this->volunteer(), $this->schedule);
        }

        $this->assertSame(6, $this->slot->fresh()->peopleCount());
    }
}

