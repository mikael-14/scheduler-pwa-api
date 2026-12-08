<?php

namespace App\Services;

use App\Models\ScheduleType;
use App\Models\ScheduleTypeManager;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The rules of a type's manager list, for the admin panel and the API:
 *
 * - Whoever creates a type becomes its first manager (and its creator, `created_by`).
 * - The list is changed by its managers who have `update_schedule_type`, or by
 *   `manage_all_schedule_type` (ScheduleTypeScope::can on the type).
 * - Only people who may decide on schedules (`approve_schedule` or `update_status_schedule`) and
 *   create types (`create_schedule_type`), active and approved, can be added.
 * - The creator is removed only by `manage_all_schedule_type` (or the super admin).
 */
class ScheduleTypeManagers
{
    /** Who can be picked as a manager. */
    public static function candidates(): Builder
    {
        $permissions = \Spatie\Permission\Models\Permission::query()
            ->whereIn('name', [...ScheduleTypeScope::APPROVAL_PERMISSIONS, 'create_schedule_type'])
            ->pluck('name');

        // a permission that was never generated: nobody has it, so nobody can be picked
        if (! $permissions->contains('create_schedule_type') || $permissions->count() < 2) {
            return User::query()->whereRaw('1 = 0');
        }

        return User::query()
            ->permission('create_schedule_type')
            ->permission($permissions->reject(fn($name) => $name === 'create_schedule_type')->values()->all())
            ->where('status', true)
            ->whereNotNull('approved_at');
    }

    public static function canBeManager(User $user): bool
    {
        return $user->status
            && $user->approved_at !== null
            && $user->can('create_schedule_type')
            && collect(ScheduleTypeScope::APPROVAL_PERMISSIONS)->contains(fn($permission) => $user->can($permission));
    }

    /** May decide on the type's schedules: a manager without it is on the list but does nothing. */
    public static function decides(User $user): bool
    {
        return collect(ScheduleTypeScope::APPROVAL_PERMISSIONS)->contains(fn($permission) => $user->can($permission));
    }

    public static function canEdit(?User $actor, ScheduleType $type): bool
    {
        return ScheduleTypeScope::can($actor, 'update_schedule_type', $type->id);
    }

    public static function canRemove(?User $actor, ScheduleType $type, int $userId): bool
    {
        return static::canEdit($actor, $type)
            && ($userId !== (int) $type->created_by || ScheduleTypeScope::bypasses($actor));
    }

    /** The type's managers, the creator first, then by name. */
    public static function of(ScheduleType $type): Collection
    {
        return $type->managers()
            ->orderByRaw('users.id = ? desc', [(int) $type->created_by])
            ->orderBy('users.name')
            ->get();
    }

    /** From ScheduleType::created: whoever creates a type manages it. */
    public static function addCreator(ScheduleType $type, User $creator): void
    {
        ScheduleTypeManager::firstOrCreate(['schedule_type_id' => $type->id, 'user_id' => $creator->id]);
    }

    /** @throws ValidationException */
    public static function add(User $actor, ScheduleType $type, int $userId): ScheduleTypeManager
    {
        static::authorizeEdit($actor, $type);

        $user = User::find($userId);

        if (! $user || ! static::canBeManager($user)) {
            throw ValidationException::withMessages(['user_id' => [
                __('Only active people who can approve schedules and create schedule types can be managers.'),
            ]]);
        }

        return ScheduleTypeManager::firstOrCreate(['schedule_type_id' => $type->id, 'user_id' => $user->id]);
    }

    /** @throws ValidationException */
    public static function remove(User $actor, ScheduleType $type, int $userId): void
    {
        static::authorizeEdit($actor, $type);

        if (! static::canRemove($actor, $type, $userId)) {
            throw ValidationException::withMessages(['user_id' => [
                __('The creator of a schedule type can only be removed by an administrator.'),
            ]]);
        }

        // one by one, so each removal is in the audit history
        ScheduleTypeManager::query()
            ->where('schedule_type_id', $type->id)
            ->where('user_id', $userId)
            ->get()
            ->each->delete();
    }

    /**
     * The admin form's list: adds and removes to match $userIds. The creator stays unless the
     * actor may remove them; people already on the list stay even if they no longer qualify.
     *
     * @param  list<int|string>  $userIds
     * @throws ValidationException
     */
    public static function sync(User $actor, ScheduleType $type, array $userIds): void
    {
        $wanted = collect($userIds)->map(fn($id) => (int) $id)->filter()->unique();
        $current = collect(ScheduleTypeScope::managerIds($type->id));

        foreach ($current->diff($wanted) as $userId) {
            static::remove($actor, $type, $userId);
        }

        foreach ($wanted->diff($current) as $userId) {
            static::add($actor, $type, $userId);
        }
    }

    /** @throws ValidationException */
    private static function authorizeEdit(User $actor, ScheduleType $type): void
    {
        if (! static::canEdit($actor, $type)) {
            throw ValidationException::withMessages(['user_id' => [
                __('Only managers of this schedule type can change its managers.'),
            ]]);
        }
    }
}
