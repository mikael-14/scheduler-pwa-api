<?php

namespace App\Filament\Resources\Roles;

use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Closure;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;
use Override;

/**
 * Shield's Roles screen, with the app's rules (App\Services\RoleManagement, RolePolicy): its pages
 * save only permissions that exist and that the person saving has, and the bulk delete checks
 * each role as if alone. Being in app/Filament/Resources, Shield does not register its own.
 */
class RoleResource extends ShieldRoleResource
{
    /** Shield's form, plus "Can be assigned" (super admin only). */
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
                            // hidden fields are not saved; the pages and the model check it again
                            Toggle::make('assignable')
                                ->label(__('Can be assigned'))
                                ->helperText(__('When off, only a super admin can give, remove, edit or delete this role.'))
                                ->default(true)
                                ->visible(fn($record) => RoleAssignment::isSuperAdmin(Filament::auth()->user())
                                    && ! ($record && RoleManagement::isSuperAdminRole($record))),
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
                IconColumn::make('assignable')
                    ->label(__('Can be assigned'))
                    ->boolean()
                    // the super admin role: only by a super admin, whatever the column says
                    ->state(fn($record) => $record->assignable && ! RoleManagement::isSuperAdminRole($record))
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-lock-closed')
                    ->falseColor('gray'),
            ])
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
