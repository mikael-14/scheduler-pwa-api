<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleTypeSlot;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Models\ScheduleMessage;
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
 * - Joining shows in the schedule's messages as an event ("Rita · Entrou"), as leaving does.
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
                $participant = $cancelled;
            } else {
                $participant = $schedule->schedule_users()->create(['user_id' => $user->id]);
            }

            // in the thread too; the join notice already tells the others
            ScheduleMessages::event($schedule, $user, ScheduleMessage::KIND_JOINED);

            return $participant;
        });
    }

    public static function leave(User $user, Schedule $schedule): void
    {
        $schedule->schedule_users()->where('user_id', $user->id)->first()?->delete();
    }

    /** Set while handOver() changes the owner: no "booked for you", and no update_any_schedule needed. */
    private static bool $handingOver = false;

    public static function handingOver(): bool
    {
        return self::$handingOver;
    }

    /**
     * The participant who would take the schedule over if its owner cancelled: the first one to
     * join (pending or approved) who may own it. Not someone who only goes on approved ones
     * (ScheduleAccess::approvedOnly), nor an inactive account, nor, on a whole-day schedule, someone
     * who may not have one (AllDayRule). Null: cancelling cancels it for everyone.
     */
    public static function successor(Schedule $schedule): ?ScheduleUser
    {
        // nobody on it (relation already loaded, e.g. by the transformer): nothing to look up
        if ($schedule->relationLoaded('schedule_users') && $schedule->schedule_users->isEmpty()) {
            return null;
        }

        // whole accounts (the approval and permission checks need more than a list loads)
        return $schedule->schedule_users()->with('user')->get()
            ->filter(fn(ScheduleUser $participant) => in_array($participant->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true))
            ->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->first(function (ScheduleUser $participant) use ($schedule) {
                $user = $participant->user;

                return $user
                    && $user->status
                    && $user->approved_at
                    && ! ScheduleAccess::approvedOnly($user, $schedule)
                    && (! $schedule->all_day || AllDayRule::mayBook($user));
            });
    }

    /**
     * The owner cancels a schedule other people are on: it goes on without them. The first
     * participant to join (successor()) becomes its owner, and the old owner stays on it as a
     * cancelled participant, as if they had left. The schedule keeps its status; the primary rule
     * is checked again as when someone leaves (an approved one nobody may go alone on any more goes
     * back to pending). The new owner is told, and the others hear the old owner left.
     *
     * @return User|null the new owner; null when nobody can take it over (cancel it for everyone)
     */
    public static function handOver(Schedule $schedule): ?User
    {
        return DB::transaction(function () use ($schedule) {
            $successor = static::successor($schedule);

            if (! $successor) {
                return null;
            }

            $oldOwnerId = $schedule->user_id;
            $newOwner = $successor->user;

            $was = self::$handingOver;
            self::$handingOver = true;
            try {
                // Schedule::updated removes the new owner's participation for good
                $schedule->user_id = $newOwner->id;
                $schedule->save();
            } finally {
                self::$handingOver = $was;
            }

            if ($oldOwnerId) {
                // on it as a participant (quietly: they never joined), then cancelled like leaving,
                // which tells the new owner, the others and the approvers they left
                ScheduleUser::onlyTrashed()->where('schedule_id', $schedule->id)->where('user_id', $oldOwnerId)->forceDelete();
                $former = new ScheduleUser([
                    'schedule_id' => $schedule->id,
                    'user_id' => $oldOwnerId,
                    'status' => Schedule::statusForNewParticipant($schedule->id) ?? ScheduleStatus::Pending,
                ]);
                $former->saveQuietly();
                $former->delete();
            }

            if ($newOwner->id !== auth()->id() && $newOwner->status && $newOwner->approved_at) {
                try {
                    $newOwner->notify(new \App\Notifications\ScheduleHandedOverToYou(
                        $schedule->fresh(['schedule_type']),
                        $oldOwnerId ? User::find($oldOwnerId) : null,
                    ));
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            $schedule->unsetRelation('schedule_users');
            $schedule->unsetRelation('user');

            return $newOwner;
        });
    }

    /**
     * The admin panel's forms (Edit page, calendar modal): the signed-in owner set the status to
     * cancelled. Their participants are stored already (Filament saves them first), so: the rest of
     * the form is saved as usual, then the schedule is handed over (handOver), or cancelled for
     * everyone when nobody can take it over. Anything else is saved by $update unchanged.
     *
     * @param callable(array): mixed $update saves the form's data on $schedule
     * @return User|null the new owner, when it was handed over
     */
    public static function saveFromForm(Schedule $schedule, array $data, callable $update): ?User
    {
        if (! static::ownerCancels($schedule, $data)) {
            $update($data);

            return null;
        }

        unset($data['status']);
        $update($data);
        $schedule->refresh();

        $newOwner = static::handOver($schedule);
        if (! $newOwner) {
            $schedule->update(['status' => ScheduleStatus::Cancelled]);
        }

        return $newOwner;
    }

    /** The signed-in owner cancels it (pending or approved, before it starts). */
    private static function ownerCancels(Schedule $schedule, array $data): bool
    {
        $status = $data['status'] ?? null;
        $status = $status instanceof ScheduleStatus ? $status : ScheduleStatus::tryFrom((string) $status);
        $user = auth()->user();

        return $schedule->exists
            && $status === ScheduleStatus::Cancelled
            && $user instanceof User
            && $schedule->user_id === $user->id
            && ScheduleAccess::canCancel($user, $schedule);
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
