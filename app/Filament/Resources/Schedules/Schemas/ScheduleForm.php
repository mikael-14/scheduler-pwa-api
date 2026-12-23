<?php

namespace App\Filament\Resources\Schedules\Schemas;

use App\Enums\ScheduleStatus;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\ScheduleAccess;
use App\Services\ScheduleTypeRules;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use App\Models\ScheduleUser; // Import the new pivot model
use Filament\Schemas\Schema;
use Coolsam\Flatpickr\Forms\Components\Flatpickr;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Zvizvi\UserFields\Components\UserSelect;


class ScheduleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Schedule Information'))
                    ->schema(self::formSchema())->columns(2)
                    ->columnSpan('full'),
            ]);
    }

    public static function formSchema(): array
    {
        return
            [
                Select::make('schedule_type_id')
                    ->options(fn($record) => self::getOptionWithColor(ScheduleType::query()->withMax('slots', 'end')->get(), $record instanceof \App\Models\Schedule ? $record->schedule_type_id : null))
                    ->searchable()
                    ->live()
                    ->allowHtml(true)
                    ->native(false)
                    ->preload(true)
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->required(),
                // the owner: you, unless you may book for / hand over to others (also enforced on save)
                UserSelect::make('user_id')
                    ->label(__('Booked by'))
                    // primary type: nobody who only joins approved schedules (e.g. an Externo)
                    ->relationship('user', 'name', fn(\Illuminate\Database\Eloquent\Builder $query, Get $get, $record) => ScheduleAccess::scopePossibleOwners(
                        $query,
                        $get('schedule_type_id'),
                        $record instanceof \App\Models\Schedule ? $record->getOriginal('user_id') : null,
                    ))
                    ->default(fn() => Filament::auth()->id())
                    ->disabled(fn($record) => self::startedLimits($record) || ! ScheduleAccess::maySetOwner(Filament::auth()->user(), $record instanceof \App\Models\Schedule ? $record : null))
                    ->dehydrated(fn($record) => ! self::startedLimits($record) && ScheduleAccess::maySetOwner(Filament::auth()->user(), $record instanceof \App\Models\Schedule ? $record : null))
                    ->live()
                    ->searchable()
                    ->preload(true),
                // Types with slots (shifts): pick one of its slots instead of the hours; the rest of the
                // form is the same, each person with their own schedule. New: booked through
                // ScheduleSlots (CreateSchedule, the calendar's create modal). Edit: moved to another
                // slot, with its times (ScheduleSlots::withSlotTimes).
                Select::make('schedule_type_slot_id')
                    ->label(__('Slot'))
                    ->visible(fn(Get $get) => self::usesSlots($get))
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->live()
                    ->options(fn(Get $get, $record) => self::slotOptions($get('schedule_type_id'), $record))
                    // a full slot can't be picked (its own stays); the save checks it again (ScheduleRulesValidator)
                    ->disableOptionWhen(fn($value, $record) => ! (self::isExisting($record) && (int) $value === (int) $record->schedule_type_slot_id)
                        && (bool) \App\Models\ScheduleTypeSlot::find($value)?->isFull())
                    ->allowHtml()
                    ->native(false)
                    ->required()
                    ->columnSpanFull(),
                // The type's rules (ScheduleTypeRules), also enforced on save by ScheduleRulesValidator:
                // the pickers stop at the type's start / end, "all day" only when the type allows it,
                // an end only when the type needs one.
                Flatpickr::make('start')
                    ->allowInput()
                    // a new picker when the type or "all day" changes (limits and time picker differ)
                    ->key(fn(Get $get) => 'start_' . $get('schedule_type_id') . '_' . (int) self::isAllDay($get))
                    ->visible(fn(Get $get) => ($get('schedule_type_id') ?? false) && ! self::usesSlots($get))
                    ->minDate(fn(Get $get) => self::pickerDate(self::rules($get)?->windowStart(), $get))
                    ->maxDate(fn(Get $get) => self::pickerDate(self::rules($get)?->windowEnd(), $get))
                    ->time(fn(Get $get) => ! self::isAllDay($get))
                    ->hourIncrement(1) // Intervals of incrementing hours in a time picker
                    ->minuteIncrement(5) // Intervals of minute increment in a time picker
                    ->seconds(false) // Enable seconds in a time picker
                    ->format(fn(Get $get) => self::pickerFormat($get))
                    ->altFormat(fn(Get $get) => self::pickerFormat($get))
                    ->time24hr(true)
                    ->live()
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->required(),
                Flatpickr::make('end')
                    ->allowInput()
                    ->key(fn(Get $get) => 'end_' . $get('schedule_type_id') . '_' . (int) self::isAllDay($get))
                    ->visible(fn(Get $get) => (self::rules($get)?->requiresEnd() ?? false) && ! self::usesSlots($get))
                    ->maxDate(fn(Get $get) => self::pickerDate(self::rules($get)?->windowEnd(), $get))
                    // never before the start
                    ->minDate(fn(Get $get) => $get('start') ?: self::pickerDate(self::rules($get)?->windowStart(), $get))
                    ->time(fn(Get $get) => ! self::isAllDay($get))
                    ->hourIncrement(1) // Intervals of incrementing hours in a time picker
                    ->minuteIncrement(5) // Intervals of minute increment in a time picker
                    ->seconds(false) // Enable seconds in a time picker
                    ->format(fn(Get $get) => self::pickerFormat($get))
                    ->altFormat(fn(Get $get) => self::pickerFormat($get))
                    ->time24hr(true)
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->required(),
                Toggle::make('all_day')
                    ->label(__('No time'))
                    ->inline(false)
                    ->live()
                    // only on types that allow it, for people who may give no hours (AllDayRule)
                    ->visible(fn(Get $get, $record) => (self::rules($get)?->allowsAllDay() ?? false) && ! self::usesSlots($get)
                        && (\App\Services\AllDayRule::mayBook(Filament::auth()->user()) || $record?->all_day))
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->default(false),
                // the summary: fixed once it started (updates go in its messages)
                Textarea::make('description')->autosize()
                    ->disabled(fn($record) => self::startedLimits($record))
                    ->helperText(fn($record) => self::startedLimits($record) ? __('This schedule has already started: it can no longer be changed. Post updates in its messages.') : null),
                // staff only; hidden fields are not saved, so others cannot change it either
                Textarea::make('internal_note')
                    ->autosize()
                    // staff of the schedule's type (ScheduleTypeScope): the type chosen in the form,
                    // so a new schedule shows it once a type they manage is picked (also enforced on save)
                    ->visible(fn($record, Get $get) => ScheduleAccess::seesInternalNote(
                        Filament::auth()->user(),
                        new \App\Models\Schedule(['schedule_type_id' => $get('schedule_type_id') ?: ($record instanceof \App\Models\Schedule ? $record->schedule_type_id : null)])
                    )),
                ToggleButtons::make('status')
                    ->inline()
                    ->default(ScheduleStatus::Pending->value)
                    ->options(ScheduleStatus::class)
                    ->required()
                    // the same rules as everywhere (ScheduleAccess::mayChangeStatus, enforced on save):
                    // completed only by the system, cancelled by its creator before it starts,
                    // not shown by admins once it started, approved / rejected by approvers
                    ->disableOptionWhen(function ($value, $record) {
                        $schedule = $record instanceof \App\Models\Schedule
                            ? $record
                            : new \App\Models\Schedule(['user_id' => Filament::auth()->id()]);

                        return ! \App\Services\ScheduleAccess::mayChangeStatus(
                            Filament::auth()->user(),
                            $schedule,
                            $schedule->exists ? $schedule->status : null,
                            $value instanceof ScheduleStatus ? $value : ScheduleStatus::from($value),
                        );
                    }, merge: true)
                    // its owner, with people on it: cancelling only cancels their own place
                    // (ScheduleParticipation::saveFromForm)
                    ->helperText(fn($record) => self::handOverTo($record)
                        ? __('If you cancel it, only your place is cancelled and it goes on for the other participants.')
                        : null)
                    // started: only approvers / admins change it (not shown, ...), as enforced on save
                    ->disabled(fn($record) => self::startedLimits($record) && ! ScheduleAccess::canApprove(Filament::auth()->user(), $record instanceof \App\Models\Schedule ? $record : null))
                    ->columnSpanFull(),
                Repeater::make('schedules')
                    ->label(__('Going with'))
                    // a slot's maximum of people counts everyone on it, this schedule's owner too
                    ->maxItems(fn(Get $get, $record) => self::slotRoom($get, $record))
                    ->defaultItems(0)
                    ->relationship('schedule_users') // Use the new hasMany relationship to the pivot model
                    ->reorderable(false)
                    // started: nobody added or removed, only marked as not shown
                    ->addable(fn($record) => ! self::startedLimits($record))
                    ->deletable(fn($record) => ! self::startedLimits($record))
                    ->schema([
                        UserSelect::make('user_id')
                            ->label(__('Select User'))
                            // Relationship from ScheduleUser to User: active, approved people, plus the one already there
                            ->relationship('user', 'name', fn(\Illuminate\Database\Eloquent\Builder $query, $record) => ScheduleAccess::scopeSelectablePeople(
                                $query,
                                $record instanceof ScheduleUser ? $record->getOriginal('user_id') : null,
                            ))
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                            ->disableOptionWhen(function ($value, Get $get) {
                                $mainUserId = $get('../../user_id', false);
                                return $value && $mainUserId && (string) $value === (string) $mainUserId;
                            }, merge: true)
                            ->searchable()
                            ->disabled(fn($record) => $record instanceof ScheduleUser && $record->schedule && self::startedLimits($record->schedule))
                            ->required()
                            ->preload(true)
                            // with its status beside it (saved participants), half the row; alone, all of it
                            ->columnSpan(fn($record) => $record instanceof ScheduleUser && $record->exists ? 1 : 'full'),
                        // Participants share the schedule's status: a new one gets it when saved, and
                        // for the others only "not shown" (once it started) can be chosen here
                        Select::make('status')
                            ->visible(fn($record) => $record instanceof ScheduleUser && $record->exists)
                            ->searchable()
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->live()
                            ->options(ScheduleStatus::class)
                            // completed only by the system; not shown by the owner once it started
                            ->disableOptionWhen(function ($value, $record) {
                                $participant = $record instanceof ScheduleUser ? $record : new ScheduleUser();

                                return ! \App\Services\ScheduleAccess::mayChangeParticipantStatus(
                                    Filament::auth()->user(),
                                    $participant,
                                    $participant->exists ? $participant->status : null,
                                    $value instanceof ScheduleStatus ? $value : ScheduleStatus::from($value),
                                );
                            }, merge: true)
                            ->suffixIcon(fn($state) => ($state instanceof ScheduleStatus ? $state : ScheduleStatus::tryFrom((string) $state))?->getIcon() ?? Heroicon::QuestionMarkCircle)
                            ->suffixIconColor(fn($state) => ($state instanceof ScheduleStatus ? $state : ScheduleStatus::tryFrom((string) $state))?->getColor() ?? 'gray')
                            ->required(),
                    ])
                    ->mutateRelationshipDataBeforeCreateUsing(function (array $data, Get $get): ?array {
                        $mainUserId = $get('../../user_id');

                        if ($mainUserId && isset($data['user_id']) && (string) $data['user_id'] === (string) $mainUserId) {
                            return null;
                        }

                        return $data;
                    })
                    ->mutateRelationshipDataBeforeSaveUsing(function (array $data, Get $get): ?array {
                        $mainUserId = $get('../../user_id');

                        if ($mainUserId && isset($data['user_id']) && (string) $data['user_id'] === (string) $mainUserId) {
                            return null;
                        }

                        return $data;
                    })
                    ->defaultItems(0)
                    ->addActionLabel(__('Add Participant'))
                    // person and status share the row (each on its own row on a phone)
                    ->columns(2)
                    ->columnSpanFull()

            ];
    }

    /**
     * The participant who takes it over if its signed-in owner cancels it (pending or approved),
     * or null: cancelling it cancels it for everyone.
     */
    private static function handOverTo(mixed $record): ?string
    {
        if (! $record instanceof \App\Models\Schedule
            || ! $record->exists
            || $record->user_id !== Filament::auth()->id()
            || ! in_array($record->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true)) {
            return null;
        }

        return \App\Services\ScheduleParticipation::successor($record)?->user?->name;
    }

    /**
     * An existing schedule that has started, for someone without `update_past_schedule`: only the
     * staff's internal note can change, and participants be marked as not shown (the description
     * is fixed: updates go in its messages).
     * Disabled fields are not saved; ScheduleAccess::enforceStartLock checks it again on save.
     */
    private static function startedLimits(mixed $record): bool
    {
        $user = Filament::auth()->user();

        return $record instanceof \App\Models\Schedule && $record->exists && $user instanceof User
            && ScheduleAccess::startedLimits($user, $record);
    }

    /** The rules of the type chosen in the form (looked up once per request). */
    private static function rules(Get $get): ?ScheduleTypeRules
    {
        return ScheduleTypeRules::for($get('schedule_type_id'));
    }

    private static function usesSlots(Get $get): bool
    {
        return self::rules($get)?->usesSlots() ?? false;
    }

    private static function isExisting(mixed $record): bool
    {
        return $record instanceof \App\Models\Schedule && $record->exists;
    }

    /**
     * How many participants this schedule may have on the picked slot: the places the other
     * schedules on it leave, less its owner (null = no limit).
     */
    private static function slotRoom(Get $get, mixed $record): ?int
    {
        if (! self::usesSlots($get) || ! filled($get('schedule_type_slot_id'))) {
            return null;
        }

        $room = \App\Models\ScheduleTypeSlot::find($get('schedule_type_slot_id'))
            ?->roomLeft(self::isExisting($record) ? $record : null);

        return $room === null ? null : max(0, $room - 1);
    }

    /** The slots of the type still to come (plus the schedule's own), with people and comment. */
    private static function slotOptions(mixed $typeId, mixed $record): array
    {
        if (! $typeId) {
            return [];
        }

        $ownSlotId = $record instanceof \App\Models\Schedule ? $record->schedule_type_slot_id : null;

        return \App\Models\ScheduleTypeSlot::query()
            ->where('schedule_type_id', $typeId)
            ->where(fn($query) => $query->where('end', '>', now())->when($ownSlotId, fn($q) => $q->orWhere('id', $ownSlotId)))
            ->orderBy('start')
            ->get()
            ->mapWithKeys(fn(\App\Models\ScheduleTypeSlot $slot) => [$slot->id => self::slotLabel($slot)])
            ->all();
    }

    /** "Sat, 21 Nov · 09:00–11:00 (2 of 5 people)" and the comment below. */
    public static function slotLabel(\App\Models\ScheduleTypeSlot $slot): string
    {
        $tz = config('app.timezone');
        $start = $slot->start->copy()->setTimezone($tz);
        $end = $slot->end->copy()->setTimezone($tz);
        $people = $slot->peopleCount();

        $when = $start->translatedFormat('D, d M') . ' · ' . $start->format('H:i') . '–' . $end->format('H:i');
        $count = $slot->capacity !== null
            ? __(':people of :capacity people', ['people' => $people, 'capacity' => $slot->capacity])
            : trans_choice(':count person|:count people', $people, ['count' => $people]);
        if ($slot->isFull()) {
            $count .= ' · ' . __('Full');
        }

        return '<div><strong>' . e($when) . '</strong> <span style="opacity:.7">(' . e($count) . ')</span>'
            . (filled($slot->comment) ? '<div style="opacity:.7;font-size:.85em;white-space:pre-line">' . e($slot->comment) . '</div>' : '')
            . '</div>';
    }

    /** "All day" counts only when the type allows it. */
    private static function isAllDay(Get $get): bool
    {
        return (bool) $get('all_day') && (self::rules($get)?->allowsAllDay() ?? false);
    }

    /** Date only for all-day schedules, date and time otherwise. */
    private static function pickerFormat(Get $get): string
    {
        return self::isAllDay($get) ? config('app.date_format') : config('app.date_time_format');
    }

    private static function pickerDate(?\Carbon\CarbonInterface $moment, Get $get): ?string
    {
        return $moment?->format(self::pickerFormat($get));
    }

    /**
     * Each type with its colour. Those that ended (end date or last slot passed) are left out, except
     * $keepTypeId (the type an edited schedule already has), which comes last tagged "Ended".
     */
    public static function getOptionWithColor(\Illuminate\Database\Eloquent\Collection $model, int|string|null $keepTypeId = null)
    {
        return $model
            ->reject(fn(ScheduleType $type) => (new ScheduleTypeRules($type))->hasEnded() && (int) $type->id !== (int) $keepTypeId)
            ->sortBy(fn(ScheduleType $type) => (new ScheduleTypeRules($type))->hasEnded() ? 1 : 0)
            ->mapWithKeys(function (ScheduleType $item) {
                return [$item['id'] => view('filament.components.select-with-color')
                    ->with('name', $item['name'])
                    ->with('color', $item['color'])
                    ->with('ended', (new ScheduleTypeRules($item))->hasEnded())
                    ->render()];
            });
    }
}
