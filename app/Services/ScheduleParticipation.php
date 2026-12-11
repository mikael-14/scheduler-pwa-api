<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleTypeSlot;
use App\Models\ScheduleUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Joining and leaving other people's schedules, for the API (PWA) and the admin panel. Who may do
 * it: ScheduleAccess::canJoin / canLeave.
 *
 * - Joining adds the person with the schedule's status: an approved schedule stays approved, and
 *   someone the primary rule does not allow there is refused (PrimaryScheduleRule).
 * - Leaving cancels the participation (a soft delete, ScheduleUser::cancelled_at): it stays on the
 *   schedule as cancelled, and an approved schedule that relied on them goes back to pending.
 * - Joining again after cancelling restores that same row, with the schedule's status at that moment.
 * - The owner, the other people on it and the approvers are told (ScheduleUserObserver).
 */
class ScheduleParticipation
{
    public static function join(User $user, Schedule $schedule): ScheduleUser
    {
        return DB::transaction(function () use ($user, $schedule) {
            // the check before (ScheduleAccess::canJoin) ran unlocked: two people taking the last
            // place at once both passed it
            static::lockRoomOnSlot($schedule);

            $cancelled = $schedule->cancelled_schedule_users()->where('user_id', $user->id)->first();

            if ($cancelled) {
                $cancelled->restore();

                return $cancelled;
            }

            return $schedule->schedule_users()->create(['user_id' => $user->id]);
        });
    }

    public static function leave(User $user, Schedule $schedule): void
    {
        $schedule->schedule_users()->where('user_id', $user->id)->first()?->delete();
    }

    /**
     * From ScheduleObserver: a primary schedule went back to pending. The people on it who only go
     * on approved ones (ScheduleAccess::approvedOnly, e.g. an Externo) are taken off, marked
     * CANCELLED_NOT_APPROVED: they are told (ScheduleUserObserver) and, once it is approved again,
     * told they can join again (approvedAgain). The owner, the others and the approvers hear it
     * like any cancellation.
     */
    public static function dropApprovedOnly(Schedule $schedule): void
    {
        if (! $schedule->wasChanged('status') || $schedule->status !== ScheduleStatus::Pending) {
            return;
        }

        // their status first (as Schedule::updated does too): an approved participant leaving
        // would make the primary rule check the hours again, for someone who covers nobody
        $schedule->shareStatusWithParticipants();

        $dropped = $schedule->schedule_users()->with('user')->get()
            ->filter(fn(ScheduleUser $participant) => $participant->user && ScheduleAccess::approvedOnly($participant->user, $schedule));

        foreach ($dropped as $participant) {
            $participant->forceFill(['cancel_reason' => ScheduleUser::CANCELLED_NOT_APPROVED])->saveQuietly();
            $participant->delete();
        }

        if ($dropped->isNotEmpty()) {
            // the notices that follow (changes, back to pending) are not for them any more
            $schedule->unsetRelation('schedule_users');
        }
    }

    /**
     * From ScheduleObserver: a primary schedule is approved again. Whoever dropApprovedOnly took off
     * is told they can join again, when they still can (it has not started, a place is free...).
     * Told once: the mark goes, and they stay a plain cancelled participation.
     */
    public static function approvedAgain(Schedule $schedule): void
    {
        if (! $schedule->wasChanged('status') || $schedule->status !== ScheduleStatus::Approved) {
            return;
        }

        $dropped = $schedule->cancelled_schedule_users()
            ->where('cancel_reason', ScheduleUser::CANCELLED_NOT_APPROVED)
            ->with('user')
            ->get();

        if ($dropped->isEmpty()) {
            return;
        }

        ScheduleUser::onlyTrashed()->whereKey($dropped->modelKeys())->update(['cancel_reason' => null]);
        $schedule->loadMissing('schedule_type');

        foreach ($dropped as $participant) {
            $user = $participant->user;

            if (! $user || ! $user->status || ! $user->approved_at || ! ScheduleAccess::canJoin($user, $schedule)) {
                continue;
            }

            try {
                $user->notify(new \App\Notifications\ScheduleApprovedAgain($schedule));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Admin panel: a cancelled participation put back, as if they joined again. */
    /** Admin panel: a cancelled participant back on the schedule, only while its slot has room. */
    public static function restore(ScheduleUser $participant): void
    {
        DB::transaction(function () use ($participant) {
            $schedule = Schedule::withTrashed()->find($participant->schedule_id);
            if ($schedule) {
                static::lockRoomOnSlot($schedule);
            }

            $participant->restore();
        });
    }

    /**
     * A slot (shift): locks it for the rest of the transaction, so people are added to it one at a
     * time, and refuses when it has no place left (pending ones count too: ScheduleTypeSlot::isFull).
     * Runs inside a transaction.
     *
     * @throws ValidationException when the slot is full
     */
    private static function lockRoomOnSlot(Schedule $schedule): void
    {
        if (! $schedule->schedule_type_slot_id) {
            return;
        }

        $slot = ScheduleTypeSlot::query()->whereKey($schedule->schedule_type_slot_id)->lockForUpdate()->first();
        if ($slot?->isFull()) {
            throw ValidationException::withMessages(['schedule' => __('This slot is full.')]);
        }
    }

    /** Admin panel: a cancelled participation removed from the schedule for good (audited). */
    public static function removeForGood(ScheduleUser $participant): void
    {
        $participant->forceDelete();
    }
}
