<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\ActivityEventEnum;
use App\Services\SettingsRepositoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Queued security alert to the account owner when a second factor is enrolled, confirmed,
 * removed or its recovery codes are regenerated (#168).
 *
 * The mail describes the kind of change. Authenticators and recovery secrets stay
 * in the user's Security settings.
 */
final class SecondFactorChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ActivityEventEnum $secondFactorChange,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = is_string(data_get($notifiable, 'locale'))
            ? (string) data_get($notifiable, 'locale')
            : (string) config('app.locale', 'en');

        $replacements = [
            'app' => app(SettingsRepositoryService::class)->appName(),
            'email' => (string) data_get($notifiable, 'email', ''),
        ];

        return (new MailMessage)
            ->subject(__('second_factors.changed.subject', $replacements, $locale))
            ->line(__('second_factors.changed.intro', $replacements, $locale))
            ->line(__('second_factors.changes.'.$this->secondFactorChange->value, [], $locale))
            ->line(__('second_factors.changed.advice', [], $locale))
            ->action(__('second_factors.changed.action', [], $locale), route('security.edit'));
    }

    /**
     * Typed payload for the in-app notification centre. The client maps `change`
     * to localised labels; never store pre-rendered title/body here.
     *
     * @return array{change: string, url: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'change' => $this->secondFactorChange->value,
            'url' => route('security.edit'),
        ];
    }
}
