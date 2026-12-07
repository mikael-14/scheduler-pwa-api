<?php

namespace App\Services;

use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Spatie\Permission\Models\Role;

/**
 * Who may give roles to whom, on the user create / edit pages and when approving an account:
 * - a role with an empty "Can be assigned by" (role_assigners, set by a super admin) is open:
 *   anyone with the permission below gives it; one with a list is protected: only members of the
 *   listed roles give it. The super admin role: only a super admin
 * - where: changing roles needs `assign_role_user` (seeing the roles, `view_any_role`, is not
 *   enough); giving them when approving an account, `approve_user`
 * - never one's own roles (no promoting or locking out oneself)
 * - never to someone with permissions one lacks, nor to a super admin (UserManagement: never
 *   above yourself). Giving a role does not need its permissions: the list decides
 * - whoever has a role keeps it when someone who may not give it saves their roles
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
     * @return array<int, string> id => name, the roles $actor may give: all for a super admin;
     * otherwise the open ones (empty "Can be assigned by") and the ones whose list has one of $actor's roles
     */
    public static function options(?User $actor): array
    {
        if (! $actor) {
            return [];
        }

        $mine = $actor->roles()->pluck('id')->all();

        return Role::query()
            ->where('guard_name', 'web')
            ->unless(self::isSuperAdmin($actor), fn($query) => $query
                ->where('name', '!=', Utils::getSuperAdminName())
                // open (nobody listed), or protected with one of $actor's roles listed
                ->where(fn($open) => $open
                    ->whereNotIn('id', fn($sub) => $sub->select('role_id')->from('role_assigners'))
                    ->orWhereIn('id', fn($sub) => $sub->select('role_id')->from('role_assigners')->whereIn('assigner_role_id', $mine))))
            ->orderBy('name')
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
