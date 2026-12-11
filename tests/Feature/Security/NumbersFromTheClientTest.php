<?php

namespace Tests\Feature\Security;

use App\Models\ScheduleType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 5 (numbers from the client): every number the API takes is a whole
 * number between a minimum and a sensible maximum, checked on the server. A bad one is refused
 * (422), never passed on to the database query.
 */
class NumbersFromTheClientTest extends TestCase
{
    use RefreshDatabase;

    private const BAD = ['-1', '0', '1.5', '999999999', 'abc', "1' OR 1=1; --"];

    private function signIn(array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => 'r' . uniqid(), 'guard_name' => 'web']);
        foreach (static::onEveryType($permissions) as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_the_schedule_types_list_takes_only_a_sensible_page_size(): void
    {
        $this->signIn(['view_any_schedule_type']);
        $this->asSystem(fn() => collect(range(1, 3))->each(fn($i) => ScheduleType::create(['name' => "Type $i", 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false])));

        foreach (self::BAD as $value) {
            $this->getJson('/api/admin/schedule-types?per_page=' . urlencode($value))
                ->assertStatus(422)
                ->assertJsonValidationErrors('per_page');
        }

        // what the app asks for, and nothing at all, still work
        $this->getJson('/api/admin/schedule-types?per_page=500')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/admin/schedule-types?per_page=2')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/schedule-types')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_the_schedules_list_keeps_the_page_size_within_its_limits(): void
    {
        $this->signIn(['view_any_schedule']);

        // clamped between 1 and 500 (PaginationHandler::MAX_PER_PAGE): never an error, never more
        foreach (self::BAD as $value) {
            $perPage = $this->getJson('/api/admin/schedules?per_page=' . urlencode($value))->assertOk()->json('meta.per_page');
            $this->assertGreaterThanOrEqual(1, $perPage, "per_page=$value");
            $this->assertLessThanOrEqual(500, $perPage, "per_page=$value");
        }
    }

    public function test_the_notifications_list_and_slot_capacity_refuse_bad_numbers(): void
    {
        $this->signIn(['view_any_schedule_type', 'create_schedule_type']);

        foreach (self::BAD as $value) {
            $this->getJson('/api/notifications?per_page=' . urlencode($value))->assertStatus(422);
        }

        foreach (['-1', '0', '1.5', '999999999', 'abc'] as $value) {
            $this->postJson('/api/admin/schedule-types', [
                'name' => 'Shifts', 'status' => true, 'range' => true, 'all_day' => false, 'uses_slots' => true,
                'slots' => [['day' => now()->addDay()->format('Y-m-d'), 'from' => '09:00', 'to' => '11:00', 'capacity' => $value]],
            ])->assertStatus(422)->assertJsonValidationErrors('slots.0.capacity');
        }
        $this->assertSame(0, ScheduleType::count());
    }
}
