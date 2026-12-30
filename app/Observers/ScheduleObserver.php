<?php

namespace App\Observers;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use App\Notifications\ScheduleBookedForYou;
use App\Notifications\SchedulePendingApproval;
use App\Notifications\ScheduleStatusChanged;
use App\Notifications\ScheduleActivity;
use App\Notifications\ScheduleUpdated;
use App\Services\ScheduleActivityFeed;
use App\Services\ScheduleParticipation;
use Spatie\Permission\Models\Permission;

/**
 * One place that tells people about a schedule decision, whatever triggered it:
 * the API, the table or page actions of the admin panel, a widget or a bulk action.
 */
class ScheduleObserver
{
    /** Changes the owner and participants are told about. */
    private const WATCHED = ['start', 'end', 'all_day', 'schedule_type_id', 'description'];

    private const NOTIFIED = [
        ScheduleStatus::Approved,
        ScheduleStatus::Rejected,
        ScheduleStatus::Cancelled,
    ];

    /** A new request is waiting for a decision. */
    public function created(Schedule $schedule): void
    {
        if ($schedule->status === ScheduleStatus::Pending) {
            $this->notifyApprovers($schedule);
        }

        $this->notifyOwnerBookedBySomeoneElse($schedule);

        // "all notifications": everyone else who wants to know
        ScheduleActivityFeed::instance()->booked($schedule);

        // booked already approved: the notices for its day (people added later get theirs on joining)
        if ($schedule->status === ScheduleStatus::Approved) {
            $schedule->loadMissing('user');
            \App\Services\DayBoard::deliverForSchedule($schedule, [$schedule->user]);
        }
    }

    /** Set during quietly(): changes are saved (and audited) without telling anyone. */
    private static bool $quiet = false;

    /**
     * Runs $save without the notices about a change of time, type or description: e.g. a schedule
     * that already happened taking its slot's corrected times (ScheduleSlots::followSlot).
     *
     * @template T
     * @param  callable(): T  $save
     * @return T
     */
    public static function quietly(callable $save): mixed
    {
        $was = static::$quiet;
        static::$quiet = true;
        try {
            return $save();
        } finally {
            static::$quiet = $was;
        }
    }

    public function updated(Schedule $schedule): void
    {
        // primary type, people who only go on approved schedules (e.g. an Externo): taken off one
        // back to pending, invited to join again once approved. First, so the notices below that
        // are about who is on it already leave them out.
        ScheduleParticipation::dropApprovedOnly($schedule);
        ScheduleParticipation::approvedAgain($schedule);

        $this->tellEveryone($schedule);

        $this->deliverDayNotices($schedule);

        // handed over to another owner (update_any_schedule); the owner cancelling tells the new
        // one themselves (ScheduleParticipation::handOver)
        if ($schedule->wasChanged('user_id') && ! ScheduleParticipation::handingOver()) {
            $this->notifyOwnerBookedBySomeoneElse($schedule);
        }

        $this->notifyOfChanges($schedule);

        if (! $schedule->wasChanged('status')) {
            return;
        }

        // e.g. an approved schedule moved to another slot goes back to pending
        if ($schedule->status === ScheduleStatus::Pending) {
            $this->notifyApprovers($schedule);

            return;
        }

        // an admin marked it: its owner did not come (participants keep their own status)
        if ($schedule->status === ScheduleStatus::NotShown) {
            $this->notifyNotShown($schedule);

            return;
        }

        if (! in_array($schedule->status, self::NOTIFIED, true)) {
            return;
        }

        $schedule->loadMissing(['user', 'schedule_type', 'schedule_users.user']);

        $actorId = auth()->id();

        collect([$schedule->user])
            ->merge($schedule->schedule_users->pluck('user'))
            ->filter()
            ->unique('id')
            // the person who made the change already knows
            ->reject(fn($user) => $user->id === $actorId)
            ->each(function ($user) use ($schedule) {
                try {
                    $user->notify(new ScheduleStatusChanged($schedule));
                } catch (\Throwable $e) {
                    // a mail server hiccup must never undo or block an approval
                    report($e);
                }
            });
    }

    /**
     * Approved now, or moved to another day or type while approved: its owner and people get the
     * notices left for that day (DayBoard), each one once.
     */
    private function deliverDayNotices(Schedule $schedule): void
    {
        if ($schedule->status !== ScheduleStatus::Approved
            || ! $schedule->wasChanged(['status', 'start', 'schedule_type_id', 'user_id'])) {
            return;
        }

        $schedule->load(['user', 'schedule_users.user', 'schedule_type']);

        \App\Services\DayBoard::deliverForSchedule(
            $schedule,
            collect([$schedule->user])->merge($schedule->schedule_users->pluck('user'))
        );
    }

    /**
     * "All notifications": approved, cancelled, rejected, or a change of time / type /
     * description (one notice per save; a decision says enough).
     */
    private function tellEveryone(Schedule $schedule): void
    {
        $feed = ScheduleActivityFeed::instance();

        if (static::$quiet) {
            return;
        }

        if ($schedule->wasChanged('status')) {
            $event = match ($schedule->status) {
                ScheduleStatus::Approved => ScheduleActivity::APPROVED,
                ScheduleStatus::Cancelled => ScheduleActivity::CANCELLED,
                ScheduleStatus::Rejected => ScheduleActivity::REJECTED,
                default => null,
            };

            if ($event) {
                $feed->decided($schedule, $event);

                return;
            }
        }

        $changed = array_values(array_intersect(array_keys($schedule->getChanges()), self::WATCHED));
        if ($changed !== []) {
            $feed->changed($schedule, $changed);
        }
    }

    /**
     * The owner and participants, when someone else changed the time, type or description.
     * Not for a save that also approves / rejects / cancels it: that decision is announced
     * already (ScheduleStatusChanged). Not for the internal note: staff only.
     */
    private function notifyOfChanges(Schedule $schedule): void
    {
        $changed = array_values(array_intersect(array_keys($schedule->getChanges()), self::WATCHED));

        if (static::$quiet || $changed === [] || ($schedule->wasChanged('status') && in_array($schedule->status, self::NOTIFIED, true))) {
            return;
        }

        $schedule->loadMissing(['user', 'schedule_type', 'schedule_users.user']);
        $notification = new ScheduleUpdated($schedule, $changed);

        collect([$schedule->wasChanged('user_id') ? null : $schedule->user]) // a new owner was told already
            ->merge($schedule->schedule_users->pluck('user'))
            ->filter(fn($user) => ScheduleUserObserver::shouldTell($user))
            ->unique('id')
            ->each(function ($user) use ($notification) {
                try {
                    $user->notify($notification);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }

    /** The owner, when someone else booked the schedule for them (never for their own booking). */
    private function notifyOwnerBookedBySomeoneElse(Schedule $schedule): void
    {
        $schedule->loadMissing(['user', 'schedule_type']);
        $owner = $schedule->user;

        if (! ScheduleUserObserver::shouldTell($owner)) {
            return;
        }

        try {
            $owner->notify(new ScheduleBookedForYou($schedule, auth()->user()));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The schedule's approvers (approvers()), except the person who made the request. */
    private function notifyApprovers(Schedule $schedule): void
    {
        $schedule->loadMissing(['user', 'schedule_type']);

        static::tellApprovers($schedule, new SchedulePendingApproval($schedule));
    }

    /** The owner is told they were marked as not shown, and so are the approvers. */
    private function notifyNotShown(Schedule $schedule): void
    {
        if (! auth()->check()) {
            return;
        }

        $schedule->loadMissing(['user', 'schedule_type']);
        $owner = $schedule->user;

        if (ScheduleUserObserver::shouldTell($owner)) {
            try {
                $owner->notify(new \App\Notifications\MarkedNotShown($schedule));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        \App\Notifications\NotShownRecorded::tellApprovers($schedule, $owner);
    }

    /**
     * Who decides on this schedule, so nobody hears about types that are not theirs:
     * the managers of its type who may decide on schedules (approve_schedule or
     * update_status_schedule). A type nobody manages that way (or no type): the people who act
     * on every type (`manage_all_schedule_type` or the super admin) and may decide.
     * Only active, approved accounts, never the signed-in person.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function approvers(Schedule $schedule): \Illuminate\Support\Collection
    {
        $permissions = Permission::whereIn('name', \App\Services\ScheduleTypeScope::APPROVAL_PERMISSIONS)->pluck('name')->all();

        if ($permissions === []) {
            return collect();
        }

        $deciders = User::permission($permissions)
            ->where('status', true)
            ->whereNotNull('approved_at')
            ->get()
            ->unique('id');

        $managerIds = $schedule->schedule_type_id
            ? \App\Services\ScheduleTypeScope::managerIds((int) $schedule->schedule_type_id)
            : [];
        $managers = $deciders->filter(fn(User $user) => in_array($user->id, $managerIds, true));

        // decided before leaving out the signed-in person: a manager acting is not a type without managers
        $approvers = $managers->isNotEmpty()
            ? $managers
            : $deciders->filter(fn(User $user) => \App\Services\ScheduleTypeScope::bypasses($user));

        return $approvers
            ->reject(fn(User $user) => $user->id === auth()->id())
            ->values();
    }

    /** Sends a notification to the schedule's approvers (see approvers). */
    public static function tellApprovers(Schedule $schedule, \App\Notifications\AppNotification $notification): void
    {
        static::approvers($schedule)
            ->each(function (User $approver) use ($notification) {
                try {
                    $approver->notify($notification);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }
}
