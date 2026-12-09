<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Pages\ListSchedules;
use App\Filament\Widgets\PendingSchedulesWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeManager;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Services\ScheduleTypeScope;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Deciding from the admin panel's tables (ScheduleDecisions): one row or the selected ones, only
 * pending schedules of managed types, the primary rule checked one by one; and the Approvals
 * page's day groups and type filter, and the Schedules list's filters.
 */
class AdminScheduleDecisionsTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVER = ['view_any_schedule', 'view_schedule', 'approve_schedule', 'view_inactive_schedule'];

    private const VOLUNTEER = ['view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule'];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
    }

    private function person(array $permissions, string $name = 'Someone'): User
    {
        static $n = 0;
        $role = Role::create(['name' => 'decisions-role-' . ++$n, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    private function type(string $name, ?User $manager = null, bool $primary = false): ScheduleType
    {
        $type = ScheduleType::create(['name' => $name, 'color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => $primary]);
        if ($manager) {
            ScheduleTypeManager::create(['schedule_type_id' => $type->id, 'user_id' => $manager->id]);
        }

        return $type;
    }

    private function schedule(ScheduleType $type, ?User $owner = null, ScheduleStatus $status = ScheduleStatus::Pending, int $daysAhead = 3, string $from = '10:00', string $to = '12:00'): Schedule
    {
        $day = now()->addDays($daysAhead)->format('Y-m-d');
        $schedule = new Schedule([
            'schedule_type_id' => $type->id, 'user_id' => ($owner ?? User::factory()->create())->id, 'status' => $status,
            'start' => "$day $from", 'end' => "$day $to",
        ]);
        $schedule->saveQuietly();

        return $schedule;
    }

    public function test_bulk_approve_skips_other_types_and_waits_for_whoever_may_go_alone(): void
    {
        $lea = $this->person(self::APPROVER, 'Lea');
        $shelter = $this->type('Abrigo', $lea, primary: true);
        $kitchen = $this->type('Cozinha');

        // the new volunteer can only be approved once Eva (who may go alone) is: selected in that
        // order, it still works out
        $novo = $this->schedule($shelter, $this->person(self::VOLUNTEER, 'Nuno Novo'));
        $eva = $this->schedule($shelter, $this->person([...self::VOLUNTEER, 'independent_schedule'], 'Eva'));
        $alone = $this->schedule($shelter, $this->person(self::VOLUNTEER, 'Nina'), daysAhead: 5);
        $notMine = $this->schedule($kitchen);

        $this->actingAs($lea);
        Livewire::test(PendingSchedulesWidget::class)
            ->selectTableRecords([$novo->id, $eva->id, $alone->id])
            ->callAction(TestAction::make('approve')->table()->bulk(), ['message' => 'Ok'])
            ->assertNotified();

        $this->assertSame(ScheduleStatus::Approved, $eva->fresh()->status);
        $this->assertSame(ScheduleStatus::Approved, $novo->fresh()->status);
        $this->assertStringEndsWith(': Ok', $novo->fresh()->internal_note);
        // nobody who may go alone on that day: left pending, not a halt for the others
        $this->assertSame(ScheduleStatus::Pending, $alone->fresh()->status);
        $this->assertSame(ScheduleStatus::Pending, $notMine->fresh()->status);
    }

    public function test_bulk_reject_and_the_type_filter_on_the_approvals_page(): void
    {
        $lea = $this->person(self::APPROVER, 'Lea');
        $walks = $this->type('Walks', $lea);
        $kitchen = $this->type('Kitchen', $lea);
        $other = $this->type('Other');
        $a = $this->schedule($walks);
        $b = $this->schedule($kitchen);
        $hidden = $this->schedule($other);
        $this->schedule($walks, status: ScheduleStatus::Approved);

        $this->actingAs($lea);
        Livewire::test(PendingSchedulesWidget::class)
            ->assertCanSeeTableRecords([$a, $b])
            ->assertCanNotSeeTableRecords([$hidden])
            // the day's heading counts what is already approved
            ->assertSee(__('Approved: :schedules schedules · :people people', ['schedules' => 1, 'people' => 1]))
            ->filterTable('schedule_type', [$kitchen->id])
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a])
            ->selectTableRecords([$b->id])
            ->callAction(TestAction::make('reject')->table()->bulk(), ['message' => 'Full']);

        $this->assertSame(ScheduleStatus::Rejected, $b->fresh()->status);
        $this->assertSame(ScheduleStatus::Pending, $a->fresh()->status);
    }

    public function test_the_schedules_list_approves_through_the_model_and_rejects_too(): void
    {
        $admin = $this->person([...self::APPROVER, ScheduleTypeScope::MANAGE_ALL], 'Admin');
        $type = $this->type('Walks');
        $toApprove = $this->schedule($type);
        $participant = ScheduleUser::withoutEvents(fn() => ScheduleUser::create([
            'schedule_id' => $toApprove->id, 'user_id' => User::factory()->create()->id, 'status' => ScheduleStatus::Pending,
        ]));
        $toReject = $this->schedule($type, daysAhead: 4);

        $this->actingAs($admin);
        Livewire::test(ListSchedules::class)
            ->callAction(TestAction::make('approve')->table($toApprove))
            ->callAction(TestAction::make('reject')->table($toReject));

        $this->assertSame(ScheduleStatus::Approved, $toApprove->fresh()->status);
        $this->assertSame(ScheduleStatus::Approved, $participant->fresh()->status);
        $this->assertSame(ScheduleStatus::Rejected, $toReject->fresh()->status);
    }

    public function test_an_approved_schedule_moved_by_someone_who_cannot_approve_waits_again_on_every_path(): void
    {
        $type = $this->type('Walks');
        $owner = $this->person(self::VOLUNTEER, 'Owner');
        $admin = $this->person([...self::APPROVER, 'update_any_schedule', ScheduleTypeScope::MANAGE_ALL], 'Admin');
        $schedule = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: 5);

        // the admin moves it: still approved
        $this->actingAs($admin);
        $schedule->update(['start' => now()->addDays(5)->format('Y-m-d') . ' 09:00']);
        $this->assertSame(ScheduleStatus::Approved, $schedule->fresh()->status);

        // its owner moves it (admin form, calendar or API, all through the model): pending again
        $this->actingAs($owner);
        $schedule->fresh()->update(['start' => now()->addDays(5)->format('Y-m-d') . ' 08:00']);
        $this->assertSame(ScheduleStatus::Pending, $schedule->fresh()->status);

        // only the description: stays as it is
        $other = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: 6);
        $other->update(['description' => 'Bring water']);
        $this->assertSame(ScheduleStatus::Approved, $other->fresh()->status);
    }

    public function test_the_schedule_page_cancels_and_marks_not_shown_as_the_pwa(): void
    {
        $type = $this->type('Walks');
        $owner = $this->person(self::VOLUNTEER, 'Owner');
        $coming = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: 2);
        $started = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: -1);

        // the owner cancels their own, before it starts; not once it started, and never "not shown"
        $this->actingAs($owner);
        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $started->id])
            ->assertActionHidden('cancelSchedule')
            ->assertActionHidden('notShown');
        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $coming->id])
            ->assertActionVisible('cancelSchedule')
            ->callAction('cancelSchedule');
        $this->assertSame(ScheduleStatus::Cancelled, $coming->fresh()->status);

        // update_status_schedule without any edit permission: marks it not shown once it started
        $desk = $this->person(['view_any_schedule', 'view_schedule', 'view_inactive_schedule', 'update_status_schedule', ScheduleTypeScope::MANAGE_ALL], 'Desk');
        $this->actingAs($desk);
        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $started->id])
            ->assertActionVisible('notShown')
            ->callAction('notShown', ['message' => 'No call']);
        $this->assertSame(ScheduleStatus::NotShown, $started->fresh()->status);
        $this->assertStringEndsWith(': No call', $started->fresh()->internal_note);
    }

    public function test_the_calendar_modal_counts_the_participants_added_for_the_primary_rule(): void
    {
        $admin = $this->person([...self::APPROVER, 'update_schedule', 'update_any_schedule', 'participate_schedule', ScheduleTypeScope::MANAGE_ALL], 'Admin');
        $shelter = $this->type('Abrigo', primary: true);
        $novo = $this->schedule($shelter, $this->person([...self::VOLUNTEER, 'participate_schedule'], 'Nuno Novo'));
        $eva = $this->person([...self::VOLUNTEER, 'participate_schedule', 'independent_schedule'], 'Eva');

        $this->actingAs($admin);
        // the Edit page of a primary-type schedule opens (its owner picker once failed on orWhereKey)
        Livewire::test(\App\Filament\Resources\Schedules\Pages\EditSchedule::class, ['record' => $novo->id])
            ->assertOk()
            ->assertSee('Nuno Novo');

        // approved together with Eva, who may go alone, added in the same modal (as the Edit page)
        Livewire::test(\App\Livewire\CalendarWidget::class)
            ->call('onEventClick', ['id' => $novo->id])
            ->set('mountedActions.0.data.status', ScheduleStatus::Approved->value)
            ->set('mountedActions.0.data.schedules', ['new-1' => ['user_id' => (string) $eva->id, 'description' => null]])
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertSame(ScheduleStatus::Approved, $novo->fresh()->status);
        $this->assertSame([$eva->id], $novo->fresh()->schedule_users->pluck('user_id')->all());
    }

    public function test_the_schedule_page_marks_a_participant_not_shown(): void
    {
        $type = $this->type('Walks');
        $owner = $this->person(self::VOLUNTEER, 'Owner');
        $started = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: -1);
        $ana = User::factory()->create(['name' => 'Ana']);
        $participant = ScheduleUser::withoutEvents(fn() => ScheduleUser::create([
            'schedule_id' => $started->id, 'user_id' => $ana->id, 'status' => ScheduleStatus::Approved,
        ]));
        $coming = $this->schedule($type, $owner, ScheduleStatus::Approved, daysAhead: 2);
        ScheduleUser::withoutEvents(fn() => ScheduleUser::create([
            'schedule_id' => $coming->id, 'user_id' => User::factory()->create()->id, 'status' => ScheduleStatus::Approved,
        ]));

        // a role with update_status_schedule only, no edit permission
        $desk = $this->person(['view_any_schedule', 'view_schedule', 'view_inactive_schedule', 'update_status_schedule', ScheduleTypeScope::MANAGE_ALL], 'Desk');
        $this->actingAs($desk);

        // not before it starts
        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $coming->id])
            ->assertActionHidden('participantNotShown');

        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $started->id])
            ->assertActionVisible('participantNotShown')
            ->callAction('participantNotShown', ['participant' => $participant->id])
            ->assertHasNoActionErrors();
        $this->assertSame(ScheduleStatus::NotShown, $participant->fresh()->status);
        // the schedule itself is untouched
        $this->assertSame(ScheduleStatus::Approved, $started->fresh()->status);

        // someone who is neither its owner nor has update_status_schedule: no button
        $this->actingAs($this->person(self::VOLUNTEER, 'Other'));
        Livewire::test(\App\Filament\Resources\Schedules\Pages\ViewSchedule::class, ['record' => $started->id])
            ->assertActionHidden('participantNotShown');
    }

    public function test_the_schedules_list_filters_and_escapes_the_type_name(): void
    {
        $admin = $this->person([...self::APPROVER, ScheduleTypeScope::MANAGE_ALL], 'Admin');
        $type = $this->type('<b>Bold</b>');
        $ana = User::factory()->create(['name' => 'Ana']);
        $owned = $this->schedule($type, $ana, ScheduleStatus::Approved, daysAhead: 2);
        $joined = $this->schedule($type, status: ScheduleStatus::Approved, daysAhead: 6);
        ScheduleUser::withoutEvents(fn() => ScheduleUser::create(['schedule_id' => $joined->id, 'user_id' => $ana->id, 'status' => ScheduleStatus::Approved]));
        $neither = $this->schedule($type, status: ScheduleStatus::Approved, daysAhead: 2);
        // three days long, from day 1 to day 3: on day 2 too
        $long = $this->schedule($type, status: ScheduleStatus::Approved, daysAhead: 1);
        $long->forceFill(['end' => now()->addDays(3)->format('Y-m-d') . ' 12:00'])->saveQuietly();

        $this->actingAs($admin);
        Livewire::test(ListSchedules::class)
            ->assertSeeHtml('&lt;b&gt;Bold&lt;/b&gt;')
            ->assertDontSeeHtml('<b>Bold</b>')
            ->filterTable('person', [$ana->id])
            ->assertCanSeeTableRecords([$owned, $joined])
            ->assertCanNotSeeTableRecords([$neither, $long])
            ->removeTableFilter('person')
            ->filterTable('date_range', ['from' => now()->addDays(2)->toDateString(), 'end' => now()->addDays(2)->toDateString()])
            ->assertCanSeeTableRecords([$owned, $neither, $long])
            ->assertCanNotSeeTableRecords([$joined]);
    }
}
