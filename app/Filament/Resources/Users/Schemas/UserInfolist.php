<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** The user's view page: who they are, what their account may do, and how they are notified. */
class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('User information'))
                    ->schema([
                        ImageEntry::make('avatar_url')
                            ->label(__('Avatar'))
                            ->imageHeight(100)
                            ->disk('public')
                            ->visibility('public')
                            ->circular()
                            // no photo: the same initials picture as the panel's user menu
                            ->defaultImageUrl(fn(User $record) => filament()->getUserAvatarUrl($record)),
                        TextEntry::make('roles.name')
                            ->label(__('Assigned Roles'))
                            ->listWithLineBreaks()
                            ->badge()
                            ->placeholder('—')
                            ->visible(fn() => auth()->user()->can('view_any_role')),
                        TextEntry::make('name')
                            ->label(__('Username')),
                        // an unconfirmed email may not belong to whoever registered it (as in the table)
                        TextEntry::make('email')
                            ->label(__('Email'))
                            ->copyable()
                            ->icon(fn(User $record) => $record->hasVerifiedEmail() ? Heroicon::CheckBadge : Heroicon::ExclamationTriangle)
                            ->iconColor(fn(User $record) => $record->hasVerifiedEmail() ? 'success' : 'warning')
                            ->tooltip(fn(User $record) => $record->hasVerifiedEmail() ? __('Email confirmed') : __('Email not confirmed yet')),
                        TextEntry::make('locale')
                            ->label(__('Language'))
                            ->formatStateUsing(fn(?string $state) => collect(config('app-locales.available'))
                                ->firstWhere('code', $state)['name'] ?? $state),
                    ])
                    ->columns(2)
                    ->columnSpan('full'),

                Section::make(__('Account'))
                    ->schema([
                        IconEntry::make('status')
                            ->label(__('Active'))
                            ->boolean(),
                        TextEntry::make('approved_at')
                            ->label(__('Approved At'))
                            ->dateTime(config('app.date_time_format'))
                            ->icon(Heroicon::CheckBadge)
                            ->color('success')
                            ->placeholder(__('Not approved')),
                        // off: the PWA only (User::canAccessPanel)
                        IconEntry::make('panel_access')
                            ->label(__('Admin panel'))
                            ->boolean(),
                        IconEntry::make('building_key')
                            ->label(__('Building Key'))
                            ->boolean(),
                        TextEntry::make('created_at')
                            ->label(__('Created At'))
                            ->dateTime(config('app.date_time_format')),
                        TextEntry::make('updated_at')
                            ->label(__('Updated At'))
                            ->dateTime(config('app.date_time_format')),
                        TextEntry::make('deleted_at')
                            ->label(__('Deleted At'))
                            ->dateTime(config('app.date_time_format'))
                            ->color('danger')
                            ->visible(fn(User $record) => $record->trashed()),
                    ])
                    ->columns(4)
                    ->columnSpan('full'),

                // one column per channel, as in the edit form: their own schedules, then everyone's
                Section::make(__('Notifications'))
                    ->schema([
                        IconEntry::make('email_notification')
                            ->label(__('Email notifications'))
                            ->boolean(),
                        IconEntry::make('push_notification')
                            ->label(__('Push notifications'))
                            ->boolean(),
                        IconEntry::make('all_email_notification')
                            ->label(__('All notifications by email'))
                            ->boolean(),
                        IconEntry::make('all_push_notification')
                            ->label(__('All notifications by push'))
                            ->boolean(),
                        TextEntry::make('email_digest')
                            ->label(__('Email summary')),
                        IconEntry::make('push_reminders')
                            ->label(__('Push reminders'))
                            ->boolean(),
                    ])
                    ->columns(2)
                    ->columnSpan('full'),
            ]);
    }
}
