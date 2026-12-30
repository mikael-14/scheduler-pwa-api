<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notices for the people going on a type's schedules from `date` to `until_date` (the same day
 * for a one-day notice: always filled, so a day's notices are date <= day <= until_date), and
 * who was told about each one and who tapped "Got it".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_type_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->date('until_date');
            // a deleted account: its notices stay, without an author
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['schedule_type_id', 'date', 'until_date']);
        });

        Schema::create('day_notice_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_notice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['day_notice_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_notice_receipts');
        Schema::dropIfExists('day_notices');
    }
};
