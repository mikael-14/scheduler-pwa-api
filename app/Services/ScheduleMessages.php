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
     * Post a message and tell the owner and the people on the schedule (not its author). Without
     * $notify nobody is told: another notice carries it (a decision, see withDecision).
     */
    public static function post(Schedule $schedule, User $author, string $body, bool $notify = true, ?string $kind = null): ScheduleMessage
    {
        $message = $schedule->messages()->create([
            'user_id' => $author->id,
            'body' => static::clean($body),
            // the decision it came with (withDecision), shown with it in the thread
            'kind' => $kind,
        ]);

        if ($notify) {
            static::tellAround($schedule, $message, $author);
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

    /** Change the text; marked as edited when it really changed. Nobody is told again. */
    public static function edit(ScheduleMessage $message, string $body): ScheduleMessage
    {
        $body = static::clean($body);

        if ($body !== $message->body) {
            $message->body = $body;
            $message->edited_at = now();
            $message->save();
        }

        return $message;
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

    private static function tellAround(Schedule $schedule, ScheduleMessage $message, User $author): void
    {
        $schedule->loadMissing('schedule_type');

        foreach (static::recipients($schedule, $author) as $person) {
            try {
                $person->notify(new ScheduleMessagePosted($schedule, $author, $message->body, yours: $person->id === $schedule->user_id));
            } catch (\Throwable $e) {
                // a mail server hiccup must never undo or block posting the message
                report($e);
            }
        }
    }
}
