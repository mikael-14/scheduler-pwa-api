<?php

namespace App\Filament\Resources\ScheduleTypes\RelationManagers;

use App\Filament\Forms\Components\MentionTextarea;
use App\Filament\Resources\ScheduleTypes\Pages\EditScheduleType;
use App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType;
use App\Models\DayMessage;
use App\Models\ScheduleMessage;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\DayBoard;
use App\Services\Mentions;
use App\Services\ScheduleMessages;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The type's day boards (DayMessage): what was written to everyone on its schedules of a day,
 * like the app's board; the board of a past day is its diary. Pins (on top of their days, sent
 * to the people confirmed for them) and day reports ("how did it go") are day messages too.
 * Staff of the type delete any message and pin or unpin any; authors edit or delete their own for
 * a short while. Only for types with a shared day board.
 */
class DayMessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'day_messages';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return in_array($pageClass, [ViewScheduleType::class, EditScheduleType::class], true)
            && $ownerRecord instanceof ScheduleType
            && DayBoard::isEnabled($ownerRecord)
            && $user instanceof User
            && $user->can('view_any_schedule');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Day board');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    private static function actor(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    private function type(): ScheduleType
    {
        /** @var ScheduleType */
        return $this->getOwnerRecord();
    }

    private function bodyField(string $day): MentionTextarea
    {
        $type = $this->type();

        return MentionTextarea::make('body')
            ->label(__('Message'))
            ->required()
            ->rows(4)
            ->maxLength(ScheduleMessage::maxLength())
            ->mentionCandidatesUsing(fn(string $search) => Mentions::candidates(
                $search,
                DayBoard::mayBeMentioned($type, $day),
                array_values(array_unique([...DayBoard::peopleIds($type->id, $day), ...\App\Services\ScheduleTypeScope::managerIds($type->id)])),
                except: self::actor()?->id,
            ))
            ->rule(fn() => function (string $attribute, $value, \Closure $fail) {
                if (ScheduleMessages::clean((string) $value) === '') {
                    $fail(__('Write a message.'));
                }
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn(Builder $query) => $query->withTrashed()->with('user'))
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->filters([
                Filter::make('day')
                    ->schema([
                        DatePicker::make('day')->label(__('Day'))->native(false)->displayFormat(config('app.date_format')),
                    ])
                    ->query(fn(Builder $query, array $data) => $query->when($data['day'] ?? null, fn(Builder $q, $day) => $q->whereDate('date', $day))),
                SelectFilter::make('what')
                    ->label(__('Kind'))
                    ->options([
                        'pinned' => __('Pinned'),
                        'report' => __('Day reports'),
                    ])
                    ->query(fn(Builder $query, array $data) => match ($data['value'] ?? null) {
                        'pinned' => $query->whereNotNull('pinned_until'),
                        'report' => $query->where('kind', DayMessage::KIND_REPORT),
                        default => $query,
                    }),
            ])
            ->columns([
                TextColumn::make('date')
                    ->label(__('Day'))
                    ->date(config('app.date_format'))
                    ->sortable(),
                TextColumn::make('user.display_name')
                    ->label(__('Author'))
                    ->placeholder('-'),
                TextColumn::make('kind')
                    ->label(__('Kind'))
                    ->badge()
                    ->state(fn(DayMessage $record) => match (true) {
                        $record->trashed() => null,
                        $record->isReport() => __('Day report'),
                        $record->isPinned() => $record->pinned_until->isSameDay($record->date)
                            ? __('Pinned')
                            : __('Pinned until :date', ['date' => $record->pinned_until->format(config('app.date_format'))]),
                        default => null,
                    })
                    ->color(fn(DayMessage $record) => $record->isReport() ? 'info' : 'warning')
                    ->placeholder('-'),
                TextColumn::make('body')
                    ->label(__('Message'))
                    ->wrap()
                    ->formatStateUsing(fn(DayMessage $record, $state) => $record->trashed() ? __('Message deleted') : Mentions::html($state))
                    ->html()
                    ->color(fn(DayMessage $record) => $record->trashed() ? 'gray' : null)
                    ->description(fn(DayMessage $record) => ! $record->trashed() && $record->edited_at ? __('Edited') : null),
                TextColumn::make('created_at')
                    ->label(__('Posted at'))
                    ->dateTime(config('app.date_time_format'))
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('postDayMessage')
                    ->label(__('Write to a day'))
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->schema(fn() => [
                        DatePicker::make('date')
                            ->label(__('Day'))
                            ->native(false)
                            ->displayFormat(config('app.date_format'))
                            ->default(DayBoard::today())
                            ->required(),
                        $this->bodyField(DayBoard::today()),
                        Toggle::make('pinned')
                            ->label(__('Pin it'))
                            ->helperText(__('On top of that day, and sent to whoever is confirmed for it, also later.'))
                            ->live()
                            ->disabled(fn($get) => (bool) $get('report')),
                        Toggle::make('report')
                            ->label(__('Day report'))
                            ->helperText(__('How the day went: everyone who reads the day board is told.'))
                            ->live()
                            ->disabled(fn($get) => (bool) $get('pinned')),
                    ])
                    ->modalSubmitActionLabel(__('Send'))
                    ->visible(fn() => self::actor() && DayBoard::canView(self::actor(), $this->type(), DayBoard::today()))
                    ->action(function (array $data) {
                        $actor = self::actor();
                        $day = \Carbon\Carbon::parse($data['date'])->toDateString();
                        abort_unless($actor && DayBoard::canView($actor, $this->type(), $day), 403);
                        $pinned = (bool) ($data['pinned'] ?? false);
                        if ($pinned && ($problem = DayBoard::pinProblem($day, $day))) {
                            Notification::make()->title($problem)->danger()->send();

                            return;
                        }
                        DayBoard::postMessage($this->type(), $day, $actor, $data['body'], $pinned, (bool) ($data['report'] ?? false));
                        Notification::make()->title(__('Message posted'))->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('editDayMessage')
                    ->label(__('Edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema(fn(DayMessage $record) => [$this->bodyField($record->date->toDateString())])
                    ->fillForm(fn(DayMessage $record) => ['body' => $record->body])
                    ->visible(fn(DayMessage $record) => self::actor() && $record->canEdit(self::actor()))
                    ->action(function (DayMessage $record, array $data) {
                        if (! (self::actor() && $record->canEdit(self::actor()))) {
                            Notification::make()->title(__('This message can no longer be edited.'))->danger()->send();

                            return;
                        }
                        $record->setRelation('schedule_type', $this->type());
                        DayBoard::editMessage($record, $data['body'], self::actor());
                        Notification::make()->title(__('Message updated'))->success()->send();
                    }),
                Action::make('pinDayMessage')
                    ->label(fn(DayMessage $record) => $record->isPinned() ? __('Pinned until') : __('Pin'))
                    ->icon(Heroicon::OutlinedMapPin)
                    ->color('warning')
                    ->schema(fn(DayMessage $record) => [
                        DatePicker::make('pinned_until')
                            ->label(__('On top until'))
                            ->native(false)
                            ->displayFormat(config('app.date_format'))
                            ->minDate(max($record->date->toDateString(), DayBoard::today()))
                            ->maxDate($record->date->copy()->addDays(DayBoard::pinMaxDays() - 1))
                            ->helperText(__('Empty: not pinned.')),
                    ])
                    ->fillForm(fn(DayMessage $record) => ['pinned_until' => $record->pinned_until?->toDateString() ?? max($record->date->toDateString(), DayBoard::today())])
                    ->visible(fn(DayMessage $record) => self::actor() && $record->canPin(self::actor()))
                    ->action(function (DayMessage $record, array $data) {
                        $until = filled($data['pinned_until'] ?? null) ? \Carbon\Carbon::parse($data['pinned_until'])->toDateString() : null;
                        if (! (self::actor() && $record->canPin(self::actor()))) {
                            return;
                        }
                        if ($until !== null && ($problem = DayBoard::pinProblem($record->date->toDateString(), $until))) {
                            Notification::make()->title($problem)->danger()->send();

                            return;
                        }
                        $record->setRelation('schedule_type', $this->type());
                        DayBoard::pin($record, $until);
                        Notification::make()->title($until ? __('Message pinned') : __('Message unpinned'))->success()->send();
                    }),
                Action::make('deleteDayMessage')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete message'))
                    ->modalDescription(__('The message is removed for everyone. The thread shows that a message was deleted.'))
                    ->visible(fn(DayMessage $record) => self::actor() && $record->canDelete(self::actor()))
                    ->action(function (DayMessage $record) {
                        if (! (self::actor() && $record->canDelete(self::actor()))) {
                            Notification::make()->title(__('This message can no longer be deleted.'))->danger()->send();

                            return;
                        }
                        $record->delete();
                        Notification::make()->title(__('Message deleted'))->success()->send();
                    }),
            ]);
    }
}
