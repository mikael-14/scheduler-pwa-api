<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\ScheduleBookedForYou;
use App\Notifications\ScheduleHandedOverToYou;
use App\Notifications\ScheduleJoinedOrLeft;
use App\Notifications\ScheduleParticipantRemoved;
use App\Notifications\ScheduleStatusChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The owner cancelling a schedule other people are on only cancels their own place: the first
 * participant to join becomes its owner (ScheduleParticipation::handOver). An admin's cancel
 * button does the same; an admin's status change in the edit form cancels it for everyone.
 */
class OwnerCancelHandOverTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/schedules';

    private const VOLUNTEER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule',
        'participate_schedule', 'cancel_participation_schedule',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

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

    private function volunteer(string $name): User
    {
        return $this->person('volunteer', self::VOLUNTEER, $name);
    }

    private function admin(): User
    {
        return $this->person('admin', [
            ...self::VOLUNTEER, 'view_inactive_schedule', 'create_any_schedule', 'update_any_schedule',
            'approve_schedule', 'independent_schedule',
        ], 'Ana Admin');
    }

    /** Stored without the model hooks, with its participants joined in this order. */
    private function schedule(User $owner, array $participants = [], ScheduleStatus $status = ScheduleStatus::Approved): Schedule
    {
        $type = ScheduleType::firstOrCreate(['name' => 'Passeios'], ['color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $start = now()->addDays(3)->setTime(10, 0);
        $schedule = new Schedule([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => $status,
            'start' => $start, 'end' => $start->copy()->addHours(2),
        ]);
        $schedule->saveQuietly();

        foreach (array_values($participants) as $i => $participant) {
            $row = new ScheduleUser(['schedule_id' => $schedule->id, 'user_id' => $participant->id, 'status' => $status]);
            $row->created_at = now()->subMinutes(10 - $i);
            $row->saveQuietly();
        }

        return $schedule;
    }

    public function test_the_owner_cancelling_hands_it_to_the_first_participant(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $second = $this->volunteer('Sara Second');
        $schedule = $this->schedule($owner, [$first, $second]);

        Sanctum::actingAs($owner);
        $shown = $this->getJson(self::URL . "/{$schedule->id}")->assertOk()->json('data');
        $this->assertSame(['user_id' => $first->id, 'name' => 'Filipa First'], $shown['hand_over_to']);

        $data = $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk()->json('data');

        $schedule->refresh();
        $this->assertSame($first->id, $schedule->user_id);
        $this->assertSame(ScheduleStatus::Approved, $schedule->status);
        // the new owner is no longer a participant; the old owner is a cancelled one
        $this->assertSame([$second->id], $schedule->schedule_users()->pluck('user_id')->all());
        $former = ScheduleUser::onlyTrashed()->where('schedule_id', $schedule->id)->sole();
        $this->assertSame($owner->id, $former->user_id);
        $this->assertSame(ScheduleStatus::Cancelled, $former->status);
        $this->assertSame('Olga Owner', $data['cancelled_users'][0]['name']);
        $this->assertSame('Filipa First', $data['user']['name']);

        Notification::assertSentTo($first, ScheduleHandedOverToYou::class);
        Notification::assertNotSentTo($first, ScheduleBookedForYou::class);
        Notification::assertSentTo($second, ScheduleJoinedOrLeft::class, fn(ScheduleJoinedOrLeft $n) => ! $n->joined);
        Notification::assertNotSentTo([$first, $second], ScheduleStatusChanged::class);
        Notification::assertNotSentTo($owner, ScheduleParticipantRemoved::class);
    }

    public function test_without_participants_it_is_cancelled_as_before(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $schedule = $this->schedule($owner);

        Sanctum::actingAs($owner);
        $this->assertNull($this->getJson(self::URL . "/{$schedule->id}")->json('data.hand_over_to'));
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(ScheduleStatus::Cancelled, $schedule->fresh()->status);
        $this->assertSame($owner->id, $schedule->fresh()->user_id);
    }

    public function test_nobody_who_may_own_it_cancels_it_for_everyone(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $inactive = $this->volunteer('Ines Inactive');
        $inactive->forceFill(['status' => false])->saveQuietly();
        $schedule = $this->schedule($owner, [$inactive]);

        Sanctum::actingAs($owner);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(ScheduleStatus::Cancelled, $schedule->fresh()->status);
        $this->assertSame($owner->id, $schedule->fresh()->user_id);
    }

    public function test_an_admin_cancels_for_everyone_by_default_or_for_the_owner_only(): void
    {
        $admin = $this->admin();
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');

        Sanctum::actingAs($admin);

        $everyone = $this->schedule($owner, [$first]);
        $this->patchJson(self::URL . "/{$everyone->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(ScheduleStatus::Cancelled, $everyone->fresh()->status);
        $this->assertSame($owner->id, $everyone->fresh()->user_id);

        $ownerOnly = $this->schedule($owner, [$first]);
        $this->patchJson(self::URL . "/{$ownerOnly->id}", ['status' => 'cancelled', 'everyone' => false])->assertOk();
        $this->assertSame(ScheduleStatus::Approved, $ownerOnly->fresh()->status);
        $this->assertSame($first->id, $ownerOnly->fresh()->user_id);
        // the owner did not do it: they are told they were taken off
        Notification::assertSentTo($owner, ScheduleParticipantRemoved::class);
        Notification::assertSentTo($first, ScheduleHandedOverToYou::class);
    }

    public function test_the_admin_panel_hands_it_over_too(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $admin = $this->admin();
        $page = \App\Filament\Resources\Schedules\Pages\ViewSchedule::class;

        // the owner: only their own place, without naming who takes it over
        $mine = $this->schedule($owner, [$first]);
        $this->actingAs($owner);
        \Livewire\Livewire::test($page, ['record' => $mine->id])
            ->assertActionVisible('cancelSchedule')
            ->callAction('cancelSchedule')
            ->assertNotified(__('Your participation was cancelled. The schedule goes on for the other participants.'));
        $this->assertSame($first->id, $mine->fresh()->user_id);
        $this->assertSame(ScheduleStatus::Approved, $mine->fresh()->status);
        $this->assertSame($owner->id, ScheduleUser::onlyTrashed()->where('schedule_id', $mine->id)->value('user_id'));

        // an admin: the same, only the owner's place (for everyone: the status, in the edit form)
        $this->actingAs($admin);
        $ownerOnly = $this->schedule($owner, [$first]);
        \Livewire\Livewire::test($page, ['record' => $ownerOnly->id])
            ->callAction('cancelSchedule')
            ->assertNotified(__(':owner\'s participation was cancelled. The schedule goes on for the other participants.', ['owner' => 'Olga Owner']));
        $this->assertSame($first->id, $ownerOnly->fresh()->user_id);
        $this->assertSame(ScheduleStatus::Approved, $ownerOnly->fresh()->status);
    }

    public function test_the_owner_cancelling_from_the_edit_page_hands_it_over(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $second = $this->volunteer('Sara Second');
        $schedule = $this->schedule($owner, [$first, $second]);

        $this->actingAs($owner);
        \Livewire\Livewire::test(\App\Filament\Resources\Schedules\Pages\EditSchedule::class, ['record' => $schedule->id])
            ->assertSee(__('If you cancel it, only your place is cancelled and it goes on for the other participants.'))            // the rest of the form is saved too
            ->fillForm(['status' => ScheduleStatus::Cancelled->value, 'description' => 'Bring water'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('Your participation was cancelled. The schedule goes on for the other participants.'))
            ->assertRedirect(\App\Filament\Resources\Schedules\ScheduleResource::getUrl('infolist', ['record' => $schedule]));

        $schedule->refresh();
        $this->assertSame($first->id, $schedule->user_id);
        $this->assertSame(ScheduleStatus::Approved, $schedule->status);
        $this->assertSame('Bring water', $schedule->description);
        $this->assertSame([$second->id], $schedule->schedule_users()->pluck('user_id')->all());
        $this->assertSame($owner->id, ScheduleUser::onlyTrashed()->where('schedule_id', $schedule->id)->value('user_id'));
        Notification::assertSentTo($first, ScheduleHandedOverToYou::class);
    }

    public function test_the_edit_form_counts_the_participants_it_saves(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $schedule = $this->schedule($owner, [$first]);

        // the only participant taken off in the same save: nobody takes it over, cancelled for all
        $this->actingAs($owner);
        \Livewire\Livewire::test(\App\Filament\Resources\Schedules\Pages\EditSchedule::class, ['record' => $schedule->id])
            ->fillForm(['status' => ScheduleStatus::Cancelled->value, 'schedules' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($owner->id, $schedule->fresh()->user_id);
        $this->assertSame(ScheduleStatus::Cancelled, $schedule->fresh()->status);
    }

    public function test_the_owner_cancelling_from_the_calendar_modal_hands_it_over(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $schedule = $this->schedule($owner, [$first]);

        $this->actingAs($owner);
        \Livewire\Livewire::test(\App\Livewire\CalendarWidget::class)
            ->call('onEventClick', ['id' => $schedule->id])
            ->set('mountedActions.0.data.status', ScheduleStatus::Cancelled->value)
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertNotified(__('Your participation was cancelled. The schedule goes on for the other participants.'));

        $this->assertSame($first->id, $schedule->fresh()->user_id);
        $this->assertSame(ScheduleStatus::Approved, $schedule->fresh()->status);
    }

    public function test_an_admin_cancelling_from_the_edit_form_cancels_it_for_everyone(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $schedule = $this->schedule($owner, [$first]);

        $this->actingAs($this->admin());
        \Livewire\Livewire::test(\App\Filament\Resources\Schedules\Pages\EditSchedule::class, ['record' => $schedule->id])
            ->fillForm(['status' => ScheduleStatus::Cancelled->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($owner->id, $schedule->fresh()->user_id);
        $this->assertSame(ScheduleStatus::Cancelled, $schedule->fresh()->status);
    }

    public function test_the_owner_cannot_cancel_it_for_everyone(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $first = $this->volunteer('Filipa First');
        $schedule = $this->schedule($owner, [$first]);

        Sanctum::actingAs($owner);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled', 'everyone' => true])->assertOk();

        $this->assertSame(ScheduleStatus::Approved, $schedule->fresh()->status);
        $this->assertSame($first->id, $schedule->fresh()->user_id);
    }
}
