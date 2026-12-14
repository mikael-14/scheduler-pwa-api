<?php

namespace App\Filament\Resources\ScheduleTypes\Tables;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use Dom\Text;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Collection;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use PhpParser\Node\Expr\Ternary;

class ScheduleTypesTable
{

    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->columns([
                ColorColumn::make('color'),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('color_code')->state(function (Model $record) {
                    return $record->color ?? 'N/A';
                })->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('schedules_count')
                    ->counts([
                        'schedules' => fn(Builder $query) => $query->where('status', ScheduleStatus::Pending),
                    ]),
                IconColumn::make('status')
                    ->label(__('Active'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('description')
                    ->limit(50)
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('start')
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('end')
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('range')
                    ->label(__('Needs an end time'))
                    ->sortable()
                    ->toggleable(),
                IconColumn::make('all_day')
                    ->label(__('No time'))
                    ->sortable()
                    ->toggleable(),
                // shifts: people pick one of the type's slots (the tooltip says how many there are)
                IconColumn::make('uses_slots')
                    ->label(__('Slots'))
                    ->boolean()
                    ->tooltip(fn(Model $record) => $record->uses_slots
                        ? trans_choice(':count slot|:count slots', $record->slots()->count())
                        : null)
                    ->sortable()
                    ->toggleable(),
                // who manages it (ScheduleTypeScope)
                TextColumn::make('managers.name')
                    ->label(__('Managers'))
                    ->badge()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Row 1: Quick Toggle Filters (4 Columns)
                TernaryFilter::make('status')
                    ->label(__('Active')),
                TernaryFilter::make('range')
                    ->label(__('Needs an end time')),
                TernaryFilter::make('all_day')
                    ->label(__('No time')),
                TernaryFilter::make('uses_slots')
                    ->label(__('Slots')),
                // the types the signed-in user is a manager of
                Filter::make('managed_by_me')
                    ->label(__('Managed by me'))
                    ->toggle()
                    ->query(fn(Builder $query) => $query->whereHas(
                        'managers',
                        fn(Builder $managers) => $managers->whereKey(\Filament\Facades\Filament::auth()->id())
                    )),
                Filter::make('description')
                    ->schema([
                        TextInput::make('description')
                            ->label(__('Description'))->columnSpanFull()
                    ])->query(function (Builder $query, array $data): Builder {
                        return $query->when($data['description'], fn($q, $v) => $q->where('description', 'like', "%{$v}%"));
                    }),
                Filter::make('range_date')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                DatePicker::make('start')
                                    ->label(__('Start'))
                                    ->native(false)
                                    ->displayFormat(config('app.date_format')),
                                DatePicker::make('end')
                                    ->label(__('End'))
                                    ->native(false)
                                    ->displayFormat(config('app.date_format')),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['start'], fn($q, $date) => $q->whereDate('start', '>=', $date))
                            ->when($data['end'], fn($q, $date) => $q->whereDate('end', '<=', $date));
                    })->columnSpanFull(),
            ])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(4)
            ->persistFiltersInSession()
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ActionGroup::make([
                    DeleteAction::make()
                        ->before(function (DeleteAction $action) {
                            $record = $action->getRecord();
                            if (! $record->canBeDeleted()) {
                                Notification::make()
                                    ->title(__('Cannot delete record'))
                                    ->body(__('This record has related schedules and cannot be deleted.'))
                                    ->danger()
                                    ->send();
                                $action->cancel();
                            }
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(function (Collection $records) {
                            $recordsWithoutSchedules = $records->filter(function (Model $record) {
                                return $record->canBeDeleted();
                            });
                            if ($recordsWithoutSchedules->count() != $records->count()) {
                                Notification::make()
                                    ->title(__('Cannot delete some records'))
                                    ->body(__('One or more selected records have related schedules and cannot be deleted.'))
                                    ->danger()
                                    ->send();
                            }
                            $recordsWithoutSchedules->each->delete();
                        })
                        ->successNotificationTitle(__('Deleted'))
                        ->failureNotificationTitle(function (int $successCount, int $totalCount): string {
                            if ($successCount) {
                                return "{$successCount} of {$totalCount} records deleted";
                            }

                            return 'Failed to delete any records';
                        }),
                ]),
            ]);
    }
}
