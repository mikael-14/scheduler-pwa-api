<?php

namespace App\Notifications;

use Minishlink\WebPush\MessageSentReport;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\PushSubscription;
use NotificationChannels\WebPush\ReportHandler;
use NotificationChannels\WebPush\WebPushMessageInterface;

/**
 * The web push package's report handler, except that a subscription the push service dropped
 * (404/410) is marked expired instead of deleted, so the device can still swap it for a new one
 * on its own (see App\Models\PushSubscription). Bound in place of the package's in AppServiceProvider.
 */
class ExpiringReportHandler extends ReportHandler
{
    public function handleReport(MessageSentReport $report, PushSubscription $subscription, WebPushMessageInterface $message): void
    {
        if ($report->isSuccess()) {
            $this->events->dispatch(new NotificationSent($report, $subscription, $message));

            return;
        }

        if ($report->isSubscriptionExpired()) {
            $subscription->forceFill(['expired_at' => now()])->save();
        }

        $this->events->dispatch(new NotificationFailed($report, $subscription, $message));
    }
}
