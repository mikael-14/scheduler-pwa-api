<?php

namespace App\Notifications;

use App\Models\Schedule;
use App\Models\User;

/**
 * Its owner put a cancelled schedule back on (ScheduleReopen): sent to the people who were
 * cancelled together with it and can still join it. They are not put back: they join again if
 * they want to.
 */
class ScheduleReopened extends AppNotification
{
    public function __construct(
        private readonly Schedule $schedule,
        private readonly User $owner,
        /** what the owner wrote, also posted in the schedule's messages */
        private readonly ?string $message = null,
    ) {
    }

    protected function title(): string
    {
        return __(':name put a cancelled schedule back on', ['name' => $this->owner->name]);
    }

    protected function body(): string
    {
        $line = implode(' · ', array_filter([
            $this->schedule->schedule_type?->name,
            $this->schedule->start?->format(config('app.date_time_format')),
        ]));
        $body = $line . "\n" . __('You can join it again until it starts.');

        return filled($this->message) ? $body . "\n“" . $this->message . '”' : $body;
    }

    protected function status(): string
    {
        return 'info';
    }

    /** By email, in full sentences. */
    protected function mailLines(): array
    {
        return array_values(array_filter([
            __(':name put :type on :date back on. It waits for approval again.', [
                'name' => $this->owner->name,
                'type' => $this->schedule->schedule_type?->name ?? __('Schedule'),
                'date' => $this->schedule->start?->format(config('app.date_time_format')),
            ]),
            filled($this->message) ? '“' . $this->message . '”' : null,
            __('You were cancelled together with it. If you still want to go, you can join again in the app until it starts.'),
        ]));
    }

    protected function mailActionLabel(): string
    {
        return __('Open the schedule');
    }

    protected function path(): string
    {
        return "/schedules/{$this->schedule->id}";
    }
}
