<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages on a schedule (updates, information...), written by anyone who can see it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained()->cascadeOnDelete();
            // a deleted account: its messages stay, without an author
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['schedule_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_messages');
    }
};
