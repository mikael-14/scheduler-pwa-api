<?php

namespace App\Filament\Resources\Roles;

use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Closure;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/**
 * Shield's Roles screen, with the app's rules (App\Services\RoleManagement, RolePolicy): its pages
 * save only permissions that exist and that the person saving has, and the bulk delete checks
 * each role as if alone. Being in app/Filament/Resources, Shield does not register its own.
 */
class RoleResource extends ShieldRoleResource
{
    /** The form's "Can be assigned by" (role ids), saved apart from the permissions by the pages. */
    public const ASSIGNERS = 'assigner_ids';

    /** The form's "Volunteer type" switch (roles.volunteer_type), saved apart in the same way. */
    public const VOLUNTEER_TYPE = 'volunteer_type';

    /** Shield's form, plus "Can be assigned by" (changed by a super admin only). */
    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make()
                ->schema([
                    Section::make()
                        ->schema([
                            TextInput::make('name')
                                ->label(__('filament-shield::filament-shield.field.name'))
                                ->unique(ignoreRecord: true)
                                ->required()
                                ->maxLength(255)
                                ->rule(fn(): Closure => function (string $attribute, mixed $value, Closure $fail) {
                                    if (RoleManagement::isSuperAdminName($value) && ! RoleAssignment::isSuperAdmin(Filament::auth()->user())) {
                                        $fail(__('Only a super admin can use this name.'));
                                    }
                                }),
                            TextInput::make('guard_name')
                                ->label(__('filament-shield::filament-shield.field.guard_name'))
                                ->default(Utils::getFilamentAuthGuard())
                                ->nullable()
                                ->maxLength(255),
                            static::getSelectAllFormComponent(),
                            // shown to who sees the role; changed only by a super admin (the pages check it again)
                            Select::make(self::ASSIGNERS)
                                ->label(__('Can be assigned by'))
                                ->helperText(__('Members of these roles can give this role (when approving users, or editing them with the permission to assign roles). Empty: anyone who can approve users or assign roles.'))
                                // the super admin role (Developer) alone: only a super admin gives it
                                ->options(fn() => \App\Models\Role::query()
                                    ->orderBy('name')
                                    ->pluck('name', 'id'))
                                ->multiple()
                                ->native(false)
                                ->searchable()
                                ->preload()
                                ->columnSpanFull()
                                ->disabled(fn() => ! RoleAssignment::isSuperAdmin(Filament::auth()->user()))
                                ->dehydrated(fn() => RoleAssignment::isSuperAdmin(Filament::auth()->user()))
                                ->visible(fn($record) => ! ($record && RoleManagement::isSuperAdminRole($record))),
                            Toggle::make(self::VOLUNTEER_TYPE)
                                ->label(__('Volunteer type'))
                                ->helperText(__('A person has at most one of these roles. They are the ones offered in the app when approving someone or changing their type.'))
                                ->default(false)
                                ->columnSpanFull()
                                ->disabled(fn() => ! RoleAssignment::isSuperAdmin(Filament::auth()->user()))
                                ->dehydrated(fn() => RoleAssignment::isSuperAdmin(Filament::auth()->user()))
                                ->visible(fn($record) => ! ($record && RoleManagement::isSuperAdminRole($record))),
                        ])
                        ->columns(['sm' => 2, 'lg' => 3])
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            static::getShieldFormComponents(),
        ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return parent::table($table)
            ->pushColumns([
                TextColumn::make('assigners.name')
                    ->label(__('Can be assigned by'))
                    ->badge()
                    ->color('gray')
                    // nobody listed: open; the super admin role: only a super admin
                    ->state(fn($record) => RoleManagement::isSuperAdminRole($record)
                        ? [__('Only super admin')]
                        : $record->assigners->pluck('name')->sort()->values()->all())
                    ->placeholder(__('Anyone who can assign roles')),
                IconColumn::make(self::VOLUNTEER_TYPE)
                    ->label(__('Volunteer type'))
                    ->boolean(),
            ])
            ->modifyQueryUsing(fn($query) => $query->with('assigners:id,name'))
            ->toolbarActions([
                DeleteBulkAction::make()->authorizeIndividualRecords(),
            ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'view' => Pages\ViewRole::route('/{record}'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }
}
