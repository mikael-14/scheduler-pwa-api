<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The Roles screen never reaches above yourself (the same idea as UserManagement):
 * - the super admin role is only edited by a super admin, and never deleted;
 * - nobody edits or deletes a role they have themselves (no giving yourself more, nor locking
 *   yourself out); a super admin may;
 * - a role is edited / deleted only by who can give it (it is open, or its "Can be assigned by" has
 *   one of their roles, RoleAssignment), and who has every permission it has;
 * - "Can be assigned by" is changed only by a super admin, and nobody else names a role like the
 *   super admin's;
 * - a role is saved only with permissions that exist and that the person saving it has
 *   (Shield's pages would create any name the browser sends).
 * Used by RolePolicy, the app's role pages (App\Filament\Resources\Roles) and the Role model.
 */
class RoleManagement
{
    public static function mayManage(?User $actor, ?Role $role): bool
    {
        if (! $actor || ! $role) {
            return false;
        }

        if (RoleAssignment::isSuperAdmin($actor)) {
            return true;
        }

        if (static::isSuperAdminRole($role) || $actor->hasRole($role->name)
            || ! array_key_exists($role->getKey(), RoleAssignment::options($actor))) {
            return false;
        }

        return $role->permissions()->pluck('name')->diff(static::permissionsOf($actor))->isEmpty();
    }

    public static function mayDelete(?User $actor, ?Role $role): bool
    {
        return $role && ! static::isSuperAdminRole($role) && static::mayManage($actor, $role);
    }

    /**
     * The chosen permission names that may be saved: existing ones, and (except for a super admin)
     * only ones $actor has.
     */
    public static function allowed(?User $actor, Collection $chosen, string $guard = 'web'): Collection
    {
        $existing = Permission::query()->where('guard_name', $guard)->pluck('name');
        $allowed = $chosen->filter(fn($name) => is_string($name))->unique()->intersect($existing);

        if (! RoleAssignment::isSuperAdmin($actor)) {
            $allowed = $allowed->intersect(static::permissionsOf($actor));
        }

        return $allowed->values();
    }

    public static function isSuperAdminRole(Role $role): bool
    {
        return $role->name === \BezhanSalleh\FilamentShield\Support\Utils::getSuperAdminName();
    }

    /** The super admin role's name, however it is written: only a super admin uses it. */
    public static function isSuperAdminName(?string $name): bool
    {
        return strcasecmp(trim((string) $name), \BezhanSalleh\FilamentShield\Support\Utils::getSuperAdminName()) === 0;
    }

    private static function permissionsOf(?User $actor): Collection
    {
        return $actor?->getAllPermissions()->pluck('name') ?? collect();
    }
}
