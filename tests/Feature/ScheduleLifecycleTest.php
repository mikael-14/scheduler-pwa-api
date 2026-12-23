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

/**
 * How a schedule ends in the apps: its creator cancels it before it starts, approvers approve or
 * reject it, an admin marks a no-show (the owner does it for participants), and schedules:complete
 * marks it completed. Nobody deletes or completes one by hand.
 */
class ScheduleLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/schedules';

    private const MEMBER = ['view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule'];

    private const ADMIN = [...self::MEMBER, 'approve_schedule', 'update_status_schedule', 'update_any_schedule', 'update_past_schedule'];

    private function user(array $permissions): User
    {
        $permissions = static::onEveryType($permissions);
        static $n = 0;
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $role = Role::create(['name' => 'lifecycle-' . ++$n, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $role->syncPermissions($permissions);
        $user->assignRole($role);

        return $user;
    }

    private function schedule(User $owner, ScheduleStatus $status, string $start, ?string $end = null, bool $allDay = false): Schedule
    {
        $type = ScheduleType::firstOrCreate(['name' => 'Cleaning'], [
            'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => true,
        ]);

        // past ones too: the "no past schedules" rule is for people booking, not for these fixtures
        return Schedule::withoutEvents(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => $status,
            'start' => $start, 'end' => $end, 'all_day' => $allDay,
        ]));
    }

    private function tomorrow(): Schedule
    {
        return $this->schedule($this->owner, ScheduleStatus::Approved, now()->addDay()->setTime(10, 0), now()->addDay()->setTime(12, 0));
    }

    private function startedAnHourAgo(ScheduleStatus $status = ScheduleStatus::Approved): Schedule
    {
        return $this->schedule($this->owner, $status, now()->subHour(), now()->addHour());
    }

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user(self::MEMBER);
    }

    public function test_the_creator_cancels_pending_or_approved_schedules_until_they_start(): void
    {
        // midday: "an hour ago" must still be today (just after midnight it would be a past day)
        $this->travelTo(now()->setTime(12, 0));
        $pending = $this->schedule($this->owner, ScheduleStatus::Pending, now()->addDay()->setTime(10, 0));
        $approved = $this->tomorrow();
        $started = $this->startedAnHourAgo();

        Sanctum::actingAs($this->owner);
        $this->assertTrue($this->getJson(self::URL . "/{$approved->id}")->json('data.can.cancel'));
        $this->assertFalse($this->getJson(self::URL . "/{$started->id}")->json('data.can.cancel'));

        $this->patchJson(self::URL . "/{$pending->id}", ['status' => 'cancelled'])->assertOk();
        $this->patchJson(self::URL . "/{$approved->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(ScheduleStatus::Cancelled, $approved->fresh()->status);

        // once it started it is too late (updates go in its messages)
        $this->patchJson(self::URL . "/{$started->id}", ['status' => 'cancelled'])->assertForbidden();
        $this->assertSame(ScheduleStatus::Approved, $started->fresh()->status);

        // and someone else cannot cancel it
        $other = $this->tomorrow();
        Sanctum::actingAs($this->user(self::MEMBER));
        $this->assertFalse($this->getJson(self::URL . "/{$other->id}")->json('data.can.cancel'));
        $this->patchJson(self::URL . "/{$other->id}", ['status' => 'cancelled'])->assertStatus(403);
    }

    public function test_the_owner_edits_everything_until_the_start_then_nothing(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $later = $this->schedule($this->owner, ScheduleStatus::Approved, now()->addHour(), now()->addHours(2));
        $started = $this->startedAnHourAgo();

        Sanctum::actingAs($this->owner);

        // not started yet (same day): everything, the description too
        $this->assertTrue($this->getJson(self::URL . "/{$later->id}")->json('data.can.update'));
        $this->patchJson(self::URL . "/{$later->id}", ['end' => now()->addHours(3)->format('Y-m-d H:i')])->assertOk();
        $this->patchJson(self::URL . "/{$later->id}", ['description' => 'Bring gloves'])->assertOk();

        // started: the times, the participants, the description are fixed (updates go in its messages)
        $this->assertFalse($this->getJson(self::URL . "/{$started->id}")->json('data.can.update'));
        $this->assertFalse($this->getJson(self::URL . "/{$started->id}")->json('data.can.update_note'));
        $this->patchJson(self::URL . "/{$started->id}", ['end' => now()->addHours(3)->format('Y-m-d H:i')])
            ->assertForbidden()
            ->assertJsonPath('message', __('This schedule has already started: it can no longer be changed. Post updates in its messages.'));
        $this->patchJson(self::URL . "/{$started->id}", ['description' => 'Running late'])->assertForbidden();
        $this->putJson(self::URL . "/{$started->id}", ['description' => 'Running late'])->assertForbidden();
        $this->assertNull($started->fresh()->description);
        $this->assertSame(ScheduleStatus::Approved, $started->fresh()->status);
    }

    public function test_the_description_locks_once_the_schedule_is_completed_or_cancelled(): void
    {
        $completed = $this->schedule($this->owner, ScheduleStatus::Completed, now()->subDays(2), now()->subDays(2)->addHour());
        $cancelled = $this->schedule($this->owner, ScheduleStatus::Cancelled, now()->subHour(), now()->addHour());

        Sanctum::actingAs($this->owner);
        foreach ([$completed, $cancelled] as $schedule) {
            $this->assertFalse($this->getJson(self::URL . "/{$schedule->id}")->json('data.can.update_note'));
            $this->patchJson(self::URL . "/{$schedule->id}", ['description' => 'too late'])->assertForbidden();
        }
    }

    public function test_others_schedules_follow_the_same_rule_and_update_past_schedule_lifts_it(): void
    {
        $started = $this->startedAnHourAgo();
        $newEnd = now()->addHours(3)->format('Y-m-d H:i');

        // update_any_schedule without update_past_schedule: the internal note only
        Sanctum::actingAs($this->user([...self::MEMBER, 'update_any_schedule']));
        $this->assertTrue($this->getJson(self::URL . "/{$started->id}")->json('data.can.update_note'));
        $this->patchJson(self::URL . "/{$started->id}", ['end' => $newEnd])->assertForbidden();
        $this->patchJson(self::URL . "/{$started->id}", ['description' => 'noted'])->assertForbidden();
        $this->patchJson(self::URL . "/{$started->id}", ['internal_note' => 'noted'])->assertOk();
        $this->assertSame('noted', $started->fresh()->internal_note);

        // update_past_schedule: everything, at any time, the description too
        Sanctum::actingAs($this->user(self::ADMIN));
        $this->patchJson(self::URL . "/{$started->id}", ['end' => $newEnd])->assertOk();
        $this->assertSame($newEnd, $started->fresh()->end->format('Y-m-d H:i'));
        $this->patchJson(self::URL . "/{$started->id}", ['description' => 'Corrected'])->assertOk();
        $this->assertSame('Corrected', $started->fresh()->description);
    }

    public function test_the_description_keeps_who_wrote_it(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $later = $this->schedule($this->owner, ScheduleStatus::Approved, now()->addHour(), now()->addHours(2));

        Sanctum::actingAs($this->owner);
        $this->patchJson(self::URL . "/{$later->id}", ['description' => 'Bring gloves'])->assertOk();
        $this->assertSame($this->owner->id, $later->fresh()->description_updated_by);
        $this->getJson(self::URL . "/{$later->id}")
            ->assertJsonPath('data.description_by.id', $this->owner->id)
            ->assertJsonPath('data.description_by.name', $this->owner->name);

        // corrected by a manager: they are its author now
        $manager = $this->user([...self::MEMBER, 'update_any_schedule']);
        Sanctum::actingAs($manager);
        $this->patchJson(self::URL . "/{$later->id}", ['description' => 'Bring gloves and boots'])->assertOk();
        $this->assertSame($manager->id, $later->fresh()->description_updated_by);

        // another change leaves it as it is; emptied: no author
        $this->patchJson(self::URL . "/{$later->id}", ['end' => now()->addHours(3)->format('Y-m-d H:i')])->assertOk();
        $this->assertSame($manager->id, $later->fresh()->description_updated_by);
        $this->patchJson(self::URL . "/{$later->id}", ['description' => null])->assertOk();
        $this->assertNull($later->fresh()->description_updated_by);
        $this->assertNull($this->getJson(self::URL . "/{$later->id}")->json('data.description_by'));
    }

    public function test_a_cancel_with_a_message_posts_it_and_sends_one_notice(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $schedule = $this->tomorrow();
        $participant = $this->user(self::MEMBER);
        $schedule->schedule_users()->create(['user_id' => $participant->id, 'status' => ScheduleStatus::Approved]);

        // an approver cancels it for everyone, saying why
        $admin = $this->user(self::ADMIN);
        Sanctum::actingAs($admin);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled', 'message' => 'The van broke down'])->assertOk();

        $this->assertSame(ScheduleStatus::Cancelled, $schedule->fresh()->status);
        $message = $schedule->messages()->sole();
        $this->assertSame('The van broke down', $message->body);
        $this->assertSame($admin->id, $message->user_id);
        // shown in the thread as the cancel it came with
        $this->assertSame('cancelled', $message->kind);
        Sanctum::actingAs($this->owner);
        $this->assertSame('cancelled', $this->getJson(self::URL . "/{$schedule->id}/messages")->assertOk()->json('data.0.kind'));

        // the cancel notice quotes it; no separate notice for the message
        \Illuminate\Support\Facades\Notification::assertSentTo($participant, \App\Notifications\ScheduleStatusChanged::class,
            fn($notification) => str_contains($notification->toDatabase($participant)['body'], 'The van broke down'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($participant, \App\Notifications\ScheduleMessagePosted::class);
    }

    public function test_leaving_with_a_message_posts_it_and_the_leave_notice_quotes_it(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $schedule = $this->tomorrow();
        $leaver = $this->user([...self::MEMBER, 'participate_schedule', 'cancel_participation_schedule']);
        $other = $this->user(self::MEMBER);
        $schedule->schedule_users()->create(['user_id' => $leaver->id, 'status' => ScheduleStatus::Approved]);
        $schedule->schedule_users()->create(['user_id' => $other->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($leaver);
        $this->deleteJson(self::URL . "/{$schedule->id}/participation", ['message' => 'Sick today'])->assertOk();

        $message = $schedule->messages()->sole();
        $this->assertSame('Sick today', $message->body);
        $this->assertSame($leaver->id, $message->user_id);
        $this->assertSame(\App\Models\ScheduleMessage::KIND_LEFT, $message->kind);

        foreach ([$this->owner, $other] as $person) {
            \Illuminate\Support\Facades\Notification::assertSentTo($person, \App\Notifications\ScheduleJoinedOrLeft::class,
                fn($notification) => str_contains($notification->toDatabase($person)['body'], 'Sick today'));
            \Illuminate\Support\Facades\Notification::assertNotSentTo($person, \App\Notifications\ScheduleMessagePosted::class);
        }

        // without one: that they left shows as an event
        $schedule->schedule_users()->create(['user_id' => $quiet = $this->user([...self::MEMBER, 'participate_schedule', 'cancel_participation_schedule'])->id, 'status' => ScheduleStatus::Approved]);
        Sanctum::actingAs(\App\Models\User::find($quiet));
        $this->deleteJson(self::URL . "/{$schedule->id}/participation")->assertOk();
        $event = $schedule->messages()->where('user_id', $quiet)->sole();
        $this->assertNull($event->body);
        $this->assertSame(\App\Models\ScheduleMessage::KIND_LEFT, $event->kind);
    }

    public function test_an_owner_handing_over_with_a_message_sends_one_notice(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $schedule = $this->tomorrow();
        $successor = $this->user(self::MEMBER);
        $schedule->schedule_users()->create(['user_id' => $successor->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($this->owner);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled', 'message' => 'Cannot make it'])->assertOk();

        $this->assertSame($successor->id, $schedule->fresh()->user_id);
        $this->assertSame('Cannot make it', $schedule->messages()->sole()->body);
        // the owner gave up their own place: left, the schedule goes on
        $this->assertSame(\App\Models\ScheduleMessage::KIND_LEFT, $schedule->messages()->sole()->kind);
        \Illuminate\Support\Facades\Notification::assertSentTo($successor, \App\Notifications\ScheduleJoinedOrLeft::class,
            fn($notification) => str_contains($notification->toDatabase($successor)['body'], 'Cannot make it'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($successor, \App\Notifications\ScheduleMessagePosted::class);
    }

    public function test_the_owner_reopens_their_cancelled_schedule_and_the_approvers_are_told(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $approver = $this->user(self::ADMIN);
        $schedule = $this->tomorrow();

        Sanctum::actingAs($this->owner);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertTrue($this->getJson(self::URL . "/{$schedule->id}")->json('data.can.reopen'));

        $this->postJson(self::URL . "/{$schedule->id}/reopen", ['message' => 'I can make it after all'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can.reopen', false);
        // the cancel without a message left its event; then the reopening with its message
        $this->assertSame([['cancelled', null], [\App\Models\ScheduleMessage::KIND_REOPENED, 'I can make it after all']],
            $schedule->messages()->orderBy('id')->get()->map(fn($m) => [$m->kind, $m->body])->all());
        \Illuminate\Support\Facades\Notification::assertSentTo($approver, \App\Notifications\SchedulePendingApproval::class);
    }

    public function test_the_owner_puts_their_cancelled_schedule_back_to_pending_from_the_edit_form(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $approver = $this->user(self::ADMIN);
        $schedule = $this->tomorrow();

        Sanctum::actingAs($this->owner);
        $this->assertSame([], $this->getJson(self::URL . "/{$schedule->id}")->json('data.can.statuses'));
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();

        // the form offers its status back to pending, and saving it reopens the schedule
        $this->assertSame(['cancelled', 'pending'], $this->getJson(self::URL . "/{$schedule->id}")->json('data.can.statuses'));
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'pending'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can.statuses', []);
        \Illuminate\Support\Facades\Notification::assertSentTo($approver, \App\Notifications\SchedulePendingApproval::class);

        // nothing more than that: not approved by its owner
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'approved'])->assertStatus(422);
        $this->assertSame(ScheduleStatus::Pending, $schedule->fresh()->status);
    }

    public function test_staff_change_a_status_with_a_message_as_a_decision(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $admin = $this->user(self::ADMIN);
        $schedule = $this->tomorrow();

        // undoing an approval: in its internal note, posted in its messages, and the people on it
        // are told by the message (going back to pending has no notice of its own for them)
        Sanctum::actingAs($admin);
        $this->assertContains('pending', $this->getJson(self::URL . "/{$schedule->id}")->json('data.can.statuses'));
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'pending', 'message' => 'Approved by mistake', 'post_message' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');
        $this->assertStringContainsString('Approved by mistake', $schedule->fresh()->internal_note);
        $this->assertSame('Approved by mistake', $schedule->messages()->sole()->body);
        $this->assertSame('pending', $schedule->messages()->sole()->kind);
        \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\ScheduleMessagePosted::class);

        // cancelled for everyone, the message kept for the staff only
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled', 'message' => 'Shelter closed', 'post_message' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertStringContainsString('Shelter closed', $schedule->fresh()->internal_note);
        $this->assertSame(1, $schedule->messages()->count());
        \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\ScheduleStatusChanged::class);

        // its owner has no status to choose on an approved one
        $other = $this->tomorrow();
        Sanctum::actingAs($this->owner);
        $this->assertSame([], $this->getJson(self::URL . "/{$other->id}")->json('data.can.statuses'));
    }

    public function test_only_its_owner_reopens_it_and_only_before_it_starts(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $cancelled = $this->schedule($this->owner, ScheduleStatus::Cancelled, now()->addDay()->setTime(10, 0), now()->addDay()->setTime(12, 0));
        $started = $this->schedule($this->owner, ScheduleStatus::Cancelled, now()->subHour(), now()->addHour());
        $rejected = $this->schedule($this->owner, ScheduleStatus::Rejected, now()->addDays(2)->setTime(10, 0), now()->addDays(2)->setTime(12, 0));

        Sanctum::actingAs($this->user(self::ADMIN));
        $this->postJson(self::URL . "/{$cancelled->id}/reopen")->assertStatus(422)->assertJsonPath('code', 'cannot_reopen');

        Sanctum::actingAs($this->owner);
        $this->postJson(self::URL . "/{$started->id}/reopen")->assertStatus(422);
        // a rejection is the approvers' decision: not undone by its owner
        $this->postJson(self::URL . "/{$rejected->id}/reopen")->assertStatus(422);
        $this->assertSame(ScheduleStatus::Cancelled, $cancelled->fresh()->status);
    }

    public function test_reopening_does_not_put_back_the_people_cancelled_with_it_but_tells_them(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $schedule = $this->tomorrow();
        $joiner = [...self::MEMBER, 'participate_schedule', 'cancel_participation_schedule'];
        $maria = $this->user($joiner);
        $schedule->schedule_users()->create(['user_id' => $maria->id, 'status' => ScheduleStatus::Approved]);

        // cancelled for everyone (an admin), then put back on by its owner
        Sanctum::actingAs($this->user(self::ADMIN));
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled', 'everyone' => true])->assertOk();
        $this->assertSame($this->owner->id, $schedule->fresh()->user_id);

        Sanctum::actingAs($this->owner);
        $this->postJson(self::URL . "/{$schedule->id}/reopen", ['message' => 'Back on'])->assertOk();

        // Maria is a cancelled participation, told she can join again (with the message)
        $this->assertSame(0, $schedule->fresh()->schedule_users()->count());
        $this->assertSame(1, $schedule->fresh()->cancelled_schedule_users()->where('user_id', $maria->id)->count());
        \Illuminate\Support\Facades\Notification::assertSentTo($maria, \App\Notifications\ScheduleReopened::class,
            fn($notification) => str_contains($notification->toDatabase($maria)['body'], 'Back on'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($maria, \App\Notifications\ScheduleJoinedOrLeft::class);

        // and she can
        Sanctum::actingAs($maria);
        $this->assertTrue($this->getJson(self::URL . "/{$schedule->id}")->json('data.can.join'));
        $this->postJson(self::URL . "/{$schedule->id}/participation")->assertOk();
        $this->assertSame(ScheduleStatus::Pending, $schedule->fresh()->schedule_users()->where('user_id', $maria->id)->value('status'));
    }

    public function test_reopening_on_a_slot_is_checked_as_a_new_booking(): void
    {
        $type = ScheduleType::create(['name' => 'Shifts', 'color' => '#445566', 'status' => true, 'range' => true, 'uses_slots' => true]);
        $day = now()->addDays(2)->format('Y-m-d');
        $slot = $type->slots()->create(['start' => "$day 09:00", 'end' => "$day 11:00", 'capacity' => 1]);
        $on = fn(User $owner, ScheduleStatus $status) => Schedule::withoutEvents(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'schedule_type_slot_id' => $slot->id, 'user_id' => $owner->id,
            'status' => $status, 'start' => $slot->start, 'end' => $slot->end,
        ]));

        $mine = $on($this->owner, ScheduleStatus::Cancelled);
        // its place was taken meanwhile (pending counts too)
        $taken = $on($this->user(self::MEMBER), ScheduleStatus::Pending);

        Sanctum::actingAs($this->owner);
        $this->postJson(self::URL . "/{$mine->id}/reopen")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', __('This slot is full.'));
        $this->assertSame(ScheduleStatus::Cancelled, $mine->fresh()->status);

        // a place again: it reopens
        $taken->forceFill(['status' => ScheduleStatus::Cancelled])->saveQuietly();
        $this->postJson(self::URL . "/{$mine->id}/reopen")->assertOk()->assertJsonPath('data.status', 'pending');

        // room left, but its owner booked that slot again meanwhile: not twice
        $slot->update(['capacity' => 5]);
        $again = $on($this->owner, ScheduleStatus::Cancelled);
        $this->postJson(self::URL . "/{$again->id}/reopen")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', __('This person is already on this slot.'));
        $this->assertSame(ScheduleStatus::Cancelled, $again->fresh()->status);
    }

    public function test_handed_over_the_old_owner_joins_again_instead_of_reopening(): void
    {
        $owner = $this->user([...self::MEMBER, 'participate_schedule']);
        $schedule = $this->schedule($owner, ScheduleStatus::Approved, now()->addDay()->setTime(10, 0), now()->addDay()->setTime(12, 0));
        $next = $this->user(self::MEMBER);
        $schedule->schedule_users()->create(['user_id' => $next->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($owner);
        $data = $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk()->json('data');

        $this->assertSame($next->id, $data['user_id']);
        $can = $this->getJson(self::URL . "/{$schedule->id}")->json('data.can');
        $this->assertFalse($can['reopen']);
        $this->assertTrue($can['join']);
    }

    public function test_a_rejection_message_is_posted_unless_unticked(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $posted = $this->schedule($this->owner, ScheduleStatus::Pending, now()->addDay()->setTime(10, 0), now()->addDay()->setTime(12, 0));
        $kept = $this->schedule($this->owner, ScheduleStatus::Pending, now()->addDays(2)->setTime(10, 0), now()->addDays(2)->setTime(12, 0));

        Sanctum::actingAs($this->user(self::ADMIN));
        $this->postJson(self::URL . "/{$posted->id}/reject", ['message' => 'Full that day'])->assertOk();
        $this->postJson(self::URL . "/{$kept->id}/reject", ['message' => 'Staff only', 'post_message' => false])->assertOk();

        // both in the internal note; only the first in the messages and the notice
        $this->assertStringContainsString('Full that day', $posted->fresh()->internal_note);
        $this->assertStringContainsString('Staff only', $kept->fresh()->internal_note);
        $this->assertSame('Full that day', $posted->messages()->sole()->body);
        $this->assertSame('rejected', $posted->messages()->sole()->kind);
        $this->assertSame(0, $kept->messages()->count());

        \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\ScheduleStatusChanged::class,
            fn($notification) => str_contains($notification->toDatabase($this->owner)['body'], 'Full that day'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->owner, \App\Notifications\ScheduleStatusChanged::class,
            fn($notification) => str_contains($notification->toDatabase($this->owner)['body'], 'Staff only'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->owner, \App\Notifications\ScheduleMessagePosted::class);
    }

    public function test_the_start_lock_also_holds_outside_the_api(): void
    {
        $started = $this->startedAnHourAgo();
        $this->actingAs($this->owner);

        // e.g. a drag on the panel calendar
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $started->update(['end' => now()->addHours(3)]);
    }

    public function test_the_owner_still_marks_a_participant_as_not_shown_after_the_start(): void
    {
        $started = $this->startedAnHourAgo();
        $participant = $started->schedule_users()->create(['user_id' => $this->user(self::MEMBER)->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($this->owner);
        $this->assertTrue(\App\Services\ScheduleAccess::canMarkParticipantNotShown($this->owner, $started, $participant));
    }

    public function test_deleting_follows_the_start_time(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $later = $this->schedule($this->owner, ScheduleStatus::Pending, now()->addHour(), now()->addHours(2));
        $started = $this->startedAnHourAgo(ScheduleStatus::Pending);

        $this->assertTrue(\App\Services\ScheduleAccess::canDelete($this->owner, $later));
        $this->assertFalse(\App\Services\ScheduleAccess::canDelete($this->owner, $started));
        $this->assertTrue(\App\Services\ScheduleAccess::canDelete($this->user(['delete_any_schedule', 'update_past_schedule']), $started));
    }

    public function test_nobody_completes_a_schedule_by_hand(): void
    {
        $started = $this->startedAnHourAgo();

        Sanctum::actingAs($this->user(self::ADMIN));
        $this->patchJson(self::URL . "/{$started->id}", ['status' => 'completed'])->assertStatus(422);

        $statuses = array_column($this->getJson(self::URL . '/form-options')->json('data.statuses'), 'value');
        $this->assertNotContains('completed', $statuses);
    }

    public function test_an_admin_marks_a_started_schedule_as_not_shown_with_an_optional_message(): void
    {
        $started = $this->startedAnHourAgo();
        $future = $this->tomorrow();
        $admin = $this->user(self::ADMIN);

        // members cannot
        Sanctum::actingAs($this->owner);
        $this->assertFalse($this->getJson(self::URL . "/{$started->id}")->json('data.can.not_shown'));
        $this->postJson(self::URL . "/{$started->id}/not-shown")->assertForbidden();

        Sanctum::actingAs($admin);
        // not before it starts
        $this->assertFalse($this->getJson(self::URL . "/{$future->id}")->json('data.can.not_shown'));
        $this->postJson(self::URL . "/{$future->id}/not-shown")->assertStatus(422)->assertJsonPath('code', 'cannot_mark_not_shown');
        $this->patchJson(self::URL . "/{$future->id}", ['status' => 'not_shown'])->assertStatus(422);

        $this->assertTrue($this->getJson(self::URL . "/{$started->id}")->json('data.can.not_shown'));
        $otherApprover = $this->user(self::ADMIN);
        \Illuminate\Support\Facades\Notification::fake();
        $this->postJson(self::URL . "/{$started->id}/not-shown", ['message' => 'Phoned in sick'])
            ->assertOk()->assertJsonPath('data.status', 'not_shown');
        $this->assertStringEndsWith(': Phoned in sick', $started->fresh()->internal_note);

        // the owner is told, and the approvers; not the admin who marked it
        \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\MarkedNotShown::class);
        \Illuminate\Support\Facades\Notification::assertSentTo($otherApprover, \App\Notifications\NotShownRecorded::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($admin, \App\Notifications\NotShownRecorded::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->owner, \App\Notifications\NotShownRecorded::class);

        // a pending one (nobody decided on it) is not a no-show
        $pending = $this->startedAnHourAgo(ScheduleStatus::Pending);
        $this->postJson(self::URL . "/{$pending->id}/not-shown")->assertStatus(422);
    }

    public function test_the_owner_marks_a_participant_who_did_not_come(): void
    {
        $friend = $this->user(self::MEMBER);
        $started = $this->startedAnHourAgo();
        $started->schedule_users()->create(['user_id' => $friend->id, 'status' => ScheduleStatus::Approved]);
        $future = $this->tomorrow();
        $future->schedule_users()->create(['user_id' => $friend->id, 'status' => ScheduleStatus::Approved]);

        // not the participant themselves, nor anyone else
        Sanctum::actingAs($friend);
        $this->assertFalse($this->getJson(self::URL . "/{$started->id}")->json('data.schedule_users.0.can_mark_not_shown'));
        $this->postJson(self::URL . "/{$started->id}/participants/{$friend->id}/not-shown")->assertStatus(422);

        Sanctum::actingAs($this->owner);
        // not before it starts
        $this->postJson(self::URL . "/{$future->id}/participants/{$friend->id}/not-shown")->assertStatus(422);

        $this->assertTrue($this->getJson(self::URL . "/{$started->id}")->json('data.schedule_users.0.can_mark_not_shown'));
        $approver = $this->user(self::ADMIN);
        \Illuminate\Support\Facades\Notification::fake();
        $this->postJson(self::URL . "/{$started->id}/participants/{$friend->id}/not-shown")
            ->assertOk()->assertJsonPath('data.schedule_users.0.status', 'not_shown');
        // the schedule itself keeps its status
        $this->assertSame(ScheduleStatus::Approved, $started->fresh()->status);

        // the person marked is told; the owner, who did it, is not
        \Illuminate\Support\Facades\Notification::assertSentTo($friend, \App\Notifications\MarkedNotShown::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->owner, \App\Notifications\MarkedNotShown::class);
        \Illuminate\Support\Facades\Notification::assertSentTo($approver, \App\Notifications\NotShownRecorded::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($friend, \App\Notifications\NotShownRecorded::class);
    }

    public function test_the_same_rules_hold_for_saves_in_the_admin_panel(): void
    {
        $admin = $this->user(self::ADMIN);
        $friend = $this->user(self::MEMBER);
        $future = $this->tomorrow();
        $started = $this->startedAnHourAgo();
        $participant = $started->schedule_users()->create(['user_id' => $friend->id, 'status' => ScheduleStatus::Approved]);

        // the panel saves the model as the signed-in person
        $this->actingAs($admin);
        $this->assertFalse(\App\Services\ScheduleAccess::mayChangeStatus($admin, $future, ScheduleStatus::Approved, ScheduleStatus::Completed));
        $this->assertThrowsStatus(fn() => $started->update(['status' => ScheduleStatus::Completed]));
        $this->assertThrowsStatus(fn() => $future->update(['status' => ScheduleStatus::NotShown]));
        $this->assertThrowsStatus(fn() => $participant->update(['status' => ScheduleStatus::Completed]));

        $started->update(['status' => ScheduleStatus::NotShown]);
        $this->assertSame(ScheduleStatus::NotShown, $started->fresh()->status);

        // a member cannot cancel someone else's schedule, nor their own once it started
        $this->actingAs($friend);
        $this->assertThrowsStatus(fn() => $future->fresh()->update(['status' => ScheduleStatus::Cancelled]));
        $this->actingAs($this->owner);
        $this->assertThrowsStatus(fn() => $this->startedAnHourAgo()->update(['status' => ScheduleStatus::Cancelled]));
        $future->fresh()->update(['status' => ScheduleStatus::Cancelled]);
        $this->assertSame(ScheduleStatus::Cancelled, $future->fresh()->status);

        // the owner marks the participant who did not come
        $participant->fresh()->update(['status' => ScheduleStatus::NotShown]);
        $this->assertSame(ScheduleStatus::NotShown, $participant->fresh()->status);
    }

    private function assertThrowsStatus(callable $save): void
    {
        try {
            $save();
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());

            return;
        }

        $this->fail('The status change should have been refused.');
    }

    public function test_approved_schedules_that_are_over_become_completed(): void
    {
        $friend = $this->user(self::MEMBER);
        $over = $this->schedule($this->owner, ScheduleStatus::Approved, now()->subHours(3), now()->subHour());
        $over->schedule_users()->create(['user_id' => $friend->id, 'status' => ScheduleStatus::Approved]);
        $noEnd = $this->schedule($this->owner, ScheduleStatus::Approved, now()->subMinute());
        $running = $this->startedAnHourAgo();
        $pending = $this->schedule($this->owner, ScheduleStatus::Pending, now()->subHours(3), now()->subHour());
        $notShown = $this->schedule($this->owner, ScheduleStatus::NotShown, now()->subHours(3), now()->subHour());
        $yesterday = $this->schedule($this->owner, ScheduleStatus::Approved, now()->subDay()->startOfDay(), now()->subDay()->startOfDay(), allDay: true);
        $today = $this->schedule($this->owner, ScheduleStatus::Approved, now()->startOfDay(), now()->startOfDay(), allDay: true);

        $this->artisan('schedules:complete')->assertSuccessful();

        $this->assertSame(ScheduleStatus::Completed, $over->fresh()->status);
        $this->assertSame(ScheduleStatus::Completed, $over->schedule_users()->first()->status);
        $this->assertSame(ScheduleStatus::Completed, $noEnd->fresh()->status);
        $this->assertSame(ScheduleStatus::Completed, $yesterday->fresh()->status);
        // still going, never decided, or already marked
        $this->assertSame(ScheduleStatus::Approved, $running->fresh()->status);
        $this->assertSame(ScheduleStatus::Approved, $today->fresh()->status);
        $this->assertSame(ScheduleStatus::Pending, $pending->fresh()->status);
        $this->assertSame(ScheduleStatus::NotShown, $notShown->fresh()->status);
    }
}
