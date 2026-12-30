<?php
namespace App\Filament\Resources\ScheduleTypes\Api\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Models\User;
use App\Services\ScheduleTypeManagers;
use App\Services\ScheduleTypeRules;
use App\Services\ScheduleTypeScope;
use App\Services\SlotDefinitions;

/**
 * A schedule type as the PWA's management screens use it.
 *
 * @property ScheduleType $resource
 */
class ScheduleTypeTransformer extends JsonResource
{

    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $type = $this->resource;
        $user = $request->user();
        // loaded by the list (withCount); counted here for a single type
        $schedules = $type->schedules_count ?? $type->schedules()->count();

        return [
            'id' => $type->id,
            'name' => $type->name,
            'color' => $type->color,
            'description' => $type->description,
            'status' => (bool) $type->status,
            // set in the database only: shown, never edited from the API
            'primary' => (bool) $type->primary,
            // its schedules on one day share a day board (DayBoard)
            'shared_day_messages' => (bool) $type->shared_day_messages,
            'range' => (bool) $type->range,
            'all_day' => (bool) $type->all_day,
            // date window (ISO, the PWA shows it in the server's timezone)
            'start' => $type->start?->toIso8601String(),
            'end' => $type->end?->toIso8601String(),
            // its end date or last slot has passed (ScheduleTypeRules::hasEnded): the list hides it by default
            'ended' => (new ScheduleTypeRules($type))->hasEnded(),
            // daily hours, "HH:mm" (time columns: the raw value, not the datetime cast)
            'min_time' => self::hhmm($type->getRawOriginal('min_time')),
            'max_time' => self::hhmm($type->getRawOriginal('max_time')),
            // shifts: the slots come with a single type (detail, after a save), not with the list
            'uses_slots' => (bool) $type->uses_slots,
            'slots' => $this->when($type->relationLoaded('slots'), fn() => $type->slots->map(fn(ScheduleTypeSlot $slot) => [
                'id' => $slot->id,
                ...SlotDefinitions::toRow($slot),
                'start' => $slot->start->toIso8601String(),
                'end' => $slot->end->toIso8601String(),
                'capacity' => $slot->capacity,
                'comment' => $slot->comment,
                'people' => $people = $slot->peopleCount(),
                // with a schedule going on: its times are fixed and it can't be removed
                'taken' => $people > 0,
            ])->values()),
            // active schedules (deleted ones don't count, see ScheduleType::canBeDeleted)
            'schedules_count' => (int) $schedules,
            // who manages it (ScheduleTypeScope): the creator first. `decides` false: on the list,
            // but without a permission to approve, so they neither decide nor are told
            'created_by' => $type->created_by,
            'managers' => $type->managers
                ->sortBy(fn(User $manager) => [$manager->id === (int) $type->created_by ? 0 : 1, $manager->name])
                ->map(fn(User $manager) => self::person($manager) + [
                    'is_creator' => $manager->id === (int) $type->created_by,
                    'decides' => ScheduleTypeManagers::decides($manager),
                    'can_remove' => $user !== null && ScheduleTypeManagers::canRemove($user, $type, $manager->id),
                ])
                ->values(),
            // the signed-in user manages it (or every type)
            'managed' => $user !== null && ScheduleTypeScope::manages($user, $type->id),
            'can' => [
                'update' => $user !== null && ScheduleTypeScope::can($user, 'update_schedule_type', $type->id),
                'delete' => $user !== null && ScheduleTypeScope::can($user, 'delete_schedule_type', $type->id) && $schedules === 0,
                'manage_managers' => $user !== null && ScheduleTypeManagers::canEdit($user, $type),
            ],
            'created_at' => $type->created_at?->toIso8601String(),
            'updated_at' => $type->updated_at?->toIso8601String(),
        ];
    }

    /** Id, name and photo (as a full URL; null = the app shows initials). */
    public static function person(User $user): array
    {
        $avatar = $user->getFilamentAvatarUrl();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $avatar ? asset($avatar) : null,
        ];
    }

    /** "09:00:00", or "2026-10-31 09:00:00" right after a save (the datetime cast) → "09:00" */
    private static function hhmm(?string $time): ?string
    {
        return $time && preg_match('/(\d{2}:\d{2})(?::\d{2})?$/', $time, $m) ? $m[1] : null;
    }
}
