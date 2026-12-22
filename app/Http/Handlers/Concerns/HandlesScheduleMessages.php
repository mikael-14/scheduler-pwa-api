<?php

namespace App\Http\Handlers\Concerns;

use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\User;
use App\Services\ScheduleAccess;
use App\Services\ScheduleMessages;
use Illuminate\Validation\ValidationException;

/**
 * The schedule message handlers: a schedule's thread is there for whoever can see the schedule
 * (the same as GET /schedules/{id}), on any status.
 */
trait HandlesScheduleMessages
{
    /** The schedule, when the user can see it; null otherwise (answered as not found). */
    protected function visibleSchedule(User $user, mixed $id): ?Schedule
    {
        return ScheduleAccess::scopeVisible(Schedule::query(), $user)->whereKey($id)->first();
    }

    /** One message of the schedule, deleted ones included. */
    protected function scheduleMessage(Schedule $schedule, mixed $messageId): ?ScheduleMessage
    {
        $message = $schedule->messages()->withTrashed()->whereKey($messageId)->first();

        return $message?->setRelation('schedule', $schedule);
    }

    /** The message's text, validated: not empty once cleaned up, not too long. */
    protected function validatedBody(\Illuminate\Http\Request $request): string
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:' . ScheduleMessage::maxLength()],
        ]);

        if (ScheduleMessages::clean($data['body']) === '') {
            throw ValidationException::withMessages(['body' => [__('Write a message.')]]);
        }

        return $data['body'];
    }

    protected function messageForbidden(string $message, string $code)
    {
        return response()->json(['message' => $message, 'code' => $code], 403);
    }
}
