<?php

namespace App\Notifications;

use App\Models\Schedule;

/**
 * Sent to someone who only goes on approved schedules of the primary type (e.g. an Externo) when
 * the system took them off one that went back to pending (ScheduleParticipation::dropApprovedOnly).
 * They no longer see it; ScheduleApprovedAgain tells them when it is approved again.
 */
class AttendanceCancelledNotApproved extends AppNotification
{
    public function __construct(private readonly Schedule $schedule)
    {
    }

    protected function title(): string
    {
        return __('Your attendance was cancelled');
    }

    protected function body(): string
    {
        return $this->what() . "\n" . __('The schedule is waiting for approval again. You will be told if it is approved, and can join again then.');
    }

    protected function status(): string
    {
        return 'warning';
    }

    /** By email, in full sentences. */
    protected function mailLines(): array
    {
        return [
            __('Your attendance at :type on :date was cancelled because the schedule is no longer approved.', $this->parts()),
            __('You will be told if it is approved again, and can join again then.'),
        ];
    }

    private function what(): string
    {
        return implode(' · ', array_filter([
            $this->schedule->schedule_type?->name,
            $this->schedule->start?->format(config('app.date_time_format')),
        ]));
    }

    /** @return array{type: string, date: ?string} */
    private function parts(): array
    {
        return [
            'type' => $this->schedule->schedule_type?->name ?? __('Schedule'),
            'date' => $this->schedule->start?->format(config('app.date_time_format')),
        ];
    }
}
