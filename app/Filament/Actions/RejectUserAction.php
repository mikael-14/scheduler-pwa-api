<?php

namespace App\Filament\Actions;

use App\Models\User;
use App\Services\RoleAssignment;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

/**
 * Rejecting an account waiting for approval: it is deactivated (users.status = false) and stays
 * not approved, so it leaves the "Pending Users" count, can no longer sign in (panel or API) and
 * its email cannot register again. Nobody is told: no email, push or in-app notification.
 * Undone by turning "Active" back on in the user's form: the account is waiting again.
 * Who may reject is who may approve (RoleAssignment::mayApprove). The row and bulk actions and the PWA share it.
 */
class RejectUserAction
{
    public static function make(): Action
    {
        return Action::make('reject')
            ->label(__('Reject'))
            ->icon('heroicon-o-x-mark')
            ->iconButton()
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn(User $record) => __('Reject :name', ['name' => $record->name]))
            ->modalDescription(__('The account is deactivated and leaves the pending list. The user is not notified. To undo, turn "Active" back on in the user\'s form.'))
            ->modalSubmitActionLabel(__('Reject'))
            ->action(function (User $record, Action $action) {
                if (! self::reject($record)) {
                    Notification::make()
                        ->title(__('Not rejected'))
                        ->body(__('You may not reject this user.'))
                        ->danger()
                        ->send();
                    $action->halt();
                }

                Notification::make()->title(__('User rejected'))->success()->send();
            })
            ->visible(fn(User $record): bool => self::isPending($record)
                && RoleAssignment::mayApprove(Filament::auth()->user(), $record));
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('reject')
            ->label(__('Reject selected'))
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Reject selected users'))
            ->modalDescription(__('Every selected user that is still waiting for approval is deactivated and leaves the pending list. Nobody is notified.'))
            ->modalSubmitActionLabel(__('Reject'))
            ->action(function (Collection $records) {
                $pending = $records->filter(fn(User $record) => self::isPending($record));
                $count = $pending->filter(fn(User $record) => self::reject($record))->count();
                $skipped = $records->count() - $count;

                Notification::make()
                    ->title($count ? __('Users rejected') : __('No users were rejected'))
                    ->body(__(':count user(s) rejected.', ['count' => $count])
                        . ($skipped ? ' ' . __(':count skipped: already approved, already inactive or not yours to reject.', ['count' => $skipped]) : ''))
                    ->status($count ? 'success' : 'warning')
                    ->send();
            })
            ->deselectRecordsAfterCompletion()
            ->visible(fn(): bool => (bool) Filament::auth()->user()?->can('approve_user'));
    }

    /** Waiting for a decision: not approved and still active. */
    public static function isPending(User $user): bool
    {
        return is_null($user->approved_at) && (bool) $user->status;
    }

    /** False, and nothing is saved, when $user is not waiting or $actor (by default who is signed in to the panel) may not decide on them. */
    public static function reject(User $user, ?User $actor = null): bool
    {
        if (! self::isPending($user) || ! RoleAssignment::mayApprove($actor ?? Filament::auth()->user(), $user)) {
            return false;
        }

        $user->update(['status' => false]);
        // signed out of the PWA too (EnsureUserIsActive would refuse the token anyway)
        $user->tokens()->delete();

        return true;
    }
}
