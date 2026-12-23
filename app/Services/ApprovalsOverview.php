<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The PWA's approvals screen, day by day: the pending schedules that already started (`past`),
 * then today and the next days (DAYS of them, always, even when empty), plus any later day that
 * has something pending. Each day says what is already approved on it (schedules and people),
 * lists its pending schedules (the cards to decide on) and, for types that use slots, every slot
 * of the day with how it is filled.
 *
 * Only the types the user manages (ScheduleTypeScope), optionally narrowed to some of them.
 */
class ApprovalsOverview
{
    /** Days always shown, from today. */
    public const DAYS = 14;

    /** Pending schedules sent at most (as GET /pending). */
    public const LIMIT = 200;

    /**
     * @param  list<int>  $typeIds  only these types (empty = every type the user manages)
     */
    public static function build(User $user, array $typeIds = []): array
    {
        $today = CarbonImmutable::today();
        $types = static::types($user);
        // inactive or ended types: no lines of their own, only where they still have something
        $retired = $types->filter(fn(ScheduleType $type) => static::isRetired($type))->pluck('id');
        $chosen = $typeIds === [] ? null : array_values(array_intersect($types->pluck('id')->all(), $typeIds));

        $pending = static::pendingQuery($user)
            ->when($chosen !== null, fn($query) => $query->whereIn('schedule_type_id', $chosen))
            ->with(['user:id,name,avatar_url,status', 'schedule_type:id,name,color', 'schedule_users.user:id,name,avatar_url,status'])
            // its messages (deleted ones and decision events not counted): the card shows the
            // manager there is talk on it
            ->withCount(['messages' => fn($query) => $query->whereNotNull('body')])
            ->orderBy('start')
            ->limit(self::LIMIT)
            ->get();

        [$past, $upcoming] = $pending->partition(fn(Schedule $schedule) => $schedule->start < $today);
        $byDay = $upcoming->groupBy(fn(Schedule $schedule) => $schedule->start->toDateString());

        // the next DAYS days, then any later day with something pending
        $dates = collect(range(0, self::DAYS - 1))->map(fn(int $i) => $today->addDays($i)->toDateString())
            ->merge($byDay->keys())
            ->unique()
            ->sort()
            ->values();

        // the counts: the chosen types, else every type they manage (null = all, types or not)
        $countTypes = $chosen ?? (ScheduleTypeScope::bypasses($user) ? null : $types->pluck('id')->all());
        $approved = AgendaSummary::approvedOn($dates->all(), $countTypes, byType: true);
        // the types the screen shows, each on its own line under every day
        $shown = $types->when($chosen !== null, fn($list) => $list->whereIn('id', $chosen))->pluck('id');
        $slots = static::slots($dates->all(), $types->where('uses_slots', true)
            ->when($chosen !== null, fn($list) => $list->whereIn('id', $chosen))
            ->pluck('id')->all());

        // per day, the shown types minus the retired ones that have nothing approved or pending on it
        $shownOn = function (string $date) use ($shown, $retired, $approved, $byDay) {
            $pendingTypes = ($byDay[$date] ?? collect())->pluck('schedule_type_id');

            return $shown->filter(fn(int $id) => ! $retired->contains($id)
                || ($approved[$date]['types'][$id]['schedules'] ?? 0) > 0
                || $pendingTypes->contains($id))->values();
        };

        // the filter offers a retired type only while it has something pending
        $pendingTypeIds = static::pendingQuery($user)->distinct()->pluck('schedule_type_id');
        $offered = $types->filter(fn(ScheduleType $type) => ! $retired->contains($type->id)
            || $pendingTypeIds->contains($type->id)
            || in_array($type->id, $chosen ?? [], true));

        return [
            'types' => $offered->map(fn(ScheduleType $type) => $type->only(['id', 'name', 'color', 'uses_slots']))->values()->all(),
            // the whole work list, whatever the filter (for the menu's badge)
            'pending_total' => static::pendingQuery($user)->count(),
            'past' => $past->map(fn(Schedule $schedule) => static::item($schedule, $user))->values()->all(),
            'days' => $dates->map(function (string $date) use ($shownOn, $approved, $byDay, $slots, $user) {
                $onDay = $shownOn($date);

                return [
                    'date' => $date,
                    'approved' => Arr::only($approved[$date], ['schedules', 'people']),
                    // per shown type, what is approved (zeros included: an uncovered type shows)
                    'approved_by_type' => $onDay->map(fn(int $id) => [
                        'type_id' => $id,
                        ...($approved[$date]['types'][$id] ?? ['schedules' => 0, 'people' => 0]),
                    ])->values()->all(),
                    'pending' => ($byDay[$date] ?? collect())->map(fn(Schedule $schedule) => static::item($schedule, $user))->values()->all(),
                    'slots' => array_values(array_filter($slots[$date] ?? [],
                        fn(array $slot) => $onDay->contains($slot['schedule_type']['id'] ?? null))),
                ];
            })->all(),
        ];
    }

    /** A pending schedule as the approvals lists send it (also GET /pending). */
    public static function item(Schedule $schedule, User $user): array
    {
        return [
            'id' => $schedule->id,
            'start' => $schedule->start,
            'end' => $schedule->end,
            'all_day' => $schedule->all_day,
            'description' => $schedule->description,
            'status' => $schedule->status,
            'user' => static::person($schedule->user),
            'schedule_type' => $schedule->schedule_type
                ? $schedule->schedule_type->only(['id', 'name', 'color'])
                : null,
            // the slot (shift) it is booked on: the approvals screen lists it under that slot
            'slot_id' => $schedule->schedule_type_slot_id,
            'participants' => $schedule->schedule_users
                ->map(fn($su) => $su->user?->name)
                ->filter()
                ->values(),
            // the same people with their photos (`participants` stays names only for older apps)
            'participant_people' => $schedule->schedule_users
                ->map(fn($su) => static::person($su->user))
                ->filter()
                ->values(),
            // primary type: why it cannot be approved yet (null = it can)
            'approval_problem' => PrimaryScheduleRule::scheduleProblem($schedule),
            // how many messages it has (not deleted, not decision events); null when not counted
            'messages_count' => $schedule->messages_count,
            // the approver's own schedule: they may cancel it from the list (before it starts)
            'can_cancel' => $schedule->user_id === $user->id
                && ScheduleAccess::canCancel($user, $schedule),
        ];
    }

    /** The pending schedules of the types the user manages. */
    private static function pendingQuery(User $user)
    {
        return ScheduleTypeScope::scope(Schedule::query(), $user)->where('status', ScheduleStatus::Pending);
    }

    /**
     * The types they may filter on: the ones they manage (every type when they bypass).
     *
     * @return Collection<int, ScheduleType>
     */
    private static function types(User $user): Collection
    {
        return ScheduleTypeScope::scope(ScheduleType::query(), $user, 'id')
            ->withMax('slots', 'end')
            ->orderBy('name')
            ->get(['id', 'name', 'color', 'uses_slots', 'status', 'end']);
    }

    /** Switched off, or its end date / last slot has passed (ScheduleTypeRules::hasEnded). */
    private static function isRetired(ScheduleType $type): bool
    {
        return ! $type->status || (new ScheduleTypeRules($type))->hasEnded();
    }

    /**
     * Every slot of these types on these days, with how many people are booked on it (all its
     * schedules going on) and whether someone on it is approved yet.
     *
     * @return array<string, list<array<string, mixed>>>  keyed by date
     */
    private static function slots(array $dates, array $typeIds): array
    {
        if ($dates === [] || $typeIds === []) {
            return [];
        }

        $sorted = collect($dates)->sort()->values();
        $slots = ScheduleTypeSlot::query()
            ->with('schedule_type:id,name,color')
            ->whereIn('schedule_type_id', $typeIds)
            ->where('start', '>=', CarbonImmutable::parse($sorted->first())->startOfDay())
            ->where('start', '<=', CarbonImmutable::parse($sorted->last())->endOfDay())
            ->orderBy('start')
            ->get()
            ->filter(fn(ScheduleTypeSlot $slot) => in_array($slot->start->toDateString(), $dates, true));

        // the schedules going on of each slot: each person books their own
        $schedules = Schedule::query()
            ->with('schedule_users')
            ->whereIn('schedule_type_slot_id', $slots->pluck('id'))
            ->whereIn('status', [ScheduleStatus::Pending, ScheduleStatus::Approved])
            ->get()
            ->groupBy('schedule_type_slot_id');

        return $slots->groupBy(fn(ScheduleTypeSlot $slot) => $slot->start->toDateString())
            ->map(fn(Collection $day) => $day->map(function (ScheduleTypeSlot $slot) use ($schedules) {
                $onSlot = $schedules->get($slot->id, collect());

                return [
                    'id' => $slot->id,
                    'start' => $slot->start,
                    'end' => $slot->end,
                    'comment' => $slot->comment,
                    'capacity' => $slot->capacity,
                    'people' => $onSlot->sum(fn(Schedule $schedule) => ScheduleTypeSlot::peopleOn($schedule)),
                    // approved when someone is approved on it, pending when only waiting; null: nobody yet
                    'status' => $onSlot->contains('status', ScheduleStatus::Approved)
                        ? ScheduleStatus::Approved
                        : ($onSlot->isNotEmpty() ? ScheduleStatus::Pending : null),
                    // a link only when it has a single schedule
                    'schedule_id' => $onSlot->count() === 1 ? $onSlot->first()->id : null,
                    'schedule_type' => $slot->schedule_type?->only(['id', 'name', 'color']),
                ];
            })->values()->all())
            ->all();
    }

    /**
     * Id, name, photo (as a full URL; null = the app shows initials) and whether the account is
     * inactive (deactivated or rejected), nothing else about the person.
     */
    private static function person(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        $avatar = $user->getFilamentAvatarUrl();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $avatar ? asset($avatar) : null,
            'inactive' => $user->isInactive(),
        ];
    }
}
