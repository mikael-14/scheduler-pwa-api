<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * A person and a notice: when they were told (never twice) and when they tapped "Got it".
 *
 * @property int $id
 * @property int $day_notice_id
 * @property int $user_id
 * @property Carbon|null $notified_at
 * @property Carbon|null $seen_at
 */
class DayNoticeReceipt extends Model
{
    protected $table = 'day_notice_receipts';

    protected $fillable = ['day_notice_id', 'user_id', 'notified_at', 'seen_at'];

    protected $casts = [
        'day_notice_id' => 'int',
        'user_id' => 'int',
        'notified_at' => 'datetime',
        'seen_at' => 'datetime',
    ];

    public function notice()
    {
        return $this->belongsTo(DayNotice::class, 'day_notice_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
