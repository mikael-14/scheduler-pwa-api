<?php

namespace App\Filament\Resources\ScheduleTypes\Schemas;

use App\Models\ScheduleType;
use App\Models\ScheduleTypeSlot;
use App\Services\ScheduleTypeManagers;
use App\Services\ScheduleTypeScope;
use App\Services\SlotDefinitions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Carbon\Carbon;
use Coolsam\Flatpickr\Forms\Components\Flatpickr;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;

class ScheduleTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Schedule Information'))
                    ->schema([
                        FusedGroup::make([
                            TextInput::make('name')
                                ->label(__('Name'))
                                ->placeholder(__('name'))
                                ->columnSpan(2)
                                ->required(),
                            ColorPicker::make('color')
                                ->placeholder(__('Select a color'))
                                ->label(__('Color'))
                                ->default('#000000')
                        ])
                            ->label(__('Basic Information'))
                            ->columns(3),
                        Grid::make()
                            ->columns(2)
                            ->schema([
                                Toggle::make('status')
                                    ->inline(false)
                                    ->default(true)
                                    ->label(__('Active'))
                                    ->helperText(__('Enable or disable this schedule type.')),
                                // "primary" is not edited here: it is set in the database (only one type has it)
                                Toggle::make('shared_day_messages')
                                    ->inline(false)
                                    ->default(false)
                                    ->label(__('Shared day board'))
                                    ->helperText(__('Its schedules on the same day share their messages and notices (e.g. the shelter).')),
                            ]),
                        Flatpickr::make('start')
                            ->allowInput()
                            ->placeholder(__('Start Date'))
                            ->helperText(__('Optional: Set a start date for this schedule type.'))
                            ->time(true) // the date and the hour (without it the picker only shows days)
                            ->hourIncrement(1) // Intervals of incrementing hours in a time picker
                            ->minuteIncrement(5) // Intervals of minute increment in a time picker
                            ->seconds(false) // Enable seconds in a time picker
                            ->format(config('app.date_time_format'))
                            ->altFormat(config('app.date_time_format'))
                            ->time24hr(true),
                        Flatpickr::make('end')
                            ->allowInput()
                            ->placeholder(__('End Date'))
                            ->helperText(__('Optional: Set an end date for this schedule type.'))
                            ->time(true)
                            ->hourIncrement(1)
                            ->minuteIncrement(5)
                            ->seconds(false)
                            ->format(config('app.date_time_format'))
                            ->altFormat(config('app.date_time_format'))
                            ->time24hr(true),
                        Flatpickr::make('min_time')
                            ->allowInput()
                            ->placeholder(__('Min Time'))
                            ->helperText(__('Optional: schedules cannot start before this time (the calendar starts here).'))
                            ->hourIncrement(1)
                            ->minuteIncrement(5)
                            ->seconds(false)
                            ->format(config('app.time_format'))
                            ->altFormat(config('app.time_format'))
                            ->time24hr(true)
                            ->time(true)
                            ->timePicker(),
                        Flatpickr::make('max_time')
                            ->allowInput()
                            ->placeholder(__('Max Time'))
                            ->helperText(__('Optional: schedules must end by this time (the calendar ends here). 00:00 = midnight.'))
                            ->hourIncrement(1)
                            ->minuteIncrement(5)
                            ->seconds(false)
                            ->format(config('app.time_format'))
                            ->altFormat(config('app.time_format'))
                            ->time24hr(true)
                            ->time(true)
                            ->timePicker(),
                        Textarea::make('description')
                            ->placeholder(__('Description')),
                        Flex::make([
                            Toggle::make('range')
                                ->inline(false)
                                ->default(true)
                                ->label(__('Needs an end time'))
                                ->helperText(__('Schedules of this type have a start and an end time.')),
                            Toggle::make('all_day')
                                ->inline(false)
                                ->default(false)
                                ->label(__('No time'))
                                ->helperText(__('Whether schedules of this type can be booked without hours.')),
                        ])->columns(2)
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                // Shifts: people pick one of these instead of their own hours (ScheduleSlots)
                Section::make(__('Slots'))
                    ->description(__('Fixed times people pick, like shifts. Each person books their own schedule on a slot, approved like any other.'))
                    ->schema([
                        Toggle::make('uses_slots')
                            ->label(__('Members pick a slot'))
                            ->helperText(__('Schedules of this type can only be booked on one of the slots below.'))
                            ->live(),
                        Repeater::make('slots')
                            ->label(__('Slots'))
                            ->relationship('slots', fn($query) => $query->reorder()->orderBy('start'))
                            ->visible(fn(Get $get) => (bool) $get('uses_slots'))
                            ->schema([
                                DatePicker::make('day')
                                    ->label(__('Day'))
                                    ->native(false)
                                    ->displayFormat(config('app.date_format'))
                                    ->helperText(fn($record) => self::isTaken($record)
                                        ? __('People are on this slot: changing its times moves their schedules, and they are told if it has not happened yet.')
                                        : null)
                                    ->required(),
                                TimePicker::make('from')
                                    ->label(__('Start'))
                                    ->seconds(false)
                                    ->required(),
                                TimePicker::make('to')
                                    ->label(__('End'))
                                    ->seconds(false)
                                    ->helperText(__('00:00 = midnight'))
                                    ->required()
                                    ->rule(fn(Get $get, $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                        // a slot that keeps its times is not checked again (the type may have changed since)
                                        if ($record instanceof ScheduleTypeSlot && self::sameTimes($record, $get('day'), $get('from'), $value)) {
                                            return;
                                        }
                                        if ($problem = self::slotProblem($get, $get('day'), $get('from'), $value)) {
                                            $fail($problem);
                                        }
                                    }),
                                TextInput::make('capacity')
                                    ->label(__('Max people'))
                                    ->placeholder(__('No limit'))
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(1000),
                                Textarea::make('comment')
                                    ->label(__('Comment'))
                                    ->placeholder(__('Information for the people on this slot'))
                                    ->autosize()
                                    ->rows(1)
                                    ->columnSpanFull(),
                            ])
                            ->columns(4)
                            ->cloneable()
                            ->reorderable(false)
                            ->collapsible()
                            ->itemLabel(fn(array $state) => self::itemLabel($state))
                            ->addActionLabel(__('Add slot'))
                            // a slot with a schedule going on stays (its comment and maximum can change)
                            ->deleteAction(fn(Action $action) => $action->hidden(
                                fn(array $arguments, Repeater $component) => self::isTaken(self::itemRecord($component, $arguments['item'] ?? null))
                            ))
                            ->mutateRelationshipDataBeforeFillUsing(fn(array $data) => self::toForm($data))
                            ->mutateRelationshipDataBeforeCreateUsing(fn(array $data) => self::fromForm($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn(array $data) => self::fromForm($data)),
                    ])
                    ->columnSpanFull(),
                self::managersSection(),
            ]);
    }

    /**
     * Who manages the type (ScheduleTypeManagers): they approve, edit and are told about its
     * schedules. Changed by its managers with `update_schedule_type` or `manage_all_schedule_type`;
     * whoever creates it starts on the list, and stays unless removed by `manage_all_schedule_type`.
     */
    private static function managersSection(): Section
    {
        return Section::make(__('Managers'))
            ->description(__('They approve, edit and are told about the schedules of this type. Only people who can approve schedules and create schedule types can be added.'))
            ->visible(fn(?ScheduleType $record) => self::canEditManagers($record))
            ->schema([
                Select::make('managers')
                    ->label(__('Managers'))
                    ->hiddenLabel()
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->options(fn(?ScheduleType $record) => self::managerOptions($record))
                    // a new type: whoever creates it (ScheduleType::created adds them anyway)
                    ->default(fn() => [Filament::auth()->id()])
                    ->afterStateHydrated(function (Select $component, ?ScheduleType $record) {
                        if ($record?->exists) {
                            $component->state(array_map('strval', ScheduleTypeScope::managerIds($record->id)));
                        }
                    })
                    ->rule(fn(?ScheduleType $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record) {
                        $creator = (int) ($record?->created_by ?? Filament::auth()->id());
                        $kept = in_array($creator, array_map('intval', (array) $value), true);

                        if ($creator && ! $kept && ! ScheduleTypeScope::bypasses(Filament::auth()->user())) {
                            $fail(__('The creator of a schedule type can only be removed by an administrator.'));
                        }
                    })
                    ->dehydrated(false)
                    ->saveRelationshipsUsing(function (ScheduleType $record, mixed $state) {
                        ScheduleTypeManagers::sync(Filament::auth()->user(), $record, (array) $state);
                    }),
            ])
            ->collapsible()
            ->columnSpanFull();
    }

    private static function canEditManagers(?ScheduleType $record): bool
    {
        $user = Filament::auth()->user();

        // a new type: its creator will manage it
        return $record?->exists
            ? ScheduleTypeManagers::canEdit($user, $record)
            : (bool) $user?->can('update_schedule_type');
    }

    /**
     * Who can be picked, plus whoever is on the list already (also when they no longer qualify,
     * marked), the creator marked too.
     *
     * @return array<string, string>
     */
    private static function managerOptions(?ScheduleType $record): array
    {
        $current = $record?->exists ? $record->managers()->get() : collect([Filament::auth()->user()])->filter();
        $creator = (int) ($record?->created_by ?? Filament::auth()->id());

        return ScheduleTypeManagers::candidates()->get()
            ->merge($current)
            ->unique('id')
            ->sortBy('name')
            ->mapWithKeys(function (\App\Models\User $user) use ($creator) {
                $label = $user->name;
                if ($user->id === $creator) {
                    $label .= ' (' . __('creator') . ')';
                }
                if (! ScheduleTypeManagers::decides($user)) {
                    $label .= ' (' . __('cannot approve') . ')';
                }

                return [(string) $user->id => $label];
            })
            ->all();
    }

    /** The slot's stored times are still these. */
    private static function sameTimes(ScheduleTypeSlot $slot, mixed $day, mixed $from, mixed $to): bool
    {
        if (! filled($day) || ! filled($from) || ! filled($to)) {
            return false;
        }
        [$start, $end] = self::moments((string) $day, (string) $from, (string) $to);

        return $slot->start->equalTo($start) && $slot->end->equalTo($end);
    }

    private static function isTaken(mixed $record): bool
    {
        return $record instanceof ScheduleTypeSlot && $record->isTaken();
    }

    /** The slot record of a repeater item ("record-12"), if it is saved already. */
    private static function itemRecord(Repeater $component, ?string $key): ?ScheduleTypeSlot
    {
        if (! $key || ! preg_match('/^record-(\d+)$/', $key, $match)) {
            return null;
        }

        return ScheduleTypeSlot::find((int) $match[1]);
    }

    /** The stored start / end as a day and two times. */
    private static function toForm(array $data): array
    {
        $tz = config('app.timezone');
        $start = Carbon::parse($data['start'])->setTimezone($tz);
        $end = Carbon::parse($data['end'])->setTimezone($tz);

        return $data + ['day' => $start->format('Y-m-d'), 'from' => $start->format('H:i'), 'to' => $end->format('H:i')];
    }

    /** A day and two times back to start / end (an end at or before the start is the next day). */
    private static function fromForm(array $data): array
    {
        if (filled($data['day'] ?? null) && filled($data['from'] ?? null) && filled($data['to'] ?? null)) {
            [$start, $end] = self::moments($data['day'], $data['from'], $data['to']);
            $data['start'] = $start;
            $data['end'] = $end;
        }
        $data['capacity'] = filled($data['capacity'] ?? null) ? (int) $data['capacity'] : null;

        return collect($data)->except(['day', 'from', 'to'])->all();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private static function moments(string $day, string $from, string $to): array
    {
        return SlotDefinitions::moments($day, $from, $to);
    }

    /** Why a slot does not fit (the end before the start, the type's dates or daily hours), or null. */
    private static function slotProblem(Get $get, mixed $day, mixed $from, mixed $to): ?string
    {
        if (! filled($day) || ! filled($from) || ! filled($to)) {
            return null;
        }

        [$start, $end] = self::moments((string) $day, (string) $from, (string) $to);

        // the type as it is in the form (not saved yet)
        $moment = function (string $field) use ($get): ?Carbon {
            try {
                return filled($value = $get('../../' . $field)) ? Carbon::parse($value, config('app.timezone')) : null;
            } catch (\Throwable) {
                return null; // the type's own fields report a bad value
            }
        };
        $type = new ScheduleType(['name' => $get('../../name') ?: __('This type')]);
        foreach (['start', 'end', 'min_time', 'max_time'] as $field) {
            $type->{$field} = $moment($field);
        }
        return SlotDefinitions::fitProblem($type, $start, $end);
    }

    /** "21/11/2026 · 09:00–11:00 · max 5" as the item's title. */
    private static function itemLabel(array $state): ?string
    {
        if (! filled($state['day'] ?? null)) {
            return __('New slot');
        }

        $label = Carbon::parse($state['day'])->format(config('app.date_format'))
            . ' · ' . substr((string) ($state['from'] ?? ''), 0, 5) . '–' . substr((string) ($state['to'] ?? ''), 0, 5);

        return filled($state['capacity'] ?? null) ? $label . ' · ' . __('max :count', ['count' => $state['capacity']]) : $label;
    }
}
