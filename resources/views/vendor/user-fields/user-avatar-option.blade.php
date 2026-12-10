{{-- Overrides zvizvi/user-fields: the same avatar + name, plus an "Inactive" badge for deactivated or rejected accounts (User::isInactive) --}}
<div class="flex items-center gap-2">
    @if($user)
        <x-filament-panels::avatar.user :user="$user" size="sm" />
        <span class="text-sm font-medium">{{ filament()->getUserName($user) }}</span>
        @if($user instanceof \App\Models\User && $user->isInactive())
            <x-filament::badge color="gray" size="sm">{{ __('Inactive') }}</x-filament::badge>
        @endif
    @endif
</div>
