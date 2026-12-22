<?php

namespace App\Filament\Widgets;

use App\Enums\ScheduleStatus;
use App\Filament\Actions\ScheduleDecisions;
use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Services\AgendaSummary;
use App\Services\ScheduleAccess;
use App\Services\ScheduleSlots;
use App\Services\ScheduleTypeScope;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkActionGroup;
use App\Services\PrimaryScheduleRule;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class PendingSchedulesWidget extends TableWidget
{
    protected static ?int $sort = 6;

    protected int | string | array $columnSpan = 'full';

    /** On the dashboard: half the width, the soonest few, and a link to the Approvals page. */
    public bool $compact = false;

    /** How many the compact version shows. */
    private const COMPACT_ROWS = 5;

    public function getColumnSpan(): int | string | array
    {
        return $this->compact ? ['default' => 'full', 'lg' => 1] : $this->columnSpan;
    }

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        // on at least one type; the list shows only the types they manage (ScheduleTypeScope)
        return $user !== null && \App\Services\ScheduleAccess::canApprove($user);
    }

    /**
     * "View" opens the schedule in a modal where it can be approved or rejected with a message.
     * The message is appended to the schedule's internal note (see Schedule::approve/reject).
     */
    private function reviewAction(): Action
    {
        return Action::make('review')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->iconButton()
            ->modalHeading(fn(Schedule $record) => __('Schedule of :name', ['name' => $record->user?->name ?? '-']))
            ->modalWidth('2xl')
            ->schema([
                Grid::make(2)->schema([
                    TextEntry::make('type')
                        ->label(__('Type'))
                        ->state(fn(Schedule $record) => $record->schedule_type?->name),
                    TextEntry::make('owner')
                        ->label(__('Booked by'))
                        ->state(fn(Schedule $record) => $record->user?->name)
                        ->placeholder('-'),
                    TextEntry::make('period_start')
                        ->label(__('Start'))
                        ->state(fn(Schedule $record) => $record->start?->format($record->all_day
                            ? config('app.date_format')
                            : config('app.date_time_format')))
                        ->helperText(fn(Schedule $record) => $record->all_day ? __('No time') : null),
                    TextEntry::make('period_end')
                        ->label(__('End'))
                        ->state(fn(Schedule $record) => $record->end?->format(config('app.date_time_format')))
                        ->placeholder('-'),
                    TextEntry::make('people')
                        ->label(__('Going with'))
                        ->state(fn(Schedule $record) => $record->schedule_users->pluck('user.display_name')->filter()->all())
                        ->badge()
                        ->placeholder('-')
                        ->columnSpanFull(),
                    TextEntry::make('rule')
                        ->label(__('Cannot be approved yet'))
                        ->state(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record))
                        ->visible(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record) !== null)
                        ->color('warning')
                        ->icon('heroicon-m-exclamation-triangle')
                        ->columnSpanFull(),
                    TextEntry::make('details')
                        ->label(__('Description'))
                        ->state(fn(Schedule $record) => $record->description)
                        ->placeholder('-')
                        ->columnSpanFull(),
                    TextEntry::make('history')
                        ->label(__('Internal Note'))
                        ->state(fn(Schedule $record) => $record->internal_note)
                        ->visible(fn(Schedule $record) => filled($record->internal_note))
                        ->extraAttributes(['class' => 'whitespace-pre-line'])
                        ->columnSpanFull(),
                ]),
                Textarea::make('message')
                    ->label(__('Message'))
                    ->helperText(__('Added to the internal note of the schedule.'))
                    ->rows(3)
                    ->maxLength(1000),
                ScheduleDecisions::messageFields()[1], // also post it in the schedule's messages
            ])
            ->modalSubmitActionLabel(__('Approve'))
            ->modalSubmitAction(fn(Action $action) => $action->color('success')->icon('heroicon-o-check'))
            ->extraModalFooterActions(fn(Action $action) => [
                $action->makeModalSubmitAction('reject', ['decision' => 'reject'])
                    ->label(__('Reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger'),
            ])
            ->action(function (Schedule $record, array $data, array $arguments) {
                // as the other decisions: still pending, and of a type they manage (checked again here)
                if (! ScheduleDecisions::canDecide(Filament::auth()->user(), $record->refresh())) {
                    Notification::make()->title(__('This schedule is no longer pending.'))->warning()->send();

                    return;
                }

                $message = $data['message'] ?? null;
                $post = (bool) ($data['post_message'] ?? true);
                $user = Filament::auth()->user();

                if (($arguments['decision'] ?? 'approve') === 'reject') {
                    \App\Services\ScheduleMessages::withDecision($record, $user, $message, $post, fn() => $record->reject($message));
                    Notification::make()->title(__('Schedule rejected'))->success()->send();
                } else {
                    \App\Services\ScheduleMessages::withDecision($record, $user, $message, $post, fn() => $record->approve($message));
                    Notification::make()->title(__('Records approved successfully'))->success()->send();
                }
            });
    }

    public function table(Table $table): Table
    {
        $compact = $this->compact;

        return $table
            ->heading(__('Schedules awaiting approval'))
            ->query(fn(): Builder => \App\Services\ScheduleTypeScope::scope(Schedule::query(), Filament::auth()->user())
                ->with(['user', 'schedule_type', 'schedule_users.user'])
                ->where('status', ScheduleStatus::Pending)
                ->orderBy('start')
                ->when($compact, fn(Builder $query) => $query->limit(self::COMPACT_ROWS)))
            ->defaultSort('start')
            ->headerActions($compact ? [
                Action::make('all')
                    ->label(fn() => __('See all (:count)', ['count' => \App\Services\ScheduleTypeScope::scope(Schedule::query(), Filament::auth()->user())->where('status', ScheduleStatus::Pending)->count()]))
                    ->link()
                    ->url(\App\Filament\Pages\Approvals::getUrl()),
            ] : [])
            ->columns([
                ColorColumn::make('schedule_type.color')
                    ->label(''),
                TextColumn::make('schedule_type.name')
                    ->label(__('Type')),
                TextColumn::make('user.name')
                    ->label(__('Booked by'))
                    ->placeholder('-')
                    // searchable on the name column; "(Inactive)" added for display only
                    ->formatStateUsing(fn($state, Schedule $record) => $record->user?->display_name ?? $state)
                    // primary type: nobody who may go alone is approved at these hours yet
                    ->description(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record) ? __('Cannot be approved yet') : null)
                    ->icon(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record) ? 'heroicon-m-exclamation-triangle' : null)
                    ->iconColor('warning')
                    ->tooltip(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record))
                    ->searchable(),
                TextColumn::make('schedule_users.user.display_name')
                    ->label(__('Going with'))
                    ->badge()
                    ->visible(! $compact)
                    ->placeholder('-'),
                TextColumn::make('start')
                    ->label(__('Start'))
                    ->dateTime(fn(Schedule $record) => $record->all_day
                        ? config('app.date_format')
                        : config('app.date_time_format'))
                    ->description(fn(Schedule $record) => ScheduleAccess::hasStarted($record)
                        ? __('Already started')
                        : ($record->all_day ? __('No time') : null))
                    ->color(fn(Schedule $record) => ScheduleAccess::hasStarted($record) ? 'danger' : null)
                    ->sortable(),
                // types that use slots: how full the slot is
                TextColumn::make('slot')
                    ->label(__('Slot'))
                    ->state(function (Schedule $record) {
                        $slot = ScheduleSlots::summary($record);

                        return $slot ? ($slot['capacity'] ? "{$slot['people']}/{$slot['capacity']}" : (string) $slot['people']) : null;
                    })
                    ->tooltip(fn(Schedule $record) => ScheduleSlots::summary($record)['comment'] ?? null)
                    ->icon('heroicon-m-users')
                    ->visible(fn() => ! $compact && static::managedTypes()->contains('uses_slots', true))
                    ->placeholder('-'),
                TextColumn::make('end')
                    ->label(__('End'))
                    ->dateTime(config('app.date_time_format'))
                    ->visible(! $compact)
                    ->placeholder('-'),
                TextColumn::make('description')
                    ->label(__('Description'))
                    ->limit(40)
                    ->tooltip(fn(Schedule $record) => $record->description)
                    ->visible(! $compact)
                    ->placeholder('-'),
            ])
            ->recordActions([
                $this->reviewAction(),
                ScheduleDecisions::approveAction(),
                ScheduleDecisions::rejectAction(),
            ])
            // the Approvals page: by day with what is already approved on it, a type filter, bulk decisions
            ->groups($compact ? [] : [$this->dayGroup()])
            ->defaultGroup($compact ? null : 'day')
            ->groupingSettingsHidden()
            ->filters($compact ? [] : [
                SelectFilter::make('schedule_type')
                    ->label(__('Type'))
                    ->options(fn() => static::managedTypes()->pluck('name', 'id')->all())
                    ->multiple()
                    ->query(fn(Builder $query, array $data) => $query->when(
                        $data['values'] ?? [],
                        fn(Builder $query, array $ids) => $query->whereIn('schedule_type_id', $ids),
                    )),
            ])
            ->persistFiltersInSession()
            ->toolbarActions($compact ? [] : [
                BulkActionGroup::make([
                    ScheduleDecisions::approveBulkAction(),
                    ScheduleDecisions::rejectBulkAction(),
                ]),
            ])
            ->emptyStateHeading(__('No schedules awaiting approval'))
            ->emptyStateIcon('heroicon-o-check-circle')
            ->paginated($compact ? false : [10, 25, 50]);
    }

    /** One group per day: the date (red once it started) and what is already approved on it. */
    private function dayGroup(): Group
    {
        // the id names the group ('day'); the column is what it orders and groups by
        return Group::make('day')
            ->column('start')
            ->label(__('Day'))
            ->date()
            ->collapsible()
            ->getTitleFromRecordUsing(function (Schedule $record) {
                $day = CarbonImmutable::parse($record->start->toDateString());
                $today = CarbonImmutable::today();
                $label = $day->translatedFormat('l, j M Y');

                if ($day->lt($today)) {
                    return new HtmlString('<span style="color: var(--danger-600)">' . e($label . ' · ' . __('Already started')) . '</span>');
                }

                $prefix = match (true) {
                    $day->isSameDay($today) => __('Today') . ', ',
                    $day->isSameDay($today->addDay()) => __('Tomorrow') . ', ',
                    default => '',
                };

                // Htmlable: a plain string would be parsed as a date again by Group::date()
                return new HtmlString(e($prefix . $label));
            })
            ->getDescriptionFromRecordUsing(fn(Schedule $record) => __(
                'Approved: :schedules schedules · :people people',
                $this->approvedOn($record->start->toDateString()),
            ));
    }

    /** @var array<string, array{schedules: int, people: int}> */
    private array $approvedCache = [];

    /** Approved schedules and people on a day, in the types shown (the filter, else the ones they manage). */
    private function approvedOn(string $date): array
    {
        if (! array_key_exists($date, $this->approvedCache)) {
            $chosen = array_map('intval', $this->getTableFilterState('schedule_type')['values'] ?? []);
            $types = $chosen !== []
                ? $chosen
                : (ScheduleTypeScope::bypasses(Filament::auth()->user()) ? null : static::managedTypes()->pluck('id')->all());

            $this->approvedCache[$date] = AgendaSummary::approvedOn([$date], $types)[$date];
        }

        return $this->approvedCache[$date];
    }

    /** The types the user manages (every type when they bypass). */
    private static function managedTypes(): Collection
    {
        $user = Filament::auth()->user();

        return $user
            ? ScheduleTypeScope::scope(ScheduleType::query(), $user, 'id')->orderBy('name')->get(['id', 'name', 'uses_slots'])
            : collect();
    }
}
