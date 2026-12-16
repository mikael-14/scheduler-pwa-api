<?php

namespace App\Filament\Resources\Users\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;
use App\Filament\Actions\ApproveUserAction;
use App\Filament\Actions\RejectUserAction;
use App\Filament\Actions\CustomImpersonateAction;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Zvizvi\UserFields\Components\UserColumn;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->columns([
                UserColumn::make('username')
                    ->label(__('User'))
                    ->state(fn(User $record) => $record)
                    // 'username' is only this column's key: users has no such column, search the name
                    ->searchable(['name']),
                TextColumn::make('email')
                    ->label(__('Email'))
                    ->searchable()
                    // an unconfirmed email may not belong to whoever registered it: check before approving
                    ->icon(fn(User $record) => $record->hasVerifiedEmail() ? 'heroicon-m-check-badge' : 'heroicon-m-exclamation-triangle')
                    ->iconColor(fn(User $record) => $record->hasVerifiedEmail() ? 'success' : 'warning')
                    ->tooltip(fn(User $record) => $record->hasVerifiedEmail() ? __('Email confirmed') : __('Email not confirmed yet')),
                TextColumn::make('roles.name')
                    ->label(__('Roles'))
                    ->badge()
                    ->color('primary'),
                IconColumn::make('status')
                    ->label(__('Active'))
                    ->sortable()
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: false),
                // off: the PWA only (User::canAccessPanel)
                IconColumn::make('panel_access')
                    ->label(__('Admin panel'))
                    ->sortable()
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('approved_at')
                    ->label(__('Approved At'))
                    ->dateTime(config('app.date_time_format'))
                    ->placeholder(__('Not approved'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                IconColumn::make('email_notification')
                    ->label(__('Email notifications'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('push_notification')
                    ->label(__('Push notifications'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('locale')
                    ->label(__('Locale'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Active'))
                    ->options([
                        '1' => __('Active'),
                        '0' => __('Inactive'),
                    ]),
                TernaryFilter::make('approved')
                    ->label(__('Approved'))
                    ->trueLabel(__('Approved'))
                    ->falseLabel(__('Not approved'))
                    ->queries(
                        true: fn($query) => $query->whereNotNull('approved_at'),
                        false: fn($query) => $query->whereNull('approved_at'),
                    ),
                TernaryFilter::make('panel_access')
                    ->label(__('Admin panel'))
                    ->trueLabel(__('Admin panel'))
                    ->falseLabel(__('App only')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                CustomImpersonateAction::make('impersonate'),
                ViewAction::make()->iconButton(),
                ApproveUserAction::make(),
                RejectUserAction::make(),
                EditAction::make()->iconButton(),
                RestoreAction::make()->iconButton(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ApproveUserAction::bulk(),
                    RejectUserAction::bulk(),
                    // each selected person as if alone (UserPolicy::delete: never yourself, nor above you)
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords()
                        ->action(function (Collection $records) {
                            $records->each(function ($record) {
                                if ($record->schedules()->exists()) {
                                    Notification::make()
                                        ->title(__('Cannot delete user'))
                                        ->body(__('This user has schedules and cannot be deleted.'))
                                        ->danger()
                                        ->send();
                                } else {
                                    $record->delete();
                                }
                            });
                        })
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->successNotificationTitle(__('Records deleted successfully')),
                    RestoreBulkAction::make()->authorizeIndividualRecords(),
                ]),
            ])->checkIfRecordIsSelectableUsing(
                fn(Model $record): bool => $record->id !== Auth::id(),
            );
    }
}
