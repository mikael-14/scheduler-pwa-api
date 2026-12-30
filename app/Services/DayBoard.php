<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\DayMessage;
use App\Models\DayNotice;
use App\Models\DayNoticeReceipt;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use App\Notifications\DayMessagePosted;
use App\Notifications\DayNoticePosted;
use App\Notifications\MentionedYou;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * The day board of a type with shared_day_messages (the shelter): its schedules on one day are
 * one shift, so the people on them share
 *
 * - the day's messages (DayMessage), like a group chat: everyone on that day's pending and
 *   approved schedules is told, never the author;
 * - notices (DayNotice) for the people going from `date` to `until_date`: sent right away to
 *   whoever is confirmed (an approved schedule) for one of those days, and to anyone confirmed
 *   later, once (DayNoticeReceipt). "Got it" marks one as seen.
 *
 * Anyone who sees the shared agenda (view_any_schedule), or is on one of that day's schedules,
 * reads and writes. Each schedule's own thread (ScheduleMessages) stays: decisions and their
 * reasons are only for the people on that schedule.
 */
class DayBoard
{
    /** The statuses whose people are "on" a day: told about its messages. */
    public const ON_THE_DAY = [ScheduleStatus::Pending, ScheduleStatus::Approved];

    public static function isEnabled(?ScheduleType $type): bool
    {
        return $type !== null && $type->shared_day_messages && $type->status;
    }

    /** Approvers and admins of the type: delete any message or notice. */
    public static function isStaff(User $user, ?int $typeId): bool
    {
        return ScheduleTypeScope::can($user, 'approve_schedule', $typeId)
            || ScheduleTypeScope::can($user, 'update_status_schedule', $typeId)
            || ScheduleTypeScope::can($user, 'update_any_schedule', $typeId);
    }

    /** The day a schedule is on (its start), Y-m-d. */
    public static function dayOf(Schedule $schedule): ?string
    {
        return $schedule->start?->copy()->setTimezone(config('app.timezone'))->toDateString();
    }

    /** The board a schedule belongs to: its type and day, when the type shares one. */
    public static function forSchedule(Schedule $schedule): ?array
    {
        $schedule->loadMissing('schedule_type');

        return static::isEnabled($schedule->schedule_type) && $schedule->start
            ? ['type_id' => (int) $schedule->schedule_type_id, 'date' => static::dayOf($schedule)]
            : null;
    }

    /**
     * For the schedules whose type shares a day board, how much is on that day's board:
     * `day_messages_count` (its messages) and `day_notices_count` (the notices covering the day),
     * set on each, as withCount would. Two queries for the whole list.
     *
     * @param  iterable<Schedule>  $schedules
     */
    public static function withCounts(iterable $schedules): void
    {
        $boards = collect($schedules)
            ->map(fn(Schedule $schedule) => [$schedule, static::forSchedule($schedule)])
            ->filter(fn(array $pair) => $pair[1] !== null);

        if ($boards->isEmpty()) {
            return;
        }

        $typeIds = $boards->map(fn(array $pair) => $pair[1]['type_id'])->unique()->values();
        $days = $boards->map(fn(array $pair) => $pair[1]['date'])->unique()->sort()->values();
        $from = $days->first();
        $to = $days->last();

        $messages = DayMessage::query()
            ->whereIn('schedule_type_id', $typeIds)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->get(['schedule_type_id', 'date'])
            ->countBy(fn(DayMessage $message) => (int) $message->schedule_type_id . '|' . $message->date->toDateString());

        $notices = DayNotice::query()
            ->whereIn('schedule_type_id', $typeIds)
            ->whereDate('date', '<=', $to)
            ->whereDate('until_date', '>=', $from)
            ->get(['schedule_type_id', 'date', 'until_date']);

        foreach ($boards as [$schedule, $board]) {
            $key = $board['type_id'] . '|' . $board['date'];
            $schedule->setAttribute('day_messages_count', (int) ($messages[$key] ?? 0));
            $schedule->setAttribute('day_notices_count', $notices->filter(fn(DayNotice $notice) => (int) $notice->schedule_type_id === $board['type_id']
                && $notice->date->toDateString() <= $board['date']
                && $notice->until_date->toDateString() >= $board['date'])->count());
        }
    }

    /** A valid Y-m-d, or null. */
    public static function parseDay(mixed $day): ?string
    {
        if (! is_string($day) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $day, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->toDateString() === $day ? $day : null;
    }

    public static function today(): string
    {
        return now(config('app.timezone'))->toDateString();
    }

    /** "26/12/2026" (config app.date_format). */
    public static function dayLabel(string $day): string
    {
        return Carbon::parse($day)->format(config('app.date_format', 'Y-m-d'));
    }

    /** "26/12/2026", or "26/12/2026 – 31/12/2026". */
    public static function rangeLabel(DayNotice $notice): string
    {
        $from = $notice->date->toDateString();
        $until = $notice->until_date->toDateString();

        return $from === $until ? static::dayLabel($from) : static::dayLabel($from) . ' – ' . static::dayLabel($until);
    }

    /** Where the PWA shows a board. */
    public static function path(int $typeId, string $day): string
    {
        return "/board/{$typeId}/{$day}";
    }

    /** "Abrigo on 26/12/2026" */
    public static function where(ScheduleType $type, string $day): string
    {
        return __(':type on :date', ['type' => $type->name, 'date' => static::dayLabel($day)]);
    }

    /** A text as email lines: mentions as "@Name", shown as written (never as links or formatting). */
    public static function mailLines(string $text): array
    {
        return array_map(
            fn(string $line) => static::escapeMarkdown($line),
            array_values(array_filter(array_map('trim', preg_split('/\R/', Mentions::plain($text))), fn($line) => $line !== ''))
        );
    }

    public static function escapeMarkdown(string $text): string
    {
        return addcslashes($text, '\\`*_{}[]()#+-.!<>|~');
    }

    /** Reads and writes the board: sees the shared agenda, or is on one of that day's schedules. */
    public static function canView(User $user, ?ScheduleType $type, string $day): bool
    {
        if (! static::isEnabled($type) || ! $user->status || ! $user->approved_at) {
            return false;
        }

        return $user->can('view_any_schedule') || static::isOnDay($user, $type->id, $day);
    }

    private static function isOnDay(User $user, int $typeId, string $day): bool
    {
        return static::schedulesOn($typeId, [$day], self::ON_THE_DAY)
            ->where(fn($q) => $q->where('user_id', $user->id)
                ->orWhereHas('schedule_users', fn($su) => $su->where('user_id', $user->id)))
            ->exists();
    }

    /**
     * The type's schedules starting on one of these days (Y-m-d), with one of these statuses.
     *
     * @param  list<string>  $days
     * @param  list<ScheduleStatus>  $statuses
     */
    public static function schedulesOn(int $typeId, array $days, array $statuses)
    {
        return Schedule::query()
            ->where('schedule_type_id', $typeId)
            ->whereIn('status', $statuses)
            ->where(function ($query) use ($days) {
                foreach ($days as $day) {
                    $query->orWhereBetween('start', [$day . ' 00:00:00', $day . ' 23:59:59']);
                }
            });
    }

    /**
     * The owners and people (not those who cancelled) of the type's schedules on these days,
     * active and approved, with the day each one is on first.
     *
     * @param  list<string>  $days
     * @param  list<ScheduleStatus>  $statuses
     * @return Collection<int, array{user: User, day: string}>  keyed by user id
     */
    public static function people(int $typeId, array $days, array $statuses): Collection
    {
        if ($days === []) {
            return collect();
        }

        $people = collect();

        static::schedulesOn($typeId, $days, $statuses)
            ->with(['user', 'schedule_users.user'])
            ->orderBy('start')
            ->get()
            ->each(function (Schedule $schedule) use ($people) {
                $day = static::dayOf($schedule);

                collect([$schedule->user])
                    ->merge($schedule->schedule_users->pluck('user'))
                    ->filter(fn(?User $person) => $person && $person->status && $person->approved_at)
                    ->each(function (User $person) use ($people, $day) {
                        if (! $people->has($person->id)) {
                            $people->put($person->id, ['user' => $person, 'day' => $day]);
                        }
                    });
            });

        return $people;
    }

    /** Ids of the people on that day (pending or approved), for the picker. */
    public static function peopleIds(int $typeId, string $day): array
    {
        return static::people($typeId, [$day], self::ON_THE_DAY)->keys()->map(fn($id) => (int) $id)->all();
    }

    /** Who may be mentioned on a board: whoever may read it. */
    public static function mayBeMentioned(ScheduleType $type, string $day): \Closure
    {
        return fn(User $person) => static::canView($person, $type, $day);
    }

    // ---------------------------------------------------------------- messages

    public static function postMessage(ScheduleType $type, string $day, User $author, string $body): DayMessage
    {
        [$body, $mentioned] = Mentions::resolve(ScheduleMessages::clean($body), static::mayBeMentioned($type, $day));

        $message = DayMessage::create([
            'schedule_type_id' => $type->id,
            'date' => $day,
            'user_id' => $author->id,
            'body' => $body,
        ]);

        $mentioned = array_values(array_diff(Mentions::sync($message, $mentioned), [$author->id]));
        static::tellMentioned($mentioned, $author, static::where($type, $day), $body, static::path($type->id, $day));

        static::people($type->id, [$day], self::ON_THE_DAY)
            ->map(fn(array $entry) => $entry['user'])
            ->merge(static::followers($type, $day, $author))
            ->unique('id')
            ->reject(fn(User $person) => $person->id === $author->id || in_array($person->id, $mentioned, true))
            ->each(fn(User $person) => static::send($person, new DayMessagePosted($type, $day, $author, $body)));

        return $message;
    }

    /**
     * Who wrote on the day's board before without being on that day (a question asked from
     * outside): they follow it and hear of new messages, while the day has not passed and they may
     * still read it. Never the author.
     *
     * @return Collection<int, User>
     */
    public static function followers(ScheduleType $type, string $day, User $author): Collection
    {
        if ($day < static::today()) {
            return collect();
        }

        $ids = DayMessage::query()
            ->where('schedule_type_id', $type->id)
            ->whereDate('date', $day)
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $author->id)
            ->distinct()
            ->pluck('user_id');

        return User::query()->whereKey($ids)->get()
            ->filter(fn(User $person) => static::canView($person, $type, $day))
            ->values();
    }

    /** Change the text; marked as edited when it really changed. Only people it now mentions anew are told. */
    public static function editMessage(DayMessage $message, string $body, User $author): DayMessage
    {
        $type = $message->schedule_type;
        $day = $message->date->toDateString();
        [$body, $mentioned] = Mentions::resolve(ScheduleMessages::clean($body), static::mayBeMentioned($type, $day));

        if ($body !== $message->body) {
            $message->body = $body;
            $message->edited_at = now();
            $message->save();
        }

        $added = array_values(array_diff(Mentions::sync($message, $mentioned), [$author->id]));
        static::tellMentioned($added, $author, static::where($type, $day), $body, static::path($type->id, $day));

        return $message;
    }

    // ---------------------------------------------------------------- notices

    /** Longest a notice may last, in days (from `date` to `until_date`, both counted). */
    public static function noticeMaxDays(): int
    {
        return max(1, (int) config('schedule_messages.notice_max_days', 31));
    }

    public static function postNotice(ScheduleType $type, User $author, string $date, ?string $until, string $body): DayNotice
    {
        $until = $until ?: $date;
        [$body, $mentioned] = Mentions::resolve(ScheduleMessages::clean($body), static::mayBeMentioned($type, $date));

        $notice = DayNotice::create([
            'schedule_type_id' => $type->id,
            'date' => $date,
            'until_date' => $until,
            'user_id' => $author->id,
            'body' => $body,
        ]);
        $notice->setRelation('user', $author)->setRelation('schedule_type', $type);

        $mentioned = array_values(array_diff(Mentions::sync($notice, $mentioned), [$author->id]));
        static::tellMentioned($mentioned, $author, static::where($type, $date), $body, static::path($type->id, $date));
        // they read it through the mention: not told again when confirmed
        static::markNotified($notice, $mentioned);

        static::deliverNotice($notice);

        return $notice;
    }

    /**
     * Change a notice's text or days. People it mentions anew are told; people confirmed for a
     * day it now covers get it, once.
     */
    public static function editNotice(DayNotice $notice, User $author, string $date, ?string $until, string $body): DayNotice
    {
        $type = $notice->schedule_type;
        $until = $until ?: $date;
        [$body, $mentioned] = Mentions::resolve(ScheduleMessages::clean($body), static::mayBeMentioned($type, $date));

        $notice->fill(['date' => $date, 'until_date' => $until]);
        if ($body !== $notice->body) {
            $notice->body = $body;
            $notice->edited_at = now();
        }
        $notice->save();

        $added = array_values(array_diff(Mentions::sync($notice, $mentioned), [$author->id]));
        static::tellMentioned($added, $author, static::where($type, $date), $body, static::path($type->id, $date));
        static::markNotified($notice, $added);

        static::deliverNotice($notice);

        return $notice;
    }

    /** "Got it": the person read it. */
    public static function markSeen(DayNotice $notice, User $user): void
    {
        $receipt = DayNoticeReceipt::firstOrNew(['day_notice_id' => $notice->id, 'user_id' => $user->id]);
        $receipt->seen_at ??= now();
        $receipt->save();
    }

    /**
     * The open notices for whoever is confirmed for one of its days (from today on): each person
     * once, about the first of their days it covers. Not its author; not anyone told already.
     */
    public static function deliverNotice(DayNotice $notice): void
    {
        $type = $notice->schedule_type;

        if (! static::isEnabled($type) || $notice->trashed()) {
            return;
        }

        $from = max($notice->date->toDateString(), static::today());
        $until = $notice->until_date->toDateString();

        if ($from > $until) {
            return;
        }

        $days = collect(CarbonPeriod::create($from, $until))->map(fn(Carbon $day) => $day->toDateString())->all();
        $told = $notice->receipts()->whereNotNull('notified_at')->pluck('user_id')->map(fn($id) => (int) $id)->all();

        static::people($type->id, $days, [ScheduleStatus::Approved])
            ->reject(fn(array $entry) => $entry['user']->id === $notice->user_id || in_array($entry['user']->id, $told, true))
            ->each(function (array $entry) use ($type, $notice) {
                static::markNotified($notice, [$entry['user']->id]);
                static::send($entry['user'], new DayNoticePosted($type, $entry['day'], collect([$notice])));
            });
    }

    /**
     * A schedule just confirmed (approved, booked approved, moved while approved) or someone
     * just joining an approved one: the open notices for its day, to those of $people not told
     * yet. One notification with all of them.
     *
     * @param  iterable<User|null>  $people
     */
    public static function deliverForSchedule(Schedule $schedule, iterable $people): void
    {
        $schedule->loadMissing('schedule_type');
        $type = $schedule->schedule_type;
        $day = static::dayOf($schedule);

        if (! static::isEnabled($type) || $schedule->status !== ScheduleStatus::Approved || ! $day || $day < static::today()) {
            return;
        }

        $notices = DayNotice::query()->covering($type->id, $day)->with('user')->orderBy('date')->orderBy('id')->get();

        if ($notices->isEmpty()) {
            return;
        }

        foreach (collect($people)->filter()->unique('id') as $person) {
            if (! $person->status || ! $person->approved_at) {
                continue;
            }

            $told = DayNoticeReceipt::query()
                ->where('user_id', $person->id)
                ->whereIn('day_notice_id', $notices->pluck('id'))
                ->whereNotNull('notified_at')
                ->pluck('day_notice_id')
                ->all();

            $fresh = $notices->reject(fn(DayNotice $notice) => $notice->user_id === $person->id || in_array($notice->id, $told, true))->values();

            if ($fresh->isEmpty()) {
                continue;
            }

            foreach ($fresh as $notice) {
                static::markNotified($notice, [$person->id]);
            }

            static::send($person, new DayNoticePosted($type, $day, $fresh));
        }
    }

    /** @param list<int> $ids */
    private static function markNotified(DayNotice $notice, array $ids): void
    {
        foreach ($ids as $id) {
            $receipt = DayNoticeReceipt::firstOrNew(['day_notice_id' => $notice->id, 'user_id' => $id]);
            $receipt->notified_at ??= now();
            $receipt->save();
        }
    }

    /**
     * "Ana mentioned you", to each of them.
     *
     * @param  list<int>  $ids
     */
    public static function tellMentioned(array $ids, User $author, string $where, string $body, string $path): void
    {
        if ($ids === []) {
            return;
        }

        User::query()->whereKey($ids)->get()
            ->each(fn(User $person) => static::send($person, new MentionedYou($author, $where, $body, $path)));
    }

    private static function send(User $person, \App\Notifications\AppNotification $notification): void
    {
        try {
            $person->notify($notification);
        } catch (\Throwable $e) {
            // a mail server hiccup must never undo or block posting
            report($e);
        }
    }
}
