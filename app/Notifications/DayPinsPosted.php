<?php

namespace App\Notifications;

use App\Models\DayMessage;
use App\Models\ScheduleType;
use App\Services\DayBoard;
use App\Services\Mentions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Pinned day messages for a day someone is going on (DayBoard): a new pin for the people already
 * confirmed, or the pins on top of that day for someone just confirmed (approved, or joined an
 * approved schedule). Never waits for the email summary: it is about their next shift.
 */
class DayPinsPosted extends AppNotification
{
    private const PREVIEW_LENGTH = 140;

    /**
     * @param  Collection<int, DayMessage>  $pins
     */
    public function __construct(
        private readonly ScheduleType $type,
        private readonly string $day,
        private readonly Collection $pins,
    ) {
    }

    protected function status(): string
    {
        return 'warning';
    }

    protected function title(): string
    {
        $replace = ['type' => $this->type->name, 'date' => DayBoard::dayLabel($this->day)];

        if ($this->pins->count() === 1) {
            $author = $this->pins->first()->user?->name;

            return $author
                ? __(':name pinned a notice for :type on :date', ['name' => $author, ...$replace])
                : __('A pinned notice for :type on :date', $replace);
        }

        return __(':count pinned notices for :type on :date', ['count' => $this->pins->count(), ...$replace]);
    }

    protected function body(): string
    {
        return $this->pins
            ->map(fn(DayMessage $pin) => Str::limit(Str::squish(Mentions::plain($pin->body)), self::PREVIEW_LENGTH))
            ->implode("\n");
    }

    protected function path(): string
    {
        return DayBoard::path($this->type->id, $this->day);
    }

    protected function mailLines(): array
    {
        return $this->pins
            ->flatMap(fn(DayMessage $pin) => [
                '**' . DayBoard::escapeMarkdown(($pin->user?->name ?? __('Unknown')) . ' · ' . DayBoard::pinLabel($pin)) . '**',
                ...DayBoard::mailLines($pin->body),
            ])
            ->values()
            ->all();
    }

    protected function mailActionLabel(): string
    {
        return __('Open the day board');
    }
}
