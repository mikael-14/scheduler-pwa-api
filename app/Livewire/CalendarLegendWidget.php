<?php

namespace App\Livewire;

use App\Enums\ScheduleStatus;
use App\Models\ScheduleType;
use App\Models\User;
use Filament\Forms\Components\ToggleButtons;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions; // Add this
use Filament\Actions\Contracts\HasActions;         // Add this
use Filament\Widgets\Widget;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;

class CalendarLegendWidget extends Widget implements HasForms, HasActions
{
    use InteractsWithForms;
    use InteractsWithActions; // Use the trait

    protected string $view = 'livewire.calendar-legend-widget';

    public ?array $data = [];

    // Type filter and "color by" toggle only make sense on the central calendar
    public bool $showTypeFilter = false;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Flex::make([
                    Select::make('schedule_type_id')
                        ->label(__('Type'))
                        ->multiple()
                        ->options(ScheduleType::orderBy('name')->pluck('name', 'id'))
                        ->preload()
                        ->placeholder(__('All Types'))
                        ->visible(fn() => $this->showTypeFilter)
                        ->columnSpan(2),
                    Select::make('status')
                        ->multiple() // Enable multiple selection
                        ->options(ScheduleStatus::class)
                        ->preload()
                        ->placeholder(__('All Statuses'))
                        ->columnSpan(2),
                    Select::make('user_id')
                        ->label(__('Users'))
                        ->searchable()
                        ->multiple() // Enable multiple selection
                        ->options(User::pluck('name', 'id'))
                        ->searchable()
                        ->placeholder(__('All Users'))
                        ->columnSpan(2),
                    ToggleButtons::make('color_by')
                        ->label(__('Color by'))
                        ->options(['status' => __('Status'), 'type' => __('Type')])
                        ->default('status')
                        ->inline()
                        ->live()
                        ->afterStateUpdated(fn() => $this->submit())
                        ->visible(fn() => $this->showTypeFilter),
                    ActionGroup::make([
                        Action::make('apply')
                            ->label(__('Apply Filters'))
                            ->color('primary')
                            ->icon('heroicon-m-funnel')
                            ->action(fn() => $this->submit()),
                        Action::make('clear')
                            ->label(__('Clear'))
                            ->icon('heroicon-m-x-mark')
                            ->color('gray')
                            ->action(function () {
                                $this->form->fill();
                                $this->submit();
                            }),
                    ])->buttonGroup(),
                ])
                    // one under the other until there is room for all of them in a row
                    ->from('xl')
                    ->extraAttributes(['class' => 'fi-vertical-align-end']),
            ])->statePath('data');
    }

    public function clearFilters(): void
    {
        $this->form->fill();
        $this->submit();
    }

    public function submit(): void
    {
        // Don't forget to define the submit method so the Action can call it!
        $this->dispatch(
            'filterCalendar',
            status: $this->data['status'] ?? [],
            userIds: $this->data['user_id'] ?? [],
            typeIds: $this->data['schedule_type_id'] ?? [],
            colorBy: $this->data['color_by'] ?? 'status'
        );
    }
    // If you want the widget to span the full width
    protected int | string | array $columnSpan = 'full';

    public function getViewData(): array
    {

        return [
            'types' => $this->showTypeFilter
                ? ScheduleType::orderBy('name')->get(['name', 'color'])
                : collect(),
            'items' => collect(ScheduleStatus::cases())->map(fn($status) => [
                'label' => $status->getLabel(),
                'color' => $status->getColor(), //var(--danger-400)
            ]),
        ];
    }
}
