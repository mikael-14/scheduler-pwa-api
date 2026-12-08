<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use NotificationChannels\WebPush\PushSubscription as BasePushSubscription;

/**
 * A device's push subscription (config/webpush.php `model`).
 *
 * When the push service answers 404/410 the subscription is dead, but it is not deleted: it is
 * marked `expired_at` (ExpiringReportHandler) and no longer sent to. Its endpoint, a long random
 * address only that device and this server know, stays the device's proof: the service worker can
 * still check it (/pwa/subscription/status) and swap it for a new one (/pwa/subscription/renew)
 * without anybody opening the app. Expired ones are pruned after EXPIRED_KEEP_DAYS.
 *
 * @property \Illuminate\Support\Carbon|null $expired_at
 */
class PushSubscription extends BasePushSubscription
{
    use MassPrunable;

    public const EXPIRED_KEEP_DAYS = 30;

    protected $casts = [
        'content_encoding' => \Minishlink\WebPush\ContentEncoding::class,
        'expired_at' => 'datetime',
    ];

    /** Still reachable: the ones pushes are sent to. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('expired_at');
    }

    public function isExpired(): bool
    {
        return $this->expired_at !== null;
    }

    public function prunable(): Builder
    {
        return static::where('expired_at', '<', now()->subDays(self::EXPIRED_KEEP_DAYS));
    }
}
