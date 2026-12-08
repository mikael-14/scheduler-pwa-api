<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dead subscriptions are kept for a while, marked, so the device can swap them (App\Models\PushSubscription). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('webpush.database_connection'))->table(config('webpush.table_name'), function (Blueprint $table) {
            $table->timestamp('expired_at')->nullable()->after('content_encoding')->index();
        });
    }

    public function down(): void
    {
        Schema::connection(config('webpush.database_connection'))->table(config('webpush.table_name'), function (Blueprint $table) {
            $table->dropIndex(['expired_at']);
            $table->dropColumn('expired_at');
        });
    }
};
