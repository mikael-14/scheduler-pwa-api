<?php

namespace App\Notifications;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Someone wrote a message on a schedule. Sent to its owner and the people on it, never to the
 * author (ScheduleMessages::post).
 */
class ScheduleMessagePosted extends AppNotification
{
    /** In the app and on the phone, the message is cut to this length. */
    private const PREVIEW_LENGTH = 140;

    /** Can wait for the email summary (see AppNotification::digestible). */
    protected function digestible(): bool
    {
        return true;
    }

    public function __construct(
        private readonly Schedule $schedule,
        private readonly User $author,
        private readonly string $message,
        /** the recipient owns the schedule ("your schedule") */
        private readonly bool $yours = false,
    ) {
    }

    protected function title(): string
    {
        $name = ['name' => $this->author->name];

        return $this->yours
            ? __(':name wrote on your schedule', $name)
            : __(':name wrote on a schedule', $name);
    }

    /** In the app and on the phone: which schedule, then the start of the message. */
    protected function body(): string
    {
        return $this->what() . "\n" . Str::limit(Str::squish(\App\Services\Mentions::plain($this->message)), self::PREVIEW_LENGTH);
    }

    protected function path(): string
    {
        return "/schedules/{$this->schedule->id}";
    }

    /** By email: which schedule, then the whole message. */
    protected function mailLines(): array
    {
        $lines = array_map(
            fn(string $line) => static::escapeMarkdown($line),
            array_values(array_filter(array_map('trim', preg_split('/\R/', \App\Services\Mentions::plain($this->message))), fn($line) => $line !== ''))
        );

        return [__('On :schedule:', ['schedule' => $this->what()]), ...$lines];
    }

    protected function mailActionLabel(): string
    {
        return __('Open the schedule');
    }

    /** "Passeios, 24/12/2026 10:00 (by Ana)" */
    private function what(): string
    {
        $type = $this->schedule->schedule_type?->name ?? __('Schedule');
        $date = $this->schedule->start?->format(config('app.date_time_format'));

        return $this->yours || ! $this->schedule->user
            ? __(':type on :date', ['type' => $type, 'date' => $date])
            : __(':type on :date (by :owner)', ['type' => $type, 'date' => $date, 'owner' => $this->schedule->user->name]);
    }

    /** What people type is shown as written in the email, never as links or formatting. */
    private static function escapeMarkdown(string $text): string
    {
        return addcslashes($text, '\\`*_{}[]()#+-.!<>|~');
    }
}
