<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Brings a database built before the schedule messages (a restored old backup, say) to the
 * shape the create migrations now build directly. On a fresh or already-upgraded database it
 * does nothing: every step checks first.
 *
 *  1. each participant's old note (schedule_users.description) becomes their first message on
 *     that schedule, then the column goes;
 *  2. schedules.description_updated_by / _at are added and filled: the latest audit that set a
 *     non-empty description, else the schedule's owner at its creation time.
 *
 * Production was upgraded by database/production/2026_12_21_schedule_messages.sql, which also
 * records this migration as run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schedule_users', 'description')) {
            $this->moveParticipantNotes();
        }

        if (! Schema::hasColumn('schedules', 'description_updated_by')) {
            $this->addDescriptionAuthor();
        }
    }

    /** Nothing to undo: the columns it removes or adds belong to the current shape. */
    public function down(): void {}

    private function moveParticipantNotes(): void
    {
        DB::table('schedule_users')
            ->whereNotNull('description')
            ->where('description', '<>', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                DB::table('schedule_messages')->insert($rows->map(function ($row) {
                    $at = $row->updated_at ?? $row->created_at ?? now();

                    return [
                        'schedule_id' => $row->schedule_id,
                        'user_id' => $row->user_id,
                        'body' => $row->description,
                        'created_at' => $at,
                        'updated_at' => $at,
                    ];
                })->all());
            });

        Schema::table('schedule_users', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }

    private function addDescriptionAuthor(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->foreignId('description_updated_by')->nullable()->after('internal_note')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('description_updated_at')->nullable()->after('description_updated_by');
        });

        $users = DB::table('users')->pluck('id')->flip();

        DB::table('schedules')
            ->whereNotNull('description')
            ->where('description', '<>', '')
            ->orderBy('id')
            ->select(['id', 'user_id', 'created_at', 'updated_at'])
            ->chunkById(500, function ($schedules) use ($users) {
                foreach ($schedules as $schedule) {
                    $audit = $this->latestDescriptionAudit($schedule->id);

                    // a deleted author stays unnamed, with the audit's time
                    $by = $audit ? $audit->user_id : $schedule->user_id;
                    $at = $audit ? $audit->created_at : ($schedule->created_at ?? $schedule->updated_at);

                    DB::table('schedules')->where('id', $schedule->id)->update([
                        'description_updated_by' => $by !== null && $users->has($by) ? $by : null,
                        'description_updated_at' => $at,
                    ]);
                }
            });
    }

    /** The latest audit of this schedule that set a non-empty description, if not archived. */
    private function latestDescriptionAudit(int $scheduleId): ?object
    {
        if (! Schema::hasTable('audits')) {
            return null;
        }

        $audits = DB::table('audits')
            ->where('auditable_type', 'App\\Models\\Schedule')
            ->where('auditable_id', $scheduleId)
            ->where('new_values', 'like', '%"description"%')
            ->orderByDesc('id')
            ->select(['id', 'user_id', 'created_at', 'new_values'])
            ->cursor();

        foreach ($audits as $audit) {
            $values = json_decode((string) $audit->new_values, true);
            $text = is_array($values) ? ($values['description'] ?? null) : null;

            if (is_string($text) && trim($text) !== '') {
                return $audit;
            }
        }

        return null;
    }
};
