<?php

namespace App\Notifications;

use App\Models\Schedule;
use App\Models\User;

/**
 * Sent to the participant who becomes the owner of a schedule because its owner cancelled
 * (ScheduleParticipation::handOver): the schedule goes on, now theirs.
 */
class ScheduleHandedOverToYou extends AppNotification
{
    /** Who cancelled, kept now: the queued email is written later. */
    private readonly ?string $formerOwner;

    public function __construct(private readonly Schedule $schedule, ?User $formerOwner = null)
    {
        $this->formerOwner = $formerOwner?->name;
    }

    protected function title(): string
    {
        return __('You are now the owner of a schedule');
    }

    protected function body(): string
    {
        $line = implode(' · ', array_filter([
            $this->schedule->schedule_type?->name,
            $this->schedule->start?->format(config('app.date_time_format')),
        ]));

        $why = $this->formerOwner
            ? __(':name cancelled their participation and the schedule is yours now.', ['name' => $this->formerOwner])
            : __('Its owner cancelled their participation and the schedule is yours now.');

        return $line . "\n" . $why;
    }

    protected function path(): string
    {
        return "/schedules/{$this->schedule->id}";
    }
}
