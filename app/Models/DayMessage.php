<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\DayBoard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A message on a type's day board (DayBoard): for everyone on that type's schedules that day.
 * Like a schedule message: its author edits or deletes it for a short while
 * (ScheduleMessage::editMinutes); staff of the type delete any, any time. Deleting is soft.
 *
 * @property int $id
 * @property int $schedule_type_id
 * @property Carbon $date
 * @property int|null $user_id
 * @property string $body
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 *
 * @property ScheduleType $schedule_type
 * @property User|null $user
 */
class DayMessage extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    use SoftDeletes;

    protected $table = 'day_messages';

    protected $fillable = ['schedule_type_id', 'date', 'user_id', 'body'];

    protected $casts = [
        'schedule_type_id' => 'int',
        'user_id' => 'int',
        'date' => 'date',
        'edited_at' => 'datetime',
    ];

    public function schedule_type()
    {
        return $this->belongsTo(ScheduleType::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Who it mentions (Mentions). */
    public function mentions()
    {
        return $this->morphMany(MessageMention::class, 'message');
    }

    /** When the author can no longer edit or delete it. */
    public function editableUntil(): ?Carbon
    {
        return $this->created_at?->copy()->addMinutes(ScheduleMessage::editMinutes());
    }

    public function isAuthor(User $user): bool
    {
        return $this->user_id !== null && (int) $this->user_id === (int) $user->id;
    }

    private function withinEditWindow(): bool
    {
        $until = $this->editableUntil();

        return $until !== null && now()->lessThan($until);
    }

    /** Its author, while the edit window is open. */
    public function canEdit(User $user): bool
    {
        return ! $this->trashed() && $this->isAuthor($user) && $this->withinEditWindow();
    }

    /** Its author while the edit window is open; staff of the type any time. */
    public function canDelete(User $user): bool
    {
        if ($this->trashed()) {
            return false;
        }

        return ($this->isAuthor($user) && $this->withinEditWindow())
            || DayBoard::isStaff($user, $this->schedule_type_id);
    }

    /** The audit's tags: a day message, of which type and day. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'day-message',
            $this->schedule_type?->name,
            $this->date?->toDateString(),
        ]);
    }
}
