<?php

namespace App\Livewire;

use App\Filament\Resources\Schedules\Schemas\ScheduleForm;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use App\Services\ScheduleTypeRules;
use Filament\Schemas\Components\Grid;
use Carbon\Carbon;
use Livewire\Attributes\On;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Saade\FilamentFullCalendar\Actions\CreateAction;
use Saade\FilamentFullCalendar\Actions\EditAction;
use App\Filament\Resources\Schedules\ScheduleResource;
use Illuminate\Support\Facades\Gate;

class CalendarWidget extends FullCalendarWidget
{
    // Holds the ScheduleType model on a type page; null on the central calendar
    public Model|int|string|null $record = null;

    protected int | string | array $columnSpan = 'full';

    public array $filterStatus = [];
    public array $filterUserIds = [];
    public array $filterTypeIds = [];
    public string $colorBy = 'status'; // 'status' | 'type'

    // A day to open on, in day view (YYYY-MM-DD, from the dashboard's links); null = today, week view
    public ?string $initialDate = null;

    public function getModel(): string
    {
        return Schedule::class;
    }

    protected function headerActions(): array
    {
        return [
            CreateAction::make()
                ->model(Schedule::class)
                // the modal's title and buttons say "... agendamento", not the class name
                ->modelLabel(mb_strtolower(__('Schedule')))
                ->label(__('Create Schedule'))
                // a date click / select opens it too: the same permission as the Create page
                ->authorize(fn() => Gate::allows('create', Schedule::class))
                // a slot (shift): its schedule is booked, or joined when someone took it already.
                // The participants are saved after the schedule: the primary rule counts them already,
                // as on the Create page
                ->using(fn(array $data, $action) => \App\Services\PrimaryScheduleRule::withCompanions(
                    static::participantIds($action->getRawData()),
                    fn() => \App\Services\ScheduleSlots::takeFromForm($data) ?? Schedule::create($data),
                ))
                ->schema([
                    Grid::make(2)
                        ->schema(ScheduleForm::formSchema())
                ])
                ->mountUsing(function (Schema $form) {
                    $form->model(new Schedule());
                    // the fields' defaults, as on the Create page (owner = you, pending, no participants);
                    // on a type's page that type is picked already
                    $form->fill();
                    if ($this->record instanceof ScheduleType) {
                        $form->fillPartially(['schedule_type_id' => $this->record->id], ['schedule_type_id']);
                    }
                }),
        ];
    }

    protected function modalActions(): array
    {
        return [
            EditAction::make('edit')
                ->model(Schedule::class)
                ->modelLabel(mb_strtolower(__('Schedule')))
                ->record(fn(array $arguments) => $this->visibleSchedule($arguments['event'] ?? null))
                // also reached by drag / resize requests: only who may edit it (SchedulePolicy::update)
                ->authorize(fn(?Schedule $record) => $record && Gate::allows('update', $record))
                // as the Edit page: the participants in the form count for the primary rule already
                // as the Edit page: the slot it moves to (or stays on) locked while the room is checked
                // its owner cancelling with people on it: the rest is saved, then it is handed over
                // to the first participant (ScheduleParticipation::saveFromForm)
                ->using(function (Schedule $record, array $data, $action) {
                    $newOwner = \App\Services\ScheduleParticipation::saveFromForm($record, $data, fn(array $data) => \App\Services\ScheduleSlots::withSlotLocked(
                        $data['schedule_type_slot_id'] ?? $record->schedule_type_slot_id,
                        fn() => \App\Services\PrimaryScheduleRule::withCompanions(
                            static::participantIds($action->getRawData()),
                            // on a type with slots the hours are not in the form: the picked slot's times
                            fn() => $record->update(\App\Services\ScheduleSlots::withSlotTimes($data)),
                        )
                    ));

                    if ($newOwner) {
                        // who takes it over is handled by the system: not named
                        $action->successNotificationTitle(__('Your participation was cancelled. The schedule goes on for the other participants.'));
                    }

                    return $record;
                })
                ->schema([
                    Grid::make(2)
                        ->schema(ScheduleForm::formSchema())
                ])
                ->mountUsing(function (Schedule $record, Schema $form) {
                    $form->model($record);
                    $form->fill([
                        'schedule_type_id' => $record->schedule_type_id,
                        // the slot (shift) it was booked on: shown, fixed, instead of the hours
                        'schedule_type_slot_id' => $record->schedule_type_slot_id,
                        'user_id'          => $record->user_id,
                        'start'            => $record->start,
                        'end'              => $record->end,
                        'all_day'          => $record->all_day,
                        'description'      => $record->description,
                        // staff only: for others it never reaches the browser
                        ...(ScheduleAccess::seesInternalNote(auth()->user(), $record) ? ['internal_note' => $record->internal_note] : []),
                        'status'           => $record->status,
                    ]);
                }),
        ];
    }

    public function getFormSchema(): array
    {
        // Left empty so the root widget doesn't evaluate ScheduleForm against ScheduleType ($this->record)
        return [];
    }

    #[On('filterCalendar')]
    public function updateFilter($status = [], $userIds = [], $typeIds = [], $colorBy = 'status'): void
    {
        $this->filterStatus = $status ?? [];
        $this->filterUserIds = $userIds ?? [];
        $this->filterTypeIds = $typeIds ?? [];
        $this->colorBy = in_array($colorBy, ['status', 'type'], true) ? $colorBy : 'status';

        // This tells the frontend JS: "Go call the fetchEvents method again"
        $this->dispatch('filament-fullcalendar--refresh');
    }

    public function fetchEvents(array $fetchInfo): array
    {
        $tz = config('app.timezone');
        $from = Carbon::parse($fetchInfo['start'])->setTimezone($tz);
        $to = Carbon::parse($fetchInfo['end'])->setTimezone($tz);
        $typeId = $this->record?->id;

        return \App\Services\ScheduleAccess::scopeVisible(Schedule::query(), auth()->user())
            ->with(['user', 'schedule_type', 'schedule_users.user'])
            ->when($typeId, fn($query) => $query->where('schedule_type_id', $typeId))
            ->when(!$typeId && !empty($this->filterTypeIds), fn($query) => $query->whereIn('schedule_type_id', $this->filterTypeIds))
            ->when(!empty($this->filterStatus), fn($query) => $query->whereIn('status', $this->filterStatus))
            ->when(!empty($this->filterUserIds), fn($query) => $query->where(function ($q) {
                $q->whereIn('user_id', $this->filterUserIds)
                    ->orWhereHas('schedule_users', fn($su) => $su->whereIn('user_id', $this->filterUserIds));
            }))
            // Overlap, not just "starts inside": includes multi-day schedules that began before the window
            ->where('start', '<', $to)
            ->whereRaw('COALESCE(`end`, `start`) >= ?', [$from])
            ->get()
            ->map(function (Schedule $event) {
                $type = $event->schedule_type;

                if ($this->colorBy === 'type' && $type?->color) {
                    $backgroundColor = $type->color;
                } else {
                    $backgroundColor = 'var(--' . ($event->status?->getColor() ?? 'gray') . '-600)';
                }

                $names = collect([$event->user?->name])
                    ->merge($event->schedule_users->map(fn($su) => $su->user?->name))
                    ->filter()
                    ->unique()
                    ->values();

                // the owner's name, then "+2" for the other participants
                $title = $names->first() ?? __('No user');
                if ($names->count() > 1) {
                    $title .= ' +' . ($names->count() - 1);
                }
                // symbols as \u{...} escapes, so the file's encoding can never garble them
                if ($event->all_day) {
                    $title = "\u{231B} " . $title; // ⌛ the whole day
                }
                // ⚠️ waiting for someone who may go alone (an Experiente) to join
                if (PrimaryScheduleRule::needsSomeoneWhoMayGoAlone($event)) {
                    $title = "\u{26A0}\u{FE0F} " . $title;
                }
                if (!empty($event->description)) {
                    $title .= " \u{1F4AC}"; // 💬 has a note
                }
                // On the central calendar, say which type each event belongs to
                if (!$this->record && $type) {
                    $title .= " \u{00B7} " . $type->name; // · separator
                }

                return [
                    'id'    => $event->id,
                    'title' => $title,
                    'start' => $event->start,
                    'end'   => $event->end,
                    'allDay' => $event->all_day,
                    'backgroundColor' => $backgroundColor,
                    'borderColor'     => $backgroundColor,
                    'description' => $event->description,
                    // a dot of the type's colour before the title (not needed when coloured by type)
                    'typeColor' => $this->colorBy === 'type' ? null : $type?->color,
                ];
            })
            ->toArray();
    }

    public function config(): array
    {
        $allConfig = [
            'height' => 'auto',
            'initialView' => 'timeGridWeek',
            'eventDisplay' => 'block',
            'headerToolbar' => [
                'left' => 'prev,next today',
                'center' => 'title',
                'right' => 'dayGridMonth,timeGridWeek,timeGridDay,listWeek',
            ],
            // the week/day row and the list's label for schedules without hours, as the rest of the panel
            'allDayText' => __('No time'),
            'slotDuration' => '01:00:00',
            'eventTimeFormat' => [
                'hour' => '2-digit',
                'minute' => '2-digit',
                'meridiem' => false,
                'hour12' => false, // Set to false for 24-hour format
            ],
        ];

        // Visible hours (display only): the type's own on its page, otherwise from the earliest
        // to the latest of the active types, so no type is cut off on the central calendar
        $hours = $this->record instanceof ScheduleType
            ? (new ScheduleTypeRules($this->record))->calendarHours()
            : ScheduleTypeRules::calendarHoursFor(ScheduleTypeRules::activeTypes());

        if ($hours['min']) {
            $allConfig['slotMinTime'] = $hours['min'];
        }
        if ($hours['max']) {
            $allConfig['slotMaxTime'] = $hours['max'];
        }
        // seven columns do not fit a phone: it opens on the week's list (the other views stay a tap away)
        if (preg_match('/Mobi/i', (string) request()->userAgent())) {
            $allConfig['initialView'] = 'listWeek';
        }
        if ($this->initialDate) {
            $allConfig['initialDate'] = $this->initialDate;
            $allConfig['initialView'] = 'timeGridDay';
        }
        return $allConfig;
    }

    public function eventDidMount(): string
    {
        return <<<JS
        function({ event, timeText, isStart, isEnd, isMirror, isPast, isFuture, isToday, el, view }){
            const description = event.extendedProps.description;

            // the type's colour as a little dot before the title (the background is the status)
            const typeColor = event.extendedProps.typeColor;
            const title = el.querySelector('.fc-list-event-title a') || el.querySelector('.fc-event-title');
            if (typeColor && title && !title.querySelector('.schedule-type-dot')) {
                const dot = document.createElement('span');
                dot.className = 'schedule-type-dot';
                dot.style.cssText = 'display:inline-block;width:.6rem;height:.6rem;margin-right:.3rem;border-radius:9999px;vertical-align:middle;box-shadow:0 0 0 1.5px rgba(255,255,255,.9)';
                dot.style.backgroundColor = typeColor;
                title.prepend(dot);
            }

            if (description) {
                el.setAttribute("x-tooltip", "tooltip");
                el.setAttribute("x-data", "{ tooltip: " + JSON.stringify(description) + " }");
            }
        }
        JS;
    }

    /**
     * A click opens the edit popup for who may edit the schedule (SchedulePolicy::update: their own,
     * or anyone's with update_any_schedule; once it started only the staff's note and not shown, see ScheduleForm);
     * anyone else who may see it gets its page.
     */
    public function onEventClick(array $info): void
    {
        $schedule = $this->visibleSchedule($info['id'] ?? null);

        if (! $schedule) {
            return;
        }

        if (Gate::allows('update', $schedule)) {
            $this->mountAction('edit', [
                'event' => $schedule->id,
            ]);

            return;
        }

        if (Gate::allows('view', $schedule)) {
            $this->redirect(ScheduleResource::getUrl('infolist', ['record' => $schedule]));
        }
    }

    /** The schedule behind a calendar event (an id, or FullCalendar's event object), if the user sees it. */
    /** The people in the modal's participants list (saved after the schedule), from its raw form data. */
    private static function participantIds(array $rawData): array
    {
        return collect($rawData['schedules'] ?? [])->pluck('user_id')->filter()->all();
    }

    private function visibleSchedule(mixed $event): ?Schedule
    {
        $id = is_array($event) ? ($event['id'] ?? null) : $event;
        $user = auth()->user();

        if (! $id || ! $user) {
            return null;
        }

        return ScheduleAccess::scopeVisible(Schedule::query(), $user)->with('schedule_users')->find($id);
    }
}
