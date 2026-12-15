<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Schedules as iCalendar (RFC 5545), for phone calendars: one person's feed (Google / Apple
 * Calendar subscribe to it and refresh it on their own) or a single schedule to add once.
 *
 * Times are written in UTC, all-day schedules as dates. The internal note is never included.
 */
class CalendarFeed
{
    /** What a feed covers: some history, and the year ahead. */
    public const DAYS_BACK = 90;
    public const DAYS_AHEAD = 365;

    /**
     * Statuses a feed shows: what is planned or took place. Rejected, cancelled and not shown
     * schedules drop out, so the phone calendar removes them at its next refresh.
     */
    public const STATUSES = [ScheduleStatus::Pending, ScheduleStatus::Approved, ScheduleStatus::Completed];

    /**
     * The schedules in a person's feed: theirs, and the ones they take part in. Deleted schedules
     * and the ones the person left (both soft deleted) are not matched, so they drop out too.
     */
    public static function schedulesFor(User $user): Collection
    {
        return Schedule::query()
            ->with(['schedule_type', 'user', 'schedule_users.user'])
            ->whereIn('status', self::STATUSES)
            ->where('start', '>=', now()->subDays(self::DAYS_BACK))
            ->where('start', '<=', now()->addDays(self::DAYS_AHEAD))
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhereHas('schedule_users', fn($su) => $su->where('user_id', $user->id));
            })
            ->orderBy('start')
            ->get();
    }

    /** A person's feed. */
    public static function feed(User $user): string
    {
        return self::calendar(self::schedulesFor($user), config('app.name'), withRefresh: true);
    }

    /** A single schedule, to add to a calendar once. */
    public static function single(Schedule $schedule): string
    {
        $schedule->loadMissing(['schedule_type', 'user', 'schedule_users.user']);

        return self::calendar(collect([$schedule]), null, withRefresh: false);
    }

    private static function calendar(Collection $schedules, ?string $name, bool $withRefresh): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . self::text((string) config('app.name')) . '//Scheduler//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];

        if ($name !== null) {
            $lines[] = 'X-WR-CALNAME:' . self::text($name);
        }
        if ($withRefresh) {
            // a hint: Apple honours it, Google refreshes on its own schedule (hours)
            $lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT1H';
            $lines[] = 'X-PUBLISHED-TTL:PT1H';
        }

        foreach ($schedules as $schedule) {
            array_push($lines, ...self::event($schedule));
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    /** @return list<string> */
    private static function event(Schedule $schedule): array
    {
        $type = $schedule->schedule_type?->name ?? __('Schedule');
        $pending = $schedule->status === ScheduleStatus::Pending;

        $summary = $pending ? $type . ' (' . __('Pending') . ')' : $type;

        // calendars keep the version with the newest stamp / highest sequence
        $changed = $schedule->updated_at ?? now();

        $url = rtrim((string) config('app.pwa_url'), '/') . '/schedules/' . $schedule->id;
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'scheduler';

        $lines = [
            'BEGIN:VEVENT',
            'UID:schedule-' . $schedule->id . '@' . $host,
            'DTSTAMP:' . self::utc($changed),
            // a calendar keeps the newest version of an event: the later the change, the higher
            'SEQUENCE:' . max(0, $changed->timestamp - 1700000000),
            ...self::times($schedule),
            'SUMMARY:' . self::text($summary),
            'DESCRIPTION:' . self::text(self::description($schedule, $url)),
            'URL:' . $url,
            'STATUS:' . ($pending ? 'TENTATIVE' : 'CONFIRMED'),
            'TRANSP:OPAQUE',
            'LAST-MODIFIED:' . self::utc($changed),
        ];

        if ($schedule->created_at) {
            $lines[] = 'CREATED:' . self::utc($schedule->created_at);
        }

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    /** @return list<string> DTSTART / DTEND: dates for all-day schedules (the end day is exclusive) */
    private static function times(Schedule $schedule): array
    {
        $tz = config('app.timezone');
        $start = $schedule->start->copy()->setTimezone($tz);

        if ($schedule->all_day) {
            $end = ($schedule->end ? $schedule->end->copy()->setTimezone($tz) : $start->copy())->startOfDay()->addDay();
            if ($end->lte($start)) {
                $end = $start->copy()->startOfDay()->addDay();
            }

            return [
                'DTSTART;VALUE=DATE:' . $start->format('Ymd'),
                'DTEND;VALUE=DATE:' . $end->format('Ymd'),
            ];
        }

        // no end: an hour, so it shows as a block in the day
        $end = $schedule->end && $schedule->end->gt($schedule->start) ? $schedule->end : $schedule->start->copy()->addHour();

        return ['DTSTART:' . self::utc($schedule->start), 'DTEND:' . self::utc($end)];
    }

    private static function description(Schedule $schedule, string $url): string
    {
        $parts = [];

        if (filled($schedule->description)) {
            $parts[] = $schedule->description;
        }
        if ($schedule->user) {
            $parts[] = __('Booked by') . ': ' . $schedule->user->name;
        }

        $participants = $schedule->schedule_users->map(fn($su) => $su->user?->name)->filter()->values();
        if ($participants->isNotEmpty()) {
            $parts[] = __('Going with') . ': ' . $participants->implode(', ');
        }

        $parts[] = $url;

        return implode("\n", $parts);
    }

    private static function utc(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Ymd\THis\Z');
    }

    /** TEXT value escaping (RFC 5545 3.3.11). */
    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** Lines longer than 75 bytes continue on the next one, after a space; never inside a character. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $out = '';
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out .= $current . "\r\n ";
                $current = '';
                $limit = 74; // the leading space counts
            }
            $current .= $char;
        }

        return $out . $current;
    }
}
