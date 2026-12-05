<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\ApiKeyManagementAreaEnum;
use App\Models\ApiKey;
use App\Services\SettingsRepositoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mail telling a key's owner (and its issuer, when someone else) that the key expires soon, so
 * it can be rotated or replaced before integrations break. Copy lives in `lang/<locale>/api_keys.php`.
 *
 * Carries only the key's public details (name, `key_prefix`, expiry): the queued payload holds
 * the model's identifier, and the hashes are hidden attributes, so no secret can travel here.
 * Mail only: this app has no notification bell (database channel) yet.
 */
final class ApiKeyExpiringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Built by `api-keys:notify-expiring` (qiick/laravel-api-keys) with the record and its expiry.
     */
    public function __construct(
        public readonly ApiKey $apiKey,
        public readonly \DateTimeImmutable $expiresAt,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = is_string(data_get($notifiable, 'locale'))
            ? (string) data_get($notifiable, 'locale')
            : (string) config('app.locale', 'en');

        $replacements = [
            'name' => $this->apiKey->name,
            'prefix' => $this->apiKey->key_prefix,
            'app' => app(SettingsRepositoryService::class)->appName(),
            // ISO date: unambiguous in every locale.
            'date' => $this->expiresAt->format('Y-m-d'),
        ];

        return (new MailMessage)
            ->subject(__('api_keys.expiring.subject', $replacements, $locale))
            ->line(__('api_keys.expiring.intro', $replacements, $locale))
            ->line(__('api_keys.expiring.advice', [], $locale))
            ->action(__('api_keys.expiring.action', [], $locale), route(ApiKeyManagementAreaEnum::forOrganisation($this->apiKey->organisation_id)->value));
    }
}
