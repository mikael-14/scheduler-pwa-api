<?php

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Notifications\CoverageAlert;
use App\Notifications\NotShownRecorded;
use App\Notifications\ParticipationRequested;
use App\Notifications\SchedulePendingApproval;
use App\Notifications\UnreadReminder;
use Carbon\CarbonInterface;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Reminder pushes for the important notifications people leave unread (config/reminders.php):
 * one push per person, at most once every `every_minutes`, each notification at most
 * `max_per_notification` times, and only while there is still something to do about it.
 * Used by `php artisan notifications:remind`.
 */
class UnreadReminders
{
    /** The kinds config/reminders.php can name. */
    public const KINDS = [
        'pending_approval' => SchedulePendingApproval::class,
        'participation_request' => ParticipationRequested::class,
        'coverage_urgent' => CoverageAlert::class,
        'not_shown' => NotShownRecorded::class,
    ];

    /** A run started a little late by the cron still counts as "an hour later". */
    private const LATE_MINUTES = 2;

    public function __construct(private readonly CoverageChecker $coverage)
    {
    }

    /** Inside the reminder hours and weekdays (app timezone). */
    public static function insideHours(CarbonInterface $now): bool
    {
        $local = $now->copy()->setTimezone(config('app.timezone'));
        $time = $local->format('H:i');

        return in_array($local->dayOfWeekIso, (array) config('reminders.weekdays', [1, 2, 3, 4, 5, 6, 7]), false)
            && $time >= self::time(config('reminders.from'), '00:00')
            && $time < self::time(config('reminders.until'), '24:00');
    }

    /**
     * Send the reminders that are due at `$now`.
     *
     * @return array{people: int, notifications: int}
     */
    public function send(CarbonInterface $now): array
    {
        $kinds = array_values(array_intersect((array) config('reminders.kinds', []), array_keys(self::KINDS)));
        $max = (int) config('reminders.max_per_notification', 5);
        $every = max(1, (int) config('reminders.every_minutes', 60));
        $due = $now->copy()->subMinutes($every)->addMinutes($every >= 10 ? self::LATE_MINUTES : 0);

        if ($kinds === [] || $max < 1) {
            return ['people' => 0, 'notifications' => 0];
        }

        // unread, of a reminded kind, had its own push (or last reminder) at least `every` ago
        $candidates = DatabaseNotification::query()
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereNull('read_at')
            ->whereIn('type', array_unique(array_map(fn(string $kind) => self::KINDS[$kind], $kinds)))
            ->where('reminders_sent', '<', $max)
            ->where('created_at', '<=', $due)
            ->where(fn($query) => $query->whereNull('reminded_at')->orWhere('reminded_at', '<=', $due))
            ->latest()
            ->get()
            ->filter(fn(DatabaseNotification $notification) => in_array(self::kind($notification), $kinds, true));

        if ($candidates->isEmpty()) {
            return ['people' => 0, 'notifications' => 0];
        }

        // people who want it, can get a push, and were not reminded within `every`
        $people = User::query()
            ->whereIn('id', $candidates->pluck('notifiable_id')->unique())
            ->where('status', true)
            ->whereNotNull('approved_at')
            ->where('push_notification', true)
            ->where('push_reminders', true)
            ->where(fn($query) => $query->whereNull('push_reminded_at')->orWhere('push_reminded_at', '<=', $due))
            ->whereHas('pushSubscriptions')
            ->get();

        $result = ['people' => 0, 'notifications' => 0];

        foreach ($people as $user) {
            $items = $candidates
                ->where('notifiable_id', $user->id)
                ->filter(fn(DatabaseNotification $notification) => $this->stillWaiting($notification))
                ->values();

            if ($items->isEmpty()) {
                continue;
            }

            try {
                $user->notifyNow(new UnreadReminder($items));
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            DatabaseNotification::query()->whereKey($items->pluck('id'))->increment('reminders_sent', 1, ['reminded_at' => $now]);
            // not through the model: no audit entry for a reminder
            User::query()->whereKey($user->id)->update(['push_reminded_at' => $now]);

            $result['people']++;
            $result['notifications'] += $items->count();
        }

        return $result;
    }

    /** The config/reminders.php kind of a stored notification, or null. */
    public static function kind(DatabaseNotification $notification): ?string
    {
        if ($notification->type === CoverageAlert::class) {
            return ($notification->data['level'] ?? null) === CoverageAlert::URGENT ? 'coverage_urgent' : null;
        }

        return array_search($notification->type, self::KINDS, true) ?: null;
    }

    /**
     * There is still something to do about it. Notifications from before the reminders (without
     * the ids to check) are left alone.
     */
    public function stillWaiting(DatabaseNotification $notification): bool
    {
        $data = $notification->data ?? [];

        return match ($notification->type) {
            SchedulePendingApproval::class => isset($data['schedule_id'])
                && $this->notOver(Schedule::query()->whereKey($data['schedule_id'])->where('status', ScheduleStatus::Pending))->exists(),
            ParticipationRequested::class => isset($data['schedule_id'], $data['participant_id'])
                && ScheduleUser::query()
                    ->where('schedule_id', $data['schedule_id'])
                    ->where('user_id', $data['participant_id'])
                    ->where('status', ScheduleStatus::Pending)
                    ->whereHas('schedule', fn($query) => $this->notOver($query))
                    ->exists(),
            CoverageAlert::class => $this->coverageStillOpen($notification),
            default => true,
        };
    }

    /** The newest urgent alert of its type for this person, with a day still uncovered. */
    private function coverageStillOpen(DatabaseNotification $notification): bool
    {
        $data = $notification->data ?? [];
        if (! isset($data['type_id'], $data['dates'])) {
            return false;
        }

        $newer = DatabaseNotification::query()
            ->where('notifiable_type', $notification->notifiable_type)
            ->where('notifiable_id', $notification->notifiable_id)
            ->where('type', CoverageAlert::class)
            ->where('created_at', '>', $notification->created_at)
            ->get()
            ->contains(fn(DatabaseNotification $other) => ($other->data['level'] ?? null) === CoverageAlert::URGENT
                && ($other->data['type_id'] ?? null) === $data['type_id']);

        return ! $newer && collect($data['dates'])->contains(fn(string $date) => $this->coverage->stillUncovered((int) $data['type_id'], $date));
    }

    private function notOver($query)
    {
        return $query->whereRaw('COALESCE(`end`, `start`) >= ?', [now()]);
    }

    /** "HH:MM" from config, or the fallback when it is not a time. */
    private static function time(mixed $value, string $fallback): string
    {
        $value = trim((string) $value);

        return preg_match('/^([01]?\d|2[0-4]):[0-5]\d$/', $value) ? str_pad($value, 5, '0', STR_PAD_LEFT) : $fallback;
    }
}
