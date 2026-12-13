<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Services\ScheduleTypeScope;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shift slots: a schedule type with `uses_slots` offers fixed times (ScheduleTypeSlot) that
 * people pick instead of choosing their own hours, from the PWA and the admin panel.
 *
 * - A slot is only a fixed time: each person books their own schedule on it, approved or
 *   rejected one by one like any other. Someone may book several slots and move between them.
 * - A slot may take a maximum of people: everyone on its schedules going on (pending or
 *   approved), owners and participants. A full slot can't be booked, joined or moved onto.
 * - A person is on a slot once (ScheduleRulesValidator).
 */
class ScheduleSlots
{
    /**
     * Book the slot for the person: a new schedule of theirs, pending unless $attributes says
     * otherwise (status, description, internal note: checked on save as everywhere).
     */
    public static function take(User $user, ScheduleTypeSlot $slot, array $attributes = []): Schedule
    {
        return DB::transaction(function () use ($user, $slot, $attributes) {
            // one at a time per slot: two people taking the last place at once
            $slot = ScheduleTypeSlot::query()->whereKey($slot->getKey())->lockForUpdate()->firstOrFail();

            static::fail(static::problem($user, $slot));

            $schedule = new Schedule([
                'schedule_type_id' => $slot->schedule_type_id,
                'schedule_type_slot_id' => $slot->id,
                'start' => $slot->start,
                'end' => $slot->end,
                'all_day' => false,
                ...array_filter(
                    \Illuminate\Support\Arr::only($attributes, ['description', 'internal_note']),
                    fn($value) => filled($value),
                ),
            ]);
            $schedule->user_id = $user->id;
            $schedule->status = filled($attributes['status'] ?? null)
                ? ($attributes['status'] instanceof ScheduleStatus ? $attributes['status'] : ScheduleStatus::from($attributes['status']))
                : ScheduleStatus::Pending;
            $schedule->save();

            return $schedule;
        });
    }

    /**
     * Runs $save in a transaction with the slot locked (none: just the transaction). Whatever
     * checks the slot's room inside it (ScheduleRulesValidator on save, ScheduleParticipation)
     * sees the places others took meanwhile: two people onto its last place at once are checked
     * one after the other.
     *
     * @template T
     * @param  callable(): T  $save
     * @return T
     */
    public static function withSlotLocked(int|string|null $slotId, callable $save): mixed
    {
        return DB::transaction(function () use ($slotId, $save) {
            if (filled($slotId)) {
                ScheduleTypeSlot::query()->whereKey($slotId)->lockForUpdate()->first();
            }

            return $save();
        });
    }

    /**
     * Admin panel (create page, calendar modal): the slot picked in the schedule form, for its
     * owner (someone else only with create_any_schedule). Null when no slot was picked.
     */
    public static function takeFromForm(array $data): ?Schedule
    {
        $slot = filled($data['schedule_type_slot_id'] ?? null) ? ScheduleTypeSlot::find($data['schedule_type_slot_id']) : null;
        if (! $slot) {
            return null;
        }

        $actor = auth()->user();
        $owner = $actor;
        // booking for someone else: `create_any_schedule` on the slot's type (ScheduleTypeScope)
        if (filled($data['user_id'] ?? null) && (int) $data['user_id'] !== $actor?->id
            && ScheduleTypeScope::can($actor, 'create_any_schedule', $slot->schedule_type_id)) {
            $owner = User::find($data['user_id']) ?? $actor;
        }

        return static::take($owner, $slot, $data);
    }

    /**
     * The person's schedule going on that has them on the slot, as its owner or a participant
     * who did not cancel (other than $except), or null.
     */
    public static function scheduleOf(mixed $userId, mixed $slotId, ?Schedule $except = null): ?Schedule
    {
        if (! filled($userId) || ! filled($slotId)) {
            return null;
        }

        return Schedule::query()
            ->where('schedule_type_slot_id', $slotId)
            ->whereIn('status', [ScheduleStatus::Pending, ScheduleStatus::Approved])
            ->when($except?->exists, fn($query) => $query->whereKeyNot($except->getKey()))
            ->where(fn($query) => $query
                ->where('user_id', $userId)
                ->orWhereHas('schedule_users', fn($participants) => $participants
                    ->where('user_id', $userId)
                    ->whereNotIn('status', [ScheduleStatus::Rejected, ScheduleStatus::Cancelled])))
            ->latest('id')
            ->first();
    }

    /**
     * Admin panel edit (Edit page, calendar modal): a schedule on a type with slots takes the
     * times of the slot picked in the form (the hours are not in the form then).
     */
    public static function withSlotTimes(array $data): array
    {
        $slot = filled($data['schedule_type_slot_id'] ?? null) ? ScheduleTypeSlot::find($data['schedule_type_slot_id']) : null;

        if (! $slot || ! ScheduleTypeRules::for($data['schedule_type_id'] ?? $slot->schedule_type_id)?->usesSlots()) {
            return $data;
        }

        return ['start' => $slot->start, 'end' => $slot->end, 'all_day' => false] + $data;
    }

    /** Set while schedules take their slot's new times (followSlot): see following(). */
    private static bool $following = false;

    /**
     * The slot's times were changed by a manager: every schedule on it takes the new times. The
     * owner and participants of one going on (pending or approved) are told (ScheduleUpdated, from
     * ScheduleObserver), unless it already happened: over before the change and after it.
     * The slot was checked against its type when it was changed, so the schedules are not checked
     * again (the past-date rule is about people booking, not a manager moving a shift).
     */
    public static function followSlot(ScheduleTypeSlot $slot): void
    {
        $now = now();
        $schedules = Schedule::query()->where('schedule_type_slot_id', $slot->id)->get();

        DB::transaction(function () use ($slot, $schedules, $now) {
            foreach ($schedules as $schedule) {
                $goingOn = in_array($schedule->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true);
                $happened = ($schedule->end ?? $schedule->start)?->lte($now) && $slot->end->lte($now);

                $schedule->fill(['start' => $slot->start, 'end' => $slot->end, 'all_day' => false]);
                $tell = $goingOn && ! $happened;

                static::$following = true;
                try {
                    $tell ? $schedule->save() : \App\Observers\ScheduleObserver::quietly(fn() => $schedule->save());
                } finally {
                    static::$following = false;
                }
            }
        });
    }

    /** A schedule is taking its slot's new times (followSlot): the booking rules don't apply. */
    public static function following(): bool
    {
        return static::$following;
    }

    /** Why the person can't book the slot, or null when they can. */
    public static function problem(User $user, ScheduleTypeSlot $slot): ?string
    {
        $type = $slot->schedule_type;

        if (! $type || ! $type->status || ! $type->uses_slots) {
            return __('This schedule type is not active.');
        }

        if ($slot->start->lte(now()) && ! ScheduleTypeScope::can($user, 'update_past_schedule', $slot->schedule_type_id)) {
            return __('This slot has already started.');
        }

        if (static::scheduleOf($user->id, $slot->id)) {
            return __('You are already on this slot.');
        }

        if ($slot->isFull()) {
            return __('This slot is full.');
        }

        return $user->can('create_schedule') ? null : __('This action is unauthorized.');
    }

    /**
     * The slots of a type that have not ended, as the PWA offers them.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listFor(User $user, int $typeId): array
    {
        $slots = ScheduleTypeSlot::query()
            ->with('schedule_type')
            ->where('schedule_type_id', $typeId)
            ->where('end', '>', now())
            ->orderBy('start')
            ->get();

        $schedules = Schedule::query()
            ->with('schedule_users')
            ->whereIn('schedule_type_slot_id', $slots->pluck('id'))
            ->whereIn('status', [ScheduleStatus::Pending, ScheduleStatus::Approved])
            ->get()
            ->groupBy('schedule_type_slot_id');

        return $slots->map(function (ScheduleTypeSlot $slot) use ($user, $schedules) {
            $onSlot = $schedules->get($slot->id, collect());
            $people = $onSlot->sum(fn(Schedule $schedule) => ScheduleTypeSlot::peopleOn($schedule));
            // the user's own schedule on it (theirs, or one they joined)
            $mine = $onSlot->first(fn(Schedule $schedule) => $schedule->user_id === $user->id
                || $schedule->schedule_users->contains(fn($participant) => $participant->user_id === $user->id
                    && in_array($participant->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true)));

            return [
                'id' => $slot->id,
                'start' => $slot->start,
                'end' => $slot->end,
                'comment' => $slot->comment,
                'capacity' => $slot->capacity,
                'people' => $people,
                'full' => $slot->capacity !== null && $people >= $slot->capacity,
                // the user's schedule on it, if they are on it
                'schedule_id' => $mine?->id,
                'mine' => $mine !== null,
                // why it can't be booked (null = it can)
                'problem' => $mine ? null : static::problem($user, $slot),
            ];
        })->values()->all();
    }

    /** For a schedule booked on a slot: what apps and the admin panel show about the slot. */
    public static function summary(Schedule $schedule): ?array
    {
        $slot = $schedule->schedule_type_slot_id
            ? ($schedule->relationLoaded('slot') ? $schedule->slot : $schedule->slot()->first())
            : null;

        if (! $slot) {
            return null;
        }

        return [
            'id' => $slot->id,
            'comment' => $slot->comment,
            'capacity' => $slot->capacity,
            // everyone booked on the slot, on all its schedules
            'people' => $slot->peopleCount(),
        ];
    }

    /**
     * In the admin panel (Livewire) the problem is shown as a notification and the action stops;
     * everywhere else a ValidationException (HTTP 422 on the API, under `slot`).
     */
    private static function fail(?string $problem): void
    {
        if ($problem === null) {
            return;
        }

        if (request()->hasHeader('X-Livewire') && class_exists(Halt::class)) {
            Notification::make()->title(__('This slot cannot be taken'))->body($problem)->danger()->send();

            throw new Halt();
        }

        throw ValidationException::withMessages(['slot' => [$problem]]);
    }
}
