<?php

namespace App\Filament\Resources\Schedules\Tables;

use App\Enums\ScheduleStatus;
use App\Filament\Actions\ScheduleDecisions;
use App\Filament\Resources\Schedules\Pages\ViewSchedule;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Filament\Resources\Schedules\Schemas\ScheduleForm;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Services\ScheduleSlots;
use Coolsam\Flatpickr\Forms\Components\Flatpickr;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Zvizvi\UserFields\Components\UserColumn;
use Zvizvi\UserFields\Components\UserSelectFilter;

class SchedulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('schedule_type.name')
                    ->extraCellAttributes(['class' => 'flex items-center gap-2'])
                    // escaped: type names and colours are typed by managers (also from the PWA)
                    ->formatStateUsing(fn($state, Schedule $record) =>
                    '<div class="flex items-center gap-2">
                    <div class="fi-avatar fi-size-sm fi-user-avatar" style="display:flex;background-color: ' . e($record->schedule_type?->color) . ';"> </div>
                    <span class="text-sm font-medium ml-1">' . e($state) . '</span>
                    </div>')
                    ->label(__('Type'))
                    ->html()
                    ->searchable()
                    ->sortable(),
                UserColumn::make('user')
                    ->label(__('Assigned To'))
                    ->wrapped(false)
                    ->tooltip(fn($record) => $record->description)
                    ->sortable()
                    ->searchable(),
                // a note icon when the schedule has a description (the calendar shows 💬); hover reads it
                IconColumn::make('has_description')
                    ->label('')
                    ->state(fn(Schedule $record): bool => filled($record->description))
                    ->icon(fn(bool $state) => $state ? \Filament\Support\Icons\Heroicon::OutlinedChatBubbleLeftEllipsis : null)
                    ->color('gray')
                    ->tooltip(fn(Schedule $record) => $record->description),
                TextColumn::make('start')
                    ->label(__('Start'))
                    ->date(fn($record) => $record->all_day ? config('app.date_format') : config('app.date_time_format'))
                    ->description(fn($record) => $record->all_day ? __('No time') : null)
                    ->sortable(),
                TextColumn::make('end')
                    ->label(__('End'))
                    ->date(config('app.date_time_format'))
                    ->placeholder('-')
                    ->sortable(),
                IconColumn::make('all_day')
                    ->boolean()
                    ->label(__('No time'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge(),
                // types that use slots: how full the slot is
                TextColumn::make('slot')
                    ->label(__('Slot'))
                    ->state(function (Schedule $record) {
                        $slot = ScheduleSlots::summary($record);

                        return $slot ? ($slot['capacity'] ? "{$slot['people']}/{$slot['capacity']}" : (string) $slot['people']) : null;
                    })
                    ->tooltip(fn(Schedule $record) => ScheduleSlots::summary($record)['comment'] ?? null)
                    ->icon('heroicon-m-users')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('schedule_users.user.name')
                    ->label(__('Participants'))
                    ->badge()
                    ->color(function (string $state, $record) {
                        // Find the relation item matching the current badge's user name
                        $scheduleUser = $record->schedule_users
                            ->first(fn($su) => $su->user?->name === $state);

                        // Return the color directly from your ScheduleStatus Enum
                        return $scheduleUser?->status?->getColor() ?? 'gray';
                    })
                    ->icon(function (string $state, $record) {
                        // Find the relation item matching the current badge's user name
                        $scheduleUser = $record->schedule_users
                            ->first(fn($su) => $su->user?->name === $state);

                        // Return the icon directly from your ScheduleStatus Enum
                        return $scheduleUser?->status?->getIcon();
                    })
                    // searchable on the name column; "(Inactive)" added for display only
                    ->formatStateUsing(fn(string $state, $record) => $record->schedule_users
                        ->first(fn($su) => $su->user?->name === $state)?->user?->display_name ?? $state)
                    ->placeholder('-')
                    ->toggleable()
                    ->searchable(),
                TextColumn::make('description')
                    ->label(__('Description'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('internal_note')
                    ->label(__('Internal Note'))
                    // staff only (ScheduleAccess::seesInternalNote): hidden, it is not searched either;
                    // and only of the types they manage (ScheduleTypeScope), shown and searched
                    ->visible(fn() => \App\Services\ScheduleAccess::seesInternalNote(Filament::auth()->user()))
                    ->state(fn(Schedule $record) => \App\Services\ScheduleAccess::seesInternalNote(Filament::auth()->user(), $record) ? $record->internal_note : null)
                    ->searchable(query: fn(\Illuminate\Database\Eloquent\Builder $query, string $search) => $query->where(
                        fn(\Illuminate\Database\Eloquent\Builder $note) => \App\Services\ScheduleTypeScope::scope($note, Filament::auth()->user())
                            ->where('internal_note', 'like', '%' . $search . '%')
                    ))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')
                    ->label(__('Deleted At'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn(Builder $query) => $query->with(['schedule_users.user', 'schedule_type', 'slot']))
            ->filters([
                SelectFilter::make('schedule_type')
                    ->relationship('schedule_type', 'name')
                    ->preload()
                    ->searchable()
                    ->multiple()
                    ->columnSpan(2),
                // days (the time was ignored anyway): what is on between them, so a schedule of several
                // days counts on each of its days
                Filter::make('date_range')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                DatePicker::make('from')
                                    ->label(__('From'))
                                    ->native(false)
                                    ->displayFormat(config('app.date_format')),
                                DatePicker::make('end')
                                    ->label(__('Until'))
                                    ->native(false)
                                    ->displayFormat(config('app.date_format')),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'] ?? null,
                                fn(Builder $query, $date): Builder => $query->whereRaw('DATE(COALESCE(`end`, `start`)) >= ?', [substr($date, 0, 10)]),
                            )
                            ->when(
                                $data['end'] ?? null,
                                fn(Builder $query, $date): Builder => $query->whereDate('start', '<=', substr($date, 0, 10)),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $format = fn($date) => \Illuminate\Support\Carbon::parse($date)->translatedFormat(config('app.date_format'));

                        return array_values(array_filter([
                            filled($data['from'] ?? null) ? __('From') . ' ' . $format($data['from']) : null,
                            filled($data['end'] ?? null) ? __('Until') . ' ' . $format($data['end']) : null,
                        ]));
                    })
                    ->columnSpan(2),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(ScheduleStatus::class)
                    ->multiple(),
                UserSelectFilter::make('assigned_to')
                    ->label(__('Assigned To'))
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload()
                    ->multiple()
                    // the option labels are avatar HTML, and the active-filter tag prints them as text: name the users instead
                    ->indicateUsing(function (array $data): array {
                        $names = \App\Models\User::query()->whereKey($data['values'] ?? [])->orderBy('name')->pluck('name');

                        return $names->isEmpty() ? [] : [__('Assigned To') . ': ' . $names->join(', ')];
                    })
                    ->columnSpan(3),
                // someone's schedules: the ones they own or take part in
                SelectFilter::make('person')
                    ->label(__('Person (owner or participant)'))
                    ->options(fn() => \App\Models\User::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->multiple()
                    ->query(fn(Builder $query, array $data) => $query->when(
                        $data['values'] ?? [],
                        fn(Builder $query, array $ids) => $query->where(fn(Builder $people) => $people
                            ->whereIn('user_id', $ids)
                            ->orWhereHas('schedule_users', fn(Builder $participant) => $participant->whereIn('user_id', $ids))),
                    ))
                    ->columnSpan(2),
                // a type manager: only the types they look after
                TernaryFilter::make('managed')
                    ->label(__('Types I manage'))
                    ->queries(
                        true: fn(Builder $query) => \App\Services\ScheduleTypeScope::scope($query, Filament::auth()->user()),
                        false: fn(Builder $query) => $query->whereNotIn('schedule_type_id', \App\Services\ScheduleTypeScope::managedTypeIds(Filament::auth()->user())),
                        blank: fn(Builder $query) => $query,
                    )
                    ->visible(fn() => ($user = Filament::auth()->user())
                        && ! \App\Services\ScheduleTypeScope::bypasses($user)
                        && \App\Services\ScheduleTypeScope::managesAny($user)),
                TernaryFilter::make('all_day')
                    ->label(__('No time')),
                TrashedFilter::make(),
            ])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->persistFiltersInSession()
            ->recordActions([
                ViewAction::make(),
                // pending, of a type they manage; through Schedule::approve / reject (ScheduleDecisions)
                ScheduleDecisions::approveAction(),
                ScheduleDecisions::rejectAction(),
                Action::make('infolist')->label(__('View'))->url(fn ($record) => ScheduleResource::getUrl('infolist', ['record' => $record,]))->icon('heroicon-o-eye')->iconButton(),
                EditAction::make()->iconButton(),
            ])
            ->columnManagerColumns(2)
            ->toolbarActions([
                BulkActionGroup::make([
                    // each selected schedule as if alone (e.g. past ones need update_past_schedule);
                    // Filament only checks deleteAny / forceDeleteAny / restoreAny otherwise
                    DeleteBulkAction::make()->authorizeIndividualRecords(),
                    ForceDeleteBulkAction::make()->authorizeIndividualRecords(),
                    RestoreBulkAction::make()->authorizeIndividualRecords(),
                    ScheduleDecisions::approveBulkAction(),
                    ScheduleDecisions::rejectBulkAction(),
                ]),
            ]);
    }
}
