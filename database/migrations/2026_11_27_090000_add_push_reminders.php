<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reminder pushes for important notifications left unread (config/reminders.php,
 * `notifications:remind`): the person's switch, when they were last reminded, and how many
 * reminders each notification has had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('push_reminders')->default(true)->after('all_push_notification');
            $table->timestamp('push_reminded_at')->nullable()->after('push_reminders');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedTinyInteger('reminders_sent')->default(0);
            $table->timestamp('reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['push_reminders', 'push_reminded_at']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn(['reminders_sent', 'reminded_at']);
        });
    }
};
