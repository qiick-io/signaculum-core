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
 * The queued payload holds only the key's public ID and expiry; the name and `key_prefix` are
 * read when the notice renders, so no secret and no stale display data travel in the queue.
 */
final class ApiKeyExpiringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private ?ApiKey $apiKey = null;

    /**
     * Built by `api-keys:notify-expiring` (qiick/laravel-api-keys) with the key's public ID and expiry.
     */
    public function __construct(
        public readonly string $apiKeyId,
        public readonly \DateTimeImmutable $expiresAt,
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

        $replacements = $this->copyReplacements();

        return (new MailMessage)
            ->subject(__('api_keys.expiring.subject', $replacements, $locale))
            ->line(__('api_keys.expiring.intro', $replacements, $locale))
            ->line(__('api_keys.expiring.advice', [], $locale))
            ->action(__('api_keys.expiring.action', [], $locale), route(ApiKeyManagementAreaEnum::forOrganisation($this->apiKey()->organisation_id)->value));
    }

    /**
     * Shape for the in-app notification centre (product `toNotificationItem` mapper).
     *
     * @return array{title: string, body: string, url: string}
     */
    public function toArray(object $notifiable): array
    {
        $locale = is_string(data_get($notifiable, 'locale'))
            ? (string) data_get($notifiable, 'locale')
            : (string) config('app.locale', 'en');
        $replacements = $this->copyReplacements();

        return [
            'title' => __('api_keys.expiring.subject', $replacements, $locale),
            'body' => __('api_keys.expiring.intro', $replacements, $locale),
            'url' => route(ApiKeyManagementAreaEnum::forOrganisation($this->apiKey()->organisation_id)->value),
        ];
    }

    /**
     * @return array{name: string, prefix: string, app: string, date: string}
     */
    private function copyReplacements(): array
    {
        return [
            'name' => $this->apiKey()->name,
            'prefix' => $this->apiKey()->key_prefix,
            'app' => app(SettingsRepositoryService::class)->appName(),
            // ISO date: unambiguous in every locale.
            'date' => $this->expiresAt->format('Y-m-d'),
        ];
    }

    private function apiKey(): ApiKey
    {
        return $this->apiKey ??= ApiKey::query()->where('public_id', $this->apiKeyId)->firstOrFail();
    }
}
