<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole as ShieldEditRole;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Override;

/**
 * Shield's page, saving only the permissions RoleManagement::allowed lets this person give, and
 * "Can be assigned by" and "Volunteer type" only for a super admin.
 */
class EditRole extends ShieldEditRole
{
    protected static string $resource = RoleResource::class;

    /** @var array<int>|null "Can be assigned by", kept apart: Shield would take it for permissions */
    protected ?array $assignerIds = null;

    /** "Volunteer type", kept apart for the same reason; null: not sent (not a super admin) */
    protected ?bool $volunteerType = null;

    #[Override]
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data[RoleResource::ASSIGNERS] = $this->record->assigners()->pluck('id')->all();

        return parent::mutateFormDataBeforeFill($data);
    }

    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->assignerIds = Arr::pull($data, RoleResource::ASSIGNERS);
        $this->volunteerType = Arr::pull($data, RoleResource::VOLUNTEER_TYPE);

        $data = parent::mutateFormDataBeforeSave($data);

        $chosen = $this->permissions;
        $this->permissions = RoleManagement::allowed(Filament::auth()->user(), $chosen, $data['guard_name'] ?? 'web');

        if ($chosen->count() !== $this->permissions->count()) {
            Notification::make()
                ->title(__('Some permissions were not saved'))
                ->body(__('You can only give permissions you have yourself.'))
                ->warning()
                ->send();
        }

        return $data;
    }

    #[Override]
    protected function afterSave(): void
    {
        parent::afterSave();

        if ($this->assignerIds !== null && RoleAssignment::isSuperAdmin(Filament::auth()->user())) {
            $this->record->setAssigners($this->assignerIds);
        }

        if ($this->volunteerType !== null && RoleAssignment::isSuperAdmin(Filament::auth()->user())) {
            $this->record->markVolunteerType($this->volunteerType);
        }
    }
}
