<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\DayBoard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A notice for the people going on a type's schedules from `date` to `until_date` (always
 * filled: the same day for a one-day notice). Shown on top of those days' schedules and boards,
 * and sent to whoever is confirmed for one of them (DayBoard). Its author edits or deletes it
 * any time; staff of the type delete any.
 *
 * @property int $id
 * @property int $schedule_type_id
 * @property Carbon $date
 * @property Carbon $until_date
 * @property int|null $user_id
 * @property string $body
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 *
 * @property ScheduleType $schedule_type
 * @property User|null $user
 */
class DayNotice extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    use SoftDeletes;

    protected $table = 'day_notices';

    protected $fillable = ['schedule_type_id', 'date', 'until_date', 'user_id', 'body'];

    protected $casts = [
        'schedule_type_id' => 'int',
        'user_id' => 'int',
        'date' => 'date',
        'until_date' => 'date',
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

    /** Who was told, and who tapped "Got it". */
    public function receipts()
    {
        return $this->hasMany(DayNoticeReceipt::class);
    }

    /** Who it mentions (Mentions). */
    public function mentions()
    {
        return $this->morphMany(MessageMention::class, 'message');
    }

    /** The notices of a type that cover a day (Y-m-d). */
    public function scopeCovering(Builder $query, int $typeId, string $day): Builder
    {
        return $query->where('schedule_type_id', $typeId)
            ->whereDate('date', '<=', $day)
            ->whereDate('until_date', '>=', $day);
    }

    public function isAuthor(User $user): bool
    {
        return $this->user_id !== null && (int) $this->user_id === (int) $user->id;
    }

    /** Its author, any time (a notice lasts: "the gate is fixed" may come days later). */
    public function canEdit(User $user): bool
    {
        return ! $this->trashed() && $this->isAuthor($user);
    }

    /** Its author, or staff of the type. */
    public function canDelete(User $user): bool
    {
        return ! $this->trashed() && ($this->isAuthor($user) || DayBoard::isStaff($user, $this->schedule_type_id));
    }

    /** The audit's tags: a notice, of which type and from which day. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'day-notice',
            $this->schedule_type?->name,
            $this->date?->toDateString(),
        ]);
    }
}
