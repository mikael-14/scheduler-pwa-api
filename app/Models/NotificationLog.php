<?php

namespace App\Models;

use App\Enums\DeliveryStatus;
use App\Notifications\AccountApproved;
use App\Notifications\SchedulePendingApproval;
use App\Notifications\ScheduleStatusChanged;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The `notifications` table seen as a log, for the admin panel's "Sent notifications" list.
 * A separate class, so the push observer on DatabaseNotification never fires from here.
 */
class NotificationLog extends DatabaseNotification
{
    protected $table = 'notifications';

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
            'mail_status' => DeliveryStatus::class,
            'mail_sent_at' => 'datetime',
            'push_status' => DeliveryStatus::class,
            'push_sent_at' => 'datetime',
        ];
    }

    /** Every notifiable in this app is a user. */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notifiable_id')->withTrashed();
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id')->withTrashed();
    }

    /** @return array<class-string, string> notification class => readable name */
    public static function typeOptions(): array
    {
        return [
            ScheduleStatusChanged::class => __('Schedule status changed'),
            SchedulePendingApproval::class => __('Schedule awaiting approval'),
            \App\Notifications\ScheduleParticipantAdded::class => __('Added to a schedule'),
            \App\Notifications\ScheduleParticipantRemoved::class => __('Removed from a schedule'),
            \App\Notifications\ScheduleBookedForYou::class => __('Booked for you'),
            \App\Notifications\ScheduleHandedOverToYou::class => __('Handed over to you'),
            \App\Notifications\ScheduleUpdated::class => __('Schedule changed'),
            \App\Notifications\ScheduleMessagePosted::class => __('Message on a schedule'),
            \App\Notifications\DayMessagePosted::class => __('Message on a day board'),
            \App\Notifications\DayPinsPosted::class => __('Pinned notice'),
            \App\Notifications\DayReportPosted::class => __('Day report'),
            \App\Notifications\MentionedYou::class => __('Mentioned'),
            \App\Notifications\CoverageAlert::class => __('Coverage alert'),
            \App\Notifications\ScheduleBackToPending::class => __('Back to pending'),
            \App\Notifications\AttendanceCancelledNotApproved::class => __('Taken off a schedule no longer approved'),
            \App\Notifications\ScheduleApprovedAgain::class => __('Approved again, can join'),
            \App\Notifications\ScheduleReopened::class => __('Cancelled schedule put back on, can join'),
            \App\Notifications\ParticipationRequested::class => __('Request to join'),
            \App\Notifications\ParticipationDecided::class => __('Participation decided'),
            \App\Notifications\ScheduleJoinedOrLeft::class => __('Joined or left a schedule'),
            \App\Notifications\MarkedNotShown::class => __('Marked as not shown'),
            \App\Notifications\NotShownRecorded::class => __('Someone did not show up'),
            \App\Notifications\ScheduleActivity::class => __('Agenda activity'),
            \App\Notifications\NewUserPending::class => __('User awaiting approval'),
            AccountApproved::class => __('Account approved'),
            \App\Notifications\CustomNotification::class => __('Announcement'),
            \Filament\Notifications\DatabaseNotification::class => __('Admin panel message'),
        ];
    }

    public function typeLabel(): string
    {
        return self::typeOptions()[$this->type] ?? class_basename($this->type);
    }
}
