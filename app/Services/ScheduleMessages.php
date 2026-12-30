<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\User;
use App\Notifications\ScheduleMessagePosted;
use Illuminate\Support\Collection;

/**
 * The message thread of a schedule: posting, editing and deleting, by the rules of
 * ScheduleMessage (who, and for how long). Used by the API and the admin panel.
 */
class ScheduleMessages
{
    /** Clean up what was typed: no surrounding blank space, Windows line ends as plain ones. */
    public static function clean(string $body): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $body));
    }

    /**
     * Post a message and tell the owner, the people on the schedule and those who wrote in its
     * thread before (followers; never its author). Without
     * $notify nobody is told: another notice carries it (a decision, see withDecision).
     */
    public static function post(Schedule $schedule, User $author, string $body, bool $notify = true, ?string $kind = null): ScheduleMessage
    {
        [$body, $mentioned] = Mentions::resolve(static::clean($body), static::mayBeMentioned($schedule));

        $message = $schedule->messages()->create([
            'user_id' => $author->id,
            'body' => $body,
            // the decision it came with (withDecision), shown with it in the thread
            'kind' => $kind,
        ]);

        $mentioned = array_values(array_diff(Mentions::sync($message, $mentioned), [$author->id]));

        if ($notify) {
            // whoever it mentions gets "mentioned you" instead of "wrote on a schedule"
            static::tellMentioned($schedule, $author, $message->body, $mentioned);
            static::tellAround($schedule, $message, $author, except: $mentioned);
        }

        return $message;
    }

    /**
     * A decision posted without a message: an event in the thread ("Mickael approved"), its `kind`
     * and no text. Nobody is told: the decision's own notice does that.
     */
    public static function event(Schedule $schedule, User $author, string $kind): ScheduleMessage
    {
        return $schedule->messages()->create([
            'user_id' => $author->id,
            'body' => null,
            'kind' => $kind,
        ]);
    }

    /**
     * What a decision leaves in the thread: its message, marked with it, or without one the event
     * alone. Nothing when there is neither a message nor a decision to show.
     */
    public static function record(Schedule $schedule, User $author, ?string $text, ?string $kind, bool $notify = false): ?ScheduleMessage
    {
        if (filled($text)) {
            return static::post($schedule, $author, (string) $text, $notify, $kind);
        }

        return $kind !== null ? static::event($schedule, $author, $kind) : null;
    }

    /** The message of the decision being saved (withDecision), for its notice; null outside one. */
    private static ?string $announced = null;

    public static function announced(): ?string
    {
        return static::$announced;
    }

    /**
     * Saves a decision (cancel, approve, reject, not shown, leaving) with what its author wrote: when
     * $post, it also goes in the schedule's messages, by $author; with nothing written, the decision
     * still shows there as an event (record). The decision's notice
     * (ScheduleStatusChanged, MarkedNotShown, ScheduleJoinedOrLeft) quotes it, so the message itself
     * tells nobody again, unless $notify (a decision with no such notice).
     *
     * The message is marked with the decision ($kind): by default the status the save left the
     * schedule in, when it changed; a decision that is not a status change names it (KIND_LEFT...).
     *
     * @template T
     * @param  callable(): T  $save
     * @return T
     */
    public static function withDecision(Schedule $schedule, User $author, ?string $text, bool $post, callable $save, bool $notify = false, ?string $kind = null): mixed
    {
        $text = filled($text) ? static::clean((string) $text) : null;
        $before = $schedule->status;

        $result = static::announcing($post ? $text : null, $save);

        if ($post) {
            $after = Schedule::withTrashed()->whereKey($schedule->getKey())->value('status');
            $after = $after instanceof \App\Enums\ScheduleStatus ? $after : \App\Enums\ScheduleStatus::tryFrom((string) $after);
            $kind ??= $after && $after !== $before ? $after->value : null;
            // the event never notifies: the decision's own notice does
            static::record($schedule, $author, $text, $kind, $text !== null && $notify);
        }

        return $result;
    }

    /**
     * Runs $save with $text as the message the notices it sends quote (announced()), without
     * posting it: for a caller that posts it only depending on how $save went.
     *
     * @template T
     * @param  callable(): T  $save
     * @return T
     */
    public static function announcing(?string $text, callable $save): mixed
    {
        $was = static::$announced;
        static::$announced = filled($text) ? static::clean((string) $text) : null;
        try {
            return $save();
        } finally {
            static::$announced = $was;
        }
    }

    /**
     * Change the text; marked as edited when it really changed. Nobody is told again, but the
     * people it now mentions anew.
     */
    public static function edit(ScheduleMessage $message, string $body): ScheduleMessage
    {
        $schedule = $message->schedule;
        [$body, $mentioned] = Mentions::resolve(static::clean($body), static::mayBeMentioned($schedule));

        if ($body !== $message->body) {
            $message->body = $body;
            $message->edited_at = now();
            $message->save();
        }

        $added = array_values(array_diff(Mentions::sync($message, $mentioned), [(int) $message->user_id]));
        if ($message->user) {
            static::tellMentioned($schedule, $message->user, $body, $added);
        }

        return $message;
    }

    /** Who may be mentioned on a schedule: whoever may see it. */
    public static function mayBeMentioned(Schedule $schedule): \Closure
    {
        return fn(User $person) => ScheduleAccess::canView($person, $schedule);
    }

    /** "Passeios on 24/12/2026 10:00" */
    public static function where(Schedule $schedule): string
    {
        $schedule->loadMissing('schedule_type');

        return __(':type on :date', [
            'type' => $schedule->schedule_type?->name ?? __('Schedule'),
            'date' => $schedule->start?->format(config('app.date_time_format')),
        ]);
    }

    /** @param list<int> $ids */
    private static function tellMentioned(Schedule $schedule, User $author, string $body, array $ids): void
    {
        DayBoard::tellMentioned($ids, $author, static::where($schedule), $body, "/schedules/{$schedule->id}");
    }

    public static function delete(ScheduleMessage $message): void
    {
        $message->delete();
    }

    /**
     * The schedule's owner and the people on it (not those who cancelled), active and approved,
     * never the author.
     *
     * @return Collection<int, User>
     */
    public static function recipients(Schedule $schedule, User $author): Collection
    {
        $schedule->loadMissing(['user', 'schedule_users.user']);

        return collect([$schedule->user])
            ->merge($schedule->schedule_users->pluck('user'))
            ->filter(fn(?User $person) => $person
                && $person->id !== $author->id
                && $person->status
                && $person->approved_at)
            ->unique('id')
            ->values();
    }

    /**
     * Who wrote in the thread before without being on the schedule (a question asked from outside):
     * they follow it and hear of new messages, while the schedule's day has not passed and they may
     * still see it. Never the author.
     *
     * @return Collection<int, User>
     */
    public static function followers(Schedule $schedule, User $author): Collection
    {
        $last = $schedule->end ?? $schedule->start;
        if (! $last || $last->copy()->timezone(config('app.timezone'))->toDateString() < DayBoard::today()) {
            return collect();
        }

        $ids = $schedule->messages()
            ->whereNotNull('body')
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $author->id)
            ->distinct()
            ->pluck('user_id');

        return User::query()->whereKey($ids)->get()
            ->filter(fn(User $person) => $person->status && $person->approved_at && ScheduleAccess::canView($person, $schedule))
            ->values();
    }

    /** @param list<int> $except  told otherwise (mentioned) */
    private static function tellAround(Schedule $schedule, ScheduleMessage $message, User $author, array $except = []): void
    {
        $schedule->loadMissing('schedule_type');

        $people = static::recipients($schedule, $author)
            ->merge(static::followers($schedule, $author))
            ->unique('id')
            ->reject(fn(User $person) => in_array($person->id, $except, true));

        foreach ($people as $person) {
            try {
                $person->notify(new ScheduleMessagePosted($schedule, $author, $message->body, yours: $person->id === $schedule->user_id));
            } catch (\Throwable $e) {
                // a mail server hiccup must never undo or block posting the message
                report($e);
            }
        }
    }
}
