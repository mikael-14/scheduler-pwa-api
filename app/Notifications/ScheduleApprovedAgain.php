<?php

namespace App\Notifications;

use App\Models\Schedule;

/**
 * Sent to whoever the system took off a primary schedule that went back to pending
 * (AttendanceCancelledNotApproved) once it is approved again and they can still join it
 * (ScheduleParticipation::approvedAgain). They are not put back: they join again if they want to.
 */
class ScheduleApprovedAgain extends AppNotification
{
    public function __construct(private readonly Schedule $schedule)
    {
    }

    protected function title(): string
    {
        return __('A schedule you were on is approved again');
    }

    protected function body(): string
    {
        $line = implode(' · ', array_filter([
            $this->schedule->schedule_type?->name,
            $this->schedule->start?->format(config('app.date_time_format')),
        ]));

        return $line . "\n" . __('You can join it again until it starts.');
    }

    protected function status(): string
    {
        return 'success';
    }

    /** By email, in full sentences. */
    protected function mailLines(): array
    {
        return [
            __(':type on :date is approved again.', [
                'type' => $this->schedule->schedule_type?->name ?? __('Schedule'),
                'date' => $this->schedule->start?->format(config('app.date_time_format')),
            ]),
            __('If you still want to go, you can join again in the app until it starts.'),
        ];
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
