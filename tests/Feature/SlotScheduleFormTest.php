<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Livewire\CalendarWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use App\Services\ScheduleSlots;
use App\Services\ScheduleTypeRules;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * In the admin panel a schedule on a type with slots has the same form as any other: the slot
 * takes the place of the hours, and can be changed to another free slot.
 */
class SlotScheduleFormTest extends TestCase
{
    use RefreshDatabase;

    private const VOLUNTEER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule',
        'participate_schedule', 'cancel_participation_schedule',
    ];

    private User $staff;

    private ScheduleType $type;

    protected function setUp(): void
    {
        parent::setUp();
        ScheduleTypeRules::flush();
        Filament::setCurrentPanel('admin');

        $this->staff = $this->userWith('manager', [...self::VOLUNTEER, 'update_any_schedule', 'create_any_schedule']);
        $this->type = ScheduleType::create([
            'name' => 'Feira', 'color' => '#aa3300', 'status' => true, 'range' => true, 'all_day' => false,
            'primary' => false, 'uses_slots' => true,
        ]);
        $this->actingAs($this->staff);
    }

    private function userWith(string $role, array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        foreach (static::onEveryType($permissions) as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
        $user = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function volunteer(): User
    {
        return $this->userWith('voluntario', self::VOLUNTEER);
    }

    private function slot(string $from, string $to, ?int $capacity = null): ScheduleTypeSlot
    {
        $day = now()->addDays(3)->format('Y-m-d');

        return $this->type->slots()->create(['start' => "$day $from", 'end' => "$day $to", 'capacity' => $capacity]);
    }

    private function bookedBy(User $user, ScheduleTypeSlot $slot): Schedule
    {
        return ScheduleSlots::take($user, $slot);
    }

    public function test_the_edit_page_moves_the_schedule_to_another_free_slot(): void
    {
        [$morning, $afternoon] = [$this->slot('09:00', '11:00'), $this->slot('15:00', '17:00')];
        $schedule = $this->bookedBy($this->staff, $morning);
        $friend = $this->volunteer();

        Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
            ->assertFormFieldIsEnabled('schedule_type_slot_id')
            ->assertFormFieldIsVisible('description')
            ->assertFormFieldIsVisible('internal_note')
            ->assertFormFieldIsVisible('schedules')
            ->fillForm([
                'schedule_type_slot_id' => $afternoon->id,
                'description' => 'Na banca',
                'internal_note' => 'Leva chaves',
                'schedules' => [['user_id' => $friend->id]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule->refresh();
        $this->assertSame($afternoon->id, $schedule->schedule_type_slot_id);
        $this->assertTrue($schedule->start->equalTo($afternoon->start));
        $this->assertTrue($schedule->end->equalTo($afternoon->end));
        $this->assertSame('Na banca', $schedule->description);
        $this->assertSame('Leva chaves', $schedule->internal_note);
        $this->assertSame([$friend->id], $schedule->schedule_users()->pluck('user_id')->all());
    }

    public function test_a_schedule_moves_onto_a_slot_others_booked_but_not_a_full_one(): void
    {
        [$morning, $afternoon] = [$this->slot('09:00', '11:00'), $this->slot('15:00', '17:00', capacity: 2)];
        $mine = $this->bookedBy($this->staff, $morning);
        $this->bookedBy($this->volunteer(), $afternoon);

        // someone else is on it, and there is room: fine
        Livewire::test(EditSchedule::class, ['record' => $mine->getRouteKey()])
            ->fillForm(['schedule_type_slot_id' => $afternoon->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($afternoon->id, $mine->fresh()->schedule_type_slot_id);
        $this->assertSame(2, Schedule::where('schedule_type_slot_id', $afternoon->id)->count());

        // now full: a third schedule can't move onto it, on any path
        $third = $this->bookedBy($this->volunteer(), $morning);
        $third->fill(['schedule_type_slot_id' => $afternoon->id, 'start' => $afternoon->start, 'end' => $afternoon->end]);
        try {
            $third->save();
            $this->fail('Moved onto a full slot');
        } catch (\Illuminate\Validation\ValidationException | \Filament\Support\Exceptions\Halt) {
            // refused (after a Livewire request it is shown as a panel notification)
        }
        $this->assertSame($morning->id, $third->fresh()->schedule_type_slot_id);
    }

    public function test_the_calendar_moves_the_schedule_to_another_slot(): void
    {
        [$morning, $afternoon] = [$this->slot('09:00', '11:00'), $this->slot('15:00', '17:00')];
        $schedule = $this->bookedBy($this->staff, $morning);

        Livewire::test(CalendarWidget::class)
            ->call('onEventClick', ['id' => $schedule->id])
            ->set('mountedActions.0.data.schedule_type_slot_id', $afternoon->id)
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertSame($afternoon->id, $schedule->fresh()->schedule_type_slot_id);
        $this->assertTrue($schedule->fresh()->start->equalTo($afternoon->start));
    }

    public function test_a_new_booking_keeps_its_participants_description_and_note(): void
    {
        $slot = $this->slot('09:00', '11:00');
        $friend = $this->volunteer();

        Livewire::test(CreateSchedule::class)
            ->fillForm(['schedule_type_id' => $this->type->id])
            ->assertFormFieldIsVisible('schedules')
            ->fillForm([
                'schedule_type_id' => $this->type->id,
                'schedule_type_slot_id' => $slot->id,
                'description' => 'Na banca',
                'internal_note' => 'Leva chaves',
                'schedules' => [['user_id' => $friend->id]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = Schedule::sole();
        $this->assertSame($this->staff->id, $schedule->user_id);
        $this->assertSame($slot->id, $schedule->schedule_type_slot_id);
        $this->assertSame('Na banca', $schedule->description);
        $this->assertSame('Leva chaves', $schedule->internal_note);
        $this->assertSame([$friend->id], $schedule->schedule_users()->pluck('user_id')->all());
    }

    public function test_booking_a_slot_others_are_on_gives_a_schedule_of_its_own(): void
    {
        $slot = $this->slot('09:00', '11:00');
        $theirs = $this->bookedBy($this->volunteer(), $slot);

        $person = $this->volunteer();
        Livewire::test(CreateSchedule::class)
            ->fillForm(['schedule_type_id' => $this->type->id, 'schedule_type_slot_id' => $slot->id])
            ->assertFormFieldIsVisible('schedules')
            ->assertFormFieldIsVisible('description')
            ->fillForm(['schedule_type_id' => $this->type->id, 'schedule_type_slot_id' => $slot->id, 'user_id' => $person->id, 'description' => 'Na banca'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2, Schedule::count());
        $this->assertSame(0, $theirs->schedule_users()->count());
        $new = Schedule::where('user_id', $person->id)->sole();
        $this->assertSame($slot->id, $new->schedule_type_slot_id);
        $this->assertSame('Na banca', $new->description);
        $this->assertSame(ScheduleStatus::Pending, $new->status);
    }

    public function test_participants_stay_within_the_slots_maximum(): void
    {
        $slot = $this->slot('09:00', '11:00', capacity: 2);
        $schedule = $this->bookedBy($this->staff, $slot);

        Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
            ->fillForm(['schedules' => [['user_id' => $this->volunteer()->id], ['user_id' => $this->volunteer()->id]]])
            ->call('save')
            ->assertHasFormErrors(['schedules']);

        $this->assertSame(0, $schedule->schedule_users()->count());
    }
}
