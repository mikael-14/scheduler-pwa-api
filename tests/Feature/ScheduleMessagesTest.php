<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Pages\ViewSchedule;
use App\Filament\Resources\Schedules\RelationManagers\MessagesRelationManager;
use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\ScheduleType;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\ScheduleMessagePosted;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A schedule's message thread: anyone who can see the schedule reads and writes, on any status;
 * the owner and the people on it are told; authors edit / delete within the window, staff delete any.
 */
class ScheduleMessagesTest extends TestCase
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
        config(['schedule_messages.edit_minutes' => 15]);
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
            ...self::VOLUNTEER, 'view_inactive_schedule', 'update_any_schedule', 'approve_schedule',
        ], 'Ana Admin');
    }

    private function schedule(User $owner, ScheduleStatus $status = ScheduleStatus::Approved, ?\Carbon\CarbonInterface $start = null): Schedule
    {
        $type = ScheduleType::firstOrCreate(['name' => 'Passeios'], ['color' => '#112233', 'status' => true, 'range' => true, 'all_day' => false, 'primary' => false]);
        $start ??= now()->addDays(3)->setTime(10, 0);
        $schedule = new Schedule([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id, 'status' => $status,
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

    public function test_anyone_who_sees_the_schedule_posts_and_the_people_on_it_are_told(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $maria = $this->volunteer('Maria');
        $joao = $this->volunteer('João');
        $outsider = $this->volunteer('Rui');
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $maria);
        $this->participant($schedule, $joao);

        // Rui is not on it, but sees it on the shared agenda: he may write
        Sanctum::actingAs($outsider);
        $data = $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => "  Levo a trela extra.\r\nAté já  "])
            ->assertCreated()
            ->json('data');

        $this->assertSame("Levo a trela extra.\nAté já", $data['body']);
        $this->assertSame('Rui', $data['user']['name']);
        $this->assertFalse($data['deleted']);
        $this->assertFalse($data['edited']);
        $this->assertTrue($data['can']['edit']);
        $this->assertTrue($data['can']['delete']);

        Notification::assertSentTo($owner, ScheduleMessagePosted::class, function (ScheduleMessagePosted $notification) use ($owner, $schedule) {
            $stored = $notification->toDatabase($owner);

            return $stored['path'] === "/schedules/{$schedule->id}"
                && str_contains($stored['body'], 'Levo a trela extra.')
                && str_contains($stored['title'], 'Rui');
        });
        Notification::assertSentTo([$maria, $joao], ScheduleMessagePosted::class);
        Notification::assertNotSentTo($outsider, ScheduleMessagePosted::class);

        // everyone who sees it reads the thread
        Sanctum::actingAs($maria);
        $thread = $this->getJson(self::URL . "/{$schedule->id}/messages")->assertOk()->json('data');
        $this->assertCount(1, $thread);
        $this->assertNull($thread[0]['kind']); // a plain message, no decision with it
        $this->assertFalse($thread[0]['can']['edit']);
        $this->assertFalse($thread[0]['can']['delete']);
    }

    public function test_the_author_is_never_told_and_cancelled_people_are_not_told(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $maria = $this->volunteer('Maria');
        $left = $this->volunteer('Leonor');
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $maria);
        $this->participant($schedule, $left)->deleteQuietly();

        Sanctum::actingAs($owner);
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'Ponto de encontro: portão.'])->assertCreated();

        Notification::assertSentTo($maria, ScheduleMessagePosted::class);
        Notification::assertNotSentTo([$owner, $left], ScheduleMessagePosted::class);
    }

    public function test_posting_works_on_every_status(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $completed = $this->schedule($owner, ScheduleStatus::Completed, now()->subDays(2));
        $cancelled = $this->schedule($owner, ScheduleStatus::Cancelled);

        Sanctum::actingAs($owner);
        $this->postJson(self::URL . "/{$completed->id}/messages", ['body' => 'Correu bem!'])->assertCreated();
        // the owner still sees their own cancelled schedule
        $this->postJson(self::URL . "/{$cancelled->id}/messages", ['body' => 'Fica para a próxima.'])->assertCreated();
    }

    public function test_who_cannot_see_the_schedule_cannot_read_or_write(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $other = $this->volunteer('Rui');
        // someone else's cancelled schedule: not on the shared agenda
        $schedule = $this->schedule($owner, ScheduleStatus::Cancelled);

        Sanctum::actingAs($other);
        $this->getJson(self::URL . "/{$schedule->id}/messages")->assertNotFound();
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'Olá'])->assertNotFound();
        $this->assertSame(0, ScheduleMessage::count());
    }

    public function test_blank_or_too_long_messages_are_refused(): void
    {
        config(['schedule_messages.max_length' => 10]);
        $owner = $this->volunteer('Olga Owner');
        $schedule = $this->schedule($owner);

        Sanctum::actingAs($owner);
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => "   \n  "])->assertJsonValidationErrors('body');
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => str_repeat('a', 11)])->assertJsonValidationErrors('body');
        $this->assertSame(0, ScheduleMessage::count());
    }

    public function test_the_author_edits_and_deletes_only_within_the_window(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $schedule = $this->schedule($owner);

        Sanctum::actingAs($owner);
        $id = $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'As 10h'])->json('data.id');

        $data = $this->patchJson(self::URL . "/{$schedule->id}/messages/{$id}", ['body' => 'Às 10h'])->assertOk()->json('data');
        $this->assertSame('Às 10h', $data['body']);
        $this->assertTrue($data['edited']);

        // 16 minutes later: too late for the author
        $this->travel(16)->minutes();
        $this->patchJson(self::URL . "/{$schedule->id}/messages/{$id}", ['body' => 'Às 11h'])
            ->assertForbidden()
            ->assertJsonPath('code', 'cannot_edit_message');
        $this->deleteJson(self::URL . "/{$schedule->id}/messages/{$id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'cannot_delete_message');
        $this->assertFalse($this->getJson(self::URL . "/{$schedule->id}/messages")->json('data.0.can.edit'));
        $this->assertSame('Às 10h', ScheduleMessage::find($id)->body);
    }

    public function test_deleting_keeps_the_place_in_the_thread_without_the_text(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $schedule = $this->schedule($owner);

        Sanctum::actingAs($owner);
        $id = $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'Ups, agendamento errado'])->json('data.id');
        $this->deleteJson(self::URL . "/{$schedule->id}/messages/{$id}")->assertOk();

        $thread = $this->getJson(self::URL . "/{$schedule->id}/messages")->json('data');
        $this->assertCount(1, $thread);
        $this->assertTrue($thread[0]['deleted']);
        $this->assertNull($thread[0]['body']);
        $this->assertFalse($thread[0]['can']['edit']);
        $this->assertFalse($thread[0]['can']['delete']);
        $this->assertSoftDeleted('schedule_messages', ['id' => $id]);

        // a deleted one cannot be edited back
        $this->patchJson(self::URL . "/{$schedule->id}/messages/{$id}", ['body' => 'Olá'])->assertForbidden();
    }

    public function test_only_the_author_edits_and_staff_delete_any_message_any_time(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $maria = $this->volunteer('Maria');
        $admin = $this->admin();
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $maria);

        Sanctum::actingAs($maria);
        $id = $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => 'Mensagem da Maria'])->json('data.id');

        // not even the schedule's owner touches someone else's message
        Sanctum::actingAs($owner);
        $this->patchJson(self::URL . "/{$schedule->id}/messages/{$id}", ['body' => 'Mudado'])->assertForbidden();
        $this->deleteJson(self::URL . "/{$schedule->id}/messages/{$id}")->assertForbidden();

        // staff: no editing, but deleting, also long after
        $this->travel(2)->days();
        Sanctum::actingAs($admin);
        $this->patchJson(self::URL . "/{$schedule->id}/messages/{$id}", ['body' => 'Mudado'])->assertForbidden();
        $this->assertTrue($this->getJson(self::URL . "/{$schedule->id}/messages")->json('data.0.can.delete'));
        $this->deleteJson(self::URL . "/{$schedule->id}/messages/{$id}")->assertOk()->assertJsonPath('data.deleted', true);
    }

    public function test_a_decision_without_a_message_shows_as_an_event_only_when_published(): void
    {
        $owner = $this->volunteer('Rita');
        $admin = $this->admin();
        $published = $this->schedule($owner, ScheduleStatus::Pending);
        $quiet = $this->schedule($owner, ScheduleStatus::Pending);
        $talked = $this->schedule($owner, ScheduleStatus::Pending);

        Sanctum::actingAs($admin);
        // ticked, nothing written: the event alone, nobody told about a message
        $this->postJson(self::URL . "/{$published->id}/approve", ['post_message' => true])->assertOk();
        // not ticked: nothing in the thread
        $this->postJson(self::URL . "/{$quiet->id}/approve", ['post_message' => false])->assertOk();

        $event = $published->messages()->sole();
        $this->assertNull($event->body);
        $this->assertSame('approved', $event->kind);
        $this->assertTrue($event->isEvent());
        $this->assertSame(0, $quiet->messages()->count());
        Notification::assertNotSentTo($owner, ScheduleMessagePosted::class);
        // a real message, so the count below has something that is not an event
        $this->postJson(self::URL . "/{$talked->id}/messages", ['body' => 'Tudo certo?'])->assertCreated();

        $thread = $this->getJson(self::URL . "/{$published->id}/messages")->assertOk()->json('data');
        $this->assertCount(1, $thread);
        $this->assertTrue($thread[0]['event']);
        $this->assertNull($thread[0]['body']);
        $this->assertSame('approved', $thread[0]['kind']);
        // never edited nor deleted, not even by staff
        $this->assertFalse($thread[0]['can']['edit']);
        $this->assertFalse($thread[0]['can']['delete']);
        $this->patchJson(self::URL . "/{$published->id}/messages/{$event->id}", ['body' => 'Mudado'])->assertForbidden();
        $this->deleteJson(self::URL . "/{$published->id}/messages/{$event->id}")->assertForbidden();

        // a plain message is not an event
        $plain = $this->getJson(self::URL . "/{$talked->id}/messages")->assertOk()->json('data.0');
        $this->assertFalse($plain['event']);

        // the pending list counts what people wrote, not events
        $this->postJson(self::URL . "/{$talked->id}/reject", ['post_message' => true])->assertOk();
        $this->assertSame(2, $talked->messages()->count());
        $this->assertSame(1, $talked->messages()->whereNotNull('body')->count());
    }

    public function test_the_owner_leaving_their_schedule_without_a_message_shows_as_an_event(): void
    {
        $owner = $this->volunteer('Rita');
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $this->volunteer('Rui'));

        Sanctum::actingAs($owner);
        $this->patchJson(self::URL . "/{$schedule->id}", ['status' => 'cancelled'])->assertOk();

        $event = $schedule->messages()->sole();
        $this->assertNull($event->body);
        $this->assertSame(ScheduleMessage::KIND_LEFT, $event->kind);
        $this->assertSame($owner->id, $event->user_id);
    }

    public function test_a_message_of_another_schedule_is_not_found(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $first = $this->schedule($owner);
        $second = $this->schedule($owner);

        Sanctum::actingAs($owner);
        $id = $this->postJson(self::URL . "/{$first->id}/messages", ['body' => 'Olá'])->json('data.id');
        $this->patchJson(self::URL . "/{$second->id}/messages/{$id}", ['body' => 'Mudado'])->assertNotFound();
        $this->deleteJson(self::URL . "/{$second->id}/messages/{$id}")->assertNotFound();
    }

    public function test_the_email_shows_what_was_typed_as_text(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $maria = $this->volunteer('Maria');
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $maria);

        Sanctum::actingAs($maria);
        $this->postJson(self::URL . "/{$schedule->id}/messages", ['body' => '[clica aqui](https://evil.example)'])->assertCreated();

        Notification::assertSentTo($owner, ScheduleMessagePosted::class, function (ScheduleMessagePosted $notification) use ($owner) {
            $mail = $notification->toMail($owner);

            // shown as written, never as a link
            return ! in_array('[clica aqui](https://evil.example)', $mail->introLines, true)
                && in_array('\\[clica aqui\\]\\(https://evil\\.example\\)', $mail->introLines, true);
        });
    }

    public function test_the_participants_api_no_longer_has_a_description(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $maria = $this->volunteer('Maria');
        $schedule = $this->schedule($owner);
        $this->participant($schedule, $maria);

        Sanctum::actingAs($owner);
        $participant = $this->getJson(self::URL . "/{$schedule->id}")->assertOk()->json('data.schedule_users.0');
        $this->assertArrayNotHasKey('description', $participant);
    }

    public function test_the_admin_panel_shows_the_thread_and_staff_delete_from_it(): void
    {
        $owner = $this->volunteer('Olga Owner');
        $admin = $this->admin();
        $schedule = $this->schedule($owner);
        $message = ScheduleMessage::create(['schedule_id' => $schedule->id, 'user_id' => $owner->id, 'body' => 'Do painel']);

        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        Livewire::test(MessagesRelationManager::class, ['ownerRecord' => $schedule, 'pageClass' => ViewSchedule::class])
            ->assertCanSeeTableRecords([$message])
            ->callTableAction('deleteMessage', $message);

        $this->assertSoftDeleted('schedule_messages', ['id' => $message->id]);
    }
}
