<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Confirm your new email", sent to the new address when an account with a confirmed email asks
 * to change it in the PWA. The account keeps its current email until this link is opened
 * (EmailVerificationController), so nobody can put an address they do not own on an account.
 * Not queued on purpose: the person is waiting for it right now.
 */
class PwaConfirmEmailChange extends Notification
{
    public function __construct(
        private readonly User $user,
        private readonly string $newEmail,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Confirm your new email address'))
            ->greeting(__('Hello :name,', ['name' => $this->user->name]))
            ->line(__('Please confirm that this email address belongs to you. Your account will use it once you do.'))
            ->action(__('Confirm email'), PwaVerifyEmail::urlFor($this->user, $this->newEmail))
            ->line(__('This link expires in :count minutes.', ['count' => (int) config('auth.verification.expire', 60)]))
            ->line(__('If you did not ask for this, you can ignore this email: nothing changes.'));
    }
}
