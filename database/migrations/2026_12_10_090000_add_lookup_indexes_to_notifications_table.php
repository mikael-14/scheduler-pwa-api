<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes for the queries that run all the time, so they stay fast as the table grows:
     * - one person's list, newest first, and its pages (User::notifications(), the PWA's cursor);
     * - one person's unread ones (the unread count, notifications:remind);
     * - what waits for the email summary (notifications:digest, mail_status = digest).
     * The first one starts with (notifiable_type, notifiable_id), so it replaces morphs()'s index.
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'created_at'], 'notifications_notifiable_created_at_index');
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_at_index');
            $table->index('mail_status');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['notifiable_type', 'notifiable_id']);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_notifiable_created_at_index');
            $table->dropIndex('notifications_notifiable_read_at_index');
            $table->dropIndex(['mail_status']);
        });
    }
};
