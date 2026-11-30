<?php

namespace App\Services;

use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Spatie\Permission\Models\Role;

/**
 * Who may give roles to whom, on the user create / edit pages and when approving an account:
 * - only with `assign_role_user` (seeing the roles, `view_any_role`, is not enough);
 *   when approving, `approve_user` instead
 * - never one's own roles (no promoting or locking out oneself)
 * - the super admin role, and the roles of a super admin, only by a super admin
 * - never to someone with permissions one lacks, nor a role with permissions one lacks
 *   (UserManagement: never above yourself)
 * - a role with "can be assigned" off (roles.assignable) only by a super admin: nobody else gives
 *   it, and whoever has it keeps it when someone else saves their roles
 * The saved list is checked again on the server, whatever the browser sends.
 */
class RoleAssignment
{
    public const PERMISSION = 'assign_role_user';

    public static function isSuperAdmin(?User $user): bool
    {
        return (bool) $user?->hasRole(Utils::getSuperAdminName());
    }

    /** $target null: a user being created. */
    public static function canAssign(?User $actor, ?User $target = null): bool
    {
        if (! $actor?->can(self::PERMISSION)) {
            return false;
        }
        if (! $target) {
            return true;
        }

        // never one's own; never above oneself (a super admin, someone with more permissions)
        return UserManagement::mayManageOther($actor, $target);
    }

    /** Approving an account (and giving it roles): someone else's, never above oneself. */
    public static function mayApprove(?User $actor, ?User $target): bool
    {
        return $actor?->can('approve_user') && UserManagement::mayManageOther($actor, $target);
    }

    /**
     * @return array<int, string> id => name, the roles $actor may give: super admin only by a
     * super admin, and only assignable roles whose permissions $actor has too (no giving more
     * than you have)
     */
    public static function options(?User $actor): array
    {
        $superAdmin = self::isSuperAdmin($actor);
        $mine = $actor?->getAllPermissions()->pluck('name') ?? collect();

        return Role::query()
            ->with('permissions:id,name')
            ->where('guard_name', 'web')
            ->when(! $superAdmin, fn($query) => $query
                ->where('name', '!=', Utils::getSuperAdminName())
                ->where('assignable', true))
            ->orderBy('name')
            ->get()
            ->filter(fn(Role $role) => $superAdmin || $role->permissions->pluck('name')->diff($mine)->isEmpty())
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<int, int>|null the chosen ids; null when there are none, or one $actor may not give */
    public static function allowedIds(?User $actor, mixed $roleIds): ?array
    {
        $ids = array_values(array_unique(array_map('intval', (array) $roleIds)));

        return $ids === [] || array_diff($ids, array_keys(self::options($actor))) !== [] ? null : $ids;
    }

    /** @return array<int, string> id => name, the roles $target has that $actor may not give or take away */
    public static function kept(?User $actor, User $target): array
    {
        return array_diff_key($target->roles()->pluck('name', 'id')->all(), self::options($actor));
    }

    /**
     * Gives $target exactly the chosen roles, of the ones $actor may give (others are ignored, and
     * kept when $target has them); nothing if $actor may not.
     */
    public static function sync(?User $actor, User $target, mixed $roleIds): void
    {
        if (! self::canAssign($actor, $target)) {
            return;
        }

        $allowed = array_keys(self::options($actor));
        $chosen = array_values(array_intersect($allowed, array_map('intval', (array) $roleIds)));
        $chosen = [...$chosen, ...array_keys(self::kept($actor, $target))];

        $target->syncRoles(Role::query()->whereIn('id', $chosen)->get());
    }
}
