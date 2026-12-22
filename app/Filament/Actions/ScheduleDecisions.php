<?php

namespace App\Filament\Actions;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use App\Services\ScheduleMessages;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Approve / reject from the admin panel's tables (the Approvals page and the Schedules list),
 * one row or the selected ones, always through Schedule::approve / reject (internal note line,
 * notifications, participants) and the same checks as the API:
 * - still pending, and of a type the user manages (ScheduleAccess::canApprove);
 * - approving: the primary type's rule (PrimaryScheduleRule), checked again for each one, in start
 *   order, because approving someone who may go alone can unblock the next.
 * What does not pass is skipped and counted, never half done.
 */
class ScheduleDecisions
{
    /** May decide on this one now. */
    public static function canDecide(?User $user, Schedule $schedule): bool
    {
        return $user !== null
            && $schedule->status === ScheduleStatus::Pending
            && ScheduleAccess::canApprove($user, $schedule);
    }

    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->label(__('Approve'))
            ->icon('heroicon-o-check')
            ->color('success')
            ->iconButton()
            ->requiresConfirmation()
            ->schema(static::messageFields())
            ->visible(fn(Schedule $record) => static::canDecide(Filament::auth()->user(), $record))
            ->action(fn(Schedule $record, array $data) => static::notify(static::approve(collect([$record]), $data['message'] ?? null, (bool) ($data['post_message'] ?? true)), true));
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label(__('Reject'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->iconButton()
            ->requiresConfirmation()
            ->schema(static::messageFields())
            ->visible(fn(Schedule $record) => static::canDecide(Filament::auth()->user(), $record))
            ->action(fn(Schedule $record, array $data) => static::notify(static::reject(collect([$record]), $data['message'] ?? null, (bool) ($data['post_message'] ?? true)), false));
    }

    public static function approveBulkAction(): BulkAction
    {
        return BulkAction::make('approve')
            ->label(__('Approve selected'))
            ->icon('heroicon-o-check')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Only pending schedules of the types you manage are approved; the others are left as they are.'))
            ->schema(static::messageFields())
            ->action(fn(Collection $records, array $data) => static::notify(static::approve($records, $data['message'] ?? null, (bool) ($data['post_message'] ?? true)), true))
            ->deselectRecordsAfterCompletion()
            ->visible(fn() => static::mayDecideSomewhere());
    }

    public static function rejectBulkAction(): BulkAction
    {
        return BulkAction::make('reject')
            ->label(__('Reject selected'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Only pending schedules of the types you manage are rejected; the others are left as they are.'))
            ->schema(static::messageFields())
            ->action(fn(Collection $records, array $data) => static::notify(static::reject($records, $data['message'] ?? null, (bool) ($data['post_message'] ?? true)), false))
            ->deselectRecordsAfterCompletion()
            ->visible(fn() => static::mayDecideSomewhere());
    }

    /**
     * @param  Collection<int, Schedule>  $records
     * @return array{done: int, skipped: int, problems: list<string>}
     */
    public static function approve(Collection $records, ?string $message = null, bool $postMessage = true): array
    {
        $user = Filament::auth()->user();
        $done = 0;
        $left = $records->sortBy('start')->values();

        // again while something got approved: it may be who the blocked ones were waiting for
        do {
            $progress = false;
            $problems = [];
            $blocked = collect();

            foreach ($left as $schedule) {
                $schedule->refresh();
                if (! static::canDecide($user, $schedule)) {
                    continue;
                }

                // checked here, so one blocked schedule does not stop the rest (Schedule::saving would halt)
                $problem = PrimaryScheduleRule::scheduleProblem($schedule);
                if ($problem !== null) {
                    $problems[] = $problem;
                    $blocked->push($schedule);

                    continue;
                }

                ScheduleMessages::withDecision($schedule, $user, $message, $postMessage, fn() => $schedule->approve($message));
                $done++;
                $progress = true;
            }

            $left = $blocked;
        } while ($progress && $left->isNotEmpty());

        return ['done' => $done, 'skipped' => $records->count() - $done, 'problems' => array_values(array_unique($problems))];
    }

    /**
     * @param  Collection<int, Schedule>  $records
     * @return array{done: int, skipped: int, problems: list<string>}
     */
    public static function reject(Collection $records, ?string $message = null, bool $postMessage = true): array
    {
        $user = Filament::auth()->user();
        $done = 0;

        foreach ($records as $schedule) {
            $schedule->refresh();
            if (static::canDecide($user, $schedule)) {
                ScheduleMessages::withDecision($schedule, $user, $message, $postMessage, fn() => $schedule->reject($message));
                $done++;
            }
        }

        return ['done' => $done, 'skipped' => $records->count() - $done, 'problems' => []];
    }

    private static function mayDecideSomewhere(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && ScheduleAccess::canApprove($user);
    }

    /**
     * The optional message of a decision: always added to the internal note, and (ticked by
     * default) posted in the schedule's messages, so its people read it (ScheduleMessages::withDecision).
     *
     * @return array<int, \Filament\Schemas\Components\Component|\Filament\Forms\Components\Field>
     */
    public static function messageFields(): array
    {
        return [
            Textarea::make('message')
                ->label(__('Message'))
                ->helperText(__('Added to the internal note of each schedule.'))
                ->rows(3)
                ->maxLength(1000),
            Checkbox::make('post_message')
                ->label(__('Also post in the schedule\'s messages'))
                ->helperText(__('The people on the schedule read it, and it goes in the notice they get.'))
                ->default(true),
        ];
    }

    /** @param array{done: int, skipped: int, problems: list<string>} $result */
    private static function notify(array $result, bool $approved): void
    {
        $notification = Notification::make()
            ->title($approved
                ? trans_choice('{0} Nothing was approved|{1} 1 schedule approved|[2,*] :count schedules approved', $result['done'], ['count' => $result['done']])
                : trans_choice('{0} Nothing was rejected|{1} 1 schedule rejected|[2,*] :count schedules rejected', $result['done'], ['count' => $result['done']]));

        $body = array_filter([
            $result['skipped'] ? trans_choice('{1} 1 was left as it is.|[2,*] :count were left as they are.', $result['skipped'], ['count' => $result['skipped']]) : null,
            ...$result['problems'],
        ]);

        $notification->body($body ? implode("\n", $body) : null);

        ($result['done'] && ! $result['skipped'] ? $notification->success() : $notification->warning())->send();
    }
}
