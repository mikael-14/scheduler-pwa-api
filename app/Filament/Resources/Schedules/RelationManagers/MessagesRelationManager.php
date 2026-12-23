<?php

namespace App\Filament\Resources\Schedules\RelationManagers;

use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Resources\Schedules\Pages\ViewSchedule;
use App\Models\Schedule;
use App\Models\ScheduleMessage;
use App\Models\User;
use App\Services\ScheduleAccess;
use App\Services\ScheduleMessages;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The schedule's message thread (ScheduleMessage): read and written by whoever can see the
 * schedule, like in the app. Staff of its type delete any message; authors edit or delete their
 * own for a short while after posting.
 */
class MessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'messages';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return in_array($pageClass, [ViewSchedule::class, EditSchedule::class], true)
            && $ownerRecord instanceof Schedule
            && $user instanceof User
            && ScheduleAccess::canView($user, $ownerRecord);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Messages');
    }

    /** Posting and deleting also work on the View page. */
    public function isReadOnly(): bool
    {
        return false;
    }

    private static function actor(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    private static function bodyField(): Textarea
    {
        return Textarea::make('body')
            ->label(__('Message'))
            ->required()
            ->rows(4)
            ->maxLength(ScheduleMessage::maxLength())
            ->rule(fn() => function (string $attribute, $value, \Closure $fail) {
                if (ScheduleMessages::clean((string) $value) === '') {
                    $fail(__('Write a message.'));
                }
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn($query) => $query->withTrashed()->with('user'))
            ->defaultSort('created_at', 'asc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('user.display_name')
                    ->label(__('Author'))
                    ->placeholder('-'),
                // posted with a decision (approved, cancelled, left...): which one
                TextColumn::make('kind')
                    ->label(__('Decision'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn(ScheduleMessage $record) => $record->trashed() ? null : $record->kindLabel())
                    ->placeholder('-'),
                TextColumn::make('body')
                    ->label(__('Message'))
                    ->wrap()
                    ->formatStateUsing(fn(ScheduleMessage $record, $state) => $record->trashed() ? __('Message deleted') : $state)
                    // a decision without a message: only its Decision column says something
                    ->placeholder(__('No message'))
                    ->color(fn(ScheduleMessage $record) => $record->trashed() ? 'gray' : null)
                    ->description(fn(ScheduleMessage $record) => ! $record->trashed() && $record->edited_at ? __('Edited') : null),
                TextColumn::make('created_at')
                    ->label(__('Posted at'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('postMessage')
                    ->label(__('Write a message'))
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->schema([self::bodyField()])
                    ->modalSubmitActionLabel(__('Send'))
                    ->visible(fn() => self::actor() && ScheduleAccess::canView(self::actor(), $this->getOwnerRecord()))
                    ->action(function (array $data) {
                        $actor = self::actor();
                        abort_unless($actor && ScheduleAccess::canView($actor, $this->getOwnerRecord()), 403);
                        ScheduleMessages::post($this->getOwnerRecord(), $actor, $data['body']);
                        Notification::make()->title(__('Message posted'))->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('editMessage')
                    ->label(__('Edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema([self::bodyField()])
                    ->fillForm(fn(ScheduleMessage $record) => ['body' => $record->body])
                    ->visible(fn(ScheduleMessage $record) => self::actor() && $record->canEdit(self::actor()))
                    ->action(function (ScheduleMessage $record, array $data) {
                        if (! (self::actor() && $record->canEdit(self::actor()))) {
                            Notification::make()->title(__('This message can no longer be edited.'))->danger()->send();

                            return;
                        }
                        ScheduleMessages::edit($record, $data['body']);
                        Notification::make()->title(__('Message updated'))->success()->send();
                    }),
                Action::make('deleteMessage')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete message'))
                    ->modalDescription(__('The message is removed for everyone. The thread shows that a message was deleted.'))
                    ->visible(fn(ScheduleMessage $record) => self::actor() && $record->canDelete(self::actor()))
                    ->action(function (ScheduleMessage $record) {
                        if (! (self::actor() && $record->canDelete(self::actor()))) {
                            Notification::make()->title(__('This message can no longer be deleted.'))->danger()->send();

                            return;
                        }
                        ScheduleMessages::delete($record);
                        Notification::make()->title(__('Message deleted'))->success()->send();
                    }),
            ]);
    }
}
