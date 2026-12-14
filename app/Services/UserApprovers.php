<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\NewUserPending;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;

/**
 * Who is told that a new account waits for approval: the people who can see it and decide on it
 * (`view_any_user` and `approve_user`, RoleAssignment::mayApprove). In the app always; by email /
 * push only when they have those on (AppNotification, FilamentNotificationObserver).
 */
class UserApprovers
{
    /** @return Collection<int, User> active, approved accounts, never the signed-in person */
    public static function for(User $newcomer): Collection
    {
        // User::permission throws for a permission that is not in the table
        if (! Permission::where('name', 'approve_user')->exists()) {
            return collect();
        }

        return User::permission('approve_user')
            ->where('status', true)
            ->whereNotNull('approved_at')
            ->get()
            ->unique('id')
            ->filter(fn(User $user) => $user->id !== auth()->id()
                && $user->can('view_any_user')
                && RoleAssignment::mayApprove($user, $newcomer))
            ->values();
    }

    /** Best effort: signing up never fails because of it. */
    public static function tell(User $newcomer): void
    {
        try {
            $approvers = static::for($newcomer);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        foreach ($approvers as $approver) {
            try {
                $approver->notify(new NewUserPending($newcomer));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
