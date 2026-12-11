<?php

namespace Tests\Feature\Security;

use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Resources\Schedules\Pages\ViewSchedule;
use App\Filament\Resources\Schedules\RelationManagers\CancelledParticipantsRelationManager;
use App\Livewire\CalendarWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Services\ScheduleParticipation;
use App\Services\ScheduleSlots;
use App\Services\ScheduleTypeRules;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 7, the admin panel's paths onto a slot (shift):
 * - moving a schedule to another slot (Edit page, calendar modal) saves inside a transaction with
 *   the slot locked, so two moves onto its last place at once are checked one after the other
 *   (as the API: CreateHandler, UpdateHandler, ScheduleParticipation::join);
 * - restoring a cancelled participant checks the slot's room at all (it did not), with the slot
 *   locked.
 */
class PanelSlotCapacityTest extends TestCase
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

    private function slot(string $from, string $to, ?int $capacity = null): ScheduleTypeSlot
    {
        $day = now()->addDays(3)->format('Y-m-d');

        return $this->type->slots()->create(['start' => "$day $from", 'end' => "$day $to", 'capacity' => $capacity]);
    }

    /**
     * When the schedule is saved: whether it is inside a transaction (beyond the test's own) that
     * already read the given slot to lock it. SQLite has no FOR UPDATE, so the lock shows as that
     * read of the slot, in the same transaction, before the save.
     */
    private function watchSave(Schedule $schedule, ScheduleTypeSlot $slot): \ArrayObject
    {
        $seen = new \ArrayObject(['locked' => false, 'saved_in_transaction' => null]);
        $baseLevel = DB::transactionLevel();

        DB::listen(function ($query) use ($seen, $slot, $baseLevel) {
            if (DB::transactionLevel() > $baseLevel && str_contains($query->sql, 'schedule_type_slots')
                && in_array($slot->id, $query->bindings, false) && ! str_contains($query->sql, 'insert')) {
                $seen['locked'] = true;
            }
        });
        Schedule::saving(function (Schedule $saving) use ($schedule, $seen, $baseLevel) {
            if ($saving->id === $schedule->id) {
                $seen['saved_in_transaction'] = DB::transactionLevel() > $baseLevel && $seen['locked'];
            }
        });

        return $seen;
    }

    public function test_the_edit_page_moves_onto_a_slot_with_it_locked(): void
    {
        [$morning, $afternoon] = [$this->slot('09:00', '11:00'), $this->slot('15:00', '17:00', capacity: 3)];
        $schedule = ScheduleSlots::take($this->staff, $morning);
        $seen = $this->watchSave($schedule, $afternoon);

        Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
            ->fillForm(['schedule_type_slot_id' => $afternoon->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($afternoon->id, $schedule->fresh()->schedule_type_slot_id);
        $this->assertTrue($seen['saved_in_transaction'], 'saved without the slot locked');
    }

    public function test_the_calendar_moves_onto_a_slot_with_it_locked(): void
    {
        [$morning, $afternoon] = [$this->slot('09:00', '11:00'), $this->slot('15:00', '17:00', capacity: 3)];
        $schedule = ScheduleSlots::take($this->staff, $morning);
        $seen = $this->watchSave($schedule, $afternoon);

        Livewire::test(CalendarWidget::class)
            ->call('onEventClick', ['id' => $schedule->id])
            ->set('mountedActions.0.data.schedule_type_slot_id', $afternoon->id)
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertSame($afternoon->id, $schedule->fresh()->schedule_type_slot_id);
        $this->assertTrue($seen['saved_in_transaction'], 'saved without the slot locked');
    }

    /** A slot for 2: the owner, plus one who joined; one more who cancelled earlier. */
    private function fullSlotWithACancelledParticipant(): array
    {
        $slot = $this->slot('09:00', '11:00', capacity: 2);
        $owner = $this->userWith('voluntario', self::VOLUNTEER);
        $schedule = ScheduleSlots::take($owner, $slot);

        $maria = $this->userWith('voluntario', self::VOLUNTEER);
        ScheduleParticipation::join($maria, $schedule);
        ScheduleParticipation::leave($maria, $schedule);
        ScheduleParticipation::join($this->userWith('voluntario', self::VOLUNTEER), $schedule);

        $cancelled = ScheduleUser::onlyTrashed()->where('schedule_id', $schedule->id)->where('user_id', $maria->id)->firstOrFail();
        $this->assertTrue($slot->fresh()->isFull());

        return [$slot, $schedule, $cancelled];
    }

    public function test_restoring_a_participant_onto_a_full_slot_is_refused(): void
    {
        [$slot, $schedule, $cancelled] = $this->fullSlotWithACancelledParticipant();

        try {
            ScheduleParticipation::restore($cancelled);
            $this->fail('restored onto a full slot');
        } catch (ValidationException $e) {
            $this->assertSame(__('This slot is full.'), collect($e->errors())->flatten()->first());
        }

        $this->assertTrue($cancelled->fresh()->trashed());
        $this->assertSame(2, $slot->fresh()->peopleCount());
    }

    public function test_the_panel_restore_button_refuses_it_too(): void
    {
        [$slot, $schedule, $cancelled] = $this->fullSlotWithACancelledParticipant();

        Livewire::test(CancelledParticipantsRelationManager::class, ['ownerRecord' => $schedule, 'pageClass' => ViewSchedule::class])
            ->callAction(TestAction::make('restoreParticipant')->table($cancelled))
            ->assertNotified(__('This slot is full.'));

        $this->assertTrue($cancelled->fresh()->trashed());
        $this->assertSame(2, $slot->fresh()->peopleCount());
    }

    public function test_restoring_still_works_while_there_is_room(): void
    {
        [$slot, $schedule, $cancelled] = $this->fullSlotWithACancelledParticipant();
        $slot->update(['capacity' => 3]);

        ScheduleParticipation::restore($cancelled);

        $this->assertFalse($cancelled->fresh()->trashed());
        $this->assertSame(3, $slot->fresh()->peopleCount());
    }
}
