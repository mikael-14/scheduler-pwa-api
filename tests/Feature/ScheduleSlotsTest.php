<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use App\Services\ScheduleTypeRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Shift slots (ScheduleSlots): a type with `uses_slots` only takes schedules on its slots; the
 * each person books their own schedule on a slot, up to its maximum of people (all its schedules).
 */
class ScheduleSlotsTest extends TestCase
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
        ScheduleTypeRules::flush();
    }

    private function volunteer(string $name): User
    {
        foreach (self::VOLUNTEER as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'voluntario', 'guard_name' => 'web'])->syncPermissions(self::VOLUNTEER);

        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => $name]);
        $user->assignRole('voluntario');

        return $user;
    }

    private function shiftType(): ScheduleType
    {
        return ScheduleType::create([
            'name' => 'Feira', 'color' => '#aa3300', 'status' => true, 'range' => true, 'all_day' => false,
            'primary' => false, 'uses_slots' => true,
        ]);
    }

    private function slot(ScheduleType $type, string $from = '09:00', string $to = '11:00', ?int $capacity = null, int $daysAhead = 3): ScheduleTypeSlot
    {
        $day = now()->addDays($daysAhead)->format('Y-m-d');

        return $type->slots()->create([
            'start' => "$day $from", 'end' => "$day $to", 'capacity' => $capacity, 'comment' => 'Trazer colete',
        ]);
    }

    private function take(User $user, ScheduleTypeSlot $slot)
    {
        Sanctum::actingAs($user);

        return $this->postJson(self::URL . "/slots/{$slot->id}");
    }

    public function test_each_person_books_their_own_schedule_on_the_slot(): void
    {
        $slot = $this->slot($this->shiftType(), capacity: 3);
        [$olga, $rui] = [$this->volunteer('Olga'), $this->volunteer('Rui')];

        $first = $this->take($olga, $slot)->assertOk();
        $schedule = Schedule::sole();
        $this->assertSame($olga->id, $schedule->user_id);
        $this->assertSame($slot->id, $schedule->schedule_type_slot_id);
        $this->assertTrue($schedule->start->equalTo($slot->start));
        $this->assertTrue($schedule->end->equalTo($slot->end));
        $this->assertSame(ScheduleStatus::Pending, $schedule->status);
        $first->assertJsonPath('data.slot.comment', 'Trazer colete')->assertJsonPath('data.slot.people', 1);

        // Rui: a schedule of his own, decided on its own; the slot counts both
        $second = $this->take($rui, $slot)->assertOk()->assertJsonPath('data.slot.people', 2);
        $this->assertNotSame($schedule->id, $second->json('data.id'));
        $this->assertSame(2, Schedule::count());
        $this->assertSame($rui->id, Schedule::find($second->json('data.id'))->user_id);
        $this->assertSame(0, $schedule->schedule_users()->count());

        // not twice
        $this->take($rui, $slot)->assertStatus(422)->assertJsonValidationErrors('slot');
    }

    public function test_a_full_slot_cannot_be_booked_nor_joined(): void
    {
        $slot = $this->slot($this->shiftType(), capacity: 2);
        $this->take($olga = $this->volunteer('Olga'), $slot)->assertOk();
        $this->take($this->volunteer('Rui'), $slot)->assertOk();

        $late = $this->volunteer('Teresa');
        $this->take($late, $slot)->assertStatus(422)->assertJsonPath('errors.slot.0', __('This slot is full.'));

        // nor by joining someone's schedule on it
        $olgas = Schedule::where('user_id', $olga->id)->sole();
        Sanctum::actingAs($late);
        $this->getJson(self::URL . "/{$olgas->id}")->assertJsonPath('data.can.join', false);
        $this->postJson(self::URL . "/{$olgas->id}/participation")->assertStatus(422);

        $this->getJson(self::URL . "/slots?schedule_type_id={$slot->schedule_type_id}")
            ->assertOk()
            ->assertJsonPath('data.0.people', 2)
            ->assertJsonPath('data.0.full', true)
            ->assertJsonPath('data.0.mine', false)
            ->assertJsonPath('data.0.schedule_id', null);
    }

    public function test_people_book_several_slots_and_move_between_them(): void
    {
        $type = $this->shiftType();
        $morning = $this->slot($type, '09:00', '11:00');
        $noon = $this->slot($type, '11:00', '13:00');
        $evening = $this->slot($type, '17:00', '19:00', capacity: 1);
        $olga = $this->volunteer('Olga');

        $this->take($olga, $morning)->assertOk();
        $this->take($olga, $noon)->assertOk();
        $this->assertSame(2, Schedule::where('user_id', $olga->id)->count());
        $schedule = Schedule::where('schedule_type_slot_id', $morning->id)->sole();

        // not onto a slot she is already on
        Sanctum::actingAs($olga);
        $this->putJson(self::URL . "/{$schedule->id}", ['schedule_type_id' => $type->id, 'schedule_type_slot_id' => $noon->id])
            ->assertStatus(422)->assertJsonValidationErrors('schedule_type_slot_id');

        // nor onto a full one
        $this->take($this->volunteer('Rui'), $evening)->assertOk();
        Sanctum::actingAs($olga);
        $this->putJson(self::URL . "/{$schedule->id}", ['schedule_type_id' => $type->id, 'schedule_type_slot_id' => $evening->id])
            ->assertStatus(422)->assertJsonValidationErrors('schedule_type_slot_id');

        // a slot with room: it takes its times
        $evening->update(['capacity' => null]);
        $this->putJson(self::URL . "/{$schedule->id}", ['schedule_type_id' => $type->id, 'schedule_type_slot_id' => $evening->id])
            ->assertOk();
        $schedule->refresh();
        $this->assertSame($evening->id, $schedule->schedule_type_slot_id);
        $this->assertTrue($schedule->start->equalTo($evening->start));
        $this->assertTrue($schedule->end->equalTo($evening->end));
    }

    public function test_the_owner_cancels_their_own_booking_and_frees_the_place(): void
    {
        $slot = $this->slot($this->shiftType(), capacity: 1);
        $olga = $this->volunteer('Olga');
        $this->take($olga, $slot)->assertOk();
        $schedule = Schedule::sole();

        Sanctum::actingAs($olga);
        $this->getJson(self::URL . "/{$schedule->id}")->assertJsonPath('data.can.leave', false)->assertJsonPath('data.can.cancel', true);

        $schedule->update(['status' => ScheduleStatus::Cancelled]);
        $this->take($this->volunteer('Rui'), $slot)->assertOk();
        $this->assertSame(2, Schedule::count());
    }

    public function test_the_app_books_a_slot_with_the_whole_form(): void
    {
        $slot = $this->slot($this->shiftType(), capacity: 2);
        [$olga, $rui] = [$this->volunteer('Olga'), $this->volunteer('Rui')];
        Sanctum::actingAs($olga);

        // the slot's times, whatever is sent; participants and description as on any schedule
        $this->postJson(self::URL, [
            'schedule_type_id' => $slot->schedule_type_id,
            'schedule_type_slot_id' => $slot->id,
            'description' => 'Na banca',
            'schedule_users' => [['user_id' => $rui->id]],
        ])->assertOk()->assertJsonPath('data.slot.people', 2);

        $schedule = Schedule::sole();
        $this->assertSame($olga->id, $schedule->user_id);
        $this->assertSame($slot->id, $schedule->schedule_type_slot_id);
        $this->assertTrue($schedule->start->equalTo($slot->start));
        $this->assertTrue($schedule->end->equalTo($slot->end));
        $this->assertSame('Na banca', $schedule->description);
        $this->assertSame(ScheduleStatus::Pending, $schedule->status);
        $this->assertSame([$rui->id], $schedule->schedule_users()->pluck('user_id')->all());

        // full now: nobody else, nor more participants than it takes
        $teresa = $this->volunteer('Teresa');
        Sanctum::actingAs($teresa);
        $this->postJson(self::URL, ['schedule_type_id' => $slot->schedule_type_id, 'schedule_type_slot_id' => $slot->id])
            ->assertStatus(422)->assertJsonValidationErrors('schedule_type_slot_id');

        $slot->update(['capacity' => 3]);
        $this->postJson(self::URL, [
            'schedule_type_id' => $slot->schedule_type_id,
            'schedule_type_slot_id' => $slot->id,
            'schedule_users' => [['user_id' => $this->volunteer('Ana')->id]],
        ])->assertStatus(422)->assertJsonValidationErrors('schedule_users');
        $this->assertSame(1, Schedule::count());
    }

    /**
     * "This slot is full" is found after the schedule and its first participants are saved, inside
     * the transaction: what they would have triggered (AppNotification: ShouldQueueAfterCommit) is
     * dropped with the rollback. Real sending here (sync queue, array mailer), nothing faked.
     */
    public function test_a_booking_refused_because_the_slot_is_full_tells_nobody(): void
    {
        $slot = $this->slot($this->shiftType(), capacity: 3);
        $approver = User::factory()->create(['approved_at' => now(), 'status' => true, 'email_notification' => true]);
        foreach (static::onEveryType(['approve_schedule']) as $permission) {
            $approver->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        [$olga, $rui, $ana, $teresa] = [$this->volunteer('Olga'), $this->volunteer('Rui'), $this->volunteer('Ana'), $this->volunteer('Teresa')];
        $ana->update(['email_notification' => true]);
        $mails = fn() => app('mailer')->getSymfonyTransport()->messages()->count();
        $told = fn() => \Illuminate\Notifications\DatabaseNotification::count();
        $logged = fn() => \App\Models\NotificationLog::count();

        // control: a booking that goes through does tell people (so the test can see a leak)
        Sanctum::actingAs($olga);
        $this->postJson(self::URL, [
            'schedule_type_id' => $slot->schedule_type_id, 'schedule_type_slot_id' => $slot->id,
            'schedule_users' => [['user_id' => $rui->id]],
        ])->assertOk();
        $this->assertGreaterThan(0, $told(), 'a successful booking should notify someone');
        [$toldBefore, $mailsBefore, $loggedBefore] = [$told(), $mails(), $logged()];
        // (Ana already has the "all notifications" feed of that booking)
        $anaBefore = $ana->notifications()->count();

        // 2 of 3 places taken: Teresa with Ana would make 4
        Sanctum::actingAs($teresa);
        $this->postJson(self::URL, [
            'schedule_type_id' => $slot->schedule_type_id, 'schedule_type_slot_id' => $slot->id,
            'schedule_users' => [['user_id' => $ana->id]],
        ])->assertStatus(422)->assertJsonValidationErrors('schedule_users');

        $this->assertSame(1, Schedule::count());
        $this->assertSame($toldBefore, $told(), 'in-app notifications for a schedule that was never saved');
        $this->assertSame($mailsBefore, $mails(), 'emails for a schedule that was never saved');
        $this->assertSame($loggedBefore, $logged(), 'delivery log entries for a schedule that was never saved');
        $this->assertSame($anaBefore, $ana->notifications()->count());
    }

    public function test_someone_who_only_joins_does_not_book_a_slot(): void
    {
        $this->take($this->externo(), $this->slot($this->shiftType()))->assertStatus(422);
        $this->assertSame(0, Schedule::count());
    }

    public function test_a_type_with_slots_takes_no_other_hours(): void
    {
        $type = $this->shiftType();
        $slot = $this->slot($type);
        $other = $this->slot(ScheduleType::create(['name' => 'Outra', 'status' => true, 'range' => true, 'uses_slots' => true]));
        Sanctum::actingAs($olga = $this->volunteer('Olga'));
        $day = now()->addDays(3)->format('Y-m-d');

        // free hours
        $this->postJson(self::URL, ['schedule_type_id' => $type->id, 'start' => "$day 09:00", 'end' => "$day 11:00"])
            ->assertStatus(422)->assertJsonValidationErrors('schedule_type_slot_id');

        // booked on its slot, then moved off it
        $this->take($olga, $slot)->assertOk();
        $schedule = Schedule::sole();
        $this->putJson(self::URL . "/{$schedule->id}", [
            'schedule_type_id' => $type->id, 'start' => "$day 10:00", 'end' => "$day 12:00",
        ])->assertStatus(422)->assertJsonValidationErrors('start');

        // another type's slot
        $schedule->schedule_type_slot_id = $other->id;
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $schedule->save();
    }

    private function externo(): User
    {
        $permissions = ['view_any_schedule', 'view_schedule', 'participate_schedule', 'cancel_participation_schedule'];
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'externo', 'guard_name' => 'web'])->syncPermissions($permissions);

        $user = User::factory()->create(['approved_at' => now(), 'status' => true, 'name' => 'Xavier Externo']);
        $user->assignRole('externo');

        return $user;
    }

    public function test_a_slot_that_started_cannot_be_taken(): void
    {
        $type = $this->shiftType();
        $slot = $type->slots()->create(['start' => now()->subHour(), 'end' => now()->addHour()]);

        $this->take($this->volunteer('Olga'), $slot)->assertStatus(422)->assertJsonPath('errors.slot.0', __('This slot has already started.'));
    }

    public function test_the_form_options_tell_which_types_use_slots(): void
    {
        $type = $this->shiftType();
        Sanctum::actingAs($this->volunteer('Olga'));

        $types = collect($this->getJson(self::URL . '/form-options')->assertOk()->json('data.types'));
        $this->assertTrue($types->firstWhere('id', $type->id)['uses_slots']);
    }

    public function test_the_admin_panel_books_each_person_their_own_schedule(): void
    {
        \Filament\Facades\Filament::setCurrentPanel('admin');
        $type = $this->shiftType();
        $slot = $this->slot($type);

        foreach ([$olga = $this->volunteer('Olga'), $rui = $this->volunteer('Rui')] as $person) {
            $this->actingAs($person, 'web');
            \Livewire\Livewire::test(\App\Filament\Resources\Schedules\Pages\CreateSchedule::class)
                ->fillForm(['schedule_type_id' => $type->id])
                ->assertFormFieldVisible('schedule_type_slot_id')
                ->fillForm(['schedule_type_id' => $type->id, 'schedule_type_slot_id' => $slot->id, 'description' => 'Na banca'])
                ->call('create')
                ->assertHasNoFormErrors();
        }

        $this->assertEqualsCanonicalizing([$olga->id, $rui->id], Schedule::pluck('user_id')->all());
        foreach (Schedule::all() as $schedule) {
            $this->assertSame('Na banca', $schedule->description);
            $this->assertTrue($schedule->start->equalTo($slot->start));
            $this->assertSame(0, $schedule->schedule_users()->count());
        }
    }

    public function test_slots_are_listed_with_the_people_on_them(): void
    {
        $type = $this->shiftType();
        $mine = $this->slot($type, '09:00', '11:00', capacity: 4);
        $this->slot($type, '11:00', '13:00');
        $this->slot($type, '08:00', '09:00', daysAhead: -2); // over: not listed
        $olga = $this->volunteer('Olga');
        $this->take($olga, $mine)->assertOk();

        $this->getJson(self::URL . "/slots?schedule_type_id={$type->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.mine', true)
            ->assertJsonPath('data.0.people', 1)
            ->assertJsonPath('data.0.capacity', 4)
            ->assertJsonPath('data.0.comment', 'Trazer colete')
            ->assertJsonPath('data.1.people', 0)
            ->assertJsonPath('data.1.schedule_id', null)
            ->assertJsonPath('data.1.problem', null);
    }
}
