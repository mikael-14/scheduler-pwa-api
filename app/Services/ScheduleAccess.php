<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleUser;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Who may do what with a schedule, for the API and the admin panel (SchedulePolicy).
 *
 * - `view_any_schedule` opens the shared agenda; without `view_inactive_schedule` it only shows
 *   pending / approved / completed schedules and the person's own (no pending ones of the primary type for
 *   someone who cannot book: approvedOnly).
 * - A person changes or deletes their own schedules until they start; other people's need the
 *   *_any_schedule permissions. Once started nothing changes but the staff's internal note (and
 *   participants marked as not shown), unless they have `update_past_schedule`: updates go in
 *   the schedule's messages.
 * - `participate_schedule` / `cancel_participation_schedule`: join / leave other people's schedules.
 * - Approving / rejecting / setting any status is limited to the approval permissions, and the
 *   primary type has its own rule (PrimaryScheduleRule).
 * - The approval, *_any_schedule, update_past and view_inactive permissions only hold on the types
 *   the person manages (ScheduleTypeScope), unless they have `manage_all_schedule_type`. Without a
 *   schedule (whole screens, form options) "somewhere" is enough; each schedule is checked on its own.
 */
class ScheduleAccess
{
    /** Other people's schedules everyone sees; the other statuses need `view_inactive_schedule`. */
    public const SEEN_BY_EVERYONE = [ScheduleStatus::Pending, ScheduleStatus::Approved, ScheduleStatus::Completed];

    /**
     * Approvers and admins: may read internal notes and touch other people's schedules. With a
     * schedule, of its type; without, of at least one type.
     */
    public static function isStaff(User $user, ?Schedule $schedule = null): bool
    {
        return static::has($user, 'approve_schedule', $schedule)
            || static::has($user, 'update_status_schedule', $schedule)
            || static::has($user, 'update_any_schedule', $schedule);
    }

    /** The internal note is read and written by staff only (API, admin panel, calendar). */
    public static function seesInternalNote(mixed $user, ?Schedule $schedule = null): bool
    {
        return $user instanceof User && static::isStaff($user, $schedule);
    }

    /**
     * From Schedule::saving: only staff of the schedule's type (its type as saved, so also after a
     * move) write its internal note, on every path (admin form, calendar, API). Anyone else's change
     * is dropped: the note keeps what it had (a new schedule: none). Tasks without a user are not limited.
     */
    public static function enforceInternalNote(Schedule $schedule): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $schedule->isDirty('internal_note')) {
            return;
        }

        if (! static::seesInternalNote($user, $schedule)) {
            $schedule->internal_note = $schedule->exists ? $schedule->getOriginal('internal_note') : null;
        }
    }

    /**
     * The permission on the schedule's type (ScheduleTypeScope), or, without a schedule, on at
     * least one type.
     */
    public static function has(User $user, string $permission, ?Schedule $schedule = null): bool
    {
        return $schedule
            ? ScheduleTypeScope::can($user, $permission, $schedule)
            : ScheduleTypeScope::canSomewhere($user, $permission);
    }

    /**
     * What the shared agenda shows. With `view_inactive_schedule`, everything of the types they
     * manage (every type with `manage_all_schedule_type`). Otherwise only pending, approved
     * and completed schedules, plus the person's own and the ones they take part in (whatever their status).
     */
    public static function scopeVisible(Builder $query, User $user): Builder
    {
        $seesInactive = $user->can('view_inactive_schedule');

        if ($seesInactive && ScheduleTypeScope::bypasses($user)) {
            return $query;
        }

        $managed = $seesInactive ? ScheduleTypeScope::managedTypeIds($user) : [];

        // pending ones of the primary type stay hidden from people who only go on approved ones
        $hiddenPending = static::cannotBook($user) ? static::primaryTypeIds() : [];

        return $query->where(function (Builder $visible) use ($user, $managed, $hiddenPending) {
            $visible->where(fn(Builder $seen) => $seen->whereIn('status', self::SEEN_BY_EVERYONE)
                ->when($hiddenPending !== [], fn(Builder $q) => $q->where(fn(Builder $shown) => $shown
                    ->where('status', '!=', ScheduleStatus::Pending)
                    ->orWhereNotIn('schedule_type_id', $hiddenPending))))
                ->orWhere('user_id', $user->id)
                ->orWhereHas('schedule_users', fn(Builder $su) => $su->where('user_id', $user->id))
                ->when($managed !== [], fn(Builder $q) => $q->orWhereIn('schedule_type_id', $managed));
        });
    }

    public static function canView(User $user, Schedule $schedule): bool
    {
        return ScheduleTypeScope::can($user, 'view_inactive_schedule', $schedule)
            || (in_array($schedule->status, self::SEEN_BY_EVERYONE, true)
                && ! ($schedule->status === ScheduleStatus::Pending && static::approvedOnly($user, $schedule)))
            || static::isOwnerOrParticipant($user, $schedule);
    }

    /**
     * The primary type (the shelter), for someone who cannot book (no `create_schedule`, e.g. an
     * Externo): they only go on approved schedules. They see and join only those, and are taken off
     * one that goes back to pending (ScheduleParticipation::dropApprovedOnly), until it is approved
     * again. Other types are not affected.
     */
    public static function approvedOnly(User $user, Schedule $schedule): bool
    {
        return static::cannotBook($user)
            && in_array((int) $schedule->schedule_type_id, static::primaryTypeIds(), true);
    }

    private static function cannotBook(User $user): bool
    {
        return ! $user->can('create_schedule');
    }

    /** @return list<int> */
    private static function primaryTypeIds(): array
    {
        return \App\Models\ScheduleType::query()->where('primary', true)->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    /** Started before today: only `update_past_schedule` may change it or take part in it. */
    public static function isPastLocked(User $user, Schedule $schedule): bool
    {
        $tz = config('app.timezone');

        return $schedule->start
            && $schedule->start->copy()->setTimezone($tz)->lt(now($tz)->startOfDay())
            && ! ScheduleTypeScope::can($user, 'update_past_schedule', $schedule);
    }

    /** Its start time has come and the user lacks `update_past_schedule`: no more full edits or deleting. */
    public static function isStartLocked(User $user, Schedule $schedule): bool
    {
        return static::hasStarted($schedule) && ! ScheduleTypeScope::can($user, 'update_past_schedule', $schedule);
    }

    /** Own schedules (or anyone's with `update_any_schedule`), everything, until they start. */
    public static function canUpdate(User $user, Schedule $schedule): bool
    {
        return static::isOwnerOrEditor($user, $schedule)
            && ! static::isStartLocked($user, $schedule);
    }

    /**
     * Opens the edit form: like canUpdate, and once it started also, while it is still pending or
     * approved (not completed, cancelled, rejected or not shown), with everything locked but the
     * staff's internal note and participants marked as not shown (startedLimits). The description
     * is fixed once it started: updates go in its messages.
     */
    public static function canOpenEdit(User $user, Schedule $schedule): bool
    {
        return static::canUpdate($user, $schedule)
            || (static::isOwnerOrEditor($user, $schedule)
                && in_array($schedule->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true));
    }

    /** Started: the edit form opens, but only the staff's note and not shown change (canOpenEdit without canUpdate). */
    public static function startedLimits(User $user, Schedule $schedule): bool
    {
        return ! static::canUpdate($user, $schedule) && static::canOpenEdit($user, $schedule);
    }

    /** Started, staff of its type: the internal note is the one thing they still change (without update_past_schedule). */
    public static function canUpdateNoteOnly(User $user, Schedule $schedule): bool
    {
        return static::startedLimits($user, $schedule) && static::isStaff($user, $schedule);
    }

    private static function isOwnerOrEditor(User $user, Schedule $schedule): bool
    {
        return $schedule->user_id === $user->id || ScheduleTypeScope::can($user, 'update_any_schedule', $schedule);
    }

    /** What a started schedule keeps, for whoever lacks `update_past_schedule` (updates go in its messages). */
    public const FIXED_ONCE_STARTED = ['start', 'end', 'all_day', 'schedule_type_id', 'schedule_type_slot_id', 'user_id', 'description'];

    /**
     * From Schedule::saving: once a schedule started, its times, type, owner and description only
     * change with `update_past_schedule`, and its status only by approvers / admins (not shown, ...),
     * on every path (API, admin form, calendar drag). Tasks without a user are not limited.
     */
    public static function enforceStartLock(Schedule $schedule): void
    {
        $user = auth()->user();

        // its slot's times were corrected by a manager: the schedule follows (ScheduleSlots::followSlot)
        if (! $user instanceof User || ! $schedule->exists || ScheduleSlots::following()) {
            return;
        }

        // the start before this change: moving a started schedule to later does not unlock it
        $start = $schedule->getOriginal('start');
        if (! $start || $start->gt(now()) || ScheduleTypeScope::can($user, 'update_past_schedule', $schedule)) {
            return;
        }

        $problem = __('This schedule has already started: it can no longer be changed. Post updates in its messages.');

        if ($schedule->isDirty(self::FIXED_ONCE_STARTED)) {
            $field = $schedule->isDirty(array_diff(self::FIXED_ONCE_STARTED, ['description'])) ? 'start' : 'description';
            static::fail($field, __('This schedule cannot be changed'), $problem);
        }

        if ($schedule->isDirty('status') && ! static::canApprove($user, $schedule)) {
            static::failStatus($problem);
        }
    }

    /**
     * From Schedule::saving (first): an approved schedule moved (times, whole day, type) by someone
     * who may not approve it in its (new) type waits for approval again: the approval was for a
     * different slot. On every path (API, admin form, calendar modal). Not when the change also
     * sets the status (that is checked as a status change), nor for tasks.
     */
    public static function resetApprovalWhenMoved(Schedule $schedule): void
    {
        $user = auth()->user();

        // moved with its slot by a manager (ScheduleSlots::followSlot): the approval stands
        if (! $user instanceof User || ! $schedule->exists || $schedule->isDirty('status') || ScheduleSlots::following()) {
            return;
        }

        if ($schedule->status === ScheduleStatus::Approved
            && $schedule->isDirty(['start', 'end', 'all_day', 'schedule_type_id', 'schedule_type_slot_id'])
            && ! static::canApprove($user, $schedule)) {
            $schedule->status = ScheduleStatus::Pending;
        }
    }

    /**
     * From Schedule::saving: someone else's schedule moves to another type only if the person
     * may edit it in both (`update_any_schedule` on each, ScheduleTypeScope). Their own moves
     * freely; tasks without a user are not limited.
     */
    public static function enforceTypeScope(Schedule $schedule): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $schedule->exists || ! $schedule->isDirty('schedule_type_id')) {
            return;
        }

        if ((int) $schedule->getOriginal('user_id') === $user->id && (int) $schedule->user_id === $user->id) {
            return;
        }

        if (! ScheduleTypeScope::can($user, 'update_any_schedule', $schedule->getOriginal('schedule_type_id'))
            || ! ScheduleTypeScope::can($user, 'update_any_schedule', $schedule->schedule_type_id)) {
            static::fail('schedule_type_id', __('This action is unauthorized.'), __('You can only move schedules between the types you manage.'));
        }
    }

    /**
     * `participate_schedule`: join someone else's pending or approved schedule, from today on
     * (only approved ones of the primary type for someone who cannot book: approvedOnly).
     * The participation has the schedule's status: joining an approved one keeps it approved.
     * Whole-day schedules are not joined: their owner or an admin adds the people.
     */
    public static function canJoin(User $user, Schedule $schedule): bool
    {
        return $user->can('participate_schedule')
            && $schedule->user_id !== $user->id
            && ! $schedule->all_day
            && ($schedule->status === ScheduleStatus::Approved
                || ($schedule->status === ScheduleStatus::Pending && ! static::approvedOnly($user, $schedule)))
            && ! static::isPastLocked($user, $schedule)
            && ! static::participation($user, $schedule)
            // joining again after cancelling: like cancelling, only before it starts
            && (! static::cancelledParticipation($user, $schedule) || ! static::hasStarted($schedule))
            // a slot (shift): not when it is full, nor for someone already on it
            && ! static::slotIsFull($schedule)
            && ! ($schedule->schedule_type_slot_id && ScheduleSlots::scheduleOf($user->id, $schedule->schedule_type_slot_id, $schedule));
    }

    /** Booked on a slot (shift) that has as many people as it takes, on all its schedules. */
    public static function slotIsFull(Schedule $schedule): bool
    {
        if (! $schedule->schedule_type_slot_id) {
            return false;
        }

        $slot = $schedule->relationLoaded('slot') ? $schedule->slot : $schedule->slot()->first();

        return $slot !== null && $slot->isFull();
    }

    /**
     * `cancel_participation_schedule`: cancel their participation (pending or approved), before
     * the schedule starts. It stays on the schedule as cancelled; they can join again.
     */
    public static function canLeave(User $user, Schedule $schedule): bool
    {
        $participation = static::participation($user, $schedule);

        return $user->can('cancel_participation_schedule')
            && $participation
            && in_array($participation->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true)
            && ! static::hasStarted($schedule);
    }

    /** The user's cancelled participation in the schedule, if they cancelled (or were taken off). */
    public static function cancelledParticipation(User $user, Schedule $schedule): ?ScheduleUser
    {
        return $schedule->relationLoaded('cancelled_schedule_users')
            ? $schedule->cancelled_schedule_users->firstWhere('user_id', $user->id)
            : $schedule->cancelled_schedule_users()->where('user_id', $user->id)->first();
    }

    /** The user's (not cancelled) participation in the schedule, if any. */
    public static function participation(User $user, Schedule $schedule): ?ScheduleUser
    {
        return $schedule->relationLoaded('schedule_users')
            ? $schedule->schedule_users->firstWhere('user_id', $user->id)
            : $schedule->schedule_users()->where('user_id', $user->id)->first();
    }

    public static function isOwnerOrParticipant(User $user, Schedule $schedule): bool
    {
        return $schedule->user_id === $user->id || (bool) static::participation($user, $schedule);
    }

    /**
     * `approve_schedule`: approve or reject pending schedules and nothing else.
     * `update_status_schedule`: put any status on any schedule (not_shown once it started; never
     * completed, which schedules:complete sets). Neither lets the holder edit a schedule's content
     * (that is `update_schedule`).
     */
    public static function canApprove(User $user, ?Schedule $schedule = null): bool
    {
        return static::has($user, 'approve_schedule', $schedule) || static::has($user, 'update_status_schedule', $schedule);
    }

    public static function canSetAnyStatus(User $user, ?Schedule $schedule = null): bool
    {
        return static::has($user, 'update_status_schedule', $schedule);
    }

    /** Its start time has come (a whole-day schedule: its first day has begun). */
    public static function hasStarted(Schedule $schedule): bool
    {
        return $schedule->start !== null && $schedule->start->lte(now());
    }

    /**
     * The person who created it (or `update_any_schedule`) cancels a pending or approved schedule,
     * up to its start. Approvers reject instead; deleting is only done in the admin panel.
     */
    public static function canCancel(User $user, Schedule $schedule, ?ScheduleStatus $from = null): bool
    {
        return $user->can('update_schedule')
            && ($schedule->user_id === $user->id || ScheduleTypeScope::can($user, 'update_any_schedule', $schedule))
            && in_array($from ?? $schedule->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true)
            && ! static::hasStarted($schedule);
    }

    /** `update_status_schedule`: the owner of an approved (or completed) schedule did not come. */
    public static function canMarkNotShown(User $user, Schedule $schedule, ?ScheduleStatus $from = null): bool
    {
        return static::canSetAnyStatus($user, $schedule)
            && static::hasStarted($schedule)
            && in_array($from ?? $schedule->status, [ScheduleStatus::Approved, ScheduleStatus::Completed], true);
    }

    /** The schedule's owner (or `update_status_schedule`): one of its approved participants did not come. */
    public static function canMarkParticipantNotShown(User $user, Schedule $schedule, ScheduleUser $participant, ?ScheduleStatus $from = null): bool
    {
        return ($schedule->user_id === $user->id || static::canSetAnyStatus($user, $schedule))
            && static::hasStarted($schedule)
            && in_array($from ?? $participant->status, [ScheduleStatus::Approved, ScheduleStatus::Completed], true);
    }

    /**
     * Whether the user may move a schedule from one status to another, wherever it happens (API,
     * admin panel form, calendar, table actions). $from is null for a new schedule.
     * Completed is never chosen: only schedules:complete sets it.
     */
    public static function mayChangeStatus(User $user, Schedule $schedule, ?ScheduleStatus $from, ScheduleStatus $to): bool
    {
        if ($to === $from) {
            return true;
        }

        return match ($to) {
            ScheduleStatus::Pending => true,
            ScheduleStatus::Approved, ScheduleStatus::Rejected => static::canApprove($user, $schedule),
            ScheduleStatus::Cancelled => static::canSetAnyStatus($user, $schedule) || ($from && static::canCancel($user, $schedule, $from)),
            ScheduleStatus::NotShown => $from !== null && static::canMarkNotShown($user, $schedule, $from),
            ScheduleStatus::Completed => false,
        };
    }

    /**
     * Participants: completed only by schedules:complete, not shown by the owner once it started.
     * Otherwise they are not decided on their own: only the schedule's own status is allowed.
     */
    public static function mayChangeParticipantStatus(User $user, ScheduleUser $participant, ?ScheduleStatus $from, ScheduleStatus $to): bool
    {
        if ($to === $from) {
            return true;
        }

        $schedule = $participant->schedule_id ? $participant->schedule()->first() : null;

        return match ($to) {
            ScheduleStatus::Completed => false,
            ScheduleStatus::NotShown => $from !== null
                && $schedule
                && static::canMarkParticipantNotShown($user, $schedule, $participant, $from),
            default => $schedule === null || $schedule->status === $to,
        };
    }

    /**
     * From Schedule::saving: a status change by a signed-in person must follow mayChangeStatus.
     * Tasks without a user (schedules:complete, seeders) are not limited.
     */
    public static function enforceStatusChange(Schedule $schedule): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ($schedule->exists && ! $schedule->isDirty('status'))) {
            return;
        }

        $from = $schedule->exists ? ScheduleStatus::tryFrom((string) $schedule->getRawOriginal('status')) : null;
        $to = $schedule->status;

        if ($to && ! static::mayChangeStatus($user, $schedule, $from, $to)) {
            static::failStatus(static::statusProblem($to));
        }
    }

    /** From ScheduleUser::saving: the same for a participant's status. */
    public static function enforceParticipantStatusChange(ScheduleUser $participant): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ($participant->exists && ! $participant->isDirty('status'))) {
            return;
        }

        $from = $participant->exists ? ScheduleStatus::tryFrom((string) $participant->getRawOriginal('status')) : null;
        $to = $participant->status;

        if ($to && ! static::mayChangeParticipantStatus($user, $participant, $from, $to)) {
            static::failStatus($to === ScheduleStatus::NotShown
                ? __('Only the owner can mark an approved participant as not shown, once the schedule has started.')
                : static::statusProblem($to));
        }
    }

    /**
     * Whether the user may choose the owner: `create_any_schedule` on a new one, `update_any_schedule`
     * after, on the schedule's type (a new one without its type yet: on at least one type; the
     * save checks it again with the type, enforceOwner).
     */
    public static function maySetOwner(?User $user, ?Schedule $schedule = null): bool
    {
        if (! $user) {
            return false;
        }

        if ($schedule?->exists) {
            return ScheduleTypeScope::can($user, 'update_any_schedule', $schedule);
        }

        return $schedule && $schedule->schedule_type_id
            ? ScheduleTypeScope::can($user, 'create_any_schedule', $schedule)
            : ScheduleTypeScope::canSomewhere($user, 'create_any_schedule');
    }

    /**
     * From Schedule::saving: who owns it, on every path (admin form, calendar, API). A signed-in
     * person books for themselves unless they have `create_any_schedule` (no owner given: them),
     * and hands a schedule over only with `update_any_schedule`. Tasks without a user are not limited.
     */
    public static function enforceOwner(Schedule $schedule): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        static::enforceOwnerCanBook($schedule);

        if (! $schedule->exists) {
            if (! $schedule->user_id) {
                $schedule->user_id = $user->id;
            } elseif ((int) $schedule->user_id !== $user->id && ! static::maySetOwner($user, $schedule)) {
                static::fail('user_id', __('This action is unauthorized.'), __('Only you can be the owner of your schedules.'));
            }

            return;
        }

        // the owner cancelling: their schedule goes on with a participant (ScheduleParticipation::handOver)
        if ($schedule->isDirty('user_id') && ! ScheduleParticipation::handingOver() && ! static::maySetOwner($user, $schedule)) {
            static::fail('user_id', __('This action is unauthorized.'), __('Only you can be the owner of your schedules.'));
        }
    }

    /**
     * A primary schedule is never owned by someone who only goes on approved ones (approvedOnly,
     * e.g. an Externo): an admin does not book one for them, hand one over to them, or move theirs
     * into the primary type.
     */
    private static function enforceOwnerCanBook(Schedule $schedule): void
    {
        if ($schedule->exists && ! $schedule->isDirty(['user_id', 'schedule_type_id'])) {
            return;
        }

        $owner = $schedule->user_id ? User::find($schedule->user_id) : null;

        if ($owner && static::approvedOnly($owner, $schedule)) {
            static::fail('user_id', __('This action is unauthorized.'), __(':name only joins approved schedules of this type and cannot be its owner.', ['name' => $owner->name]));
        }
    }

    /**
     * The admin panel's people pickers (owner, participants): active, approved accounts only, as
     * the PWA offers (FormOptionsHandler). Inactive ones (deactivated or rejected: RejectUserAction)
     * and those still waiting are left out. $keepId, the person already chosen, stays listed so
     * an existing schedule still shows who is on it.
     */
    public static function scopeSelectablePeople(Builder $users, mixed $keepId = null): Builder
    {
        $table = $users->getModel()->getTable();

        return $users->where(fn(Builder $q) => $q
            ->where(fn(Builder $q) => $q->where("$table.status", true)->whereNotNull("$table.approved_at"))
            ->when(filled($keepId), fn(Builder $q) => $q->orWhere($q->getModel()->getQualifiedKeyName(), (int) $keepId)));
    }

    /**
     * The admin panel's owner picker (also scopeSelectablePeople): on the primary type, only people who can book
     * (`create_schedule`), as enforceOwnerCanBook refuses the others. The current owner stays
     * listed, so an existing schedule still shows who has it. Other types: everyone.
     */
    public static function scopePossibleOwners(Builder $users, mixed $typeId, mixed $currentOwnerId = null): Builder
    {
        $users = static::scopeSelectablePeople($users, $currentOwnerId);

        if (! filled($typeId) || ! in_array((int) $typeId, static::primaryTypeIds(), true)) {
            return $users;
        }

        $canBook = \Spatie\Permission\Models\Permission::where('name', 'create_schedule')->exists()
            ? User::permission('create_schedule')->pluck('id')->all()
            : [];

        // (Eloquent has no orWhereKey: the key column by name)
        return $users->where(fn(Builder $q) => $q->whereKey($canBook)
            ->when(filled($currentOwnerId), fn(Builder $q) => $q->orWhere($q->getModel()->getQualifiedKeyName(), (int) $currentOwnerId)));
    }

    private static function statusProblem(ScheduleStatus $to): string
    {
        return match ($to) {
            ScheduleStatus::Completed => __('Completed is set automatically once a schedule is over.'),
            ScheduleStatus::NotShown => __('Only approved schedules that have started can be marked as not shown.'),
            ScheduleStatus::Cancelled => __('Only its creator can cancel a schedule, before it starts.'),
            default => __('You are not allowed to set this status.'),
        };
    }

    /**
     * In the admin panel (Livewire) the reason is shown as a notification and the save is halted;
     * everywhere else a ValidationException (HTTP 422 on the API).
     */
    private static function failStatus(string $problem): void
    {
        static::fail('status', __('This status cannot be set'), $problem);
    }

    private static function fail(string $field, string $title, string $problem): void
    {
        if (request()->hasHeader('X-Livewire') && class_exists(Halt::class)) {
            Notification::make()
                ->title($title)
                ->body($problem)
                ->danger()
                ->send();

            throw new Halt();
        }

        throw ValidationException::withMessages([$field => [$problem]]);
    }

    public static function canDelete(User $user, Schedule $schedule): bool
    {
        return ($schedule->user_id === $user->id || ScheduleTypeScope::can($user, 'delete_any_schedule', $schedule))
            && ! static::isStartLocked($user, $schedule);
    }

    /**
     * Whose schedule is being created: only `create_any_schedule` may book for someone else (on a
     * type they manage: the save checks it with the type, enforceOwner).
     */
    public static function ownerForCreate(User $user, mixed $requestedUserId): int
    {
        if ($requestedUserId && ScheduleTypeScope::canSomewhere($user, 'create_any_schedule')) {
            return (int) $requestedUserId;
        }

        return $user->id;
    }

    /**
     * Statuses the user may put on a schedule; with the schedule, also by its time (cancel before
     * it starts, not shown after). Never completed: only schedules:complete sets it.
     */
    public static function assignableStatuses(User $user, ?ScheduleStatus $current = null, ?Schedule $schedule = null): array
    {
        $allowed = [ScheduleStatus::Pending];

        if (static::canSetAnyStatus($user, $schedule) || ! $schedule || static::canCancel($user, $schedule)) {
            $allowed[] = ScheduleStatus::Cancelled;
        }

        if (static::canApprove($user, $schedule)) {
            $allowed = [...$allowed, ScheduleStatus::Approved, ScheduleStatus::Rejected];
        }

        if (static::canSetAnyStatus($user, $schedule) && (! $schedule || static::hasStarted($schedule))) {
            $allowed[] = ScheduleStatus::NotShown;
        }

        if ($current) {
            $allowed[] = $current;
        }

        return $allowed;
    }

    /**
     * Resolve the status to store. A missing status means "pending" on create, "unchanged" on update.
     *
     * @throws ValidationException
     */
    public static function resolveStatus(User $user, mixed $requested, ?ScheduleStatus $current = null, ?Schedule $schedule = null): ScheduleStatus
    {
        $default = $current ?? ScheduleStatus::Pending;

        if ($requested === null || $requested === '') {
            return $default;
        }

        $status = $requested instanceof ScheduleStatus ? $requested : ScheduleStatus::from($requested);

        if ($status === $default && $current) {
            return $status;
        }

        // Plain users cannot self-approve; approvers choose within their permissions
        if (! in_array($status, static::assignableStatuses($user, $current, $schedule), true)) {
            throw ValidationException::withMessages([
                'status' => [__('You are not allowed to set this status.')],
            ]);
        }

        return $status;
    }
}
