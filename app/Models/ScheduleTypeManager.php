<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\ScheduleTypeScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * One manager of a schedule type (see ScheduleTypeScope). Added and removed through
 * ScheduleTypeManagers, which applies the rules (who may, who may be picked, the creator stays).
 *
 * @property int $id
 * @property int $schedule_type_id
 * @property int $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @property ScheduleType $schedule_type
 * @property User $user
 */
class ScheduleTypeManager extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;

    protected $table = 'schedule_type_managers';

    protected $casts = [
        'schedule_type_id' => 'int',
        'user_id' => 'int',
    ];

    protected $fillable = [
        'schedule_type_id',
        'user_id',
    ];

    protected static function booted(): void
    {
        // who manages what must not be remembered from before the change (same request / job)
        static::saved(fn() => ScheduleTypeScope::flush());
        static::deleted(fn() => ScheduleTypeScope::flush());
    }

    public function schedule_type()
    {
        return $this->belongsTo(ScheduleType::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** The audit's tags: the type's name and the manager's. See AuditTags. */
    public function generateTags(): array
    {
        return AuditTags::make($this, [
            'schedule-type',
            'managers',
            $this->schedule_type?->name,
            $this->user?->name,
        ]);
    }
}
