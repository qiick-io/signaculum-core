<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Notifies the previous address without disclosing the account's new address. */
final class AccountEmailChangedNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your sign-in email changed'))
            ->line(__('The email address on your account changed.'))
            ->line(__('If you did not make this change, contact your instance administrator.'));
    }
}
