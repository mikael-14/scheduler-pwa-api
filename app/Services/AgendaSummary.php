<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How many schedules and people there are on each day, for the admin dashboard (counters, the
 * week overview, the people-per-day chart).
 *
 * Counted: pending, approved and completed schedules (not rejected, cancelled or not shown), with
 * their owner and their participants (participants not shown are not counted). A person on an
 * approved schedule counts as approved; on pending ones only, as pending. Each person once a day.
 */
class AgendaSummary
{
    private const COUNTED = [ScheduleStatus::Pending, ScheduleStatus::Approved, ScheduleStatus::Completed];

    /**
     * One row per day from $first, $days days.
     *
     * @return list<array{date: CarbonImmutable, schedules: int, approved: int, pending: int}>
     */
    public static function days(CarbonImmutable $first, int $days, ?int $typeId = null): array
    {
        $first = $first->startOfDay();
        $last = $first->addDays($days - 1)->endOfDay();
        $schedules = static::schedulesBetween($first, $last, $typeId);

        $rows = [];
        for ($i = 0; $i < $days; $i++) {
            $dayStart = $first->addDays($i);
            $dayEnd = $dayStart->endOfDay();

            $onDay = $schedules->filter(fn(Schedule $schedule) => $schedule->start <= $dayEnd
                && ($schedule->end ?? $schedule->start) >= $dayStart);

            $approved = [];
            $pending = [];
            foreach ($onDay as $schedule) {
                $people = static::people($schedule);

                if ($schedule->status === ScheduleStatus::Pending) {
                    $pending = array_merge($pending, $people);
                } else {
                    $approved = array_merge($approved, $people);
                }
            }

            $approved = array_unique($approved);
            $rows[] = [
                'date' => $dayStart,
                'schedules' => $onDay->count(),
                'approved' => count($approved),
                'pending' => count(array_diff(array_unique($pending), $approved)),
            ];
        }

        return $rows;
    }

    /** Monday to Sunday of the week of $day. */
    public static function week(?CarbonImmutable $day = null, ?int $typeId = null): array
    {
        return static::days(($day ?? CarbonImmutable::today())->startOfWeek(), 7, $typeId);
    }

    /** Schedules counted this week, by status: ['total' => n, 'approved' => n, 'pending' => n]. */
    public static function weekTotals(?CarbonImmutable $day = null): array
    {
        $monday = ($day ?? CarbonImmutable::today())->startOfWeek();
        $schedules = static::schedulesBetween($monday, $monday->addDays(6)->endOfDay());

        return [
            'total' => $schedules->count(),
            'approved' => $schedules->where('status', '!=', ScheduleStatus::Pending)->count(),
            'pending' => $schedules->where('status', ScheduleStatus::Pending)->count(),
        ];
    }

    /**
     * Whether each day from $first is filled for a type (the PWA's home strip): its people, how
     * many of its schedules were cancelled or rejected, and a state:
     * 'approved' (someone approved), 'pending' (only requests), 'cancelled' (only cancelled or
     * rejected schedules) or 'empty' (nothing at all).
     * With $onlyApprovedFor (someone who only sees approved ones, ScheduleAccess::approvedOnly)
     * requests are left out (no pending people, no 'pending' day), and only the cancelled or
     * rejected schedules that person was on count: the others are none of their business.
     *
     * @return list<array{date: string, approved: int, pending: int, cancelled: int, state: string}>
     */
    public static function coverage(CarbonImmutable $first, int $days, int $typeId, ?int $onlyApprovedFor = null): array
    {
        $withPending = $onlyApprovedFor === null;
        $first = $first->startOfDay();
        $closed = Schedule::query()
            ->where('schedule_type_id', $typeId)
            ->when(! $withPending, fn($query) => $query->where(fn($theirs) => $theirs
                ->where('user_id', $onlyApprovedFor)
                ->orWhereHas('schedule_users', fn($su) => $su->where('user_id', $onlyApprovedFor))))
            ->whereIn('status', [ScheduleStatus::Cancelled, ScheduleStatus::Rejected])
            ->where('start', '<=', $first->addDays($days - 1)->endOfDay())
            ->whereRaw('COALESCE(`end`, `start`) >= ?', [$first])
            ->get(['id', 'start', 'end']);

        return array_map(function (array $day) use ($closed, $withPending) {
            if (! $withPending) {
                $day['pending'] = 0;
            }

            $dayStart = $day['date'];
            $dayEnd = $dayStart->endOfDay();
            $cancelled = $closed->filter(fn(Schedule $schedule) => $schedule->start <= $dayEnd
                && ($schedule->end ?? $schedule->start) >= $dayStart)->count();

            return [
                'date' => $dayStart->toDateString(),
                'approved' => $day['approved'],
                'pending' => $day['pending'],
                'cancelled' => $cancelled,
                'state' => match (true) {
                    $day['approved'] > 0 => 'approved',
                    $day['pending'] > 0 => 'pending',
                    $cancelled > 0 => 'cancelled',
                    default => 'empty',
                },
            ];
        }, static::days($first, $days, $typeId));
    }

    /**
     * What is already approved on each of these days (approved and completed schedules, as the
     * rest of this class): how many schedules, and how many people on them (each person once a
     * day). For the PWA's approvals screen. $typeIds: only these types (null = every type).
     * $byType: also the same counts per type, under 'types' keyed by type id (only the types
     * with something approved that day).
     *
     * @param  list<string>  $dates  "Y-m-d", in any order
     * @param  list<int>|null  $typeIds
     * @return array<string, array{schedules: int, people: int, types?: array<int, array{schedules: int, people: int}>}>  keyed by date
     */
    public static function approvedOn(array $dates, ?array $typeIds = null, bool $byType = false): array
    {
        if ($dates === [] || $typeIds === []) {
            return array_fill_keys($dates, ['schedules' => 0, 'people' => 0] + ($byType ? ['types' => []] : []));
        }

        $sorted = collect($dates)->sort()->values();
        $schedules = static::schedulesBetween(
            CarbonImmutable::parse($sorted->first())->startOfDay(),
            CarbonImmutable::parse($sorted->last())->endOfDay(),
            $typeIds,
        )->where('status', '!=', ScheduleStatus::Pending);

        $rows = [];
        foreach ($dates as $date) {
            $dayStart = CarbonImmutable::parse($date)->startOfDay();
            $dayEnd = $dayStart->endOfDay();
            $onDay = $schedules->filter(fn(Schedule $schedule) => $schedule->start <= $dayEnd
                && ($schedule->end ?? $schedule->start) >= $dayStart);

            $rows[$date] = static::approvedCounts($onDay);

            if ($byType) {
                $rows[$date]['types'] = $onDay->groupBy('schedule_type_id')
                    ->map(fn(Collection $ofType) => static::approvedCounts($ofType))
                    ->all();
            }
        }

        return $rows;
    }

    /** @return array{schedules: int, people: int} */
    private static function approvedCounts(Collection $schedules): array
    {
        return [
            'schedules' => $schedules->count(),
            'people' => count(array_unique($schedules->flatMap(fn(Schedule $schedule) => static::people($schedule))->all())),
        ];
    }

    public static function primaryType(): ?ScheduleType
    {
        return ScheduleType::query()->where('primary', true)->orderBy('id')->first();
    }

    /** @return Collection<int, Schedule> */
    /** @param int|list<int>|null $types one type, several, or null for all */
    private static function schedulesBetween(CarbonImmutable $from, CarbonImmutable $to, int|array|null $types = null): Collection
    {
        return Schedule::query()
            ->with('schedule_users:id,schedule_id,user_id,status')
            ->whereIn('status', self::COUNTED)
            ->when(is_int($types), fn($query) => $query->where('schedule_type_id', $types))
            ->when(is_array($types), fn($query) => $query->whereIn('schedule_type_id', $types))
            ->where('start', '<=', $to)
            ->whereRaw('COALESCE(`end`, `start`) >= ?', [$from])
            ->get();
    }

    /** @return list<int> the owner and the participants who count */
    private static function people(Schedule $schedule): array
    {
        return collect([$schedule->user_id])
            ->merge($schedule->schedule_users
                ->whereNotIn('status', [ScheduleStatus::Rejected, ScheduleStatus::Cancelled, ScheduleStatus::NotShown])
                ->pluck('user_id'))
            ->filter()
            ->values()
            ->all();
    }
}
