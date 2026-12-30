<?php

namespace App\Filament\Resources\ScheduleTypes\RelationManagers;

use App\Filament\Forms\Components\MentionTextarea;
use App\Filament\Resources\ScheduleTypes\Pages\EditScheduleType;
use App\Filament\Resources\ScheduleTypes\Pages\ViewScheduleType;
use App\Models\DayNotice;
use App\Models\ScheduleMessage;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\DayBoard;
use App\Services\Mentions;
use App\Services\ScheduleMessages;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The type's notices (DayNotice) for the people going on given days, like in the app: anyone
 * who sees the shared agenda leaves one (the next day by default); its author edits it, staff of
 * the type delete any. Only for types with a shared day board.
 */
class DayNoticesRelationManager extends RelationManager
{
    protected static string $relationship = 'day_notices';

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
        return __('Notices');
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

    /** @return list<\Filament\Schemas\Components\Component> */
    private function noticeFields(?DayNotice $editing = null): array
    {
        $type = $this->type();
        $today = DayBoard::today();
        // a notice that already started keeps its first day
        $minDate = $editing && $editing->date->toDateString() < $today ? $editing->date->toDateString() : $today;

        return [
            Grid::make(2)->schema([
                DatePicker::make('date')
                    ->label(__('For'))
                    ->native(false)
                    ->displayFormat(config('app.date_format'))
                    // most notices are for the people going the next day
                    ->default(now(config('app.timezone'))->addDay()->toDateString())
                    ->minDate($minDate)
                    ->required(),
                DatePicker::make('until_date')
                    ->label(__('Until (optional)'))
                    ->native(false)
                    ->displayFormat(config('app.date_format'))
                    ->afterOrEqual('date')
                    ->rule(fn($get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                        if ($value && $get('date')
                            && \Carbon\Carbon::parse($get('date'))->diffInDays(\Carbon\Carbon::parse($value)) + 1 > DayBoard::noticeMaxDays()) {
                            $fail(__('A notice can last at most :days days.', ['days' => DayBoard::noticeMaxDays()]));
                        }
                    }),
            ]),
            MentionTextarea::make('body')
                ->label(__('Notice'))
                ->required()
                ->rows(4)
                ->maxLength(ScheduleMessage::maxLength())
                ->mentionCandidatesUsing(fn(string $search) => Mentions::candidates(
                    $search,
                    DayBoard::mayBeMentioned($type, $today),
                    \App\Services\ScheduleTypeScope::managerIds($type->id),
                    except: self::actor()?->id,
                ))
                ->rule(fn() => function (string $attribute, $value, \Closure $fail) {
                    if (ScheduleMessages::clean((string) $value) === '') {
                        $fail(__('Write a message.'));
                    }
                }),
        ];
    }

    private static function day(mixed $value): string
    {
        return \Carbon\Carbon::parse($value)->toDateString();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn(Builder $query) => $query->with(['user', 'receipts.user']))
            ->defaultSort('date', 'desc')
            ->paginated([25, 50, 100])
            ->filters([
                TernaryFilter::make('current')
                    ->label(__('Current'))
                    ->trueLabel(__('From today on'))
                    ->falseLabel(__('Past'))
                    ->default(true)
                    ->queries(
                        true: fn(Builder $query) => $query->whereDate('until_date', '>=', DayBoard::today()),
                        false: fn(Builder $query) => $query->whereDate('until_date', '<', DayBoard::today()),
                    ),
            ])
            ->columns([
                TextColumn::make('date')
                    ->label(__('For'))
                    ->state(fn(DayNotice $record) => DayBoard::rangeLabel($record))
                    ->sortable(),
                TextColumn::make('user.display_name')
                    ->label(__('Author'))
                    ->placeholder('-'),
                TextColumn::make('body')
                    ->label(__('Notice'))
                    ->wrap()
                    ->formatStateUsing(fn($state) => Mentions::html($state))
                    ->html()
                    ->description(fn(DayNotice $record) => $record->edited_at ? __('Edited') : null),
                TextColumn::make('seen')
                    ->label(__('Seen by'))
                    ->state(fn(DayNotice $record) => $record->receipts->whereNotNull('seen_at')->map(fn($receipt) => $receipt->user?->name)->filter()->implode(', '))
                    ->placeholder('-')
                    ->wrap(),
            ])
            ->headerActions([
                Action::make('leaveNotice')
                    ->label(__('Leave a notice'))
                    ->icon(Heroicon::OutlinedMegaphone)
                    ->schema(fn() => $this->noticeFields())
                    ->modalSubmitActionLabel(__('Leave the notice'))
                    ->visible(fn() => self::actor() && DayBoard::canView(self::actor(), $this->type(), DayBoard::today()))
                    ->action(function (array $data) {
                        $actor = self::actor();
                        abort_unless($actor && DayBoard::canView($actor, $this->type(), DayBoard::today()), 403);
                        $date = self::day($data['date']);
                        DayBoard::postNotice($this->type(), $actor, $date, filled($data['until_date'] ?? null) ? self::day($data['until_date']) : null, $data['body']);
                        Notification::make()->title(__('Notice left'))->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('editNotice')
                    ->label(__('Edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema(fn(DayNotice $record) => $this->noticeFields($record))
                    ->fillForm(fn(DayNotice $record) => [
                        'date' => $record->date->toDateString(),
                        'until_date' => $record->until_date->toDateString() === $record->date->toDateString() ? null : $record->until_date->toDateString(),
                        'body' => $record->body,
                    ])
                    ->visible(fn(DayNotice $record) => self::actor() && $record->canEdit(self::actor()))
                    ->action(function (DayNotice $record, array $data) {
                        $actor = self::actor();
                        abort_unless($actor && $record->canEdit($actor), 403);
                        $record->setRelation('schedule_type', $this->type());
                        DayBoard::editNotice($record, $actor, self::day($data['date']), filled($data['until_date'] ?? null) ? self::day($data['until_date']) : null, $data['body']);
                        Notification::make()->title(__('Notice updated'))->success()->send();
                    }),
                Action::make('deleteNotice')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete notice'))
                    ->modalDescription(__('The notice no longer shows to anyone.'))
                    ->visible(fn(DayNotice $record) => self::actor() && $record->canDelete(self::actor()))
                    ->action(function (DayNotice $record) {
                        abort_unless(self::actor() && $record->canDelete(self::actor()), 403);
                        $record->delete();
                        Notification::make()->title(__('Notice deleted'))->success()->send();
                    }),
            ]);
    }
}
