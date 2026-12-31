<?php

namespace App\Notifications;

use App\Models\ScheduleType;
use App\Models\User;
use App\Services\DayBoard;
use App\Services\Mentions;
use Illuminate\Support\Str;

/**
 * Someone wrote on a type's day board: sent to the people on that type's schedules that day
 * and to whoever wrote there before (DayBoard::postMessage), never to its author nor to whoever it
 * mentions (they get MentionedYou). A day report is DayReportPosted.
 */
class DayMessagePosted extends AppNotification
{
    private const PREVIEW_LENGTH = 140;

    /** Can wait for the email summary, like a schedule message. */
    protected function digestible(): bool
    {
        return true;
    }

    public function __construct(
        protected readonly ScheduleType $type,
        protected readonly string $day,
        protected readonly User $author,
        protected readonly string $message,
    ) {
    }

    protected function title(): string
    {
        return __(':name wrote to everyone at :type on :date', [
            'name' => $this->author->name,
            'type' => $this->type->name,
            'date' => DayBoard::dayLabel($this->day),
        ]);
    }

    protected function body(): string
    {
        return Str::limit(Str::squish(Mentions::plain($this->message)), self::PREVIEW_LENGTH);
    }

    protected function path(): string
    {
        return DayBoard::path($this->type->id, $this->day);
    }

    protected function mailLines(): array
    {
        return DayBoard::mailLines($this->message);
    }

    protected function mailActionLabel(): string
    {
        return __('Open the day board');
    }
}
