<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The decision a message was posted with (approved, rejected, cancelled, not_shown, pending,
 * left, reopened), so the thread shows what it was about; null: a plain message.
 * Production: database/production/2026_12_22_schedule_message_kind.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_messages', function (Blueprint $table) {
            $table->string('kind', 20)->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('schedule_messages', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
