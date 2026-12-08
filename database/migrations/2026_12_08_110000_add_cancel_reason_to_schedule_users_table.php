<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a participation was cancelled when the person did not do it themselves and nobody took them
 * off: `not_approved` = the system took them off a primary schedule that went back to pending
 * (ScheduleUser::CANCELLED_NOT_APPROVED). They are told when it is approved again. Null otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_users', function (Blueprint $table) {
            $table->string('cancel_reason', 32)->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('schedule_users', function (Blueprint $table) {
            $table->dropColumn('cancel_reason');
        });
    }
};
