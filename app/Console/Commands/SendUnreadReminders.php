<?php

namespace App\Console\Commands;

use App\Services\UnreadReminders;
use Illuminate\Console\Command;

/**
 * Reminder pushes for important notifications left unread (config/reminders.php). Scheduled
 * every 15 minutes (routes/console.php); does nothing outside the reminder hours.
 */
class SendUnreadReminders extends Command
{
    protected $signature = 'notifications:remind {--force : also outside the reminder hours and with reminders turned off}';

    protected $description = 'Push a reminder to people with important notifications still unread';

    public function handle(UnreadReminders $reminders): int
    {
        $force = (bool) $this->option('force');

        if (! $force && ! config('reminders.enabled')) {
            $this->info('Reminders are turned off (PUSH_REMINDERS).');

            return self::SUCCESS;
        }

        if (! $force && ! UnreadReminders::insideHours(now())) {
            $this->info('Outside the reminder hours.');

            return self::SUCCESS;
        }

        $result = $reminders->send(now());
        $this->info("Reminded: {$result['people']} people, {$result['notifications']} notifications.");

        return self::SUCCESS;
    }
}
