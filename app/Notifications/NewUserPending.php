<?php

namespace App\Notifications;

use App\Models\User;

/**
 * Sent to the people who can approve accounts when a new one is waiting for them
 * (App\Services\UserApprovers). It opens the person's page in the PWA, where they decide.
 */
class NewUserPending extends AppNotification
{
    public function __construct(private readonly User $user)
    {
    }

    /** Can wait for the email summary (see AppNotification::digestible). */
    protected function digestible(): bool
    {
        return true;
    }

    protected function title(): string
    {
        return __('New user awaiting approval');
    }

    protected function body(): string
    {
        return $this->user->name . ' · ' . $this->user->email;
    }

    protected function status(): string
    {
        return 'warning';
    }

    protected function path(): string
    {
        return '/users/' . $this->user->id;
    }

    protected function url(): ?string
    {
        return $this->pwaUrl($this->path());
    }
}
