<?php

/*
|--------------------------------------------------------------------------
| Reminders of important notifications left unread
|--------------------------------------------------------------------------
|
| `php artisan notifications:remind` (scheduled in routes/console.php, every 15 minutes) sends
| one push, "Reminder: 2 notifications still need you", to each person who still has an
| important notification unread, at most once every `every_minutes`, and only inside the hours
| below. Each notification is reminded at most `max_per_notification` times.
|
| A notification stops being reminded as soon as it is read, or when there is nothing to do any
| more: the schedule was decided, the participation was decided, the day got covered (or is
| past), or a newer urgent coverage alert replaced it.
|
| Push only: the reminder is not stored as a notification. People can turn it off in the app
| (Settings) or the admin panel (profile); it is on for everyone by default. It also needs push
| notifications on and a device subscribed.
|
*/

return [

    // Master switch. PUSH_REMINDERS=false in .env stops every reminder.
    'enabled' => env('PUSH_REMINDERS', true),

    // Which notifications are reminded:
    //   pending_approval       a schedule waiting for approval (approvers)
    //   participation_request  someone waiting to join a schedule (approvers)
    //   coverage_urgent        the urgent coverage alert: nobody approved yet in the coming days
    //   not_shown              someone was marked as not shown (approvers), off by default
    'kinds' => ['pending_approval', 'participation_request', 'coverage_urgent'],

    // At most one reminder per person in this many minutes (and a notification is first reminded
    // this long after it arrived: it had its own push then).
    'every_minutes' => (int) env('PUSH_REMINDERS_EVERY', 60),

    // Reminders per notification, then it is left alone.
    'max_per_notification' => (int) env('PUSH_REMINDERS_MAX', 5),

    // Only between these times (app timezone, Europe/Lisbon): from `from` until just before
    // `until`. With 10:00 / 17:00 and every 60 minutes: 10:00, 11:00 ... 16:00.
    'from' => env('PUSH_REMINDERS_FROM', '10:00'),
    'until' => env('PUSH_REMINDERS_UNTIL', '17:00'),

    // ISO weekdays when reminders go out: 1 = Monday … 7 = Sunday
    'weekdays' => [1, 2, 3, 4, 5, 6, 7],

];
