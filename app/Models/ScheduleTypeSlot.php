<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Enums\ScheduleStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A fixed time of a schedule type that uses slots (shifts): people pick it instead of choosing
 * their own hours. Each person books their own schedule on it, decided as any other (ScheduleSlots).
 *
 * @property int $id
 * @property int $schedule_type_id
 * @property Carbon $start
 * @property Carbon $end
 * @property int|null $capacity  null = no limit
 * @property string|null $comment
 *
 * @property ScheduleType $schedule_type
 */
class ScheduleTypeSlot extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;

    protected $table = 'schedule_type_slots';

    protected $casts = [
        'schedule_type_id' => 'int',
        'start' => 'datetime',
        'end' => 'datetime',
        'capacity' => 'int',
    ];

    protected $fillable = [
        'schedule_type_id',
        'start',
        'end',
        'capacity',
        'comment',
    ];

    /** Its times changed (admin panel or API): its schedules take the new times (ScheduleSlots::followSlot). */
    protected static function booted(): void
    {
        static::updated(function (ScheduleTypeSlot $slot) {
            if ($slot->wasChanged(['start', 'end'])) {
                \App\Services\ScheduleSlots::followSlot($slot);
            }
        });
    }

    public function schedule_type()
    {
        return $this->belongsTo(ScheduleType::class);
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }

    /** Its schedules going on (pending or approved): each person books their own. */
    public function activeSchedules()
    {
        return $this->schedules()->whereIn('status', [ScheduleStatus::Pending, ScheduleStatus::Approved]);
    }

    /** People on it: on each schedule going on, its owner and the participants who did not cancel. */
    public function peopleCount(?Schedule $except = null): int
    {
        return $this->activeSchedules()
            ->with('schedule_users')
            ->when($except?->exists, fn($query) => $query->whereKeyNot($except->getKey()))
            ->get()
            ->sum(fn(Schedule $schedule) => static::peopleOn($schedule));
    }

    /** As many people as it takes (pending ones count too, so it is not booked beyond its maximum). */
    public function isFull(): bool
    {
        return $this->capacity !== null && $this->peopleCount() >= $this->capacity;
    }

    /** Places left besides the ones of $except (null = no limit). */
    public function roomLeft(?Schedule $except = null): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->peopleCount($except));
    }

    /** The owner plus the participants still going (cancelled ones are soft deleted). */
    public static function peopleOn(Schedule $schedule): int
    {
        $participants = $schedule->relationLoaded('schedule_users')
            ? $schedule->schedule_users->whereNotIn('status', [ScheduleStatus::Rejected, ScheduleStatus::Cancelled])->count()
            : $schedule->schedule_users()->whereNotIn('status', [ScheduleStatus::Rejected, ScheduleStatus::Cancelled])->count();

        return ($schedule->user_id ? 1 : 0) + $participants;
    }

    /**
     * "Slot 21/11/2026 09:00–11:00" for an audit of a slot, also when the slot is gone
     * (then from the audit's values).
     */
    public static function auditLabel($audit): string
    {
        $value = fn(string $key) => $audit->auditable?->{$key}
            ?? $audit->new_values[$key]
            ?? $audit->old_values[$key]
            ?? null;
        $tz = config('app.timezone');

        try {
            $start = filled($value('start')) ? Carbon::parse($value('start'))->setTimezone($tz) : null;
            $end = filled($value('end')) ? Carbon::parse($value('end'))->setTimezone($tz) : null;
        } catch (\Throwable) {
            $start = $end = null;
        }

        return $start
            ? __('Slot') . ' ' . $start->format(config('app.date_format') . ' H:i') . ($end ? '–' . $end->format('H:i') : '')
            : __('Slot') . " #{$audit->auditable_id}";
    }

    /** The slot ids that ever belonged to the type: the ones there and the removed ones (from their audits). */
    public static function everOf(int $typeId): array
    {
        return static::where('schedule_type_id', $typeId)->pluck('id')
            ->merge(\OwenIt\Auditing\Models\Audit::query()
                ->where('auditable_type', static::class)
                ->where(fn($q) => $q
                    ->where('new_values->schedule_type_id', $typeId)
                    ->orWhere('old_values->schedule_type_id', $typeId))
                ->pluck('auditable_id'))
            ->unique()->values()->all();
    }

    /** It has a schedule going on: it can't be removed (its times can change: the schedules follow). */
    public function isTaken(): bool
    {
        return $this->exists && $this->activeSchedules()->exists();
    }

    /** The audit's tags: a slot of which type. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'slot',
            $this->schedule_type?->name,
            AuditTags::changed($this, 'start', 'end') ? 'times' : null,
            AuditTags::changed($this, 'capacity') ? 'capacity' : null,
            AuditTags::changed($this, 'comment') ? 'comment' : null,
        ]);
    }
}
