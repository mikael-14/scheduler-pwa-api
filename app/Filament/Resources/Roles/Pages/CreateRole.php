<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole as ShieldCreateRole;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Override;

/** Shield's page, saving only the permissions RoleManagement::allowed lets this person give. */
class CreateRole extends ShieldCreateRole
{
    protected static string $resource = RoleResource::class;

    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // not a permission: Shield would take every field it does not know for one
        $assignable = Arr::pull($data, 'assignable');

        $data = parent::mutateFormDataBeforeCreate($data);

        if ($assignable !== null && RoleAssignment::isSuperAdmin(Filament::auth()->user())) {
            $data['assignable'] = (bool) $assignable;
        }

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
}
