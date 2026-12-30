<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\DayNotice;
use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\ScheduleType;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\DayMessagePosted;
use App\Notifications\DayNoticePosted;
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
 * The day board of a type with shared_day_messages (DayBoard): its messages, its notices (told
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
        config(['schedule_messages.edit_minutes' => 15, 'schedule_messages.notice_max_days' => 31]);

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

    public function test_a_notice_goes_to_the_confirmed_people_now_and_to_anyone_confirmed_later_once(): void
    {
        $admin = $this->admin();
        $confirmed = $this->volunteer('Confirmada');
        $waiting = $this->volunteer('À espera');
        $joiner = $this->volunteer('Entra depois');
        $author = $this->volunteer('Rui');

        $this->schedule($confirmed, ScheduleStatus::Approved);
        $pending = $this->schedule($waiting, ScheduleStatus::Pending);

        Sanctum::actingAs($author);
        $data = $this->postJson(self::URL . "/board/{$this->shelter->id}/notices", [
            'date' => $this->day(1), 'body' => 'O Bolt toma o remédio às 18:00',
        ])->assertCreated()->json('data');

        // no "until": the same day
        $this->assertSame($this->day(1), $data['until_date']);

        Notification::assertSentTo($confirmed, DayNoticePosted::class);
        Notification::assertNotSentTo([$waiting, $author], DayNoticePosted::class);

        // approved later: told then
        Sanctum::actingAs($admin);
        $this->postJson(self::URL . "/{$pending->id}/approve", [])->assertSuccessful();
        Notification::assertSentTo($waiting, DayNoticePosted::class);

        // joining an approved schedule: told on joining, once
        Sanctum::actingAs($joiner);
        $this->postJson(self::URL . "/{$pending->id}/participation", [])->assertSuccessful();
        Notification::assertSentToTimes($joiner, DayNoticePosted::class, 1);

        // a change to the schedule while approved does not tell anyone twice
        Sanctum::actingAs($admin);
        $pending->refresh()->update(['end' => $pending->end->copy()->addHour()]);
        Notification::assertSentToTimes($waiting, DayNoticePosted::class, 1);
        Notification::assertSentToTimes($confirmed, DayNoticePosted::class, 1);
    }

    public function test_a_notice_covers_its_days_and_is_validated(): void
    {
        $author = $this->volunteer('Rui');
        Sanctum::actingAs($author);
        $url = self::URL . "/board/{$this->shelter->id}/notices";

        $this->postJson($url, ['date' => $this->day(-1), 'body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->postJson($url, ['date' => $this->day(3), 'until_date' => $this->day(2), 'body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('until_date');
        $this->postJson($url, ['date' => $this->day(1), 'until_date' => $this->day(40), 'body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('until_date');
        $this->postJson($url, ['date' => $this->day(1), 'body' => '   '])->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->postJson($url, ['date' => $this->day(1), 'until_date' => $this->day(3), 'body' => 'Portão avariado'])->assertCreated();

        $this->getJson($this->board(0))->assertJsonCount(0, 'data.notices');
        $this->getJson($this->board(1))->assertJsonCount(1, 'data.notices');
        $this->getJson($this->board(3))->assertJsonCount(1, 'data.notices');
        $this->getJson($this->board(4))->assertJsonCount(0, 'data.notices');
    }

    public function test_got_it_and_who_edits_or_deletes_a_notice(): void
    {
        $author = $this->volunteer('Rui');
        $maria = $this->volunteer('Maria');
        $admin = $this->admin();
        $url = self::URL . "/board/{$this->shelter->id}/notices";

        Sanctum::actingAs($author);
        $id = $this->postJson($url, ['date' => $this->day(1), 'body' => 'Portão avariado'])->json('data.id');

        Sanctum::actingAs($maria);
        $this->postJson("{$url}/{$id}/seen")->assertOk()
            ->assertJsonPath('data.seen', true)
            ->assertJsonPath('data.seen_by.0.name', 'Maria');
        $this->patchJson("{$url}/{$id}", ['date' => $this->day(1), 'body' => 'Outra coisa'])->assertForbidden();
        $this->deleteJson("{$url}/{$id}")->assertForbidden();

        Sanctum::actingAs($author);
        $this->patchJson("{$url}/{$id}", ['date' => $this->day(1), 'until_date' => $this->day(2), 'body' => 'Portão arranjado amanhã'])
            ->assertOk()
            ->assertJsonPath('data.edited', true)
            ->assertJsonPath('data.until_date', $this->day(2));

        // staff delete any
        Sanctum::actingAs($admin);
        $this->deleteJson("{$url}/{$id}")->assertOk();
        $this->assertSoftDeleted(DayNotice::class, ['id' => $id]);
        $this->getJson($this->board(1))->assertJsonCount(0, 'data.notices');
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

    public function test_the_admin_panel_leaves_notices_and_shows_the_day_board(): void
    {
        $admin = $this->admin();
        $confirmed = $this->volunteer('Olga');
        $this->schedule($confirmed, ScheduleStatus::Approved);
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);

        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel('admin');

        // a type without a shared board has neither tab
        $this->assertFalse(\App\Filament\Resources\ScheduleTypes\RelationManagers\DayNoticesRelationManager::canViewForRecord($walks, \App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType::class));
        $this->assertTrue(\App\Filament\Resources\ScheduleTypes\RelationManagers\DayNoticesRelationManager::canViewForRecord($this->shelter, \App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType::class));

        \Livewire\Livewire::test(\App\Filament\Resources\ScheduleTypes\RelationManagers\DayNoticesRelationManager::class, [
            'ownerRecord' => $this->shelter, 'pageClass' => \App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType::class,
        ])
            ->mountTableAction('leaveNotice')
            // the next day by default
            ->assertTableActionDataSet(['date' => $this->day(1)])
            ->setTableActionData(['body' => "@[Olga]({$confirmed->id}) traz a chave"])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $notice = DayNotice::query()->sole();
        $this->assertSame($this->day(1), $notice->until_date->toDateString());
        Notification::assertSentTo($confirmed, MentionedYou::class);

        $message = \App\Models\DayMessage::create(['schedule_type_id' => $this->shelter->id, 'date' => $this->day(1), 'user_id' => $confirmed->id, 'body' => 'Do painel']);
        \Livewire\Livewire::test(\App\Filament\Resources\ScheduleTypes\RelationManagers\DayMessagesRelationManager::class, [
            'ownerRecord' => $this->shelter, 'pageClass' => \App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType::class,
        ])
            ->assertCanSeeTableRecords([$message])
            ->callTableAction('deleteDayMessage', $message);

        $this->assertSoftDeleted('day_messages', ['id' => $message->id]);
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

    public function test_the_agenda_learns_which_days_have_notices(): void
    {
        $author = $this->volunteer('Rui');
        Sanctum::actingAs($author);
        $this->postJson(self::URL . "/board/{$this->shelter->id}/notices", ['date' => $this->day(1), 'until_date' => $this->day(2), 'body' => 'A'])->assertCreated();
        $this->postJson(self::URL . "/board/{$this->shelter->id}/notices", ['date' => $this->day(2), 'body' => 'B'])->assertCreated();

        $data = $this->getJson(self::URL . '/board-days?from=' . $this->day(0) . '&to=' . $this->day(6))->assertOk()->json('data');

        $this->assertSame([['id' => $this->shelter->id, 'name' => 'Abrigo', 'color' => '#112233']], $data['types']);
        $counts = collect($data['notices'])->mapWithKeys(fn($row) => [$row['date'] => $row['count']])->all();
        $this->assertSame([$this->day(1) => 1, $this->day(2) => 2], $counts);
    }

    public function test_a_mention_in_a_day_message_or_notice(): void
    {
        $coordinator = $this->volunteer('Carla');
        $onTheDay = $this->volunteer('Olga');
        $author = $this->volunteer('Rui');
        $this->schedule($onTheDay, ScheduleStatus::Approved);

        Sanctum::actingAs($author);
        $this->postJson($this->board() . '/messages', ['body' => "@[Carla]({$coordinator->id}) @[Olga]({$onTheDay->id}) olá"])->assertCreated();

        Notification::assertSentTo([$coordinator, $onTheDay], MentionedYou::class);
        Notification::assertNotSentTo($onTheDay, DayMessagePosted::class);

        // a notice: the mentioned person who is confirmed is not told a second time
        $this->postJson(self::URL . "/board/{$this->shelter->id}/notices", [
            'date' => $this->day(1), 'body' => "@[Olga]({$onTheDay->id}) o remédio",
        ])->assertCreated();

        Notification::assertSentToTimes($onTheDay, MentionedYou::class, 2);
        Notification::assertNotSentTo($onTheDay, DayNoticePosted::class);
    }

    public function test_the_schedule_list_counts_the_day_boards_messages_and_notices(): void
    {
        $olga = $this->volunteer('Olga');
        $tomorrow = $this->schedule($olga, ScheduleStatus::Approved, 1);
        $later = $this->schedule($olga, ScheduleStatus::Approved, 3);
        $walks = ScheduleType::create(['name' => 'Passeios', 'color' => '#445566', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $walk = $this->schedule($olga, ScheduleStatus::Approved, 1, $walks);

        DayBoard::postMessage($this->shelter, $this->day(1), $olga, 'Um');
        DayBoard::postMessage($this->shelter, $this->day(1), $olga, 'Dois');
        DayBoard::postMessage($this->shelter, $this->day(2), $olga, 'Outro dia');
        DayNotice::create(['schedule_type_id' => $this->shelter->id, 'date' => $this->day(1), 'until_date' => $this->day(1), 'user_id' => $olga->id, 'body' => 'Só amanhã']);
        DayNotice::create(['schedule_type_id' => $this->shelter->id, 'date' => $this->day(0), 'until_date' => $this->day(5), 'user_id' => $olga->id, 'body' => 'Toda a semana']);

        Sanctum::actingAs($olga);
        $rows = collect($this->getJson(self::URL . '?filter[mine]=1&per_page=50')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[$tomorrow->id]['day_messages_count']);
        $this->assertSame(2, $rows[$tomorrow->id]['day_notices_count']);
        $this->assertSame(0, $rows[$later->id]['day_messages_count']);
        $this->assertSame(1, $rows[$later->id]['day_notices_count']);
        $this->assertArrayNotHasKey('day_messages_count', $rows[$walk->id]);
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
