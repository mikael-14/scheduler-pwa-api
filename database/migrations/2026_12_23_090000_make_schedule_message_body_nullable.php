<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A decision posted without a message (approved, cancelled, left...): a message with its `kind`
 * and no text, shown in the thread as a one-line event.
 * Production: database/production/2026_12_23_schedule_message_events.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_messages', function (Blueprint $table) {
            $table->text('body')->nullable()->change();
        });
    }

    public function down(): void
    {
        // the events go: a message needs its text again
        DB::table('schedule_messages')->whereNull('body')->delete();

        Schema::table('schedule_messages', function (Blueprint $table) {
            $table->text('body')->nullable(false)->change();
        });
    }
};
