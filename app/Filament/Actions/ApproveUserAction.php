<?php

namespace App\Filament\Actions;

use App\Models\User;
use App\Notifications\AccountApproved;
use App\Services\RoleAssignment;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Approving a user always requires choosing the roles they will get, of the ones the approver may
 * give (RoleAssignment); never one's own account, nor one above oneself.
 * One implementation shared by the row action, the bulk action and the PWA (UserApprovalController).
 */
class ApproveUserAction
{
    public static function make(): Action
    {
        return Action::make('approve')
            ->label(__('Approve'))
            ->icon('heroicon-o-check')
            ->iconButton()
            ->color('success')
            ->modalHeading(fn(User $record) => __('Approve :name', ['name' => $record->name]))
            ->modalDescription(__('Choose the roles this user will have after approval. Roles they already have are kept.'))
            // The select is "required" so the modal can never be submitted without a role
            ->modalSubmitActionLabel(__('Approve'))
            ->schema([self::roleSelect()
                // the ones they already have, when on offer (the others are kept anyway)
                ->default(fn(User $record) => array_values(array_intersect(
                    $record->roles->modelKeys(),
                    array_keys(RoleAssignment::options(Filament::auth()->user())),
                )))])
            ->action(function (User $record, array $data, Action $action) {
                if (! self::approve($record, $data['roles'])) {
                    self::notifyNotAllowed();
                    $action->halt();
                }

                Notification::make()
                    ->title(__('User approved successfully'))
                    ->success()
                    ->send();
            })
            ->visible(fn(User $record): bool => RejectUserAction::isPending($record)
                && RoleAssignment::mayApprove(Filament::auth()->user(), $record));
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('approve')
            ->label(__('Approve selected'))
            ->icon('heroicon-o-check')
            ->color('success')
            ->modalHeading(__('Approve selected users'))
            ->modalDescription(__('The chosen roles are assigned to every selected user that is not approved yet and is active. Roles they already have are kept.'))
            ->modalSubmitActionLabel(__('Approve'))
            ->schema([self::roleSelect()])
            ->action(function (Collection $records, array $data, BulkAction $action) {
                if (RoleAssignment::allowedIds(Filament::auth()->user(), $data['roles']) === null) {
                    self::notifyNotAllowed();
                    $action->halt();
                }

                // each selected person as if alone
                $pending = $records->filter(fn(User $record) => RejectUserAction::isPending($record));
                $count = $pending->filter(fn(User $record) => self::approve($record, $data['roles']))->count();
                $skipped = $pending->count() - $count;

                Notification::make()
                    ->title($count ? __('Users approved successfully') : __('No users were approved'))
                    ->body(__(':count user(s) approved.', ['count' => $count])
                        . ($skipped ? ' ' . __(':count skipped: you may not approve them.', ['count' => $skipped]) : ''))
                    ->status($count ? 'success' : 'warning')
                    ->send();
            })
            ->deselectRecordsAfterCompletion()
            ->visible(fn(): bool => (bool) Filament::auth()->user()?->can('approve_user'));
    }

    /**
     * False, and nothing is saved, when $user is not waiting (approved, or inactive: rejected), or
     * $actor (by default who is signed in to the panel) may not approve them or give one of the
     * roles. A chosen volunteer type replaces the one they have (RoleAssignment).
     */
    public static function approve(User $user, mixed $roleIds, ?User $actor = null): bool
    {
        $actor ??= Filament::auth()->user();
        $ids = RoleAssignment::allowedIds($actor, $roleIds);

        if ($ids === null || ! RejectUserAction::isPending($user) || ! RoleAssignment::mayApprove($actor, $user)) {
            return false;
        }

        // one volunteer type at most, counting one the approver may not take away
        if (RoleAssignment::hasSeveralVolunteerTypes([...$ids, ...array_keys(RoleAssignment::kept($actor, $user))])) {
            return false;
        }

        DB::transaction(function () use ($user, $ids) {
            $user->update(['approved_at' => now()]);
            RoleAssignment::addRoles($user, $ids);
        });

        // In-app notification, plus email / push when the user has them enabled
        try {
            $user->notify(new AccountApproved());
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    protected static function roleSelect(): Select
    {
        return Select::make('roles')
            ->label(__('Roles'))
            ->options(fn() => RoleAssignment::options(Filament::auth()->user()))
            ->helperText(fn() => RoleAssignment::options(Filament::auth()->user()) === []
                ? __('There are no roles you can give: ask an administrator.')
                : null)
            ->multiple()
            ->rule(fn(): Closure => RoleAssignment::oneVolunteerType(Filament::auth()->user()))
            ->required()
            ->native(false)
            ->searchable()
            ->preload();
    }

    protected static function notifyNotAllowed(): void
    {
        Notification::make()
            ->title(__('Not approved'))
            ->body(__('You may not approve this user or give one of these roles.'))
            ->danger()
            ->send();
    }
}
