<?php

namespace Tests\Feature\Security;

use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use App\Notifications\ScheduleBookedForYou;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 11 (a script in the username): what people type (their name, a
 * schedule's description, a type's name) is shown as text in the admin panel, in the panel's
 * HTML select options and in emails, never run as HTML.
 */
class UserTextIsShownAsTextTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '<script>alert("name")</script>';

    private const DESCRIPTION = '<img src=x onerror=alert("description")>';

    private const TYPE = '<svg onload=alert("type")>';

    private User $admin;

    private User $mallory;

    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');

        $this->admin = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $role = Role::firstOrCreate(['name' => 'Developer', 'guard_name' => 'web']);
        foreach (static::onEveryType([
            'view_any_user', 'view_user', 'update_user', 'view_any_schedule', 'view_schedule', 'update_schedule',
            'update_any_schedule', 'approve_schedule', 'view_any_schedule_type', 'view_schedule_type',
        ]) as $permission) {
            $role->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->admin->assignRole($role);
        $this->mallory = User::factory()->create(['name' => self::NAME, 'approved_at' => now(), 'status' => true]);

        $type = $this->asSystem(fn() => ScheduleType::create(['name' => self::TYPE, 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false]));
        $this->schedule = $this->asSystem(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'user_id' => $this->mallory->id, 'description' => self::DESCRIPTION,
            'start' => now()->addDay()->setTime(10, 0), 'end' => now()->addDay()->setTime(11, 0), 'all_day' => false,
        ]));
    }

    private function assertNoRawPayload(string $html, string $where): void
    {
        foreach ([self::NAME, self::DESCRIPTION, self::TYPE] as $payload) {
            $this->assertStringNotContainsString($payload, $html, "raw HTML from a user in $where");
        }
        $this->assertStringNotContainsString('<script>alert(', $html, $where);
        // escaped it reads "&lt;img src=x onerror=alert(...": only the raw "<" is a tag
        $this->assertStringNotContainsString('<img src=x onerror', $html, $where);
        $this->assertStringNotContainsString('<svg onload=', $html, $where);
    }

    public function test_the_admin_panel_shows_it_as_text(): void
    {
        $this->actingAs($this->admin);

        foreach ([
            '/admin', '/admin/users', "/admin/users/{$this->mallory->id}",
            '/admin/schedules', "/admin/schedules/{$this->schedule->id}", "/admin/schedules/{$this->schedule->id}/edit",
            '/admin/schedule-types', "/admin/schedule-types/{$this->schedule->schedule_type_id}", '/admin/approvals',
        ] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), "$url answered " . $response->getStatusCode());
            $this->assertNoRawPayload($response->getContent(), $url);
            $shown[$url] = $response->getContent();
        }

        // each text was on a page, escaped: the pages did show the data
        foreach ([self::NAME, self::DESCRIPTION, self::TYPE] as $payload) {
            $pages = array_keys(array_filter($shown, fn(string $html) => str_contains($html, e($payload))));
            $this->assertNotEmpty($pages, "$payload was not shown on any page");
        }
    }

    public function test_emails_show_it_as_text(): void
    {
        $mail = (new ScheduleBookedForYou($this->schedule, $this->mallory))->toMail($this->admin);
        $html = (string) $mail->render();

        $this->assertNoRawPayload($html, 'the email');
    }
}
