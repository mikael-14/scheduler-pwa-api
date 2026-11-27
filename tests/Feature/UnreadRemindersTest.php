<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\CoverageAlert;
use App\Notifications\ParticipationRequested;
use App\Notifications\SchedulePendingApproval;
use App\Notifications\ScheduleStatusChanged;
use App\Notifications\UnreadReminder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnreadRemindersTest extends TestCase
{
    use RefreshDatabase;

    private ScheduleType $type;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'reminders.enabled' => true,
            'reminders.kinds' => ['pending_approval', 'participation_request', 'coverage_urgent'],
            'reminders.every_minutes' => 60,
            'reminders.max_per_notification' => 5,
            'reminders.from' => '10:00',
            'reminders.until' => '17:00',
            'reminders.weekdays' => [1, 2, 3, 4, 5, 6, 7],
            'coverage.rules' => ['abrigo' => ['type' => 'Abrigo']],
        ]);

        // stored notifications are pushed on their own (observer): nothing leaves the test
        Notification::fake();
        $this->type = ScheduleType::create(['name' => 'Abrigo', 'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false]);
        // what is stored in a test arrived at 08:30: over an hour before the first reminder hour
        $this->travelTo(Carbon::parse('2026-12-01 08:30', config('app.timezone')));
    }

    private function person(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['approved_at' => now(), 'status' => true, 'locale' => 'en'], $attributes));
        $user->updatePushSubscription('https://push.example/' . $user->id, 'p256dh-key', 'auth-key');

        return $user;
    }

    private function pendingSchedule(): Schedule
    {
        return Schedule::create([
            'schedule_type_id' => $this->type->id, 'user_id' => User::factory()->create()->id, 'status' => ScheduleStatus::Pending,
            'start' => now()->addDays(3)->setTime(10, 0), 'end' => now()->addDays(3)->setTime(12, 0),
        ]);
    }

    private function store(User $user, string $type, array $data): DatabaseNotification
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $type,
            'data' => $data + ['title' => 'Something to do', 'path' => '/approvals'],
        ]);
    }

    private function remindAt(string $time): void
    {
        $this->travelTo(Carbon::parse("2026-12-01 $time", config('app.timezone')));
        $this->artisan('notifications:remind')->assertSuccessful();
    }

    /** How many reminders the person got so far. */
    private function reminders(User $user): int
    {
        return Notification::sent($user, UnreadReminder::class)->count();
    }

    public function test_a_waiting_approval_is_reminded_every_hour_inside_the_hours_at_most_five_times(): void
    {
        $approver = $this->person();
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);

        $this->remindAt('09:45'); // before the hours
        $this->remindAt('10:00');
        $this->remindAt('10:15'); // within the hour: not again
        $this->remindAt('10:45');
        $this->assertSame(1, $this->reminders($approver));

        foreach (['11:00', '12:00', '13:00', '14:00', '15:00', '16:00'] as $time) {
            $this->remindAt($time);
        }
        $this->assertSame(5, $this->reminders($approver));

        $this->remindAt('17:00'); // until is not included
        $this->assertSame(5, $this->reminders($approver));
    }

    public function test_a_run_started_a_little_late_still_counts_as_the_next_hour(): void
    {
        $approver = $this->person();
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);

        $this->remindAt('10:01');
        $this->remindAt('11:00');
        $this->assertSame(2, $this->reminders($approver));
    }

    public function test_a_new_notification_waits_an_hour_after_its_own_push(): void
    {
        $approver = $this->person();
        $this->travelTo(Carbon::parse('2026-12-01 10:40', config('app.timezone')));
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);

        $this->remindAt('11:00');
        $this->assertSame(0, $this->reminders($approver));
        $this->remindAt('11:45');
        $this->assertSame(1, $this->reminders($approver));
    }

    public function test_reminders_stop_once_read_or_decided(): void
    {
        $approver = $this->person();
        $read = $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);
        $schedule = $this->pendingSchedule();
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $schedule->id]);

        $read->markAsRead();
        $schedule->update(['status' => ScheduleStatus::Approved]);

        $this->remindAt('10:00');
        $this->assertSame(0, $this->reminders($approver));
    }

    public function test_older_notifications_and_other_kinds_are_not_reminded(): void
    {
        $approver = $this->person();
        // from before the reminders: no schedule id to check
        $this->store($approver, SchedulePendingApproval::class, []);
        $this->store($approver, ScheduleStatusChanged::class, []);

        $this->remindAt('10:00');
        $this->assertSame(0, $this->reminders($approver));
    }

    public function test_a_participation_request_is_reminded_while_it_waits(): void
    {
        $approver = $this->person();
        $schedule = $this->pendingSchedule();
        $participant = User::factory()->create();
        $request = ScheduleUser::create(['schedule_id' => $schedule->id, 'user_id' => $participant->id, 'status' => ScheduleStatus::Pending]);
        $this->store($approver, ParticipationRequested::class, ['schedule_id' => $schedule->id, 'participant_id' => $participant->id]);

        $this->remindAt('10:00');
        $this->assertSame(1, $this->reminders($approver));

        $request->update(['status' => ScheduleStatus::Approved]);
        $this->remindAt('11:00');
        $this->assertSame(1, $this->reminders($approver));
    }

    public function test_only_the_newest_urgent_coverage_alert_while_the_day_is_still_uncovered(): void
    {
        $volunteer = $this->person();
        $tomorrow = now()->addDay()->toDateString();
        $alert = ['level' => CoverageAlert::URGENT, 'type_id' => $this->type->id, 'dates' => [$tomorrow], 'path' => '/schedules/new'];

        $this->travelTo(Carbon::parse('2026-11-30 18:00', config('app.timezone')));
        $older = $this->store($volunteer, CoverageAlert::class, $alert);
        $this->travelTo(Carbon::parse('2026-12-01 09:00', config('app.timezone')));
        $newer = $this->store($volunteer, CoverageAlert::class, $alert);
        // the look-ahead summary is never reminded
        $this->store($volunteer, CoverageAlert::class, ['level' => CoverageAlert::AHEAD] + $alert);

        $this->remindAt('10:00');
        $this->assertSame(1, $this->reminders($volunteer));
        Notification::assertSentTo($volunteer, UnreadReminder::class, function (UnreadReminder $reminder) use ($volunteer) {
            app()->setLocale('en');
            $message = $reminder->toWebPush($volunteer, null)->toArray();

            // one item: opens where it leads (the booking form)
            return $message['title'] === 'Reminder: 1 notification still needs you' && $message['data']['url'] === '/schedules/new';
        });
        $this->assertSame(0, $older->fresh()->reminders_sent);
        $this->assertSame(1, $newer->fresh()->reminders_sent);

        // somebody approved for that day: nothing to do any more
        Schedule::create([
            'schedule_type_id' => $this->type->id, 'user_id' => $volunteer->id, 'status' => ScheduleStatus::Approved,
            'start' => "$tomorrow 10:00", 'end' => "$tomorrow 12:00",
        ]);
        $this->remindAt('11:00');
        $this->assertSame(1, $this->reminders($volunteer));
    }

    public function test_one_push_per_person_with_everything_due_in_their_language(): void
    {
        $approver = $this->person(['locale' => 'pt']);
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id, 'title' => 'Primeira']);
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id, 'title' => 'Segunda']);

        $this->remindAt('10:00');

        $this->assertSame(1, $this->reminders($approver));
        Notification::assertSentTo($approver, UnreadReminder::class, function (UnreadReminder $reminder, array $channels, object $notifiable, ?string $locale) use ($approver) {
            app()->setLocale($locale ?? 'en');
            $push = $reminder->toWebPush($approver, null);
            $message = $push->toArray();

            return $locale === 'pt'
                && $message['title'] === 'Lembrete: 2 notificações ainda precisam de si'
                && str_contains($message['body'], 'Primeira') && str_contains($message['body'], 'Segunda')
                && $message['tag'] === 'reminder'
                && $message['data']['url'] === '/approvals'
                && $message['data']['reminder'] === true
                && $push->getOptions() === ['urgency' => 'high', 'TTL' => 3600, 'topic' => 'reminder'];
        });
    }

    public function test_people_who_cannot_or_do_not_want_a_push_are_skipped(): void
    {
        $off = $this->person(['push_reminders' => false]);
        $noPush = $this->person(['push_notification' => false]);
        $noDevice = User::factory()->create(['approved_at' => now(), 'status' => true]);
        foreach ([$off, $noPush, $noDevice] as $user) {
            $this->store($user, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);
        }

        $this->remindAt('10:00');

        Notification::assertNotSentTo([$off, $noPush, $noDevice], UnreadReminder::class);
    }

    public function test_switch_kinds_and_force_come_from_the_config(): void
    {
        $approver = $this->person();
        $this->store($approver, SchedulePendingApproval::class, ['schedule_id' => $this->pendingSchedule()->id]);

        config(['reminders.kinds' => ['coverage_urgent']]);
        $this->remindAt('10:00');
        $this->assertSame(0, $this->reminders($approver));

        config(['reminders.kinds' => ['pending_approval'], 'reminders.enabled' => false]);
        $this->remindAt('10:00');
        $this->assertSame(0, $this->reminders($approver));

        // by hand, outside the hours and with the switch off
        $this->travelTo(Carbon::parse('2026-12-01 20:00', config('app.timezone')));
        $this->artisan('notifications:remind --force')->assertSuccessful();
        $this->assertSame(1, $this->reminders($approver));
    }

    public function test_the_switch_is_on_by_default_and_saved_from_the_app(): void
    {
        $user = $this->person();
        $this->assertTrue($user->fresh()->push_reminders);

        Sanctum::actingAs($user);
        $this->patchJson('/api/user', ['push_reminders' => false])
            ->assertOk()
            ->assertJsonPath('user.push_reminders', false)
            ->assertJsonMissingPath('user.push_reminded_at');
        $this->assertFalse($user->fresh()->push_reminders);
    }
}
