<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Notifications\Notification;

/**
 * Filament's panel authentication, plus: a user deactivated while signed in is signed out and
 * sent to the login page with the reason, instead of being left on a bare 403 page (what
 * canAccessPanel() alone does) with no way to sign out. The same for an account without panel
 * access (users.panel_access off: PWA only), e.g. after a Google / Facebook sign-in on the panel.
 */
class AuthenticatePanel extends Authenticate
{
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if ($user && ! $user->status) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            Notification::make()
                ->title(__('Your account is inactive.'))
                ->danger()
                ->persistent()
                ->send();

            $this->unauthenticated($request, $guards);
        }

        if ($user && ! $user->panel_access) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            Notification::make()
                ->title(__('Your account does not have access to the admin panel. Use the app instead.'))
                ->danger()
                ->persistent()
                ->send();

            $this->unauthenticated($request, $guards);
        }

        parent::authenticate($request, $guards);
    }
}
