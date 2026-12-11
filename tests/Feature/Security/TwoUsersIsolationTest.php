<?php

namespace Tests\Feature\Security;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeManager;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 2 (an id in the URL): two people with the same permissions. A may see
 * B's approved and pending schedules (the calendar is shared by design), but nothing that is B's
 * alone, and A can change nothing of B's, whatever id A puts in the address.
 */
class TwoUsersIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const VOLUNTEER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule', 'participate_schedule',
        'view_any_schedule_type', 'view_schedule_type', 'update_schedule_type', 'delete_schedule_type',
    ];

    private User $a;

    private User $b;

    private ScheduleType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');

        $role = Role::firstOrCreate(['name' => 'Volunteer', 'guard_name' => 'web']);
        foreach (self::VOLUNTEER as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->a = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->b = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->a->assignRole($role);
        $this->b->assignRole($role);

        $this->type = $this->asSystem(fn() => ScheduleType::create(['name' => 'Walks', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false]));
        // B manages the type, A does not
        ScheduleTypeManager::create(['schedule_type_id' => $this->type->id, 'user_id' => $this->b->id]);
    }

    private function scheduleOfB(ScheduleStatus $status = ScheduleStatus::Pending): Schedule
    {
        return $this->asSystem(function () use ($status) {
            $schedule = Schedule::create([
                'schedule_type_id' => $this->type->id, 'user_id' => $this->b->id, 'description' => 'B only',
                'start' => now()->addDays(2)->setTime(10, 0), 'end' => now()->addDays(2)->setTime(11, 0), 'all_day' => false,
            ]);
            $schedule->forceFill(['status' => $status, 'internal_note' => 'secret note'])->saveQuietly();

            return $schedule;
        });
    }

    public function test_a_does_not_see_what_is_bs_alone(): void
    {
        $cancelled = $this->scheduleOfB(ScheduleStatus::Cancelled);
        $pending = $this->scheduleOfB();
        Sanctum::actingAs($this->a);

        // B's cancelled schedule: not in the list, not by id, no calendar file
        $this->getJson("/api/admin/schedules/{$cancelled->id}")->assertNotFound();
        $this->getJson("/api/calendar/events/{$cancelled->id}/link")->assertNotFound();
        $ids = collect($this->getJson('/api/admin/schedules?per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($cancelled->id, $ids);

        // B's pending one is shared, but never its internal note
        $this->getJson("/api/admin/schedules/{$pending->id}")->assertOk()->assertJsonMissingPath('data.internal_note');
        $this->assertStringNotContainsString('secret note', $this->getJson('/api/admin/schedules?per_page=100')->getContent());
    }

    public function test_a_changes_nothing_of_bs_schedules(): void
    {
        $schedule = $this->scheduleOfB();
        Sanctum::actingAs($this->a);

        $this->putJson("/api/admin/schedules/{$schedule->id}", [
            'schedule_type_id' => $this->type->id, 'description' => 'hacked',
            'start' => $schedule->start->toIso8601String(), 'end' => $schedule->end->toIso8601String(), 'all_day' => false,
        ])->assertForbidden();
        $this->patchJson("/api/admin/schedules/{$schedule->id}", ['description' => 'hacked'])->assertForbidden();
        $this->patchJson("/api/admin/schedules/{$schedule->id}", ['status' => 'cancelled'])->assertForbidden();
        $this->postJson("/api/admin/schedules/{$schedule->id}/approve")->assertForbidden();
        $this->postJson("/api/admin/schedules/{$schedule->id}/reject")->assertForbidden();
        // refused by the permission (403) or by the rule for this schedule (422)
        $this->assertContains($this->postJson("/api/admin/schedules/{$schedule->id}/not-shown")->getStatusCode(), [403, 422]);
        $this->assertContains($this->postJson("/api/admin/schedules/{$schedule->id}/participants/{$this->b->id}/not-shown")->getStatusCode(), [403, 404, 422]);
        // no delete through the API at all
        $this->assertContains($this->deleteJson("/api/admin/schedules/{$schedule->id}")->getStatusCode(), [404, 405]);

        $fresh = $schedule->fresh();
        $this->assertSame('B only', $fresh->description);
        $this->assertSame(ScheduleStatus::Pending, $fresh->status);
        $this->assertSame($this->b->id, $fresh->user_id);

        // nor in the admin panel
        $edit = $this->actingAs($this->a, 'web')->get("/admin/schedules/{$schedule->id}/edit");
        $this->assertSame(403, $edit->getStatusCode(), 'edit page: ' . $edit->getStatusCode() . ' ' . $edit->headers->get('Location'));
    }

    public function test_a_cannot_take_over_bs_schedule_by_sending_an_owner(): void
    {
        $schedule = $this->asSystem(fn() => Schedule::create([
            'schedule_type_id' => $this->type->id, 'user_id' => $this->a->id,
            'start' => now()->addDays(3)->setTime(10, 0), 'end' => now()->addDays(3)->setTime(11, 0), 'all_day' => false,
        ]));
        Sanctum::actingAs($this->a);

        // A's own schedule handed to B, or a new one booked in B's name: A may not choose the owner
        $this->patchJson("/api/admin/schedules/{$schedule->id}", ['user_id' => $this->b->id]);
        $this->assertSame($this->a->id, $schedule->fresh()->user_id);

        $this->postJson('/api/admin/schedules', [
            'schedule_type_id' => $this->type->id, 'user_id' => $this->b->id,
            'start' => now()->addDays(4)->setTime(10, 0)->toIso8601String(), 'end' => now()->addDays(4)->setTime(11, 0)->toIso8601String(), 'all_day' => false,
        ]);
        $this->assertSame(0, Schedule::where('user_id', $this->b->id)->count());
    }

    public function test_a_cannot_touch_bs_notifications_or_devices(): void
    {
        $this->b->notify(new \App\Notifications\CustomNotification('For B', 'Private'));
        $notification = $this->b->notifications()->first();
        $bsPhone = $this->b->createToken('B phone')->accessToken;
        Sanctum::actingAs($this->a);

        $this->postJson("/api/notifications/{$notification->id}/read")->assertNotFound();
        $this->postJson('/api/notifications/read', ['ids' => [$notification->id]]);
        $this->assertNull($notification->fresh()->read_at);
        $this->assertStringNotContainsString('For B', $this->getJson('/api/notifications')->getContent());

        $this->deleteJson("/api/user/sessions/{$bsPhone->id}")->assertNotFound();
        $this->assertNotNull($bsPhone->fresh());
        $this->assertStringNotContainsString('B phone', $this->getJson('/api/user/sessions')->getContent());
    }

    public function test_a_cannot_change_a_schedule_type_managed_by_b(): void
    {
        Sanctum::actingAs($this->a);

        $this->putJson("/api/admin/schedule-types/{$this->type->id}", [
            'name' => 'Hacked', 'status' => true, 'range' => true, 'all_day' => false,
        ])->assertForbidden();
        $this->deleteJson("/api/admin/schedule-types/{$this->type->id}")->assertForbidden();
        $this->postJson("/api/admin/schedule-types/{$this->type->id}/managers", ['user_id' => $this->a->id])->assertForbidden();
        $this->deleteJson("/api/admin/schedule-types/{$this->type->id}/managers/{$this->b->id}")->assertForbidden();

        $this->assertSame('Walks', $this->type->fresh()->name);
        $this->assertFalse(ScheduleTypeManager::where('schedule_type_id', $this->type->id)->where('user_id', $this->a->id)->exists());
    }
}
