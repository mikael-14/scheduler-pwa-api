<?php

namespace App\Notifications;

use App\Models\DayNotice;
use App\Models\ScheduleType;
use App\Services\DayBoard;
use App\Services\Mentions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Notices for a day someone is going on (DayBoard): a new one for the people already confirmed,
 * or the open ones for someone just confirmed (approved, or joined an approved schedule).
 * Never waits for the email summary: it is about their next shift.
 */
class DayNoticePosted extends AppNotification
{
    private const PREVIEW_LENGTH = 140;

    /**
     * @param  Collection<int, DayNotice>  $notices
     */
    public function __construct(
        private readonly ScheduleType $type,
        private readonly string $day,
        private readonly Collection $notices,
    ) {
    }

    protected function status(): string
    {
        return 'warning';
    }

    protected function title(): string
    {
        $replace = ['type' => $this->type->name, 'date' => DayBoard::dayLabel($this->day)];

        if ($this->notices->count() === 1) {
            $author = $this->notices->first()->user?->name;

            return $author
                ? __(':name left a notice for :type on :date', ['name' => $author, ...$replace])
                : __('A notice for :type on :date', $replace);
        }

        return __(':count notices for :type on :date', ['count' => $this->notices->count(), ...$replace]);
    }

    protected function body(): string
    {
        return $this->notices
            ->map(fn(DayNotice $notice) => Str::limit(Str::squish(Mentions::plain($notice->body)), self::PREVIEW_LENGTH))
            ->implode("\n");
    }

    protected function path(): string
    {
        return DayBoard::path($this->type->id, $this->day);
    }

    protected function mailLines(): array
    {
        return $this->notices
            ->flatMap(fn(DayNotice $notice) => [
                '**' . DayBoard::escapeMarkdown(($notice->user?->name ?? __('Unknown')) . ' · ' . DayBoard::rangeLabel($notice)) . '**',
                ...DayBoard::mailLines($notice->body),
            ])
            ->values()
            ->all();
    }

    protected function mailActionLabel(): string
    {
        return __('Open the day board');
    }
}
