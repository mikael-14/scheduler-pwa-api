<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\DayMessage;
use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\ScheduleType;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\DayMessagePosted;
use App\Notifications\DayPinsPosted;
use App\Notifications\DayReportPosted;
use App\Notifications\MentionedYou;
use App\Notifications\ScheduleMessagePosted;
use App\Services\DayBoard;
use App\Services\ScheduleMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The day board of a type with shared_day_messages (DayBoard): its messages, its pins (told
 * to the confirmed people now and to anyone confirmed later, once), "Got it", and @mentions in
 * every thread.
 */
class DayBoardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/schedules';

    private const VOLUNTEER = [
        'view_any_schedule', 'view_schedule', 'create_schedule', 'update_schedule',
        'participate_schedule', 'cancel_participation_schedule',
    ];

    private ScheduleType $shelter;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['schedule_messages.edit_minutes' => 15, 'schedule_messages.pin_max_days' => 31]);

        $this->shelter = ScheduleType::create([
            'name' => 'Abrigo', 'color' => '#112233', 'status' => true, 'range' => true,
            'all_day' => false, 'primary' => false, 'shared_day_messages' => true,
        ]);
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
            ...self::VOLUNTEER, 'view_inactive_schedule', 'update_any_schedule', 'approve_schedule', 'update_status_schedule',
        ], 'Ana Admin');
    }

    private function day(int $fromToday): string
    {
        return now()->addDays($fromToday)->toDateString();
    }

    private function schedule(User $owner, ScheduleStatus $status, int $fromToday = 1, ?ScheduleType $type = null): Schedule
    {
        $start = now()->addDays($fromToday)->setTime(10, 0);
        $schedule = new Schedule([
            'schedule_type_id' => ($type ?? $this->shelter)->id, 'user_id' => $owner->id, 'status' => $status,
            'start' => $start, 'end' => $start->copy()->addHours(2),
        ]);
        $schedule->saveQuietly();

        return $schedule;
    }

    private function participant(Schedule $schedule, User $user): ScheduleUser
    {
        return ScheduleUser::withoutEvents(fn() => ScheduleUser::create([
            'schedule_id' => $schedule->id, 'user_id' => $user->id, 'status' => $schedule->status,
        ]));
    }

    /** Post on a board (as whoever is signed in) and return the message's id. */
    private function postOn(int $fromToday, array $data): int
    {
        return (int) $this->postJson($this->board($fromToday) . '/messages', $data)->assertCreated()->json('data.id');
    }

    private function pinUrl(int $fromToday, int $id): string
    {
        return $this->board($fromToday) . "/messages/{$id}/pin";
    }

    /** A schedule of today that has started already (from midnight). */
    private function startedToday(User $owner): Schedule
    {
        $schedule = new Schedule([
            'schedule_type_id' => $this->shelter->id, 'user_id' => $owner->id, 'status' => ScheduleStatus::Approved,
            'start' => now()->startOfDay(), 'end' => now()->endOfDay()->subMinute(),
        ]);
        $schedule->saveQuietly();

        return $schedule;
    }

    private function board(int $fromToday = 1): string
    {
        return self::URL . "/board/{$this->shelter->id}/" . $this->day($fromToday);
    }

    public function test_a_type_without_a_shared_board_has_none(): void
    {
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        Sanctum::actingAs($this->volunteer('Rui'));

        $this->getJson(self::URL . "/board/{$walks->id}/" . $this->day(1))->assertNotFound();
        $this->getJson(self::URL . "/board/{$this->shelter->id}/2026-02-31")->assertNotFound();
        $this->getJson($this->board())->assertOk()
            ->assertJsonPath('data.type.name', 'Abrigo')
            ->assertJsonPath('data.date', $this->day(1));
    }

    public function test_schedules_of_a_shared_type_say_where_their_board_is(): void
    {
        $owner = $this->volunteer('Olga');
        $schedule = $this->schedule($owner, ScheduleStatus::Approved, 2);
        Sanctum::actingAs($owner);

        $this->getJson(self::URL . "/{$schedule->id}")
            ->assertOk()
            ->assertJsonPath('data.day_board.type_id', $this->shelter->id)
            ->assertJsonPath('data.day_board.date', $this->day(2));
    }

    public function test_a_day_message_tells_the_people_on_that_days_schedules(): void
    {
        $olga = $this->volunteer('Olga');
        $maria = $this->volunteer('Maria');
        $pedro = $this->volunteer('Pedro');
        $other = $this->volunteer('Outro dia');
        $rejected = $this->volunteer('Rejeitado');
        $author = $this->volunteer('Rui');

        $approved = $this->schedule($olga, ScheduleStatus::Approved);
        $this->participant($approved, $maria);
        $this->schedule($pedro, ScheduleStatus::Pending);
        $this->schedule($other, ScheduleStatus::Approved, 2);
        $this->schedule($rejected, ScheduleStatus::Rejected);

        Sanctum::actingAs($author);
        $this->postJson($this->board() . '/messages', ['body' => "  Levo mantas.\r\n "])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Levo mantas.')
            ->assertJsonPath('data.scope', 'day');

        Notification::assertSentTo([$olga, $maria, $pedro], DayMessagePosted::class);
        Notification::assertNotSentTo([$other, $rejected, $author], DayMessagePosted::class);

        $this->getJson($this->board())->assertOk()->assertJsonCount(1, 'data.messages');
        $this->getJson(self::URL . "/board/{$this->shelter->id}/" . $this->day(2))->assertJsonCount(0, 'data.messages');
    }

    public function test_a_pin_goes_to_the_confirmed_people_now_and_to_anyone_confirmed_later_once(): void
    {
        $admin = $this->admin();
        $confirmed = $this->volunteer('Confirmada');
        $waiting = $this->volunteer('À espera');
        $joiner = $this->volunteer('Entra depois');
        $author = $this->volunteer('Rui');

        $this->schedule($confirmed, ScheduleStatus::Approved);
        $pending = $this->schedule($waiting, ScheduleStatus::Pending);

        Sanctum::actingAs($author);
        $data = $this->postJson($this->board() . '/messages', ['body' => 'O Bolt toma o remédio às 18:00', 'pinned' => true])
            ->assertCreated()->json('data');

        // pinned on its own day
        $this->assertSame($this->day(1), $data['pinned_until']);

        // the confirmed get it as a pin, the pending as an ordinary message (once each)
        Notification::assertSentTo($confirmed, DayPinsPosted::class);
        Notification::assertNotSentTo($confirmed, DayMessagePosted::class);
        Notification::assertSentTo($waiting, DayMessagePosted::class);
        Notification::assertNotSentTo([$waiting, $author], DayPinsPosted::class);

        // approved later: told then
        Sanctum::actingAs($admin);
        $this->postJson(self::URL . "/{$pending->id}/approve", [])->assertSuccessful();
        Notification::assertSentTo($waiting, DayPinsPosted::class);

        // joining an approved schedule: told on joining, once
        Sanctum::actingAs($joiner);
        $this->postJson(self::URL . "/{$pending->id}/participation", [])->assertSuccessful();
        Notification::assertSentToTimes($joiner, DayPinsPosted::class, 1);

        // a change to the schedule while approved does not tell anyone twice
        Sanctum::actingAs($admin);
        $pending->refresh()->update(['end' => $pending->end->copy()->addHour()]);
        Notification::assertSentToTimes($waiting, DayPinsPosted::class, 1);
        Notification::assertSentToTimes($confirmed, DayPinsPosted::class, 1);
    }

    public function test_a_pin_stays_on_top_until_its_last_day_and_is_validated(): void
    {
        $author = $this->volunteer('Rui');
        $later = $this->volunteer('Vai depois');
        $this->schedule($later, ScheduleStatus::Approved, 3);
        Sanctum::actingAs($author);

        // a past day cannot be pinned; a report is never pinned
        $this->postJson($this->board(-1) . '/messages', ['body' => 'x', 'pinned' => true])->assertUnprocessable()->assertJsonValidationErrors('pinned');
        $this->postJson($this->board(1) . '/messages', ['body' => 'x', 'pinned' => true, 'report' => true])->assertUnprocessable()->assertJsonValidationErrors('report');

        $id = $this->postOn(1, ['body' => 'Portão avariado', 'pinned' => true]);
        $this->getJson($this->board(1))->assertJsonCount(1, 'data.pins')->assertJsonPath('data.pins.0.id', $id);
        $this->getJson($this->board(2))->assertJsonCount(0, 'data.pins');
        Notification::assertNotSentTo($later, DayPinsPosted::class);

        // not before its day, not past the longest pin, not without saying until when
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(0)])->assertUnprocessable()->assertJsonValidationErrors('pinned_until');
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(40)])->assertUnprocessable()->assertJsonValidationErrors('pinned_until');
        $this->postJson($this->pinUrl(1, $id), [])->assertUnprocessable()->assertJsonValidationErrors('pinned_until');

        // for more days: on top of each, and whoever is confirmed for a new day is told, once
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(3)])->assertOk()->assertJsonPath('data.pinned_until', $this->day(3));
        $this->getJson($this->board(3))->assertJsonCount(1, 'data.pins');
        $this->getJson($this->board(4))->assertJsonCount(0, 'data.pins');
        // only on its own day's thread
        $this->getJson($this->board(3))->assertJsonCount(0, 'data.messages');
        Notification::assertSentToTimes($later, DayPinsPosted::class, 1);
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(3)])->assertOk();
        Notification::assertSentToTimes($later, DayPinsPosted::class, 1);

        // unpinned: an ordinary message again
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => null])->assertOk()->assertJsonPath('data.pinned_until', null);
        $this->getJson($this->board(1))->assertJsonCount(0, 'data.pins')->assertJsonCount(1, 'data.messages');
    }

    public function test_got_it_and_who_pins_or_unpins(): void
    {
        $author = $this->volunteer('Rui');
        $maria = $this->volunteer('Maria');
        $admin = $this->admin();

        Sanctum::actingAs($author);
        $id = $this->postOn(1, ['body' => 'Portão avariado', 'pinned' => true]);
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(2)])->assertOk();

        // "Got it" from any day it is on top of; not from a day it is not
        Sanctum::actingAs($maria);
        $this->postJson($this->board(2) . "/messages/{$id}/seen")->assertOk()
            ->assertJsonPath('data.seen', true)
            ->assertJsonPath('data.seen_by.0.name', 'Maria');
        $this->postJson($this->board(3) . "/messages/{$id}/seen")->assertNotFound();
        $this->getJson($this->board(1))->assertJsonPath('data.pins.0.can.pin', false);

        // someone else's: neither pin nor unpin
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => null])->assertForbidden();

        // staff of the type: unpin, and delete any
        Sanctum::actingAs($admin);
        $this->getJson($this->board(1))->assertJsonPath('data.pins.0.can.pin', true);
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => null])->assertOk();
        $this->deleteJson($this->board(1) . "/messages/{$id}")->assertOk();
        $this->assertSoftDeleted(DayMessage::class, ['id' => $id]);
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(1)])->assertNotFound();
    }

    public function test_a_day_report_tells_everyone_who_reads_the_board(): void
    {
        $olga = $this->volunteer('Olga');
        $rui = $this->volunteer('Rui');
        $tomorrow = $this->volunteer('Pedro amanhã');
        $notOnIt = $this->person('viewer', ['view_schedule'], 'Sem agenda');
        $this->startedToday($olga);
        $this->schedule($tomorrow, ScheduleStatus::Approved, 1);
        $this->schedule($rui, ScheduleStatus::Approved, 0)->forceFill(['start' => now()->addDay()->startOfDay()->subMinute()])->saveQuietly();

        // only someone whose schedule that day has started
        Sanctum::actingAs($rui);
        $this->getJson($this->board(0))->assertJsonPath('data.can.report', false);
        $this->postJson($this->board(0) . '/messages', ['body' => 'Correu bem', 'report' => true])->assertUnprocessable()->assertJsonValidationErrors('report');

        Sanctum::actingAs($olga);
        $this->getJson($this->board(0))->assertJsonPath('data.can.report', true);
        $data = $this->postJson($this->board(0) . '/messages', ['body' => 'Correu tudo bem. O Pikel estava estranho.', 'report' => true])
            ->assertCreated()->json('data');
        $this->assertSame('report', $data['kind']);
        $this->assertNull($data['pinned_until']);

        // everyone who reads the board, at once; not who cannot read it, not the author
        Notification::assertSentTo([$rui, $tomorrow], DayReportPosted::class);
        Notification::assertNotSentTo([$notOnIt, $olga], DayReportPosted::class);
        Notification::assertNotSentTo([$rui, $tomorrow], DayMessagePosted::class);

        // the next day's board shows it
        $this->getJson($this->board(1))
            ->assertJsonCount(1, 'data.previous_reports')
            ->assertJsonPath('data.previous_reports.0.body', 'Correu tudo bem. O Pikel estava estranho.');
        $this->getJson($this->board(2))->assertJsonCount(0, 'data.previous_reports');
    }

    public function test_the_board_says_who_is_on_that_day(): void
    {
        $olga = $this->volunteer('Olga');
        $maria = $this->volunteer('Maria');
        $rejected = $this->volunteer('Rejeitado');
        $schedule = $this->schedule($olga, ScheduleStatus::Approved);
        $this->participant($schedule, $maria);
        $this->schedule($rejected, ScheduleStatus::Rejected);

        Sanctum::actingAs($olga);
        $board = $this->getJson($this->board())->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['Olga', 'Maria'], array_column($board['people'], 'name'));
        $this->assertSame(31, $board['pin_max_days']);
        $this->assertFalse($board['can']['report']);
    }

    public function test_a_completed_shift_is_still_on_its_day_and_may_tell_how_it_went(): void
    {
        $olga = $this->volunteer('Olga');
        $maria = $this->volunteer('Maria');
        $left = $this->volunteer('Saiu');
        // yesterday's shift, closed by CompleteSchedules
        $schedule = $this->schedule($olga, ScheduleStatus::Completed, -1);
        $this->participant($schedule, $maria);
        $this->participant($schedule, $left)->update(['status' => ScheduleStatus::Cancelled]);

        Sanctum::actingAs($olga);
        $board = $this->getJson($this->board(-1))->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['Olga', 'Maria'], array_column($board['people'], 'name'));
        $this->assertTrue($board['can']['report']);
    }

    public function test_a_mention_reaches_someone_not_on_the_schedule_instead_of_the_usual_notice(): void
    {
        $owner = $this->volunteer('Olga');
        $maria = $this->volunteer('Maria');
        $coordinator = $this->volunteer('Carla Coordenadora');
        $author = $this->volunteer('Rui');
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $schedule = $this->schedule($owner, ScheduleStatus::Approved, 2, $walks);
        $this->participant($schedule, $maria);

        Sanctum::actingAs($author);
        // the name in the token is the person's own, whatever was typed; an unknown id is plain text
        $body = $this->postJson(self::URL . "/{$schedule->id}/messages", [
            'body' => "@[Chefe]({$coordinator->id}) e @[Olga]({$owner->id}), vejam isto. @[Ninguém](999999)",
        ])->assertCreated()->json('data.body');

        $this->assertSame("@[Carla Coordenadora]({$coordinator->id}) e @[Olga]({$owner->id}), vejam isto. @Ninguém", $body);

        Notification::assertSentTo([$coordinator, $owner], MentionedYou::class, function (MentionedYou $notification) use ($coordinator) {
            $stored = $notification->toDatabase($coordinator);

            return str_contains($stored['body'], '@Carla Coordenadora') && ! str_contains($stored['body'], '](');
        });
        Notification::assertNotSentTo($owner, ScheduleMessagePosted::class);
        Notification::assertSentTo($maria, ScheduleMessagePosted::class);
        Notification::assertNotSentTo($maria, MentionedYou::class);

        // an edit tells only the people it adds
        $message = ScheduleMessage::query()->latest('id')->first();
        $this->patchJson(self::URL . "/{$schedule->id}/messages/{$message->id}", [
            'body' => "@[Carla]({$coordinator->id}) @[Maria]({$maria->id})",
        ])->assertOk();

        Notification::assertSentToTimes($coordinator, MentionedYou::class, 1);
        Notification::assertSentToTimes($maria, MentionedYou::class, 1);
        $this->assertSame([$coordinator->id, $maria->id], $message->mentions()->orderBy('id')->pluck('user_id')->map(fn($id) => (int) $id)->all());
    }

    public function test_the_picker_offers_the_people_on_it_first(): void
    {
        $owner = $this->volunteer('Olga');
        $maria = $this->volunteer('Maria');
        $marta = $this->volunteer('Marta Fora');
        $inactive = $this->volunteer('Maria Inativa');
        $inactive->forceFill(['status' => false])->save();
        $author = $this->volunteer('Rui');
        $schedule = $this->schedule($owner, ScheduleStatus::Approved);
        $this->participant($schedule, $maria);

        Sanctum::actingAs($author);

        // without a search: the people on it
        $names = collect($this->getJson(self::URL . "/mentionable?schedule_id={$schedule->id}")->assertOk()->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Olga', 'Maria'], $names);

        $people = $this->getJson(self::URL . "/mentionable?schedule_id={$schedule->id}&q=Mar")->assertOk()->json('data');
        // on it first, then the others; never an inactive account
        $this->assertSame(['Maria', 'Marta Fora'], array_column($people, 'name'));
        $this->assertTrue($people[0]['here']);
        $this->assertSame("@[Maria]({$maria->id})", $people[0]['token']);

        // a board: the people on that day
        $board = $this->getJson(self::URL . "/mentionable?type_id={$this->shelter->id}&date=" . $this->day(1))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Olga', 'Maria'], array_column($board, 'name'));
        $this->assertNotContains($marta->id, array_column($board, 'id'));
    }

    public function test_the_admin_panel_pins_and_shows_the_day_board(): void
    {
        $admin = $this->admin();
        $confirmed = $this->volunteer('Olga');
        $this->schedule($confirmed, ScheduleStatus::Approved);
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $manager = \App\Filament\Resources\ScheduleTypes\RelationManagers\DayMessagesRelationManager::class;
        $page = \App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType::class;

        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel('admin');

        // a type without a shared board has no tab
        $this->assertFalse($manager::canViewForRecord($walks, $page));
        $this->assertTrue($manager::canViewForRecord($this->shelter, $page));

        \Livewire\Livewire::test($manager, ['ownerRecord' => $this->shelter, 'pageClass' => $page])
            ->mountTableAction('postDayMessage')
            ->setTableActionData(['date' => $this->day(1), 'body' => "@[Olga]({$confirmed->id}) traz a chave", 'pinned' => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $pin = DayMessage::query()->sole();
        $this->assertSame($this->day(1), $pin->pinned_until->toDateString());
        // mentioned: told once, as a mention
        Notification::assertSentTo($confirmed, MentionedYou::class);
        Notification::assertNotSentTo($confirmed, DayPinsPosted::class);

        \Livewire\Livewire::test($manager, ['ownerRecord' => $this->shelter, 'pageClass' => $page])
            ->assertCanSeeTableRecords([$pin])
            ->callTableAction('pinDayMessage', $pin, ['pinned_until' => $this->day(2)])
            ->assertHasNoTableActionErrors();
        $this->assertSame($this->day(2), $pin->refresh()->pinned_until->toDateString());

        \Livewire\Livewire::test($manager, ['ownerRecord' => $this->shelter, 'pageClass' => $page])
            ->callTableAction('deleteDayMessage', $pin);
        $this->assertSoftDeleted('day_messages', ['id' => $pin->id]);
    }

    public function test_the_admin_picker_searches_who_may_be_mentioned(): void
    {
        $admin = $this->admin();
        $owner = $this->volunteer('Olga');
        $this->volunteer('Olívia');
        $schedule = $this->schedule($owner, ScheduleStatus::Approved);

        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel('admin');

        $component = \Livewire\Livewire::test(\App\Filament\Resources\Schedules\RelationManagers\MessagesRelationManager::class, [
            'ownerRecord' => $schedule, 'pageClass' => \App\Filament\Resources\Schedules\Pages\ViewSchedule::class,
        ])->mountTableAction('postMessage');

        // what the picker calls (callSchemaComponentMethod) on the modal's field
        $instance = $component->instance();
        $field = $instance->getSchemaComponent($instance->getMountedActionSchemaName() . '.body');
        $this->assertInstanceOf(\App\Filament\Forms\Components\MentionTextarea::class, $field);

        $people = $field->getMentionResults('Ol');
        $this->assertSame(['Olga', 'Olívia'], array_column($people, 'name'));
        $this->assertSame("@[Olga]({$owner->id})", $people[0]['token']);
        $this->assertSame(['Olga'], array_column($field->getMentionResults(''), 'name'));
    }

    public function test_the_agenda_learns_which_days_have_pins(): void
    {
        $author = $this->volunteer('Rui');
        Sanctum::actingAs($author);
        $a = $this->postOn(1, ['body' => 'A', 'pinned' => true]);
        $this->postJson($this->pinUrl(1, $a), ['pinned_until' => $this->day(2)])->assertOk();
        $this->postOn(2, ['body' => 'B', 'pinned' => true]);
        $this->postOn(3, ['body' => 'Não fixada']);

        $data = $this->getJson(self::URL . '/board-days?from=' . $this->day(0) . '&to=' . $this->day(6))->assertOk()->json('data');

        $this->assertSame([['id' => $this->shelter->id, 'name' => 'Abrigo', 'color' => '#112233']], $data['types']);
        $counts = collect($data['pins'])->mapWithKeys(fn($row) => [$row['date'] => $row['count']])->all();
        $this->assertSame([$this->day(1) => 1, $this->day(2) => 2], $counts);
    }

    public function test_a_mention_in_a_day_message_or_pin(): void
    {
        $coordinator = $this->volunteer('Carla');
        $onTheDay = $this->volunteer('Olga');
        $author = $this->volunteer('Rui');
        $this->schedule($onTheDay, ScheduleStatus::Approved);

        Sanctum::actingAs($author);
        $this->postJson($this->board() . '/messages', ['body' => "@[Carla]({$coordinator->id}) @[Olga]({$onTheDay->id}) olá"])->assertCreated();

        Notification::assertSentTo([$coordinator, $onTheDay], MentionedYou::class);
        Notification::assertNotSentTo($onTheDay, DayMessagePosted::class);

        // a pin: the mentioned person who is confirmed is not told a second time, nor when it is extended
        $id = $this->postOn(1, ['body' => "@[Olga]({$onTheDay->id}) o remédio", 'pinned' => true]);
        $this->postJson($this->pinUrl(1, $id), ['pinned_until' => $this->day(2)])->assertOk();

        Notification::assertSentToTimes($onTheDay, MentionedYou::class, 2);
        Notification::assertNotSentTo($onTheDay, DayPinsPosted::class);
    }

    public function test_the_schedule_list_counts_the_day_boards_messages_and_pins(): void
    {
        $olga = $this->volunteer('Olga');
        $tomorrow = $this->schedule($olga, ScheduleStatus::Approved, 1);
        $later = $this->schedule($olga, ScheduleStatus::Approved, 3);
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $walk = $this->schedule($olga, ScheduleStatus::Approved, 1, $walks);

        DayBoard::postMessage($this->shelter, $this->day(1), $olga, 'Um');
        DayBoard::postMessage($this->shelter, $this->day(1), $olga, 'Só amanhã', pinned: true);
        DayBoard::postMessage($this->shelter, $this->day(2), $olga, 'Outro dia');
        $week = DayBoard::postMessage($this->shelter, $this->day(0), $olga, 'Toda a semana', pinned: true);
        DayBoard::pin($week, $this->day(5));

        Sanctum::actingAs($olga);
        $rows = collect($this->getJson(self::URL . '?filter[mine]=1&per_page=50')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[$tomorrow->id]['day_messages_count']);
        $this->assertSame(2, $rows[$tomorrow->id]['day_pins_count']);
        $this->assertSame(0, $rows[$later->id]['day_messages_count']);
        $this->assertSame(1, $rows[$later->id]['day_pins_count']);
        $this->assertArrayNotHasKey('day_messages_count', $rows[$walk->id]);
    }

    public function test_the_app_tells_the_board_notifications_apart(): void
    {
        $kinds = (new \ReflectionClassConstant(\App\Http\Controllers\Api\NotificationController::class, 'KINDS'))->getValue();

        $this->assertSame('day_message', $kinds[DayMessagePosted::class]);
        $this->assertSame('day_pin', $kinds[DayPinsPosted::class]);
        $this->assertSame('day_report', $kinds[DayReportPosted::class]);
        $this->assertSame('mention', $kinds[MentionedYou::class]);
    }

    public function test_whoever_wrote_in_a_schedule_thread_hears_of_the_replies_until_its_day_passes(): void
    {
        $olga = $this->volunteer('Olga');
        $rui = $this->volunteer('Rui');
        $schedule = $this->schedule($olga, ScheduleStatus::Approved, 1);

        Sanctum::actingAs($rui);
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'O cão estava estranho?'])->assertCreated();
        Notification::assertSentTo($olga, ScheduleMessagePosted::class);
        Notification::assertNotSentTo($rui, ScheduleMessagePosted::class);

        Sanctum::actingAs($olga);
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'Sim, um pouco.'])->assertCreated();
        Notification::assertSentToTimes($rui, ScheduleMessagePosted::class, 1);

        // once the schedule's day has passed, followers are no longer told
        $past = $this->schedule($olga, ScheduleStatus::Approved, -1);
        ScheduleMessages::post($past, $rui, 'Como correu?');
        ScheduleMessages::post($past, $olga, 'Bem.');
        Notification::assertSentToTimes($rui, ScheduleMessagePosted::class, 1);
    }

    public function test_whoever_wrote_on_a_day_board_hears_of_new_messages_until_the_day_passes(): void
    {
        $olga = $this->volunteer('Olga');
        $rui = $this->volunteer('Rui');
        $this->schedule($olga, ScheduleStatus::Approved, 1);

        Sanctum::actingAs($rui);
        $this->postJson($this->board() . '/messages', ['body' => 'Alguém viu o Bobi?'])->assertCreated();
        Notification::assertSentTo($olga, DayMessagePosted::class);

        Sanctum::actingAs($olga);
        $this->postJson($this->board() . '/messages', ['body' => 'Está bem.'])->assertCreated();
        $this->postJson($this->board() . '/messages', ['body' => 'Já comeu.'])->assertCreated();
        Notification::assertSentToTimes($rui, DayMessagePosted::class, 2);

        // a day that has passed: no followers
        $yesterday = $this->day(-1);
        $this->schedule($olga, ScheduleStatus::Approved, -1);
        DayBoard::postMessage($this->shelter, $yesterday, $rui, 'Ontem?');
        DayBoard::postMessage($this->shelter, $yesterday, $olga, 'Sim.');
        Notification::assertSentToTimes($rui, DayMessagePosted::class, 2);
    }
}
