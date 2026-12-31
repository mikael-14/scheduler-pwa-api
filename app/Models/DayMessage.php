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
 * A message on a type's day board (DayBoard): for everyone on that type's schedules that day.
 * Like a schedule message: its author edits or deletes it for a short while
 * (ScheduleMessage::editMinutes); staff of the type delete any, any time. Deleting is soft.
 *
 * It may be
 * - pinned (`pinned_until` set: the last day it stays on top, its own day for a one-day pin): sent
 *   to whoever is confirmed for one of its days, also later, once (DayMessageReceipt), with
 *   "Got it". Its author or staff of the type pin, unpin and pin it for more days;
 * - a day report (`kind` = report, "how did it go"): everyone who reads the board is told.
 *
 * @property int $id
 * @property int $schedule_type_id
 * @property Carbon $date
 * @property int|null $user_id
 * @property string $body
 * @property string|null $kind  null (a message) | report
 * @property Carbon|null $pinned_until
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

    /** "How did it go": a report of the day. */
    public const KIND_REPORT = 'report';

    protected $table = 'day_messages';

    protected $fillable = ['schedule_type_id', 'date', 'user_id', 'body', 'kind', 'pinned_until'];

    protected $casts = [
        'schedule_type_id' => 'int',
        'user_id' => 'int',
        'date' => 'date',
        'pinned_until' => 'date',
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

    /** A pin's: who was told, and who tapped "Got it". */
    public function receipts()
    {
        return $this->hasMany(DayMessageReceipt::class);
    }

    /** The pins of a type on top of a day (Y-m-d): from their day to `pinned_until`. */
    public function scopePinnedOn(Builder $query, int $typeId, string $day): Builder
    {
        return $query->where('schedule_type_id', $typeId)
            ->whereNotNull('pinned_until')
            ->whereDate('date', '<=', $day)
            ->whereDate('pinned_until', '>=', $day);
    }

    public function isPinned(): bool
    {
        return $this->pinned_until !== null;
    }

    public function isReport(): bool
    {
        return $this->kind === self::KIND_REPORT;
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

    /**
     * Pin, unpin or pin it for more days: its author or staff of the type, any time; not a report.
     * The days themselves are checked when pinning (DayBoard::validatePin: up to today at least).
     */
    public function canPin(User $user): bool
    {
        return ! $this->trashed()
            && ! $this->isReport()
            && ($this->isAuthor($user) || DayBoard::isStaff($user, $this->schedule_type_id));
    }

    /** The audit's tags: a day message (a pin, a report), of which type and day. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            $this->isReport() ? 'day-report' : ($this->isPinned() ? 'day-pin' : 'day-message'),
            $this->schedule_type?->name,
            $this->date?->toDateString(),
        ]);
    }
}
