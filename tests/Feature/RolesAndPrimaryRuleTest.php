<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Filament\Widgets\PendingSchedulesWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use App\Notifications\ParticipationRequested;
use App\Notifications\ScheduleJoinedOrLeft;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The suggested roles, built from permissions only, and the approval rule of the primary type
 * (App\Services\PrimaryScheduleRule).
 */
class RolesAndPrimaryRuleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/schedules';

    private const VOLUNTEER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule',
        'participate_schedule', 'cancel_participation_schedule',
    ];

    private const ADMIN = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule', 'view_inactive_schedule',
        'create_any_schedule', 'update_any_schedule', 'approve_schedule', 'independent_schedule',
        'participate_schedule', 'cancel_participation_schedule',
    ];

    private function person(string $role, array $permissions, string $name): User
    {
        $permissions = static::onEveryType($permissions);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'])->syncPermissions($permissions);

        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    private function novo(string $name = 'Nuno Novo'): User
    {
        return $this->person('voluntario_novo', self::VOLUNTEER, $name);
    }

    private function experiente(string $name = 'Eva Experiente'): User
    {
        return $this->person('voluntario_experiente', [...self::VOLUNTEER, 'independent_schedule'], $name);
    }

    private function externo(string $name = 'Xavier Externo'): User
    {
        return $this->person('externo', ['view_any_schedule', 'view_schedule', 'participate_schedule', 'cancel_participation_schedule'], $name);
    }

    private function admin(): User
    {
        return $this->person('admin', self::ADMIN, 'Ana Admin');
    }

    private function type(bool $primary = true, string $name = 'Abrigo'): ScheduleType
    {
        return ScheduleType::create([
            'name' => $name, 'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => $primary,
        ]);
    }

    /** Stored without the model hooks: the starting situation of a test, not what it checks. */
    private function schedule(User $owner, ScheduleType $type, string $from, ?string $to, ScheduleStatus $status = ScheduleStatus::Pending, int $daysAhead = 3, bool $allDay = false): Schedule
    {
        $day = now()->addDays($daysAhead)->format('Y-m-d');
        $schedule = new Schedule([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => $status,
            'start' => "$day $from", 'end' => $to ? "$day $to" : null, 'all_day' => $allDay,
        ]);
        $schedule->saveQuietly();

        return $schedule;
    }

    // ---- the primary rule

    public function test_the_pending_list_lets_approvers_cancel_only_their_own_schedules(): void
    {
        $type = $this->type(primary: false, name: 'Passeios');
        $admin = $this->admin();
        $mine = $this->schedule($admin, $type, '10:00', '12:00');
        $theirs = $this->schedule($this->novo(), $type, '14:00', '16:00');

        Sanctum::actingAs($admin);
        $rows = collect($this->getJson(self::URL . '/pending')->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue($rows[$mine->id]['can_cancel']);
        // someone else's: approve or reject here, anything else inside the schedule
        $this->assertFalse($rows[$theirs->id]['can_cancel']);
    }

    public function test_everyone_sees_when_a_schedule_waits_for_an_experienced_volunteer(): void
    {
        $type = $this->type();
        $novo = $this->novo();
        $waiting = $this->schedule($novo, $type, '10:00', '12:00');
        $withExperiente = $this->schedule($this->experiente(), $type, '15:00', '17:00');
        $otherType = $this->schedule($this->novo('Nina Nova'), $this->type(primary: false, name: 'Passeios'), '10:00', '12:00');

        // to everyone, not only approvers: the PWA shows ⚠️ and a notice
        Sanctum::actingAs($novo);
        $this->assertTrue($this->getJson(self::URL . "/{$waiting->id}")->json('data.needs_independent'));
        $this->assertFalse($this->getJson(self::URL . "/{$withExperiente->id}")->json('data.needs_independent'));
        $this->assertFalse($this->getJson(self::URL . "/{$otherType->id}")->json('data.needs_independent'));

        // the admin calendar marks it too
        $events = collect(Livewire::test(\App\Livewire\CalendarWidget::class)->instance()->fetchEvents([
            'start' => now()->toIso8601String(), 'end' => now()->addDays(7)->toIso8601String(),
        ]))->keyBy('id');
        $this->assertStringStartsWith("\u{26A0}\u{FE0F} ", $events[$waiting->id]['title']);
        $this->assertStringNotContainsString("\u{26A0}", $events[$withExperiente->id]['title']);

        // and its View page has the notice, asking who may go alone to join
        $admin = $this->admin();
        Filament::setCurrentPanel('admin');
        $this->actingAs($admin, 'web');
        $page = fn(Schedule $schedule) => $this->get(\App\Filament\Resources\Schedules\ScheduleResource::getUrl('infolist', ['record' => $schedule]))->assertOk();
        $page($waiting)
            ->assertSee(__('Needs an experienced volunteer'))
            ->assertSee(__('This volunteer needs the help of an experienced volunteer. If you can go, join this schedule.'));
        $page($withExperiente)->assertDontSee(__('Needs an experienced volunteer'));

        // an Experiente joins: no longer waiting
        $waiting->schedule_users()->create(['user_id' => $this->experiente('Eli Experiente')->id, 'status' => ScheduleStatus::Pending]);
        $this->assertFalse($this->getJson(self::URL . "/{$waiting->id}")->json('data.needs_independent'));
    }

    public function test_a_new_volunteer_alone_stays_pending_and_cannot_be_approved(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->novo(), $type, '10:00', '12:00');

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$pending->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', fn($message) => str_contains($message, 'Nuno Novo'));
        $this->assertSame(ScheduleStatus::Pending, $pending->fresh()->status);

        // approvers see why, before trying
        $row = collect($this->getJson(self::URL . '/pending')->json('data'))->firstWhere('id', $pending->id);
        $this->assertNotNull($row['approval_problem']);
        $this->assertNotNull($this->getJson(self::URL . "/{$pending->id}")->json('data.approval_problem'));
    }

    public function test_approved_once_someone_who_may_go_alone_is_approved_at_overlapping_hours(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->novo(), $type, '10:00', '12:00');
        $this->schedule($this->experiente(), $type, '09:30', '13:00', ScheduleStatus::Approved);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$pending->id}/approve")->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $pending->fresh()->status);
    }

    public function test_the_responsible_must_be_there_when_the_new_volunteer_arrives(): void
    {
        $type = $this->type();
        $admin = $this->admin();
        // Experiente at 9h with no end: counts for one hour, so up to 10h
        $this->schedule($this->experiente(), $type, '09:00', null, ScheduleStatus::Approved);
        $at10 = $this->schedule($this->novo(), $type, '10:00', '12:00');
        $at1030 = $this->schedule($this->novo('Nina Nova'), $type, '10:30', '12:00');
        $at0830 = $this->schedule($this->novo('Olga Nova'), $type, '08:30', '12:00'); // alone before 9h

        Sanctum::actingAs($admin);

        $this->postJson(self::URL . "/{$at10->id}/approve")->assertOk();
        $this->postJson(self::URL . "/{$at1030->id}/approve")->assertStatus(422);
        $this->postJson(self::URL . "/{$at0830->id}/approve")->assertStatus(422);
    }

    public function test_a_new_volunteer_before_the_responsible_is_not_covered_even_when_hours_overlap(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->novo(), $type, '09:00', '12:00');
        $this->schedule($this->experiente(), $type, '10:00', '13:00', ScheduleStatus::Approved);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$pending->id}/approve")->assertStatus(422);
    }

    public function test_when_the_responsible_cancels_a_later_arrival_within_the_hour_goes_back_to_pending(): void
    {
        $type = $this->type();
        $eva = $this->schedule($this->experiente(), $type, '09:00', null, ScheduleStatus::Approved);
        $novo = $this->schedule($this->novo(), $type, '10:00', '11:00', ScheduleStatus::Approved);

        $this->actingAs($this->admin());
        $eva->update(['status' => ScheduleStatus::Cancelled]);

        $this->assertSame(ScheduleStatus::Pending, $novo->fresh()->status);
    }

    // ---- whole-day schedules

    private function allDayType(bool $primary = true): ScheduleType
    {
        return ScheduleType::create([
            'name' => 'Abrigo', 'color' => '#112233', 'status' => true, 'range' => false, 'all_day' => true, 'primary' => $primary,
        ]);
    }

    private function allDayPerson(string $name = 'Arlete'): User
    {
        return $this->person('experiente_dia_inteiro', [...self::VOLUNTEER, 'independent_schedule', 'all_day_schedule'], $name);
    }

    public function test_only_people_with_the_permission_book_whole_days(): void
    {
        $type = $this->allDayType();
        $day = now()->addDays(3)->format('Y-m-d');
        $booking = ['schedule_type_id' => $type->id, 'start' => "$day 00:00", 'all_day' => true];

        Sanctum::actingAs($this->experiente());
        $this->postJson(self::URL, $booking)->assertStatus(422)->assertJsonValidationErrors('all_day');

        Sanctum::actingAs($this->allDayPerson());
        $this->postJson(self::URL, $booking)->assertOk();

        // nor for someone else who may not (a Novo), even by someone who may
        $novo = $this->novo();
        Sanctum::actingAs($this->person('admin_dia', [...self::ADMIN, 'all_day_schedule'], 'Rita Admin'));
        $this->postJson(self::URL, $booking + ['user_id' => $novo->id])->assertStatus(422)->assertJsonValidationErrors('all_day');

        // the PWA only offers the switch to people who may
        $this->assertTrue($this->getJson(self::URL . '/form-options')->json('data.can.all_day'));
        Sanctum::actingAs($novo);
        $this->assertFalse($this->getJson(self::URL . '/form-options')->json('data.can.all_day'));
    }

    public function test_an_approved_whole_day_takes_the_day_and_the_other_way_round(): void
    {
        $type = $this->allDayType();
        $arlete = $this->schedule($this->allDayPerson(), $type, '00:00', null, ScheduleStatus::Approved, allDay: true);
        $timed = $this->schedule($this->experiente(), $type, '10:00', null);
        $otherDay = $this->schedule($this->experiente('Rui'), $type, '10:00', null, daysAhead: 4);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$timed->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', fn($message) => str_contains($message, 'Arlete'));
        $this->postJson(self::URL . "/{$otherDay->id}/approve")->assertOk();

        // a second whole day the next day cannot be approved: Rui is approved there
        $second = $this->schedule($this->allDayPerson('Bia'), $type, '00:00', null, daysAhead: 4, allDay: true);
        $this->postJson(self::URL . "/{$second->id}/approve")->assertStatus(422);
        $row = collect($this->getJson(self::URL . '/pending')->json('data'))->firstWhere('id', $second->id);
        $this->assertNotNull($row['approval_problem']);

        // once Arlete's day is cancelled, the timed one can be approved
        $arlete->update(['status' => ScheduleStatus::Cancelled]);
        $this->postJson(self::URL . "/{$timed->id}/approve")->assertOk();
    }

    public function test_the_whole_day_rule_is_per_type_and_applies_to_any_type(): void
    {
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#112233', 'status' => true, 'range' => false, 'all_day' => true, 'primary' => false]);
        $shelter = $this->allDayType();
        $this->schedule($this->allDayPerson(), $walks, '00:00', null, ScheduleStatus::Approved, allDay: true);
        $sameType = $this->schedule($this->novo(), $walks, '10:00', null);
        $otherType = $this->schedule($this->experiente(), $shelter, '10:00', null);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$sameType->id}/approve")->assertStatus(422);
        $this->postJson(self::URL . "/{$otherType->id}/approve")->assertOk();
    }

    public function test_a_whole_day_covers_no_new_volunteer_and_none_goes_on_one(): void
    {
        $type = $this->allDayType();
        $novo = $this->novo();
        $day = $this->schedule($this->allDayPerson(), $type, '00:00', null, allDay: true);
        $day->schedule_users()->create(['user_id' => $novo->id, 'status' => ScheduleStatus::Pending]);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$day->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', fn($message) => str_contains($message, 'Nuno Novo'));
    }

    public function test_same_day_but_other_hours_is_not_enough(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->novo(), $type, '10:00', '12:00');
        $this->schedule($this->experiente(), $type, '14:00', '16:00', ScheduleStatus::Approved);
        // pending does not count either
        $this->schedule($this->experiente('Paula Pendente'), $type, '10:00', '12:00');

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$pending->id}/approve")->assertStatus(422);
    }

    public function test_an_approved_participant_who_may_go_alone_counts_too(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->novo(), $type, '10:00', '12:00');
        $other = $this->schedule($this->novo('Nina Nova'), $type, '09:00', '13:00', ScheduleStatus::Approved);
        $other->schedule_users()->create(['user_id' => $this->experiente()->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$pending->id}/approve")->assertOk();
    }

    public function test_booking_together_with_someone_who_may_go_alone_is_approved_in_one_go(): void
    {
        $type = $this->type();
        $novo = $this->novo();
        $eva = $this->experiente();

        // created by the volunteer with Eva on it; both pending
        Sanctum::actingAs($novo);
        $id = $this->postJson(self::URL, [
            'schedule_type_id' => $type->id,
            'start' => now()->addDays(3)->format('Y-m-d') . ' 10:00',
            'end' => now()->addDays(3)->format('Y-m-d') . ' 12:00',
            'schedule_users' => [['user_id' => $eva->id]],
        ])->assertOk()->json('data.id');

        Sanctum::actingAs($this->admin());
        $this->postJson(self::URL . "/$id/approve")->assertOk();
        $this->assertSame(ScheduleStatus::Approved, Schedule::find($id)->schedule_users()->first()->status);
    }

    public function test_other_types_and_people_who_may_go_alone_are_not_affected(): void
    {
        $walk = $this->schedule($this->novo(), $this->type(false, 'Passeios'), '10:00', '12:00');
        $eva = $this->schedule($this->experiente(), $this->type(), '10:00', '12:00');

        Sanctum::actingAs($this->admin());

        $this->postJson(self::URL . "/{$walk->id}/approve")->assertOk();
        $this->postJson(self::URL . "/{$eva->id}/approve")->assertOk();
    }

    public function test_setting_the_status_directly_obeys_the_rule_too(): void
    {
        $pending = $this->schedule($this->novo(), $this->type(), '10:00', '12:00');

        $this->actingAs($this->admin());
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $pending->update(['status' => ScheduleStatus::Approved]);
    }

    #[RunInSeparateProcess]
    public function test_the_admin_panel_shows_the_reason_and_keeps_it_pending(): void
    {
        Filament::setCurrentPanel('admin');
        $pending = $this->schedule($this->novo(), $this->type(), '10:00', '12:00');
        $this->actingAs($this->admin());

        Livewire::test(PendingSchedulesWidget::class)
            ->callAction(\Filament\Actions\Testing\TestAction::make('approve')->table($pending));

        $this->assertSame(ScheduleStatus::Pending, $pending->fresh()->status);
    }

    // ---- losing the person who may go alone

    public function test_when_the_only_responsible_cancels_the_new_volunteer_goes_back_to_pending(): void
    {
        Notification::fake();
        $type = $this->type();
        $novo = $this->novo();
        $eva = $this->experiente();
        $evaSchedule = $this->schedule($eva, $type, '09:00', '13:00', ScheduleStatus::Approved);
        $novoSchedule = $this->schedule($novo, $type, '10:00', '12:00', ScheduleStatus::Approved);
        $otherHours = $this->schedule($this->novo('Nina Nova'), $type, '15:00', '16:00', ScheduleStatus::Approved);
        $admin = $this->admin();

        // Eva cancels her own schedule (as the PWA does)
        Sanctum::actingAs($eva);
        $this->patchJson(self::URL . "/{$evaSchedule->id}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(ScheduleStatus::Pending, $novoSchedule->fresh()->status);
        // other hours never relied on Eva: untouched
        $this->assertSame(ScheduleStatus::Approved, $otherHours->fresh()->status);
        Notification::assertSentTo($novo, \App\Notifications\ScheduleBackToPending::class);
        Notification::assertSentTo($admin, \App\Notifications\SchedulePendingApproval::class);
    }

    public function test_it_stays_approved_while_someone_else_still_covers_the_hours(): void
    {
        $type = $this->type();
        $evaSchedule = $this->schedule($this->experiente(), $type, '09:00', '13:00', ScheduleStatus::Approved);
        $this->schedule($this->experiente('Rui Responsavel'), $type, '10:00', '11:00', ScheduleStatus::Approved);
        $novoSchedule = $this->schedule($this->novo(), $type, '10:00', '12:00', ScheduleStatus::Approved);

        $this->actingAs($this->admin());
        $evaSchedule->delete();

        $this->assertSame(ScheduleStatus::Approved, $novoSchedule->fresh()->status);
    }

    public function test_when_the_responsible_participant_leaves_the_schedule_goes_back_to_pending(): void
    {
        $type = $this->type();
        $eva = $this->experiente();
        $novo = $this->novo();
        $nina = $this->novo('Nina Nova');
        $novoSchedule = $this->schedule($novo, $type, '10:00', '12:00', ScheduleStatus::Approved);
        $novoSchedule->schedule_users()->create(['user_id' => $eva->id, 'status' => ScheduleStatus::Approved]);
        $novoSchedule->schedule_users()->create(['user_id' => $nina->id, 'status' => ScheduleStatus::Approved]);
        $admin = $this->admin();
        Notification::fake();

        Sanctum::actingAs($eva);
        $this->deleteJson(self::URL . "/{$novoSchedule->id}/participation")->assertOk();

        $this->assertSame(ScheduleStatus::Pending, $novoSchedule->fresh()->status);
        // the people still on it go back to pending with it
        $this->assertSame(ScheduleStatus::Pending, $novoSchedule->schedule_users()->where('user_id', $nina->id)->value('status'));

        // told she left, and that it waits for a decision again
        Notification::assertSentTo([$novo, $nina, $admin], ScheduleJoinedOrLeft::class);
        Notification::assertNotSentTo($eva, ScheduleJoinedOrLeft::class);
        Notification::assertSentTo([$novo, $nina], \App\Notifications\ScheduleBackToPending::class);
        Notification::assertSentTo($admin, \App\Notifications\SchedulePendingApproval::class);
    }

    public function test_it_stays_approved_when_someone_it_does_not_rely_on_leaves(): void
    {
        $type = $this->type();
        $eva = $this->experiente();
        $novo = $this->novo();
        $schedule = $this->schedule($eva, $type, '10:00', '12:00', ScheduleStatus::Approved);
        $schedule->schedule_users()->create(['user_id' => $novo->id]);

        Sanctum::actingAs($novo);
        $this->deleteJson(self::URL . "/{$schedule->id}/participation")->assertOk();

        $this->assertSame(ScheduleStatus::Approved, $schedule->fresh()->status);
    }

    // ---- joining and leaving

    public function test_joining_an_approved_schedule_keeps_it_approved_and_tells_everyone_on_it(): void
    {
        $type = $this->type();
        $eva = $this->experiente();
        $approved = $this->schedule($eva, $type, '10:00', '12:00', ScheduleStatus::Approved);
        $rui = $this->experiente('Rui Responsavel');
        $approved->schedule_users()->createQuietly(['user_id' => $rui->id, 'status' => ScheduleStatus::Approved]);
        $novo = $this->novo();
        $admin = $this->admin();
        Notification::fake();

        Sanctum::actingAs($novo);
        $this->postJson(self::URL . "/{$approved->id}/participation")
            ->assertOk()
            ->assertJsonPath('data.can.leave', true)
            ->assertJsonPath('data.can.join', false);

        // nobody decides on it: it has the schedule's status
        $this->assertSame(ScheduleStatus::Approved, $approved->schedule_users()->where('user_id', $novo->id)->value('status'));
        $this->assertSame(ScheduleStatus::Approved, $approved->fresh()->status);

        // the owner, the other people on it and the approvers; not the person who joined
        Notification::assertSentTo($eva, ScheduleJoinedOrLeft::class);
        Notification::assertSentTo($rui, ScheduleJoinedOrLeft::class);
        Notification::assertSentTo($admin, ScheduleJoinedOrLeft::class);
        Notification::assertNotSentTo($novo, ScheduleJoinedOrLeft::class);
        Notification::assertNotSentTo($admin, ParticipationRequested::class);

        // and nothing waits for a decision
        Sanctum::actingAs($admin);
        $this->assertNull($this->getJson(self::URL . '/pending')->json('participations'));
        $this->postJson(self::URL . "/{$approved->id}/participants/{$novo->id}/approve")->assertNotFound();
    }

    public function test_joining_a_pending_schedule_is_pending_and_approved_with_it(): void
    {
        $type = $this->type();
        $pending = $this->schedule($this->experiente(), $type, '10:00', '12:00');
        $novo = $this->novo();

        Sanctum::actingAs($novo);
        $this->postJson(self::URL . "/{$pending->id}/participation")->assertOk();
        $this->assertSame(ScheduleStatus::Pending, $pending->schedule_users()->value('status'));

        Sanctum::actingAs($this->admin());
        $this->postJson(self::URL . "/{$pending->id}/approve")->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $pending->schedule_users()->value('status'));
    }

    public function test_someone_the_rule_does_not_allow_cannot_join_an_approved_schedule(): void
    {
        $type = $this->type();
        // e.g. approved before the rule existed: nobody who may go alone is there
        $approved = $this->schedule($this->novo('Nina Nova'), $type, '10:00', '12:00', ScheduleStatus::Approved);
        $novo = $this->novo();

        Sanctum::actingAs($novo);
        $this->postJson(self::URL . "/{$approved->id}/participation")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', fn($message) => str_contains($message, 'Nuno Novo'));

        $this->assertSame(0, $approved->schedule_users()->count());
        $this->assertSame(ScheduleStatus::Approved, $approved->fresh()->status);
    }

    public function test_whole_day_schedules_are_not_joined_but_their_owner_adds_people(): void
    {
        Notification::fake();
        $type = ScheduleType::create(['name' => 'Feira', 'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => true, 'primary' => false]);
        $owner = $this->experiente();
        $day = $this->schedule($owner, $type, '00:00', '23:59', ScheduleStatus::Approved, allDay: true);
        $rui = $this->experiente('Rui Responsavel');

        Sanctum::actingAs($rui);
        $this->getJson(self::URL . "/{$day->id}")->assertJsonPath('data.can.join', false);
        $this->postJson(self::URL . "/{$day->id}/participation")->assertStatus(422)->assertJsonPath('code', 'cannot_join');

        // its owner adds them, with the schedule's status
        Sanctum::actingAs($owner);
        $this->patchJson(self::URL . "/{$day->id}", ['schedule_users' => [['user_id' => $rui->id]]])->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $day->schedule_users()->where('user_id', $rui->id)->value('status'));
        Notification::assertSentTo($rui, \App\Notifications\ScheduleParticipantAdded::class);
    }

    public function test_participants_always_have_the_schedules_status(): void
    {
        $type = $this->type(false, 'Passeios');
        $owner = $this->experiente();
        $schedule = $this->schedule($owner, $type, '10:00', '12:00');
        $novo = $this->novo();
        $nina = $this->novo('Nina Nova');
        $schedule->schedule_users()->create(['user_id' => $novo->id]);
        $schedule->schedule_users()->create(['user_id' => $nina->id]);
        $admin = $this->admin();
        $statuses = fn() => $schedule->schedule_users()->pluck('status')->unique()->values()->all();

        // a status sent for one participant is ignored: nobody is decided on alone
        Sanctum::actingAs($admin);
        $this->patchJson(self::URL . "/{$schedule->id}", ['schedule_users' => [
            ['user_id' => $novo->id, 'status' => 'approved'], ['user_id' => $nina->id],
        ]])->assertOk();
        $this->assertSame([ScheduleStatus::Pending], $statuses());

        $this->postJson(self::URL . "/{$schedule->id}/approve")->assertOk();
        $this->assertSame([ScheduleStatus::Approved], $statuses());

        // the owner moves it: back to pending, everyone with it
        Sanctum::actingAs($owner);
        $later = now()->addDays(3)->format('Y-m-d');
        $this->patchJson(self::URL . "/{$schedule->id}", ['start' => "$later 14:00", 'end' => "$later 16:00"])->assertOk();
        $this->assertSame(ScheduleStatus::Pending, $schedule->fresh()->status);
        $this->assertSame([ScheduleStatus::Pending], $statuses());

        // an admin cancels it for everyone (the owner would only cancel their own place:
        // OwnerCancelHandOverTest)
        Sanctum::actingAs($admin);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame([ScheduleStatus::Cancelled], $statuses());
    }

    public function test_rejecting_a_schedule_rejects_everyone_on_it(): void
    {
        $type = $this->type(false, 'Passeios');
        $schedule = $this->schedule($this->experiente(), $type, '10:00', '12:00');
        $schedule->schedule_users()->create(['user_id' => $this->novo()->id]);
        $schedule->schedule_users()->create(['user_id' => $this->novo('Nina Nova')->id]);

        Sanctum::actingAs($this->admin());
        $this->postJson(self::URL . "/{$schedule->id}/reject")->assertOk();

        $this->assertSame(ScheduleStatus::Rejected, $schedule->fresh()->status);
        $this->assertSame([ScheduleStatus::Rejected], $schedule->schedule_users()->pluck('status')->unique()->values()->all());
    }

    public function test_what_happened_to_each_person_is_kept(): void
    {
        $type = $this->type(false, 'Passeios');
        $schedule = $this->schedule($this->experiente(), $type, '10:00', '12:00', ScheduleStatus::Approved, daysAhead: -1);
        $novo = $this->novo();
        $nina = $this->novo('Nina Nova');
        $schedule->schedule_users()->createQuietly(['user_id' => $novo->id, 'status' => ScheduleStatus::NotShown]);
        $schedule->schedule_users()->createQuietly(['user_id' => $nina->id, 'status' => ScheduleStatus::Approved]);

        // a task without a signed-in user (as an admin correcting it would)
        $schedule->update(['status' => ScheduleStatus::Cancelled]);

        $this->assertSame(ScheduleStatus::NotShown, $schedule->schedule_users()->where('user_id', $novo->id)->value('status'));
        $this->assertSame(ScheduleStatus::Cancelled, $schedule->schedule_users()->where('user_id', $nina->id)->value('status'));
    }

    public function test_external_people_only_join_and_leave(): void
    {
        $type = $this->type(false, 'Passeios');
        $approved = $this->schedule($this->experiente(), $type, '10:00', '12:00', ScheduleStatus::Approved);
        $externo = $this->externo();

        Sanctum::actingAs($externo);

        $this->postJson(self::URL, [
            'schedule_type_id' => $type->id,
            'start' => now()->addDays(3)->format('Y-m-d') . ' 10:00',
            'end' => now()->addDays(3)->format('Y-m-d') . ' 12:00',
        ])->assertForbidden();

        $this->postJson(self::URL . "/{$approved->id}/participation")->assertOk();
        $this->postJson(self::URL . "/{$approved->id}/participation")->assertStatus(422); // already in
        $this->deleteJson(self::URL . "/{$approved->id}/participation")->assertOk();
        $this->assertSame(0, $approved->schedule_users()->count());
    }

    public function test_on_the_primary_type_an_externo_only_sees_and_joins_approved_schedules(): void
    {
        $abrigo = $this->type();
        $limpeza = $this->type(primary: false, name: 'Limpeza');
        $pending = $this->schedule($this->novo(), $abrigo, '10:00', '12:00');
        $approved = $this->schedule($this->experiente(), $abrigo, '14:00', '16:00', ScheduleStatus::Approved);
        $otherType = $this->schedule($this->novo('Nina Nova'), $limpeza, '10:00', '12:00');
        $externo = $this->externo();

        Sanctum::actingAs($externo);

        $listed = collect($this->getJson(self::URL)->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($pending->id, $listed);
        $this->assertContains($approved->id, $listed);
        $this->assertContains($otherType->id, $listed);

        $this->assertNotSame(200, $this->getJson(self::URL . "/{$pending->id}")->status());
        $this->assertNotSame(200, $this->postJson(self::URL . "/{$pending->id}/participation")->status());
        $this->assertSame(0, $pending->schedule_users()->count());

        $this->assertTrue($this->getJson(self::URL . "/{$approved->id}")->json('data.can.join'));
        $this->postJson(self::URL . "/{$approved->id}/participation")->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $approved->schedule_users()->where('user_id', $externo->id)->value('status'));

        // other types: pending ones are seen and joined as before
        $this->postJson(self::URL . "/{$otherType->id}/participation")->assertOk();

        // and anyone who can book still sees and joins pending ones of the primary type
        Sanctum::actingAs($this->novo('Nuno Segundo'));
        $this->assertTrue($this->getJson(self::URL . "/{$pending->id}")->assertOk()->json('data.can.join'));
    }

    public function test_an_externo_is_taken_off_a_primary_schedule_back_to_pending_and_told_when_approved_again(): void
    {
        $type = $this->type();
        $eva = $this->experiente();
        $novo = $this->novo();
        $externo = $this->externo();
        $leftBefore = $this->externo('Xana Externa');
        $schedule = $this->schedule($novo, $type, '10:00', '12:00', ScheduleStatus::Approved);
        $schedule->schedule_users()->create(['user_id' => $eva->id, 'status' => ScheduleStatus::Approved]);
        $schedule->schedule_users()->create(['user_id' => $externo->id, 'status' => ScheduleStatus::Approved]);
        $schedule->schedule_users()->create(['user_id' => $leftBefore->id, 'status' => ScheduleStatus::Approved]);
        $schedule->schedule_users()->where('user_id', $leftBefore->id)->first()->delete(); // left on their own
        $admin = $this->admin();
        Notification::fake();

        // the only one who may go alone leaves: back to pending, the Externo is taken off
        Sanctum::actingAs($eva);
        $this->deleteJson(self::URL . "/{$schedule->id}/participation")->assertOk();

        $this->assertSame(ScheduleStatus::Pending, $schedule->fresh()->status);
        $taken = $schedule->cancelled_schedule_users()->where('user_id', $externo->id)->first();
        $this->assertNotNull($taken);
        $this->assertSame(ScheduleStatus::Cancelled, $taken->status);
        $this->assertSame(\App\Models\ScheduleUser::CANCELLED_NOT_APPROVED, $taken->cancel_reason);
        // the Novo stays on it, pending with it
        $this->assertSame($novo->id, $schedule->fresh()->user_id);

        Notification::assertSentTo($externo, \App\Notifications\AttendanceCancelledNotApproved::class);
        Notification::assertNotSentTo($externo, \App\Notifications\ScheduleBackToPending::class);
        Notification::assertNotSentTo($externo, \App\Notifications\ScheduleParticipantRemoved::class);
        Notification::assertSentTo($novo, \App\Notifications\ScheduleBackToPending::class);

        // the app marks who comes back once it is approved again, not who left on their own
        Sanctum::actingAs($novo);
        $back = collect($this->getJson(self::URL . "/{$schedule->id}")->assertOk()->json('data.cancelled_users'))
            ->pluck('back_when_approved', 'user_id');
        $this->assertTrue($back[$externo->id]);
        $this->assertFalse($back[$leftBefore->id]);

        // they no longer see it
        Sanctum::actingAs($externo);
        $this->assertNotSame(200, $this->getJson(self::URL . "/{$schedule->id}")->status());

        // someone who may go alone comes back and it is approved again: told they can join again
        Sanctum::actingAs($eva);
        $this->postJson(self::URL . "/{$schedule->id}/participation")->assertOk();
        $this->actingAs($admin, 'web');
        $schedule->fresh()->update(['status' => ScheduleStatus::Approved]);

        Notification::assertSentTo($externo, \App\Notifications\ScheduleApprovedAgain::class);
        Notification::assertNotSentTo($leftBefore, \App\Notifications\ScheduleApprovedAgain::class);
        $this->assertNull($schedule->cancelled_schedule_users()->where('user_id', $externo->id)->value('cancel_reason'));

        // not put back: they join again themselves
        $this->assertNull($schedule->schedule_users()->where('user_id', $externo->id)->first());
        Sanctum::actingAs($externo);
        $this->postJson(self::URL . "/{$schedule->id}/participation")->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $schedule->schedule_users()->where('user_id', $externo->id)->value('status'));
    }

    public function test_an_admin_never_makes_an_externo_the_owner_of_a_primary_schedule(): void
    {
        $abrigo = $this->type();
        $limpeza = $this->type(primary: false, name: 'Limpeza');
        $admin = $this->admin();
        $externo = $this->externo();
        $novo = $this->novo();
        $day = now()->addDays(3)->format('Y-m-d');
        $schedule = $this->schedule($admin, $abrigo, '10:00', '12:00', ScheduleStatus::Approved);
        $other = $this->schedule($admin, $limpeza, '10:00', '12:00', ScheduleStatus::Approved);

        Sanctum::actingAs($admin);

        // handing it over
        $refused = __(':name only joins approved schedules of this type and cannot be its owner.', ['name' => $externo->name]);
        $this->patchJson(self::URL . "/{$schedule->id}", ['user_id' => $externo->id])->assertStatus(422)->assertJsonPath('errors.user_id.0', $refused);
        $this->assertSame($admin->id, $schedule->fresh()->user_id);

        // booking for them
        $this->postJson(self::URL, [
            'schedule_type_id' => $abrigo->id, 'user_id' => $externo->id,
            'start' => "$day 14:00", 'end' => "$day 16:00",
        ])->assertStatus(422)->assertJsonPath('errors.user_id.0', $refused);
        $this->assertSame(0, Schedule::where('user_id', $externo->id)->count());

        // moving one of theirs (another type) into the primary type
        $this->patchJson(self::URL . "/{$other->id}", ['user_id' => $externo->id])->assertOk();
        $this->patchJson(self::URL . "/{$other->id}", ['schedule_type_id' => $abrigo->id])->assertStatus(422)->assertJsonPath('errors.user_id.0', $refused);
        $this->assertSame($limpeza->id, $other->fresh()->schedule_type_id);

        // anyone who can book still takes it over
        $this->patchJson(self::URL . "/{$schedule->id}", ['user_id' => $novo->id])->assertOk();
        $this->assertSame($novo->id, $schedule->fresh()->user_id);
    }

    public function test_the_admin_owner_list_leaves_out_externos_on_the_primary_type(): void
    {
        $abrigo = $this->type();
        $limpeza = $this->type(primary: false, name: 'Limpeza');
        $admin = $this->admin();
        $externo = $this->externo();
        $novo = $this->novo();

        Filament::setCurrentPanel('admin');
        $this->actingAs($admin, 'web');

        $owners = function (ScheduleType $type): array {
            $ids = [];
            Livewire::test(\App\Filament\Resources\Schedules\Pages\CreateSchedule::class)
                ->fillForm(['schedule_type_id' => $type->id])
                ->assertFormFieldExists('user_id', function ($field) use (&$ids) {
                    $ids = array_keys($field->getOptions());

                    return true;
                });

            return $ids;
        };

        $this->assertNotContains($externo->id, $owners($abrigo));
        $this->assertContains($novo->id, $owners($abrigo));
        $this->assertContains($admin->id, $owners($abrigo));
        $this->assertContains($externo->id, $owners($limpeza));
    }

    public function test_an_externo_stays_on_a_schedule_of_another_type_back_to_pending(): void
    {
        $limpeza = $this->type(primary: false, name: 'Limpeza');
        $externo = $this->externo();
        $schedule = $this->schedule($this->experiente(), $limpeza, '10:00', '12:00', ScheduleStatus::Approved);
        $schedule->schedule_users()->create(['user_id' => $externo->id, 'status' => ScheduleStatus::Approved]);
        Notification::fake();

        $this->actingAs($this->admin(), 'web');
        $schedule->update(['status' => ScheduleStatus::Pending]);

        $this->assertSame(ScheduleStatus::Pending, $schedule->schedule_users()->where('user_id', $externo->id)->value('status'));
        Notification::assertNotSentTo($externo, \App\Notifications\AttendanceCancelledNotApproved::class);
    }

    public function test_past_schedules_cannot_be_joined_left_or_edited_without_the_permission(): void
    {
        $type = $this->type(false, 'Passeios');
        $novo = $this->novo();
        $past = $this->schedule($this->experiente(), $type, '10:00', '12:00', ScheduleStatus::Approved, daysAhead: -2);
        $mine = $this->schedule($novo, $type, '10:00', '12:00', ScheduleStatus::Pending, daysAhead: -2);
        $past->schedule_users()->create(['user_id' => $this->externo()->id, 'status' => ScheduleStatus::Approved]);

        Sanctum::actingAs($novo);
        $this->postJson(self::URL . "/{$past->id}/participation")->assertStatus(422);
        // started: nothing changes any more, the description neither (updates go in its messages)
        $this->patchJson(self::URL . "/{$mine->id}", ['start' => now()->addDay()->format('Y-m-d') . ' 10:00'])->assertForbidden();
        $this->patchJson(self::URL . "/{$mine->id}", ['description' => 'late edit'])->assertForbidden();
        $this->assertFalse($this->getJson(self::URL . "/{$mine->id}")->json('data.can.update'));
        $this->assertFalse($this->getJson(self::URL . "/{$mine->id}")->json('data.can.update_note'));

        Sanctum::actingAs($past->schedule_users()->first()->user);
        $this->deleteJson(self::URL . "/{$past->id}/participation")->assertStatus(422);
    }

    // ---- owner and participant

    public function test_the_owner_is_never_also_a_participant(): void
    {
        $type = $this->type(false, 'Passeios');
        $novo = $this->novo();
        $eva = $this->experiente();
        $schedule = $this->schedule($novo, $type, '10:00', '12:00', ScheduleStatus::Approved);

        $this->actingAs($this->admin());

        // nothing can add the owner as a participant
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            $schedule->schedule_users()->create(['user_id' => $novo->id, 'status' => ScheduleStatus::Pending]);
        } finally {
            // handed over to a participant: they stop being a participant
            $schedule->schedule_users()->create(['user_id' => $eva->id, 'status' => ScheduleStatus::Approved]);
            $schedule->update(['user_id' => $eva->id]);
            $this->assertSame(0, $schedule->schedule_users()->where('user_id', $eva->id)->count());
        }
    }

    // ---- what the agenda shows

    public function test_volunteers_see_pending_approved_and_their_own_while_admins_see_everything(): void
    {
        $type = $this->type(false, 'Passeios');
        $novo = $this->novo();
        $other = $this->experiente();
        $visible = $this->schedule($other, $type, '08:00', '09:00', ScheduleStatus::Approved);
        $hidden = $this->schedule($other, $type, '10:00', '11:00', ScheduleStatus::Rejected);
        $mineRejected = $this->schedule($novo, $type, '12:00', '13:00', ScheduleStatus::Rejected);
        $joinedCancelled = $this->schedule($other, $type, '14:00', '15:00', ScheduleStatus::Cancelled);
        $joinedCancelled->schedule_users()->create(['user_id' => $novo->id, 'status' => ScheduleStatus::Cancelled]);

        Sanctum::actingAs($novo);
        $ids = collect($this->getJson(self::URL . '?per_page=100')->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$visible->id, $mineRejected->id, $joinedCancelled->id], $ids->all());
        $this->getJson(self::URL . "/{$hidden->id}")->assertNotFound();

        Sanctum::actingAs($this->admin());
        $this->assertCount(4, $this->getJson(self::URL . '?per_page=100')->json('data'));
    }
}
