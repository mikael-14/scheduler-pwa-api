<?php

namespace App\Notifications;

use App\Services\DayBoard;

/**
 * Someone told how their day went ("how did it go", a day report: DayBoard::postMessage): sent to
 * everyone who reads that day's board, right away (never in the email summary), so the next
 * teams know.
 */
class DayReportPosted extends DayMessagePosted
{
    protected function digestible(): bool
    {
        return false;
    }

    protected function title(): string
    {
        return __(':name told how :type went on :date', [
            'name' => $this->author->name,
            'type' => $this->type->name,
            'date' => DayBoard::dayLabel($this->day),
        ]);
    }
}
