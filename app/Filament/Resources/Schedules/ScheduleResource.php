<?php

namespace App\Filament\Resources\Schedules;

use App\Filament\Resources\Schedules\RelationManagers\AuditsRelationManager;
use App\Filament\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Resources\Schedules\Pages\ListSchedules;
use App\Filament\Resources\Schedules\Pages\ViewSchedule;
use App\Filament\Resources\Schedules\Schemas\ScheduleForm;
use App\Filament\Resources\Schedules\Schemas\ScheduleInfolist;
use App\Filament\Resources\Schedules\Tables\SchedulesTable;
use App\Models\Schedule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

class ScheduleResource extends Resource
{
    protected static ?string $model = Schedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::CalendarDays;

    public static function getNavigationGroup(): ?string
    {
        return __('Scheduler');
    }

    public static function getNavigationLabel(): string
    {
        return __('Schedules');
    }
    public static function getModelLabel(): string
    {
        return __('Schedule');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Schedules');
    }
    public static function form(Schema $schema): Schema
    {
        return ScheduleForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ScheduleInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SchedulesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            // who cancelled their participation (shown when someone did)
            \App\Filament\Resources\Schedules\RelationManagers\CancelledParticipantsRelationManager::class,
            // the message thread (updates, information...), see ScheduleMessage
            \App\Filament\Resources\Schedules\RelationManagers\MessagesRelationManager::class,
            AuditsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSchedules::route('/'),
            'create' => CreateSchedule::route('/create'),
            //'view' => ViewSchedule::route('/{record}'),
            'edit' => EditSchedule::route('/{record}/edit'),
            'infolist' => ViewSchedule::route('/{record}'),
        ];
    }

    /** Without `view_inactive_schedule`: pending / approved / completed schedules and the user's own (ScheduleAccess). */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = \Filament\Facades\Filament::auth()->user();

        return $user ? \App\Services\ScheduleAccess::scopeVisible($query, $user) : $query;
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
