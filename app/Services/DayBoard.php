<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\DayMessage;
use App\Models\DayMessageReceipt;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use App\Notifications\DayMessagePosted;
use App\Notifications\DayPinsPosted;
use App\Notifications\DayReportPosted;
use App\Notifications\MentionedYou;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * The day board of a type with shared_day_messages (the shelter): its schedules on one day are
 * one shift, so the people on them share
 *
 * - the day's messages (DayMessage), like a group chat: everyone on that day's pending and
 *   approved schedules is told, and whoever wrote there before, never the author;
 * - pins: a message pinned from its day to `pinned_until`, on top of those days. Sent right away
 *   to whoever is confirmed (an approved schedule) for one of them, and to anyone confirmed
 *   later, once (DayMessageReceipt). "Got it" marks one as seen;
 * - day reports ("how did it go", from someone whose schedule that day has started): everyone
 *   who reads the board is told, and the next day's board shows them.
 *
 * Anyone who sees the shared agenda (view_any_schedule), or is on one of that day's schedules,
 * reads and writes. Each schedule's own thread (ScheduleMessages) stays: decisions and their
 * reasons are only for the people on that schedule.
 */
class DayBoard
{
    /**
     * The statuses whose people are "on" a day: they read its board, are told about its messages
     * and may tell how it went. Completed too: a shift that ended (CompleteSchedules) was on that
     * day, and is who reports on it.
     */
    public const ON_THE_DAY = [ScheduleStatus::Pending, ScheduleStatus::Approved, ScheduleStatus::Completed];

    public static function isEnabled(?ScheduleType $type): bool
    {
        return $type !== null && $type->shared_day_messages && $type->status;
    }

    /** Approvers and admins of the type: delete any message, pin or unpin any. */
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
     * `day_messages_count` (its messages) and `day_pins_count` (the pins on top of that day), set
     * on each, as withCount would. Two queries for the whole list.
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

        $pins = DayMessage::query()
            ->whereIn('schedule_type_id', $typeIds)
            ->whereNotNull('pinned_until')
            ->whereDate('date', '<=', $to)
            ->whereDate('pinned_until', '>=', $from)
            ->get(['schedule_type_id', 'date', 'pinned_until']);

        foreach ($boards as [$schedule, $board]) {
            $key = $board['type_id'] . '|' . $board['date'];
            $schedule->setAttribute('day_messages_count', (int) ($messages[$key] ?? 0));
            $schedule->setAttribute('day_pins_count', $pins->filter(fn(DayMessage $pin) => (int) $pin->schedule_type_id === $board['type_id']
                && $pin->date->toDateString() <= $board['date']
                && $pin->pinned_until->toDateString() >= $board['date'])->count());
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

    /** A pin's days: "26/12/2026", or "26/12/2026 – 31/12/2026". */
    public static function pinLabel(DayMessage $pin): string
    {
        $from = $pin->date->toDateString();
        $until = ($pin->pinned_until ?? $pin->date)->toDateString();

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
            ->each(function (Schedule $schedule) use ($people, $statuses) {
                $day = static::dayOf($schedule);

                // its people count by their own status (one who cancelled or was refused is not on it)
                collect([$schedule->user])
                    ->merge($schedule->schedule_users
                        ->filter(fn($participant) => in_array($participant->status, $statuses, true))
                        ->pluck('user'))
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

    /**
     * Write on a day's board. Whoever it mentions gets "mentioned you"; then
     * - pinned (on top of that day, see pin()): the people confirmed for that day get it as a pin;
     * - a report: everyone who reads the board (readers()) is told;
     * - otherwise, and for whoever the above left out: the people on that day (pending or
     *   approved) and whoever wrote there before (followers()).
     * Never its author. The caller checks that a pin's day is still to come and that the author may
     * report (mayReport).
     */
    public static function postMessage(ScheduleType $type, string $day, User $author, string $body, bool $pinned = false, bool $report = false): DayMessage
    {
        [$body, $mentioned] = Mentions::resolve(ScheduleMessages::clean($body), static::mayBeMentioned($type, $day));

        $message = DayMessage::create([
            'schedule_type_id' => $type->id,
            'date' => $day,
            'user_id' => $author->id,
            'body' => $body,
            'kind' => $report ? DayMessage::KIND_REPORT : null,
            'pinned_until' => $pinned && ! $report ? $day : null,
        ]);
        $message->setRelation('user', $author)->setRelation('schedule_type', $type);

        $mentioned = array_values(array_diff(Mentions::sync($message, $mentioned), [$author->id]));
        static::tellMentioned($mentioned, $author, static::where($type, $day), $body, static::path($type->id, $day));
        $told = $mentioned;

        if ($message->isPinned()) {
            // they read it through the mention: not told again when confirmed
            static::markNotified($message, $mentioned);
            $told = [...$told, ...static::deliverPin($message)];
        }

        $audience = $report
            ? static::readers($type, $day)
            : static::people($type->id, [$day], self::ON_THE_DAY)
                ->map(fn(array $entry) => $entry['user'])
                ->merge(static::followers($type, $day, $author));

        $audience
            ->unique('id')
            ->reject(fn(User $person) => $person->id === $author->id || in_array($person->id, $told, true))
            ->each(fn(User $person) => static::send($person, $report
                ? new DayReportPosted($type, $day, $author, $body)
                : new DayMessagePosted($type, $day, $author, $body)));

        return $message;
    }

    /**
     * Everyone who reads the board that day (canView): whoever sees the shared agenda, and the
     * people on that day's schedules. Active and approved.
     *
     * @return Collection<int, User>
     */
    public static function readers(ScheduleType $type, string $day): Collection
    {
        if (! static::isEnabled($type)) {
            return collect();
        }

        return User::query()->where('status', true)->whereNotNull('approved_at')->get()
            ->filter(fn(User $person) => $person->can('view_any_schedule'))
            ->merge(static::people($type->id, [$day], self::ON_THE_DAY)->map(fn(array $entry) => $entry['user']))
            ->unique('id')
            ->values();
    }

    /**
     * May tell how that day went: they own or take part in (not cancelled) one of that day's
     * pending or approved schedules of the type, and it has started.
     */
    public static function mayReport(User $user, ScheduleType $type, string $day): bool
    {
        return static::isEnabled($type) && static::schedulesOn($type->id, [$day], self::ON_THE_DAY)
            ->where('start', '<=', now())
            ->where(fn($q) => $q->where('user_id', $user->id)
                ->orWhereHas('schedule_users', fn($su) => $su->where('user_id', $user->id)))
            ->exists();
    }

    /** The reports of the day before (Y-m-d), oldest first: "how yesterday went", for the next team. */
    public static function reportsBefore(ScheduleType $type, string $day): Collection
    {
        $before = Carbon::parse($day)->subDay()->toDateString();

        return $type->day_messages()
            ->where('kind', DayMessage::KIND_REPORT)
            ->whereDate('date', $before)
            ->oldest()->orderBy('id')
            ->get();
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
        if ($message->isPinned()) {
            static::markNotified($message, $added);
        }

        return $message;
    }

    // ---------------------------------------------------------------- pins

    /** Longest a message may stay pinned, in days (from its day to `pinned_until`, both counted). */
    public static function pinMaxDays(): int
    {
        return max(1, (int) config('schedule_messages.pin_max_days', 31));
    }

    /**
     * Why a message of that day (Y-m-d) cannot stay pinned until $until, or null when it can: not
     * before its day, at least until today (a pin is for the people still going), and at most
     * pinMaxDays() days in all.
     */
    public static function pinProblem(string $day, string $until): ?string
    {
        if ($until < $day) {
            return __('A pin cannot end before its day.');
        }

        if ($until < static::today()) {
            return __('A pin must stay at least until today.');
        }

        if (Carbon::parse($day)->diffInDays(Carbon::parse($until)) + 1 > static::pinMaxDays()) {
            return __('A message can stay pinned for at most :days days.', ['days' => static::pinMaxDays()]);
        }

        return null;
    }

    /**
     * Pin it until $until (Y-m-d, valid by pinProblem), or unpin it (null). People confirmed for a
     * day it now covers get it, once; whoever it mentions read it already.
     */
    public static function pin(DayMessage $message, ?string $until): DayMessage
    {
        $message->pinned_until = $until;
        $message->save();

        if ($until !== null) {
            static::markNotified($message, $message->mentions()->pluck('user_id')->map(fn($id) => (int) $id)->all());
            static::deliverPin($message);
        }

        return $message;
    }

    /** "Got it": the person read the pin. */
    public static function markSeen(DayMessage $pin, User $user): void
    {
        $receipt = DayMessageReceipt::firstOrNew(['day_message_id' => $pin->id, 'user_id' => $user->id]);
        $receipt->seen_at ??= now();
        $receipt->save();
    }

    /**
     * A pin, for whoever is confirmed for one of its days (from today on): each person once, about
     * the first of their days it covers. Not its author; not anyone told already.
     *
     * @return list<int>  who was told now
     */
    public static function deliverPin(DayMessage $pin): array
    {
        $type = $pin->schedule_type;

        if (! static::isEnabled($type) || $pin->trashed() || ! $pin->isPinned()) {
            return [];
        }

        $from = max($pin->date->toDateString(), static::today());
        $until = $pin->pinned_until->toDateString();

        if ($from > $until) {
            return [];
        }

        $days = collect(CarbonPeriod::create($from, $until))->map(fn(Carbon $day) => $day->toDateString())->all();
        $told = $pin->receipts()->whereNotNull('notified_at')->pluck('user_id')->map(fn($id) => (int) $id)->all();
        $pin->loadMissing('user');
        $now = [];

        static::people($type->id, $days, [ScheduleStatus::Approved])
            ->reject(fn(array $entry) => $entry['user']->id === $pin->user_id || in_array($entry['user']->id, $told, true))
            ->each(function (array $entry) use ($type, $pin, &$now) {
                static::markNotified($pin, [$entry['user']->id]);
                static::send($entry['user'], new DayPinsPosted($type, $entry['day'], collect([$pin])));
                $now[] = (int) $entry['user']->id;
            });

        return $now;
    }

    /**
     * A schedule just confirmed (approved, booked approved, moved while approved) or someone
     * just joining an approved one: the pins on top of its day, to those of $people not told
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

        $pins = DayMessage::query()->pinnedOn($type->id, $day)->with('user')->orderBy('date')->orderBy('id')->get();

        if ($pins->isEmpty()) {
            return;
        }

        foreach (collect($people)->filter()->unique('id') as $person) {
            if (! $person->status || ! $person->approved_at) {
                continue;
            }

            $told = DayMessageReceipt::query()
                ->where('user_id', $person->id)
                ->whereIn('day_message_id', $pins->pluck('id'))
                ->whereNotNull('notified_at')
                ->pluck('day_message_id')
                ->all();

            $fresh = $pins->reject(fn(DayMessage $pin) => $pin->user_id === $person->id || in_array($pin->id, $told, true))->values();

            if ($fresh->isEmpty()) {
                continue;
            }

            foreach ($fresh as $pin) {
                static::markNotified($pin, [$person->id]);
            }

            static::send($person, new DayPinsPosted($type, $day, $fresh));
        }
    }

    /** @param list<int> $ids */
    private static function markNotified(DayMessage $pin, array $ids): void
    {
        foreach ($ids as $id) {
            $receipt = DayMessageReceipt::firstOrNew(['day_message_id' => $pin->id, 'user_id' => $id]);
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
