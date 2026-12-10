<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Scheduled tasks. They only run when the scheduler is called every minute:
 *   - Linux:   * * * * * cd /path/to/scheduler-api && php artisan schedule:run >> /dev/null 2>&1
 *   - Windows: Task Scheduler, every minute: php artisan schedule:run (start in the project folder)
 *   - Dev:     php artisan schedule:work
 */

// API tokens past their expiry (30 days, or a renewed token's short grace period) are useless:
// delete those expired for more than a day, so personal_access_tokens does not grow forever.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Push subscriptions the push service dropped and no device swapped within 30 days
// (App\Models\PushSubscription::EXPIRED_KEEP_DAYS)
Schedule::command('model:prune', ['--model' => [\App\Models\PushSubscription::class]])
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'));

// Shared hosting (cPanel) has no Supervisor to keep `queue:work` running: with
// QUEUE_WORK_VIA_SCHEDULER=true the cron that calls schedule:run every minute also sends the queued
// emails and pushes, so they leave within a minute. Leave it off where a real worker runs.
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3 --backoff=60')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(fn() => (bool) config('queue.work_via_scheduler'));

// The coming days with nobody approved for a schedule type: an urgent and a look-ahead summary
// (rules and on/off switch in config/coverage.php)
// once per time in coverage.run_at; --at says which run it is, even when the cron starts it late
foreach (\App\Services\CoverageChecker::runTimes() as $time) {
    Schedule::command("coverage:check --at={$time}")
        ->dailyAt($time)
        ->timezone(config('app.timezone'))
        ->when(fn() => (bool) config('coverage.enabled'));
}

// Email summaries of the news that can wait (users.email_digest): 09:00 for everyone who chose a
// summary (twice or once a day), 18:00 only for those who chose twice a day
Schedule::command('notifications:digest --with-daily')
    ->dailyAt('09:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);
Schedule::command('notifications:digest')
    ->dailyAt('18:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

// Reminder pushes for important notifications left unread (rules, hours and on/off switch in
// config/reminders.php); every 15 minutes, each person at most once every reminders.every_minutes
Schedule::command('notifications:remind')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->when(fn() => (bool) config('reminders.enabled'));

// Notifications older than 6 months and audits older than 2 years (config/archive.php, each can be
// switched off) go to CSV files in storage/app/private, never served by the web server, and leave the table
Schedule::command('records:archive')
    ->dailyAt('03:45')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60)
    ->when(fn() => (bool) config('archive.enabled'));

// The jobs monitor's records older than 7 days (Administração → Jobs)
Schedule::command('filament-jobs-monitor:prune')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'));

// Approved schedules that are over become completed (nobody else sets that status)
Schedule::command('schedules:complete')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);
