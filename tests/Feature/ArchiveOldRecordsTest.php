<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** records:archive moves notifications and audits past their retention period to private CSV files. */
class ArchiveOldRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
    }

    private function notification(string $createdAt, string $title = 'Olá, é um teste'): string
    {
        $user = User::factory()->create();
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\CustomNotification',
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'data' => json_encode(['title' => $title, 'body' => "linha 1\nlinha 2, \"citada\""]),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $id;
    }

    private function audit(string $createdAt): int
    {
        return DB::table('audits')->insertGetId([
            'event' => 'updated',
            'auditable_type' => 'App\\Models\\Schedule',
            'auditable_id' => 1,
            'old_values' => json_encode(['status' => 'pending']),
            'new_values' => json_encode(['status' => 'approved']),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /** @return list<array<int, string|null>> */
    private function csv(string $path): array
    {
        $content = Storage::disk('local')->get($path);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, substr($content, 3));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    public function test_old_notifications_go_to_a_csv_per_month_and_leave_the_table(): void
    {
        $may = $this->notification('2026-05-20 10:00:00');
        $april = $this->notification('2026-04-01 08:00:00');
        $recent = $this->notification('2026-06-11 09:00:00');

        $this->artisan('records:archive')->assertSuccessful();

        $this->assertSame([$recent], DB::table('notifications')->pluck('id')->all());

        $rows = $this->csv('notification-archive/notifications-2026-05.csv');
        $this->assertCount(2, $rows);
        $header = $rows[0];
        $this->assertContains('data', $header);
        $line = array_combine($header, $rows[1]);
        $this->assertSame($may, $line['id']);
        $this->assertSame("linha 1\nlinha 2, \"citada\"", json_decode($line['data'], true)['body']);
        $this->assertSame('Olá, é um teste', json_decode($line['data'], true)['title']);

        $this->assertSame($april, array_combine($header, $this->csv('notification-archive/notifications-2026-04.csv')[1])['id']);
    }

    public function test_audits_are_kept_two_years(): void
    {
        $old = $this->audit('2024-12-01 10:00:00');
        $kept = $this->audit('2025-01-15 10:00:00');

        $this->artisan('records:archive')->assertSuccessful();

        $this->assertTrue(DB::table('audits')->where('id', $kept)->exists());
        $this->assertFalse(DB::table('audits')->where('id', $old)->exists());

        $rows = $this->csv('audit-archive/audits-2024-12.csv');
        $this->assertCount(2, $rows);
        $line = array_combine($rows[0], $rows[1]);
        $this->assertSame((string) $old, $line['id']);
        $this->assertSame('approved', json_decode($line['new_values'], true)['status']);
    }

    public function test_a_table_can_be_switched_off(): void
    {
        config(['archive.tables.audits.enabled' => false]);
        $audit = $this->audit('2020-01-01 10:00:00');
        $this->notification('2026-01-01 10:00:00');

        $this->artisan('records:archive')->assertSuccessful();

        $this->assertTrue(DB::table('audits')->where('id', $audit)->exists());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertFalse(Storage::disk('local')->exists('audit-archive'));
    }

    public function test_one_table_can_be_archived_alone(): void
    {
        $audit = $this->audit('2020-01-01 10:00:00');
        $this->notification('2026-01-01 10:00:00');

        $this->artisan('records:archive', ['table' => 'notifications'])->assertSuccessful();

        $this->assertTrue(DB::table('audits')->where('id', $audit)->exists());
        $this->assertSame(0, DB::table('notifications')->count());

        $this->artisan('records:archive', ['table' => 'users'])->assertFailed();
    }

    public function test_the_master_switch_stops_the_daily_run(): void
    {
        $event = fn() => collect(app(Schedule::class)->events())
            ->first(fn($event) => str_contains((string) $event->command, 'records:archive'));

        $this->assertNotNull($event());
        $this->assertTrue($event()->filtersPass($this->app));

        config(['archive.enabled' => false]);
        $this->assertFalse($event()->filtersPass($this->app));
    }

    public function test_a_later_run_appends_to_the_months_file_without_a_second_header(): void
    {
        $this->notification('2026-05-02 10:00:00');
        $this->artisan('records:archive')->assertSuccessful();

        $this->notification('2026-05-25 10:00:00');
        $this->travel(1)->months();
        $this->artisan('records:archive')->assertSuccessful();

        $this->assertCount(3, $this->csv('notification-archive/notifications-2026-05.csv'));
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_file_with_other_columns_is_left_alone(): void
    {
        $path = 'notification-archive/notifications-2026-05.csv';
        Storage::disk('local')->put($path, "\xEF\xBB\xBFid,old_column\nx,y\n");
        $this->notification('2026-05-02 10:00:00');

        $this->artisan('records:archive')->assertSuccessful();

        $this->assertSame("\xEF\xBB\xBFid,old_column\nx,y\n", Storage::disk('local')->get($path));
        $this->assertCount(2, Storage::disk('local')->files('notification-archive'));
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_the_retention_can_be_changed(): void
    {
        $this->notification('2026-10-01 10:00:00');

        $this->artisan('records:archive')->assertSuccessful();
        $this->assertSame(1, DB::table('notifications')->count());

        $this->artisan('records:archive', ['table' => 'notifications', '--months' => 1])->assertSuccessful();
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_more_than_one_batch_is_archived(): void
    {
        $user = User::factory()->create();
        $rows = [];
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'type' => 'x',
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->id,
                'data' => '{}',
                'created_at' => '2026-03-01 10:00:00',
                'updated_at' => '2026-03-01 10:00:00',
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('notifications')->insert($chunk);
        }

        $this->artisan('records:archive')->assertSuccessful();

        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertCount(1002, $this->csv('notification-archive/notifications-2026-03.csv'));
    }
}
