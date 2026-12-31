<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * A person and a pinned day message: when they were told (never twice) and when they tapped
 * "Got it".
 *
 * @property int $id
 * @property int $day_message_id
 * @property int $user_id
 * @property Carbon|null $notified_at
 * @property Carbon|null $seen_at
 */
class DayMessageReceipt extends Model
{
    protected $table = 'day_message_receipts';

    protected $fillable = ['day_message_id', 'user_id', 'notified_at', 'seen_at'];

    protected $casts = [
        'day_message_id' => 'int',
        'user_id' => 'int',
        'notified_at' => 'datetime',
        'seen_at' => 'datetime',
    ];

    public function message()
    {
        return $this->belongsTo(DayMessage::class, 'day_message_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
