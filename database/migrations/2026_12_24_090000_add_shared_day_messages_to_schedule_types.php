<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A type whose schedules on one day are one shift (the shelter): they share a day board, the
 * day's messages and notices (DayBoard), besides each schedule's own thread.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_types', function (Blueprint $table) {
            $table->boolean('shared_day_messages')->default(false)->after('primary');
        });
    }

    public function down(): void
    {
        Schema::table('schedule_types', function (Blueprint $table) {
            $table->dropColumn('shared_day_messages');
        });
    }
};
