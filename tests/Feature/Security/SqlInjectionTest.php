<?php

namespace Tests\Feature\Security;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 14 (SQL injection): what the client sends reaches the database only as
 * a bound value, and column names / sort order only from fixed lists. Every place the API takes
 * text that ends up in a query gets the classic payloads: no error, nothing more than allowed.
 */
class SqlInjectionTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOADS = ["' OR 1=1; --", '" OR ""="', "1) OR (1=1", "1; DROP TABLE users; --", "x' UNION SELECT password FROM users --"];

    private User $member;

    private Schedule $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['name' => 'Volunteer', 'guard_name' => 'web']);
        foreach (['view_any_schedule', 'view_schedule', 'view_any_schedule_type', 'view_schedule_type'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->member = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->member->assignRole($role);
        $other = User::factory()->create(['approved_at' => now(), 'status' => true]);

        $type = $this->asSystem(fn() => ScheduleType::create(['name' => 'Walks', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false]));
        // someone else's cancelled schedule, with an internal note: never in this member's answers
        $this->hidden = $this->asSystem(function () use ($type, $other) {
            $schedule = Schedule::create([
                'schedule_type_id' => $type->id, 'user_id' => $other->id,
                'start' => now()->addDay()->setTime(10, 0), 'end' => now()->addDay()->setTime(11, 0), 'all_day' => false,
            ]);
            $schedule->forceFill(['status' => ScheduleStatus::Cancelled, 'internal_note' => 'TOP-SECRET'])->saveQuietly();

            return $schedule;
        });
    }

    private function assertSafe(\Illuminate\Testing\TestResponse $response, string $what): void
    {
        $this->assertLessThan(500, $response->getStatusCode(), "$what: {$response->getStatusCode()}");
        $body = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body, $what);
        $this->assertStringNotContainsString('TOP-SECRET', $body, $what);
        $this->assertStringNotContainsString('$2y$', $body, "$what: a password hash");
        if ($response->getStatusCode() === 200 && is_array($response->json('data'))) {
            $this->assertNotContains($this->hidden->id, collect($response->json('data'))->pluck('id')->all(), $what);
        }
    }

    public function test_the_schedule_list_filters_sorts_and_fields(): void
    {
        Sanctum::actingAs($this->member);

        foreach (self::PAYLOADS as $payload) {
            foreach ([
                'filter[status]', 'filter[schedule_type_id]', 'filter[user_id]', 'filter[mine]', 'filter[person]',
                'filter[start_from]', 'filter[start_to]', 'sort', 'fields[schedules]', 'include', 'per_page', 'page',
            ] as $param) {
                $this->assertSafe($this->getJson('/api/admin/schedules?' . http_build_query([$param => $payload])), "$param=$payload");
            }
            // a column that is not on the list is refused, not passed on
            $this->assertSafe($this->getJson('/api/admin/schedules?sort=' . urlencode("start,(select password from users)")), 'sort subquery');
        }

        // the internal note is never selected for someone who may not see it, even when asked for
        $this->assertSafe($this->getJson('/api/admin/schedules?fields[schedules]=id,internal_note'), 'fields internal_note');
    }

    public function test_ids_in_the_address_and_the_other_lists(): void
    {
        Sanctum::actingAs($this->member);

        foreach (self::PAYLOADS as $payload) {
            $id = rawurlencode($payload);
            $this->assertSafe($this->getJson("/api/admin/schedules/$id"), "schedules/$payload");
            $this->assertSafe($this->getJson("/api/admin/schedule-types/$id"), "schedule-types/$payload");
            $this->assertSafe($this->postJson("/api/notifications/$id/read"), "notifications/$payload/read");
            $this->assertSafe($this->getJson('/api/notifications?' . http_build_query(['cursor' => $payload, 'filter' => $payload])), "notifications cursor=$payload");
            $this->assertSafe($this->postJson('/api/notifications/read', ['ids' => [$payload]]), "notifications read ids=$payload");
            $this->assertSafe($this->getJson('/api/admin/schedule-types?' . http_build_query(['sort' => $payload, 'filter[name]' => $payload])), "schedule-types sort=$payload");
            $this->assertSafe($this->getJson('/api/admin/schedules/approvals?' . http_build_query(['types' => [$payload]])), "approvals types=$payload");
            $this->assertSafe($this->getJson('/api/admin/schedules/slots?' . http_build_query(['schedule_type_id' => $payload])), "slots type=$payload");
        }
    }

    public function test_signing_in_and_signing_up(): void
    {
        $count = User::count();

        foreach (self::PAYLOADS as $payload) {
            $login = $this->postJson('/api/auth/login', ['email' => $payload, 'password' => $payload]);
            $this->assertSafe($login, "login $payload");
            $this->assertArrayNotHasKey('token', $login->json() ?? []);

            $this->assertSafe($this->postJson('/api/auth/login', ['email' => "admin@example.com' OR '1'='1", 'password' => 'x']), 'login email');
            $this->assertSafe($this->postJson('/api/auth/forgot-password', ['email' => $payload]), "forgot $payload");
        }
        $this->assertGuest('sanctum');
        $this->assertSame($count, User::count());
    }
}
