<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleTypeSlot;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\ScheduleReopened;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Its owner puts their cancelled schedule back on (pending again, waiting for a decision), before
 * it starts, instead of booking a new one. For the API (POST /{id}/reopen) and the admin panel.
 *
 * - Only a schedule they still own: one they cancelled while others were on it went to the first
 *   participant (ScheduleParticipation::handOver), and they join that one again instead.
 * - Checked as a new booking would be: the type is still active, the slot (shift) has room, and
 *   they are not on that slot already. A status change alone skips those (ScheduleRulesValidator).
 * - The people cancelled together with it are not put back: they did not choose it, and may have
 *   made other plans. They stay cancelled participants and are told they can join again
 *   (ScheduleReopened); those who only go on approved ones (ScheduleAccess::approvedOnly) are
 *   told once it is approved (ScheduleParticipation::approvedAgain).
 * - The approvers are told it waits for a decision (ScheduleObserver, as for any pending one).
 * - An optional message (why) goes in its messages and is quoted in those notices.
 */
class ScheduleReopen
{
    public static function can(User $user, Schedule $schedule): bool
    {
        return $user->can('update_schedule')
            && $schedule->user_id === $user->id
            && $schedule->status === ScheduleStatus::Cancelled
            && ! $schedule->trashed()
            && ! ScheduleAccess::hasStarted($schedule);
    }

    /** @throws ValidationException when the type or its slot no longer has room for it */
    public static function reopen(User $user, Schedule $schedule, ?string $message = null): Schedule
    {
        $dropped = ScheduleMessages::withDecision($schedule, $user, $message, true, fn() => DB::transaction(function () use ($user, $schedule) {
            static::checkStillBookable($user, $schedule);

            // the others cancelled with it: cancelled participations, quietly (no "left" notices)
            $others = $schedule->schedule_users()->with('user')->get();
            foreach ($others as $participant) {
                if ($participant->user && ScheduleAccess::approvedOnly($participant->user, $schedule)) {
                    // told once it is approved (ScheduleParticipation::approvedAgain)
                    $participant->forceFill(['cancel_reason' => ScheduleUser::CANCELLED_NOT_APPROVED])->saveQuietly();
                }
            }
            if ($others->isNotEmpty()) {
                ScheduleUser::query()->whereKey($others->modelKeys())->update(['cancelled_at' => now()]);
                $schedule->unsetRelation('schedule_users');
            }

            $schedule->status = ScheduleStatus::Pending;
            $schedule->save();

            return $others;
        }), kind: \App\Models\ScheduleMessage::KIND_REOPENED);

        static::tellTheOthers($schedule, $dropped, $user, ScheduleMessages::clean((string) $message) ?: null);

        return $schedule;
    }

    /** @throws ValidationException */
    private static function checkStillBookable(User $user, Schedule $schedule): void
    {
        $rules = ScheduleTypeRules::for($schedule->schedule_type_id);
        if ($rules && ! $rules->isActive()) {
            throw ValidationException::withMessages(['status' => __('This schedule type is not active.')]);
        }

        if (! $schedule->schedule_type_slot_id) {
            return;
        }

        // locked, as joining does: two people taking the last place at once
        $slot = ScheduleTypeSlot::query()->whereKey($schedule->schedule_type_slot_id)->lockForUpdate()->first();
        if (! $slot) {
            return;
        }

        if (ScheduleSlots::scheduleOf($user->id, $slot->id, $schedule)) {
            throw ValidationException::withMessages(['status' => __('This person is already on this slot.')]);
        }

        if ($slot->isFull()) {
            throw ValidationException::withMessages(['status' => __('This slot is full.')]);
        }
    }

    /** @param \Illuminate\Support\Collection<int, ScheduleUser> $dropped */
    private static function tellTheOthers(Schedule $schedule, $dropped, User $owner, ?string $message): void
    {
        $schedule->loadMissing('schedule_type');
        $schedule->unsetRelation('cancelled_schedule_users');

        foreach ($dropped as $participant) {
            $person = $participant->user;

            if (! $person || $person->id === $owner->id || ! $person->status || ! $person->approved_at
                || ! ScheduleAccess::canJoin($person, $schedule)) {
                continue;
            }

            try {
                $person->notify(new ScheduleReopened($schedule, $owner, $message));
            } catch (\Throwable $e) {
                // a mail server hiccup must never undo reopening it
                report($e);
            }
        }
    }
}
