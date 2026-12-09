<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Livewire\CalendarWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\ScheduleTypeRules;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The calendar's create / edit popups start with what the Create / Edit pages show. */
class CalendarFormFillTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        ScheduleTypeRules::flush();
        Filament::setCurrentPanel('admin');

        $role = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        foreach (static::onEveryType(['view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule', 'update_any_schedule']) as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
        $this->admin = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->admin->assignRole($role);
        $this->actingAs($this->admin);
    }

    private function shiftType(): ScheduleType
    {
        return ScheduleType::create([
            'name' => 'Feira', 'color' => '#aa3300', 'status' => true, 'range' => true, 'all_day' => false,
            'primary' => false, 'uses_slots' => true,
        ]);
    }

    public function test_editing_a_slot_schedule_shows_its_slot(): void
    {
        $type = $this->shiftType();
        $day = now()->addDays(3)->format('Y-m-d');
        $slot = $type->slots()->create(['start' => "$day 09:00", 'end' => "$day 11:00"]);
        $schedule = Schedule::withoutEvents(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'schedule_type_slot_id' => $slot->id, 'user_id' => $this->admin->id,
            'status' => ScheduleStatus::Pending, 'start' => $slot->start, 'end' => $slot->end,
        ]));

        Livewire::test(CalendarWidget::class)
            ->call('onEventClick', ['id' => $schedule->id])
            ->assertSet('mountedActions.0.data.schedule_type_slot_id', $slot->id)
            ->set('mountedActions.0.data.description', 'Na banca')
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertSame('Na banca', $schedule->fresh()->description);
        $this->assertSame($slot->id, $schedule->fresh()->schedule_type_slot_id);
    }

    public function test_creating_starts_with_the_forms_defaults(): void
    {
        Livewire::test(CalendarWidget::class)
            ->mountAction('create')
            ->assertSet('mountedActions.0.data.user_id', $this->admin->id)
            ->assertSet('mountedActions.0.data.status', ScheduleStatus::Pending->value)
            ->assertSet('mountedActions.0.data.schedules', []);
    }

    public function test_creating_on_a_types_page_picks_that_type(): void
    {
        $type = $this->shiftType();

        Livewire::test(CalendarWidget::class, ['record' => $type])
            ->mountAction('create')
            ->assertSet('mountedActions.0.data.schedule_type_id', $type->id)
            ->assertSet('mountedActions.0.data.user_id', $this->admin->id);
    }
}
