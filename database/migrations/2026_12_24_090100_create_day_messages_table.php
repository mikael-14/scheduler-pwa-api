<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day board's chat: messages for everyone on a type's schedules on one day (DayBoard).
 *
 * A message may be pinned (`pinned_until`: the last day it stays on top, its own day for a one-day
 * pin) and sent to whoever is confirmed for those days, once: day_message_receipts says who was
 * told and who tapped "Got it". It may also be a day report (`kind` = report, "how did it go").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_type_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // a deleted account: its messages stay, without an author
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            // null (a message) | report
            $table->string('kind', 20)->nullable();
            $table->date('pinned_until')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['schedule_type_id', 'date', 'created_at']);
            $table->index(['schedule_type_id', 'pinned_until']);
        });

        Schema::create('day_message_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['day_message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_message_receipts');
        Schema::dropIfExists('day_messages');
    }
};
