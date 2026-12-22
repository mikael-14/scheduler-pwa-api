<?php

namespace App\Filament\Resources\Schedules\Schemas;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use BladeUI\Icons\Components\Icon;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use App\Services\PrimaryScheduleRule;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ScheduleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // waiting for someone who may go alone (an Experiente): shown to everyone
                Callout::make(__('Needs an experienced volunteer'))
                    ->description(fn() => PrimaryScheduleRule::mayGoAlone(auth()->user())
                        ? __('This volunteer needs the help of an experienced volunteer. If you can go, join this schedule.')
                        : __('This volunteer needs the help of an experienced volunteer.'))
                    ->warning()
                    ->visible(fn(Schedule $record) => PrimaryScheduleRule::needsSomeoneWhoMayGoAlone($record))
                    ->columnSpanFull(),
                // booked on a slot (shift): its comment and how many people it has / takes
                Callout::make(fn(Schedule $record) => self::slotTitle($record))
                    ->description(fn(Schedule $record) => \App\Services\ScheduleSlots::summary($record)['comment'] ?? null)
                    ->icon(Heroicon::OutlinedClock)
                    ->info()
                    ->visible(fn(Schedule $record) => $record->schedule_type_slot_id !== null)
                    ->columnSpanFull(),
                Section::make(fn(Schedule $record) => "#({$record->id}) - {$record->schedule_type->name}")
                    ->schema([
                        TextEntry::make('schedule_type.name')
                            ->label(__('Schedule Type'))
                            ->view('filament.components.select-with-color')
                            // We use a closure here to capture the record, then return the data array
                            ->viewData(function ($record) {
                                return [
                                    'name' => $record->schedule_type?->name ?? '-',
                                    'color' => $record->schedule_type?->color ?? '#eee',
                                    'label' => __('Schedule Type'),
                                ];
                            }),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge(),
                        TextEntry::make('user.display_name')
                            ->label(__('Booked by'))
                            ->placeholder('-'),
                        TextEntry::make('start')
                            ->label(__('Start'))
                            ->dateTime(fn($record) => $record->all_day ? config('app.date_format') : config('app.date_time_format'))
                            ->placeholder('-'),
                        IconEntry::make('all_day')
                            ->label(__('No time'))
                            ->visible(fn(Schedule $record) => $record->all_day)
                            ->boolean(),
                        TextEntry::make('end')
                            ->label(__('End'))
                            ->dateTime(config('app.date_time_format'))
                            ->visible(fn(Schedule $record) => $record->end !== null)
                            ->placeholder('-'),
                        TextEntry::make('description')
                            ->label(__('Description'))
                            // who last wrote it, and when (stored on the schedule, as in the app)
                            ->belowContent(fn(Schedule $record) => self::descriptionByline($record))
                            ->placeholder('-'),
                        TextEntry::make('internal_note')
                            ->label(__('Internal Note'))
                            ->visible(fn($record) => \App\Services\ScheduleAccess::seesInternalNote(\Filament\Facades\Filament::auth()->user(), $record))
                            ->placeholder('-'),
                        TextEntry::make('created_at')
                            ->label(__('Created At'))
                            ->dateTime(config('app.date_time_format'))
                            ->placeholder('-'),
                        TextEntry::make('updated_at')
                            ->label(__('Updated At'))
                            ->dateTime(config('app.date_time_format'))
                            ->placeholder('-'),
                        TextEntry::make('deleted_at')
                            ->label(__('Deleted At'))
                            ->dateTime(config('app.date_time_format'))
                            ->visible(fn(Schedule $record): bool => $record->trashed()),

                    ])->columnSpan('full')
                    ->columns(2),
                Section::make(__('Going with'))
                    ->heading(__('Going with'))
                    ->columnSpanFull()
                    ->schema([
                        // one chip per person, in the colour and icon of their status (as the
                        // schedules list): side by side, wrapping, instead of a full-width table
                        TextEntry::make('participants')
                            ->hiddenLabel()
                            ->state(fn(Schedule $record) => $record->schedule_users->pluck('id')->all())
                            ->badge()
                            ->formatStateUsing(fn($state, Schedule $record) => ($participant = $record->schedule_users->firstWhere('id', $state))
                                ? ($participant->user?->display_name ?? '-') . ' · ' . ($participant->status?->getLabel() ?? '')
                                : '-')
                            ->color(fn($state, Schedule $record) => $record->schedule_users->firstWhere('id', $state)?->status?->getColor() ?? 'gray')
                            ->icon(fn($state, Schedule $record) => $record->schedule_users->firstWhere('id', $state)?->status?->getIcon()),
                    ])->visible(fn(Schedule $record) => $record->schedule_users()->exists()),
            ]);
    }

    /** "Written by Ana · 12/01/2027 10:00", or null with no description or nobody known. */
    private static function descriptionByline(Schedule $record): ?string
    {
        $author = $record->description_author;
        if (! $author || blank($record->description)) {
            return null;
        }

        return $record->description_updated_at
            ? __('Written by :name · :date', [
                'name' => $author->display_name,
                'date' => $record->description_updated_at->translatedFormat(config('app.date_time_format')),
            ])
            : __('Written by :name', ['name' => $author->display_name]);
    }

    /** "Slot · 2 of 5 people" */
    private static function slotTitle(Schedule $record): string
    {
        $slot = \App\Services\ScheduleSlots::summary($record);
        if (! $slot) {
            return __('Slot');
        }

        return __('Slot') . ' · ' . ($slot['capacity'] !== null
            ? __(':people of :capacity people', ['people' => $slot['people'], 'capacity' => $slot['capacity']])
            : trans_choice(':count person|:count people', $slot['people'], ['count' => $slot['people']]));
    }
}
