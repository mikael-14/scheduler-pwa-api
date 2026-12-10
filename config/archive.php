<?php

/*
|--------------------------------------------------------------------------
| Archive of old records
|--------------------------------------------------------------------------
|
| `php artisan records:archive` (scheduled daily in routes/console.php) writes, for each table
| below, every row older than its `keep_months` to a CSV file, one per month of creation, then
| deletes it from the table, so those tables do not grow forever.
|
| The files go to storage/app/private/<dir> (the "local" disk), e.g.
| storage/app/private/notification-archive/notifications-2026-05.csv. That folder is outside
| public/, so the web server never serves it: copy the files from the server (File Manager, SFTP)
| and delete them there once they are kept elsewhere.
|
| After changing .env in production: php artisan config:cache
|
*/

return [

    // Master switch. ARCHIVE_ENABLED=false stops the daily run for every table
    // (`php artisan records:archive` by hand still runs, for the tables switched on below).
    'enabled' => env('ARCHIVE_ENABLED', true),

    'tables' => [

        // The bell, the PWA list and "Sent notifications" in the panel only show what is still here.
        'notifications' => [
            'enabled' => env('ARCHIVE_NOTIFICATIONS', true),
            'keep_months' => (int) env('ARCHIVE_NOTIFICATIONS_KEEP_MONTHS', 6),
            'dir' => 'notification-archive',
        ],

        // The change history (Activity / Audits tabs in the panel): kept longer, it answers
        // "who changed this and when".
        'audits' => [
            'enabled' => env('ARCHIVE_AUDITS', true),
            'keep_months' => (int) env('ARCHIVE_AUDITS_KEEP_MONTHS', 24),
            'dir' => 'audit-archive',
        ],

    ],

];
