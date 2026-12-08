<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\ScheduleTypeManager;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where a person's schedule powers hold: the role says *what* they may do, the type's managers
 * (schedule_type_managers) say *where*.
 *
 * - The permissions in SCOPED only hold on the types the person manages.
 * - `manage_all_schedule_type` (and the super admin) skips that: every type, also the ones
 *   without a type. They are also who hears about the types nobody manages (approversFor).
 * - The rest (booking for oneself, joining, seeing the agenda and every active type) is not scoped.
 */
class ScheduleTypeScope
{
    /** Acts on every type: no manager list needed. */
    public const MANAGE_ALL = 'manage_all_schedule_type';

    /** Deciding on schedules (approving / rejecting, or any status). */
    public const APPROVAL_PERMISSIONS = ['approve_schedule', 'update_status_schedule'];

    /** Only hold on the types the person manages (unless they bypass). */
    public const SCOPED = [
        'approve_schedule',
        'update_status_schedule',
        'create_any_schedule',
        'update_any_schedule',
        'delete_any_schedule',
        'update_past_schedule',
        'view_inactive_schedule',
        'update_schedule_type',
        'delete_schedule_type',
    ];

    /** Container key of what this request / job already looked up (scoped: see AppServiceProvider). */
    public const CACHE = 'schedule-type-scope.cache';

    /** Acts on every type: the super admin, or `manage_all_schedule_type`. */
    public static function bypasses(?User $user): bool
    {
        // not remembered here: roles change in the middle of a request (Spatie keeps its own cache)
        return $user !== null && (RoleAssignment::isSuperAdmin($user) || $user->can(self::MANAGE_ALL));
    }

    /**
     * The ids of the types the user is a manager of (the list itself, whether they bypass or not).
     *
     * @return list<int>
     */
    public static function managedTypeIds(User $user): array
    {
        return static::remember("managed.{$user->id}", fn() => ScheduleTypeManager::query()
            ->where('user_id', $user->id)
            ->pluck('schedule_type_id')
            ->map(fn($id) => (int) $id)
            ->all());
    }

    /**
     * The managers of a type (user ids).
     *
     * @return list<int>
     */
    public static function managerIds(int $typeId): array
    {
        return static::remember("managers.{$typeId}", fn() => ScheduleTypeManager::query()
            ->where('schedule_type_id', $typeId)
            ->pluck('user_id')
            ->map(fn($id) => (int) $id)
            ->all());
    }

    /** May act on this type: they bypass, or manage it. No type: only who bypasses. */
    public static function manages(?User $user, int|string|null $typeId): bool
    {
        if (! $user) {
            return false;
        }

        if (static::bypasses($user)) {
            return true;
        }

        return $typeId !== null && $typeId !== ''
            && in_array((int) $typeId, static::managedTypeIds($user), true);
    }

    /** Manages at least one type (or all of them). */
    public static function managesAny(?User $user): bool
    {
        return $user !== null && (static::bypasses($user) || static::managedTypeIds($user) !== []);
    }

    /**
     * Has the permission on this type: the role gives it, and, for SCOPED ones, they manage the type.
     * $type: a type id, a schedule (its type as it is now, unsaved changes included) or null (no type).
     */
    public static function can(?User $user, string $permission, Schedule|int|string|null $type): bool
    {
        if (! $user || ! $user->can($permission)) {
            return false;
        }

        if (! in_array($permission, self::SCOPED, true)) {
            return true;
        }

        return static::manages($user, $type instanceof Schedule ? $type->schedule_type_id : $type);
    }

    /**
     * Has the permission on at least one type: for whole screens and lists (the Approvals page,
     * the form's options), where each schedule is then checked on its own.
     */
    public static function canSomewhere(?User $user, string $permission): bool
    {
        if (! $user || ! $user->can($permission)) {
            return false;
        }

        return ! in_array($permission, self::SCOPED, true) || static::managesAny($user);
    }

    /**
     * Limits a query of schedules (or anything with a type column) to the types the user manages.
     * Who bypasses sees everything; the others never see the ones without a type.
     */
    public static function scope(Builder $query, User $user, string $column = 'schedule_type_id'): Builder
    {
        if (static::bypasses($user)) {
            return $query;
        }

        return $query->whereIn($column, static::managedTypeIds($user));
    }

    /** Forget what was looked up: managers or roles changed. */
    public static function flush(): void
    {
        if (app()->bound(self::CACHE)) {
            app()->forgetInstance(self::CACHE);
        }
    }

    private static function remember(string $key, callable $resolve): mixed
    {
        /** @var \ArrayObject $cache */
        $cache = app(self::CACHE);

        if (! $cache->offsetExists($key)) {
            $cache[$key] = $resolve();
        }

        return $cache[$key];
    }
}
