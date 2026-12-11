<?php

namespace App\Filament\Resources\Schedules\Pages;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Models\Schedule;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use App\Services\ScheduleParticipation;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewSchedule extends ViewRecord
{
    protected static string $resource = ScheduleResource::class;

    /** The page sends the record's columns to the browser: the internal note only to staff. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (! ScheduleAccess::seesInternalNote(Filament::auth()->user(), $this->getRecord())) {
            unset($data['internal_note']);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        $canDecide = fn(Schedule $record): bool => $record->status === ScheduleStatus::Pending
            && ScheduleAccess::canApprove(Filament::auth()->user(), $record);

        return [
            // Schedule::approve / reject: participants follow, and the primary rule is checked
            Action::make('approve')
                ->label(__('Approve'))
                ->icon('heroicon-o-check')
                ->requiresConfirmation()
                ->modalDescription(fn(Schedule $record) => PrimaryScheduleRule::scheduleProblem($record))
                ->color('success')
                ->action(function (Schedule $record) {
                    $record->approve();
                    Notification::make()->title(__('Records approved successfully'))->success()->send();
                })
                ->visible($canDecide),
            Action::make('reject')
                ->label(__('Reject'))
                ->icon('heroicon-o-x-circle')
                ->requiresConfirmation()
                ->color('danger')
                ->action(function (Schedule $record) {
                    $record->reject();
                    Notification::make()->title(__('Schedule rejected'))->success()->send();
                })
                ->visible($canDecide),
            // as the PWA: its creator (or update_any / update_status_schedule) cancels it before it
            // starts, without having to open the edit form; Schedule::saving checks it again
            Action::make('cancelSchedule')
                ->label(__('Cancel schedule'))
                ->icon('heroicon-o-minus-circle')
                ->color('danger')
                ->outlined()
                ->requiresConfirmation()
                ->modalDescription(__('The schedule and its participants are cancelled.'))
                ->action(function (Schedule $record) {
                    $record->update(['status' => ScheduleStatus::Cancelled]);
                    Notification::make()->title(__('Schedule cancelled'))->success()->send();
                })
                ->visible(fn(Schedule $record) => in_array($record->status, [ScheduleStatus::Pending, ScheduleStatus::Approved], true)
                    && ! ScheduleAccess::hasStarted($record)
                    && ScheduleAccess::mayChangeStatus(Filament::auth()->user(), $record, $record->status, ScheduleStatus::Cancelled)),
            // update_status_schedule, once it started: its owner did not come (as POST /{id}/not-shown)
            Action::make('notShown')
                ->label(__('Did not show'))
                ->icon('heroicon-o-eye-slash')
                ->color('info')
                ->requiresConfirmation()
                ->schema([
                    \Filament\Forms\Components\Textarea::make('message')
                        ->label(__('Message'))
                        ->helperText(__('Added to the internal note of the schedule.'))
                        ->rows(3)
                        ->maxLength(1000),
                ])
                ->action(function (Schedule $record, array $data) {
                    $record->markNotShown($data['message'] ?? null);
                    Notification::make()->title(__('Marked as not shown'))->success()->send();
                })
                ->visible(fn(Schedule $record) => ScheduleAccess::canMarkNotShown(Filament::auth()->user(), $record)),
            // the owner (or update_status_schedule), once it started: one of its approved participants
            // did not come (as POST /{id}/participants/{userId}/not-shown), without the edit form
            Action::make('participantNotShown')
                ->label(__('Participant did not show'))
                ->icon('heroicon-o-eye-slash')
                ->color('gray')
                ->schema([
                    \Filament\Forms\Components\Select::make('participant')
                        ->label(__('Participant'))
                        ->options(fn(Schedule $record) => static::markableParticipants($record)
                            ->mapWithKeys(fn($participant) => [$participant->id => $participant->user?->name ?? '-'])
                            ->all())
                        ->required(),
                ])
                ->action(function (Schedule $record, array $data) {
                    $participant = static::markableParticipants($record)->firstWhere('id', (int) $data['participant']);
                    // checked again: it may have changed since the list was shown
                    abort_unless($participant !== null, 403);

                    $participant->update(['status' => ScheduleStatus::NotShown]);
                    $record->load('schedule_users');
                    Notification::make()->title(__('Marked as not shown'))->success()->send();
                })
                ->visible(fn(Schedule $record) => static::markableParticipants($record)->isNotEmpty()),
            Action::make('join')
                // after cancelling: joining again (before it starts)
                ->label(fn(Schedule $record) => ScheduleAccess::cancelledParticipation(Filament::auth()->user(), $record)
                    ? __('Join again')
                    : __('Join'))
                ->icon('heroicon-o-user-plus')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('You are going to take part in this schedule. Please do not arrive before the scheduled time.'))
                ->action(function (Schedule $record) {
                    try {
                        ScheduleParticipation::join(Filament::auth()->user(), $record);
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        // the last place was taken meanwhile (ScheduleParticipation::join)
                        Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();

                        return;
                    }
                    $record->load(['schedule_users', 'cancelled_schedule_users']);
                    Notification::make()->title(__('You joined this schedule'))
                        ->body(__('Please do not arrive before the scheduled time.'))
                        ->success()->send();
                })
                ->visible(fn(Schedule $record) => ScheduleAccess::canJoin(Filament::auth()->user(), $record)),
            // cancels the participation: they stay on the schedule as cancelled and can join again
            Action::make('leave')
                ->label(__('Cancel attendance'))
                ->icon('heroicon-o-user-minus')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('You are going to cancel your attendance. If you change your mind, you can join again until it starts.'))
                ->action(function (Schedule $record) {
                    ScheduleParticipation::leave(Filament::auth()->user(), $record);
                    $record->load(['schedule_users', 'cancelled_schedule_users']);
                    Notification::make()->title(__('Your attendance was cancelled'))
                        ->body(__('You can join again until it starts.'))
                        ->success()->send();
                })
                ->visible(fn(Schedule $record) => ScheduleAccess::canLeave(Filament::auth()->user(), $record)),
            EditAction::make(),
        ];
    }

    /** The participants the user may mark as not shown now (ScheduleAccess::canMarkParticipantNotShown). */
    private static function markableParticipants(Schedule $record): \Illuminate\Support\Collection
    {
        $user = Filament::auth()->user();

        return $user
            ? $record->schedule_users()->with('user:id,name')->get()
                ->filter(fn($participant) => ScheduleAccess::canMarkParticipantNotShown($user, $record, $participant))
                ->values()
            : collect();
    }
}
