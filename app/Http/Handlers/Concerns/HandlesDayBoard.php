<?php

namespace App\Http\Handlers\Concerns;

use App\Models\DayMessage;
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

    /**
     * A new message's text and what it is: `pinned` (on top of that day: from today on) or `report`
     * ("how did it go": only once the author's own schedule that day has started), not both.
     *
     * @return array{body: string, pinned: bool, report: bool}
     */
    protected function validatedPost(Request $request, ScheduleType $type, string $day): array
    {
        $flags = $request->validate([
            'pinned' => ['sometimes', 'boolean'],
            'report' => ['sometimes', 'boolean', 'prohibited_if_accepted:pinned'],
        ]);
        $body = $this->validatedBody($request);
        $pinned = (bool) ($flags['pinned'] ?? false);
        $report = (bool) ($flags['report'] ?? false);

        if ($pinned && ($problem = DayBoard::pinProblem($day, $day))) {
            throw ValidationException::withMessages(['pinned' => [$problem]]);
        }

        if ($report && ! DayBoard::mayReport($request->user(), $type, $day)) {
            throw ValidationException::withMessages([
                'report' => [__('Only the people of that day can tell how it went, once their schedule has started.')],
            ]);
        }

        return ['body' => $body, 'pinned' => $pinned, 'report' => $report];
    }

    /** The last day a pin stays on top (`pinned_until`, null = unpin), valid for its day. */
    protected function validatedPinUntil(Request $request, DayMessage $message): ?string
    {
        $data = $request->validate([
            'pinned_until' => ['present', 'nullable', 'date_format:Y-m-d'],
        ]);
        $until = $data['pinned_until'] ?? null;

        if ($until !== null && ($problem = DayBoard::pinProblem($message->date->toDateString(), $until))) {
            throw ValidationException::withMessages(['pinned_until' => [$problem]]);
        }

        return $until;
    }
}
