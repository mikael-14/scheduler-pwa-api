<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\ScheduleAccess;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A message on a schedule: an update, some information... Anyone who can see the schedule reads
 * and writes them (ScheduleAccess::canView), on any status.
 *
 * Like a chat: its author may edit or delete it for a short while after posting
 * (config schedule_messages.edit_minutes); staff of the schedule's type may delete any, any time.
 * Deleting is a soft delete: the thread shows "message deleted" in its place.
 *
 * @property int $id
 * @property int $schedule_id
 * @property int|null $user_id
 * @property string|null $body null: a decision without a message, shown as an event (isEvent)
 * @property string|null $kind the decision it was posted with: a ScheduleStatus value, KIND_JOINED, KIND_LEFT or
 *                             KIND_REOPENED; null for a plain message
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 *
 * @property Schedule $schedule
 * @property User|null $user
 */
class ScheduleMessage extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    use SoftDeletes;

    protected $table = 'schedule_messages';

    /** Not a schedule status: whoever posted it joined the schedule (an event, ScheduleParticipation::join). */
    public const KIND_JOINED = 'joined';

    /** Not a schedule status: whoever posted it left the schedule (or cancelled their own place). */
    public const KIND_LEFT = 'left';

    /** Not a schedule status: its owner put it back on after cancelling it (ScheduleReopen). */
    public const KIND_REOPENED = 'reopened';

    protected $fillable = [
        'schedule_id',
        'user_id',
        'body',
        'kind',
    ];

    protected $casts = [
        'schedule_id' => 'int',
        'user_id' => 'int',
        'edited_at' => 'datetime',
    ];

    public function schedule()
    {
        return $this->belongsTo(Schedule::class)->withTrashed();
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

    /** Minutes after posting during which the author may still edit or delete it. */
    public static function editMinutes(): int
    {
        return max(0, (int) config('schedule_messages.edit_minutes', 15));
    }

    /** The decision it was posted with, in words (the admin panel); null for a plain message. */
    public function kindLabel(): ?string
    {
        return match ($this->kind) {
            null, '' => null,
            self::KIND_JOINED => __('Joined the schedule'),
            self::KIND_LEFT => __('Left the schedule'),
            self::KIND_REOPENED => __('Reopened'),
            default => \App\Enums\ScheduleStatus::tryFrom($this->kind)?->getLabel() ?? $this->kind,
        };
    }

    public static function maxLength(): int
    {
        return max(1, (int) config('schedule_messages.max_length', 2000));
    }

    /** When the author can no longer edit or delete it. */
    public function editableUntil(): ?Carbon
    {
        return $this->created_at?->copy()->addMinutes(static::editMinutes());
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

    /** A decision posted without a message: shown as a one-line event, never edited or deleted. */
    public function isEvent(): bool
    {
        return $this->body === null;
    }

    /** Its author, while the edit window is open. */
    public function canEdit(User $user): bool
    {
        return ! $this->isEvent() && ! $this->trashed() && $this->isAuthor($user) && $this->withinEditWindow();
    }

    /** Its author while the edit window is open; staff of the schedule's type any time. */
    public function canDelete(User $user): bool
    {
        if ($this->trashed() || $this->isEvent()) {
            return false;
        }

        if ($this->isAuthor($user) && $this->withinEditWindow()) {
            return true;
        }

        $schedule = $this->schedule;

        return $schedule !== null && ScheduleAccess::isStaff($user, $schedule);
    }

    /** The audit's tags: a message, of which schedule. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'message',
            $this->schedule_id ? 'schedule:' . $this->schedule_id : null,
            $this->schedule?->schedule_type?->name,
        ]);
    }
}
