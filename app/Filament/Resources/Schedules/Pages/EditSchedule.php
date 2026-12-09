<?php

namespace App\Filament\Resources\Schedules\Pages;

use App\Filament\Resources\Schedules\ScheduleResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSchedule extends EditRecord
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

    /** On a type with slots the hours are not in the form: the picked slot's times. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return \App\Services\ScheduleSlots::withSlotTimes($data);
    }

    /** The participants in the form are saved after the schedule; the primary rule counts them already. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return PrimaryScheduleRule::withCompanions(
            collect($this->data['schedules'] ?? [])->pluck('user_id')->all(),
            fn() => parent::handleRecordUpdate($record, $data)
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
