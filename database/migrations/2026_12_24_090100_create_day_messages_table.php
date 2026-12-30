<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day board's chat: messages for everyone on a type's schedules on one day (DayBoard).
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
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['schedule_type_id', 'date', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_messages');
    }
};
