<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeManager;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use App\Services\ScheduleTypeScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The PWA's approvals screen (GET schedules/approvals): past pending, then today and the next
 * 13 days (empty ones too) and any later day with something pending, each with what is approved
 * on it, its pending schedules and its slots. Only the types the approver manages.
 */
class ApprovalsOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/schedules/approvals';

    private function person(array $permissions, string $name = 'Someone'): User
    {
        static $n = 0;
        $role = Role::create(['name' => 'approvals-role-' . ++$n, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    private function approver(string $name = 'Lea'): User
    {
        return $this->person(['approve_schedule'], $name);
    }

    private function type(string $name, ?User $manager = null, array $extra = []): ScheduleType
    {
        $type = ScheduleType::create(['name' => $name, 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false, ...$extra]);
        if ($manager) {
            ScheduleTypeManager::create(['schedule_type_id' => $type->id, 'user_id' => $manager->id]);
        }

        return $type;
    }

    private function on(ScheduleType $type, int $daysAhead, ScheduleStatus $status, array $extra = []): Schedule
    {
        $day = now()->addDays($daysAhead)->format('Y-m-d');

        return Schedule::withoutEvents(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'user_id' => User::factory()->create()->id, 'status' => $status,
            'start' => "$day 10:00", 'end' => "$day 12:00", ...$extra,
        ]));
    }

    public function test_days_past_and_counts_of_the_managed_types(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 09:00'));
        $lea = $this->approver();
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen', $this->approver('Kim'));

        $late = $this->on($walks, -2, ScheduleStatus::Pending);       // past
        $this->on($walks, -1, ScheduleStatus::Approved);              // past, approved: not shown
        $today = $this->on($walks, 0, ScheduleStatus::Pending);
        $this->on($walks, 0, ScheduleStatus::Approved);
        $this->on($walks, 0, ScheduleStatus::Completed);
        $this->on($walks, 0, ScheduleStatus::Rejected);               // not counted
        $this->on($kitchen, 0, ScheduleStatus::Approved);             // not their type
        $this->on($kitchen, 1, ScheduleStatus::Pending);              // not their type
        $farAway = $this->on($walks, 30, ScheduleStatus::Pending);    // beyond the 14 days

        Sanctum::actingAs($lea);
        $data = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame([$late->id], array_column($data['past'], 'id'));
        $this->assertSame(['Walks'], array_column($data['types'], 'name'));
        $this->assertSame(3, $data['pending_total']);

        // 14 days in a row, then the far one only
        $dates = array_column($data['days'], 'date');
        $this->assertCount(15, $dates);
        $this->assertSame('2026-12-09', $dates[0]);
        $this->assertSame('2026-12-22', $dates[13]);
        $this->assertSame('2027-01-08', $dates[14]);

        $this->assertSame([$today->id], array_column($data['days'][0]['pending'], 'id'));
        $this->assertSame(['schedules' => 2, 'people' => 2], $data['days'][0]['approved']);
        // an empty day is still there
        $this->assertSame(['schedules' => 0, 'people' => 0], $data['days'][1]['approved']);
        $this->assertSame([], $data['days'][1]['pending']);
        $this->assertSame([$farAway->id], array_column($data['days'][14]['pending'], 'id'));
    }

    public function test_pending_cards_tell_how_many_messages_they_have(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 09:00'));
        $lea = $this->approver();
        $walks = $this->type('Walks', $lea);
        $talked = $this->on($walks, 1, ScheduleStatus::Pending);
        $quiet = $this->on($walks, 1, ScheduleStatus::Pending);
        foreach (['One', 'Two', 'Gone'] as $body) {
            \App\Models\ScheduleMessage::create(['schedule_id' => $talked->id, 'user_id' => $talked->user_id, 'body' => $body]);
        }
        // a deleted one is not counted
        \App\Models\ScheduleMessage::where('body', 'Gone')->first()->delete();

        Sanctum::actingAs($lea);
        $pending = collect($this->getJson(self::URL)->assertOk()->json('data.days.1.pending'))->keyBy('id');
        $this->assertSame(2, $pending[$talked->id]['messages_count']);
        $this->assertSame(0, $pending[$quiet->id]['messages_count']);

        // the plain pending list too
        $list = collect($this->getJson('/api/admin/schedules/pending')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(2, $list[$talked->id]['messages_count']);
    }

    public function test_the_type_filter_and_who_may_ask(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 09:00'));
        $admin = $this->person(['approve_schedule', ScheduleTypeScope::MANAGE_ALL], 'Admin');
        $walks = $this->type('Walks');
        $kitchen = $this->type('Kitchen');
        $inWalks = $this->on($walks, 1, ScheduleStatus::Pending);
        $this->on($kitchen, 1, ScheduleStatus::Pending);
        $this->on($kitchen, 1, ScheduleStatus::Approved);

        Sanctum::actingAs($admin);
        $all = $this->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame(['Kitchen', 'Walks'], array_column($all['types'], 'name'));
        $this->assertCount(2, $all['days'][1]['pending']);
        $this->assertSame(1, $all['days'][1]['approved']['schedules']);
        // per type, in the types' order, zeros included
        $this->assertSame([
            ['type_id' => $kitchen->id, 'schedules' => 1, 'people' => 1],
            ['type_id' => $walks->id, 'schedules' => 0, 'people' => 0],
        ], $all['days'][1]['approved_by_type']);

        $only = $this->getJson(self::URL . '?types[]=' . $walks->id)->assertOk()->json('data');
        $this->assertSame([$inWalks->id], array_column($only['days'][1]['pending'], 'id'));
        $this->assertSame(0, $only['days'][1]['approved']['schedules']);
        $this->assertSame([$walks->id], array_column($only['days'][1]['approved_by_type'], 'type_id'));
        // the badge still counts everything
        $this->assertSame(2, $only['pending_total']);

        // no approval permission
        Sanctum::actingAs($this->person(['view_any_schedule']));
        $this->getJson(self::URL)->assertForbidden();

        // approves, but manages nothing: an empty screen
        Sanctum::actingAs($this->approver('Nobody'));
        $none = $this->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame([], $none['types']);
        $this->assertSame(0, $none['pending_total']);
        $this->assertSame(0, $none['days'][1]['approved']['schedules']);
    }

    public function test_inactive_and_ended_types_only_show_where_they_still_have_something(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 09:00'));
        $lea = $this->approver();
        $walks = $this->type('Walks', $lea);
        $off = $this->type('Off', $lea, ['status' => false]);
        $ended = $this->type('Ended', $lea, ['end' => '2026-12-01 00:00']);
        $left = $this->type('Leftover', $lea, ['status' => false]);
        $late = $this->on($left, 2, ScheduleStatus::Pending);      // still to decide

        Sanctum::actingAs($lea);
        $data = $this->getJson(self::URL)->assertOk()->json('data');

        // the filter: the live type, and the retired one that still has something pending
        $this->assertSame(['Leftover', 'Walks'], array_column($data['types'], 'name'));
        // a day: only the live type's line
        $this->assertSame([$walks->id], array_column($data['days'][0]['approved_by_type'], 'type_id'));
        // the day it has a pending schedule, the retired type shows too
        $this->assertSame([$left->id, $walks->id], array_column($data['days'][2]['approved_by_type'], 'type_id'));
        $this->assertSame([$late->id], array_column($data['days'][2]['pending'], 'id'));
        $this->assertNotContains($off->id, array_column($data['days'][2]['approved_by_type'], 'type_id'));
        $this->assertNotContains($ended->id, array_column($data['days'][2]['approved_by_type'], 'type_id'));
    }

    public function test_slots_of_the_day_with_how_they_are_filled(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 09:00'));
        $lea = $this->approver();
        $shifts = $this->type('Shifts', $lea, ['uses_slots' => true]);

        $morning = ScheduleTypeSlot::create(['schedule_type_id' => $shifts->id, 'start' => '2026-12-10 08:00', 'end' => '2026-12-10 12:00', 'capacity' => 3]);
        $night = ScheduleTypeSlot::create(['schedule_type_id' => $shifts->id, 'start' => '2026-12-10 20:00', 'end' => '2026-12-10 23:00', 'capacity' => 2]);
        ScheduleTypeSlot::create(['schedule_type_id' => $shifts->id, 'start' => '2027-02-01 08:00', 'end' => '2027-02-01 12:00']); // outside

        $taken = $this->on($shifts, 1, ScheduleStatus::Pending, ['start' => '2026-12-10 08:00', 'end' => '2026-12-10 12:00', 'schedule_type_slot_id' => $morning->id]);

        Sanctum::actingAs($lea);
        $slots = $this->getJson(self::URL)->assertOk()->json('data.days.1.slots');

        $this->assertSame([$morning->id, $night->id], array_column($slots, 'id'));
        $this->assertSame(['pending', $taken->id, 1, 3], [$slots[0]['status'], $slots[0]['schedule_id'], $slots[0]['people'], $slots[0]['capacity']]);
        $this->assertSame([null, null, 0], [$slots[1]['status'], $slots[1]['schedule_id'], $slots[1]['people']]);
    }
}
