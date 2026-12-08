<?php

namespace App\Filament\Resources\Audits;

use App\Filament\Resources\Audits\Pages\ListAudits;
use App\Filament\Columns\AuditContextColumn;
use App\Filament\Columns\AuditTagsColumn;
use App\Filament\Resources\Audits\Pages\ViewAudit;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Tapp\FilamentAuditing\Filament\Actions\RestoreAuditAction;
use Tapp\FilamentAuditing\Filament\Resources\Audits\AuditResource as BaseAuditResource;
use Tapp\FilamentAuditing\Filament\Resources\Audits\Schemas\AuditFilters;
use Tapp\FilamentAuditing\Models\Audit;

/**
 * The package resource with translated labels. Its navigation group and label cannot be set
 * through the package's static setters (they are shared by every resource), and the package
 * hard-codes English, so they are overridden here and registered in config/filament-auditing.php.
 */
class AuditResource extends BaseAuditResource
{
    public static function getNavigationGroup(): ?string
    {
        return __('Administration');
    }

    public static function getNavigationLabel(): string
    {
        return __('Audits');
    }

    public static function getModelLabel(): string
    {
        return __('Audit');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Audits');
    }

    /**
     * A compact list instead of the package's table, which prints every old and new value in the
     * row (a role's whole permission list runs off the screen). The row shows which fields changed;
     * the values themselves are on the View page.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn(Builder $query) => $query->with(['user', 'auditable']))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(trans('filament-auditing::filament-auditing.table.empty_state_heading'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('Date'))
                    ->since()
                    ->dateTimeTooltip(config('app.date_time_format'))
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label(__('Action By'))
                    ->placeholder(__('System'))
                    ->searchable(),
                TextColumn::make('event')
                    ->label(__('Event'))
                    ->badge()
                    ->color(fn(string $state): string => self::eventColor($state)),
                AuditContextColumn::make('audit_context')
                    ->label(__('Resource'))
                    ->wrap(),
                TextColumn::make('changes')
                    ->label(__('Changes'))
                    ->state(fn(Audit $record): array => self::changedFields($record))
                    ->badge()
                    ->color('gray')
                    ->limitList(4)
                    ->expandableLimitedList()
                    ->placeholder('—'),
                AuditTagsColumn::make()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label(__('Event'))
                    ->options(fn(): array => Audit::query()->distinct()->orderBy('event')->pluck('event', 'event')->all()),
                SelectFilter::make('auditable_type')
                    ->label(__('Resource'))
                    ->options(fn(): array => Audit::query()->distinct()->pluck('auditable_type')
                        ->mapWithKeys(fn(string $type) => [$type => class_basename($type)])
                        ->sort()
                        ->all()),
                ...AuditFilters::configure(),
            ])
            ->recordActions([
                ViewAction::make(),
                RestoreAuditAction::make('restore'),
            ]);
    }

    private static function eventColor(string $state): string
    {
        return match ($state) {
            'created' => 'success',
            'updated', 'roles', 'permissions', 'assigners' => 'warning',
            'deleted' => 'danger',
            'restored' => 'info',
            default => 'gray',
        };
    }

    /**
     * The names of the fields this audit changed, readable and translated: "schedule_type_id" →
     * "Schedule Type" → "Tipo de agendamento" (lang/pt.json has every audited field).
     */
    private static function changedFields(Audit $record): array
    {
        return collect(array_keys((array) $record->old_values))
            ->merge(array_keys((array) $record->new_values))
            ->unique()
            ->map(fn(string $field) => __(Str::headline(preg_replace('/_id$/', '', $field))))
            ->values()
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAudits::route('/'),
            'view' => ViewAudit::route('/{record}'),
        ];
    }
}
