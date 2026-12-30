<?php

namespace App\Http\Handlers\Concerns;

use App\Models\DayMessage;
use App\Models\DayNotice;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\DayBoard;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The day board handlers (DayBoard): a board is there for whoever may read it; anything else,
 * a type without one or a date that is not one, is answered as not found.
 */
trait HandlesDayBoard
{
    use HandlesScheduleMessages;

    /** The type, when it has a board the user may read on that day; null otherwise. */
    protected function boardType(User $user, mixed $typeId, ?string $day): ?ScheduleType
    {
        if (! $day || ! is_numeric($typeId)) {
            return null;
        }

        $type = ScheduleType::query()->find((int) $typeId);

        return $type && DayBoard::canView($user, $type, $day) ? $type : null;
    }

    protected function dayMessage(ScheduleType $type, string $day, mixed $messageId): ?DayMessage
    {
        $message = DayMessage::withTrashed()
            ->where('schedule_type_id', $type->id)
            ->whereDate('date', $day)
            ->whereKey($messageId)
            ->first();

        return $message?->setRelation('schedule_type', $type);
    }

    /** A notice of the type, when the user may read its board (on its first day). */
    protected function visibleNotice(User $user, mixed $typeId, mixed $noticeId): ?DayNotice
    {
        if (! is_numeric($typeId) || ! is_numeric($noticeId)) {
            return null;
        }

        $notice = DayNotice::query()->where('schedule_type_id', (int) $typeId)->whereKey((int) $noticeId)->with('schedule_type')->first();

        return $notice && DayBoard::canView($user, $notice->schedule_type, $notice->date->toDateString()) ? $notice : null;
    }

    /**
     * A notice's days and text, validated: from today on (an edited one may keep its first day),
     * `until_date` (optional: the same day)
     * not before `date` and at most DayBoard::noticeMaxDays() days in all.
     *
     * @return array{date: string, until_date: string, body: string}
     */
    protected function validatedNotice(Request $request, ?DayNotice $editing = null): array
    {
        // a notice that already started keeps its first day
        $kept = $editing && $request->input('date') === $editing->date->toDateString();

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', ...($kept ? [] : ['after_or_equal:' . DayBoard::today()])],
            'until_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
        ]);
        $body = $this->validatedBody($request);
        $until = ($data['until_date'] ?? null) ?: $data['date'];

        $days = \Carbon\Carbon::parse($data['date'])->diffInDays(\Carbon\Carbon::parse($until)) + 1;
        if ($days > DayBoard::noticeMaxDays()) {
            throw ValidationException::withMessages([
                'until_date' => [__('A notice can last at most :days days.', ['days' => DayBoard::noticeMaxDays()])],
            ]);
        }

        return ['date' => $data['date'], 'until_date' => $until, 'body' => $body];
    }
}
