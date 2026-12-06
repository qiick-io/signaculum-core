<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Data\LogoutTokenRequestData;
use App\Models\Client;
use App\Rules\BackchannelLogoutUriRule;
use App\Services\LogoutTokenService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use RuntimeException;
use Throwable;

/**
 * Deliver the logout only after commit. The queue holds public identifiers;
 * the worker reads the current endpoint and signs the JWT at delivery time.
 */
final class SendBackChannelLogoutJob implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly string $clientId,
        public readonly ?string $subject,
        public readonly ?string $oidcSessionId,
    ) {
        $this->tries = max(1, (int) config('oidc.backchannel_logout_tries', 3));
    }

    /** A session without sid is identified by the public subject (§2.4). */
    public function uniqueId(): string
    {
        return $this->clientId.'|'.($this->oidcSessionId ?? 'sub:'.$this->subject);
    }

    public function handle(LogoutTokenService $logoutTokenService, PinnedHttpClient $http): void
    {
        $uri = Client::query()->find($this->clientId)?->backchannel_logout_uri;

        if ($uri === null || $uri === '' || str_contains($uri, '#')) {
            return;
        }

        $logoutToken = $logoutTokenService->issue(new LogoutTokenRequestData(
            clientId: $this->clientId,
            subject: $this->subject,
            oidcSessionId: $this->oidcSessionId,
        ));

        $isInline = $this->job instanceof SyncJob;
        $attempts = $isInline ? $this->tries : 1;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $this->deliver($http, $uri, $logoutToken);

                return;
            } catch (UnsafeUrlException) {
                Log::warning('Back-channel logout destination refused.', ['client_id' => $this->clientId]);

                return;
            } catch (RuntimeException $exception) {
                if (! $isInline) {
                    throw $exception;
                }

                if ($attempt === $attempts) {
                    $this->failed($exception);
                }
            }
        }
    }

    private function deliver(PinnedHttpClient $http, string $uri, #[\SensitiveParameter] string $logoutToken): void
    {
        $timeout = (int) config('oidc.backchannel_logout_timeout', 5);

        try {
            $response = $http->send(
                'POST',
                $uri,
                static function (OutboundRequest $request) use ($logoutToken): void {
                    $request->asForm(['logout_token' => $logoutToken]);
                },
                new HttpRequestOptions(
                    timeoutSeconds: $timeout,
                    connectTimeoutSeconds: $timeout,
                    urlOptions: BackchannelLogoutUriRule::urlOptions(),
                ),
            );
        } catch (OutboundHttpException) {
            // Transport errors can include the full URL. Avoid keeping it in failed_jobs.
            throw new RuntimeException('Back-channel logout transport failed.');
        }

        if (! $response->successful()) {
            Log::warning('Back-channel logout delivery failed.', [
                'client_id' => $this->clientId,
                'status' => $response->status(),
            ]);

            throw new RuntimeException('Back-channel logout did not return a successful HTTP status.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Back-channel logout gave up after retries.', ['client_id' => $this->clientId]);
    }
}
