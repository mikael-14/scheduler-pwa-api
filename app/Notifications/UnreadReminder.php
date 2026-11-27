<?php

namespace App\Notifications;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * "Reminder: 2 notifications still need you": a push about important notifications left unread
 * (App\Services\UnreadReminders, config/reminders.php). Push only, never stored: it would be
 * one more unread notification itself. Each reminder replaces the previous one on the phone.
 */
class UnreadReminder extends Notification
{
    /** @param Collection<int, DatabaseNotification> $items  newest first */
    public function __construct(private readonly Collection $items)
    {
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush($notifiable, $notification): WebPushMessage
    {
        $count = $this->items->count();
        $paths = $this->items->map(fn(DatabaseNotification $item) => $item->data['path'] ?? '/notifications')->unique();

        return (new WebPushMessage)
            ->title(trans_choice('Reminder: :count notification still needs you|Reminder: :count notifications still need you', $count))
            // the titles were written in the person's language when they were stored
            ->body($this->items->take(4)->map(fn(DatabaseNotification $item) => strip_tags((string) ($item->data['title'] ?? '')))->filter()->implode("\n"))
            ->icon('/img/icons/icon-192x192.png')
            ->tag('reminder')
            ->data([
                // all about the same place (e.g. /approvals): straight there
                'url' => $paths->count() === 1 ? $paths->first() : '/notifications',
                'reminder' => true,
                'unread' => $notifiable->unreadNotifications()->count(),
            ])
            // a phone off for longer than until the next reminder gets that one instead
            ->options([
                'urgency' => 'high',
                'TTL' => max(1, (int) config('reminders.every_minutes', 60)) * 60,
                'topic' => 'reminder',
            ]);
    }
}
