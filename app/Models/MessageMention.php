<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Someone a message mentions (Mentions): of a schedule message, a day message or a notice.
 *
 * @property int $id
 * @property string $message_type
 * @property int $message_id
 * @property int $user_id
 */
class MessageMention extends Model
{
    protected $table = 'message_mentions';

    protected $fillable = ['message_type', 'message_id', 'user_id'];

    protected $casts = ['message_id' => 'int', 'user_id' => 'int'];

    public function message()
    {
        return $this->morphTo();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
