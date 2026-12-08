<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The phone calendar: a person's subscribed feed, and one schedule added once (.ics). */
class CalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER = ['view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule'];

    private function user(array $attributes = []): User
    {
        static $n = 0;
        $user = User::factory()->create(array_merge(['approved_at' => now(), 'status' => true], $attributes));
        $role = Role::create(['name' => 'cal-role-' . ++$n, 'guard_name' => 'web']);
        foreach (self::MEMBER as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $role->syncPermissions(self::MEMBER);
        $user->assignRole($role);

        return $user;
    }

    private function type(): ScheduleType
    {
        return ScheduleType::create([
            'name' => 'Cleaning', 'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false,
            'min_time' => '08:00', 'max_time' => '18:00',
        ]);
    }

    private function schedule(User $owner, ScheduleType $type, ScheduleStatus $status, array $attributes = []): Schedule
    {
        $day = now()->addDays(3)->format('Y-m-d');

        return Schedule::withoutEvents(fn() => Schedule::create(array_merge([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => $status,
            'start' => "$day 10:00", 'end' => "$day 12:00", 'description' => 'Bring gloves, please; thanks',
            'internal_note' => 'secret staff note',
        ], $attributes)));
    }

    private function feedUrl(User $user): string
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/calendar/feed')->assertOk()->json('feed.https');
    }

    public function test_feed_is_off_until_turned_on_and_gives_subscribe_links(): void
    {
        $me = $this->user();
        Sanctum::actingAs($me);

        $this->getJson('/api/calendar/feed')->assertOk()->assertJson(['feed' => null]);

        $feed = $this->postJson('/api/calendar/feed')->assertOk()->json('feed');
        $this->assertStringStartsWith('webcal://', $feed['webcal']);
        $this->assertStringStartsWith('https://calendar.google.com/calendar/render?cid=', $feed['google']);
        $this->assertSame($feed, $this->getJson('/api/calendar/feed')->json('feed'));

        // never part of the profile
        $this->assertArrayNotHasKey('calendar_token', $this->getJson('/api/user')->json('user'));
    }

    /** The VEVENT block of one schedule in a feed (unfolded), or null when it is not there. */
    private function event(string $ics, Schedule $schedule): ?string
    {
        $ics = str_replace("\r\n ", '', $ics);
        preg_match_all('/BEGIN:VEVENT\r\n.*?END:VEVENT/s', $ics, $events);

        return collect($events[0])->first(fn($e) => str_contains($e, 'UID:schedule-' . $schedule->id . '@'));
    }

    public function test_feed_has_my_schedules_and_participations_but_not_other_peoples(): void
    {
        $type = $this->type();
        $me = $this->user();
        $other = $this->user();

        $mine = $this->schedule($me, $type, ScheduleStatus::Approved);
        $minePending = $this->schedule($me, $type, ScheduleStatus::Pending);
        $joined = $this->schedule($other, $type, ScheduleStatus::Approved);
        $joined->schedule_users()->create(['user_id' => $me->id, 'status' => ScheduleStatus::Approved]);
        $notMine = $this->schedule($other, $type, ScheduleStatus::Approved);

        $url = $this->feedUrl($me);
        app('auth')->forgetGuards();

        $response = $this->get($url)->assertOk();
        $this->assertStringStartsWith('text/calendar', $response->headers->get('Content-Type'));
        $ics = $response->getContent();

        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringContainsString('STATUS:CONFIRMED', $this->event($ics, $mine));
        $this->assertStringContainsString('STATUS:CONFIRMED', $this->event($ics, $joined));
        $this->assertStringContainsString('STATUS:TENTATIVE', $this->event($ics, $minePending));
        $this->assertNull($this->event($ics, $notMine));
        $this->assertStringContainsString('Bring gloves\, please\; thanks', $ics);
        $this->assertStringNotContainsString('secret staff note', $ics);
        // times in UTC
        $this->assertStringContainsString('DTSTART:' . $mine->start->copy()->utc()->format('Ymd\THis\Z'), $ics);
    }

    public function test_called_off_schedules_drop_out_of_the_feed(): void
    {
        $type = $this->type();
        $me = $this->user();
        $other = $this->user();

        $rejected = $this->schedule($me, $type, ScheduleStatus::Rejected);
        $cancelled = $this->schedule($me, $type, ScheduleStatus::Cancelled);
        $notShown = $this->schedule($me, $type, ScheduleStatus::NotShown);
        $deleted = $this->schedule($me, $type, ScheduleStatus::Approved);
        Schedule::withoutEvents(fn() => $deleted->delete());
        // I left someone else's schedule: called off for me only
        $left = $this->schedule($other, $type, ScheduleStatus::Approved);
        $left->schedule_users()->create(['user_id' => $me->id, 'status' => ScheduleStatus::Approved])->delete();

        $ics = $this->get($this->feedUrl($me))->assertOk()->getContent();

        foreach ([$rejected, $cancelled, $notShown, $deleted, $left] as $schedule) {
            $this->assertNull($this->event($ics, $schedule), "schedule {$schedule->id} is not in the feed");
        }

        // the schedule I left: the owner still has it
        $theirs = $this->get($this->feedUrl($other))->getContent();
        $this->assertStringContainsString('STATUS:CONFIRMED', $this->event($theirs, $left));
    }

    public function test_all_day_schedules_are_dates_with_an_exclusive_end(): void
    {
        $me = $this->user();
        $day = now()->addDays(5);
        $this->schedule($me, $this->type(), ScheduleStatus::Approved, [
            'all_day' => true, 'start' => $day->format('Y-m-d') . ' 00:00', 'end' => $day->format('Y-m-d') . ' 23:59',
        ]);

        $ics = $this->get($this->feedUrl($me))->getContent();

        $this->assertStringContainsString('DTSTART;VALUE=DATE:' . $day->format('Ymd'), $ics);
        $this->assertStringContainsString('DTEND;VALUE=DATE:' . $day->copy()->addDay()->format('Ymd'), $ics);
    }

    public function test_a_new_address_or_turning_it_off_ends_the_old_one(): void
    {
        $me = $this->user();
        $old = $this->feedUrl($me);
        $new = $this->feedUrl($me);

        $this->get($old)->assertNotFound();
        $this->get($new)->assertOk();

        Sanctum::actingAs($me);
        $this->deleteJson('/api/calendar/feed')->assertOk();
        $this->get($new)->assertNotFound();
    }

    public function test_feed_of_an_inactive_account_is_not_served(): void
    {
        $me = $this->user();
        $url = $this->feedUrl($me);
        $me->forceFill(['status' => false])->save();

        $this->get($url)->assertNotFound();
        $this->get('/api/calendar/feed/' . str_repeat('a', 48) . '.ics')->assertNotFound();
    }

    public function test_single_schedule_file_needs_a_valid_signed_link(): void
    {
        $type = $this->type();
        $me = $this->user();
        $other = $this->user();
        $theirs = $this->schedule($other, $type, ScheduleStatus::Approved);

        Sanctum::actingAs($me);
        $url = $this->getJson("/api/calendar/events/{$theirs->id}/link")->assertOk()->json('ics_url');

        $ics = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('UID:schedule-' . $theirs->id . '@', $ics);
        $this->assertStringNotContainsString('X-WR-CALNAME', $ics);

        // tampered with: refused
        $this->get(str_replace("events/{$theirs->id}.ics", 'events/' . ($theirs->id + 1) . '.ics', $url))->assertForbidden();
    }

    public function test_no_link_for_a_schedule_i_cannot_see(): void
    {
        $type = $this->type();
        $me = $this->user();
        $rejected = $this->schedule($this->user(), $type, ScheduleStatus::Rejected);

        Sanctum::actingAs($me);
        $this->getJson("/api/calendar/events/{$rejected->id}/link")->assertNotFound();
        $this->getJson('/api/calendar/events/999999/link')->assertNotFound();
    }
}
