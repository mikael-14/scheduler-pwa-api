<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who manages each schedule type (App\Services\ScheduleTypeScope): its managers approve, edit and
 * are told about its schedules, within the permissions of their roles. `created_by` is the person
 * who created the type: always one of its managers, removed only by `manage_all_schedule_type`.
 * Existing types start with no managers (and no creator): `manage_all_schedule_type` covers them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_types', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('primary')
                ->constrained('users')->nullOnDelete();
        });

        Schema::create('schedule_type_managers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_type_id')->constrained('schedule_types')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['schedule_type_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_type_managers');

        Schema::table('schedule_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
