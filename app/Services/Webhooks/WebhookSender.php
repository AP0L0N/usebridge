<?php

namespace App\Services\Webhooks;

use App\Jobs\SendWebhookDelivery;
use App\Models\AgentWebhook;
use App\Models\AgentWebhookDelivery;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * One delivery attempt (SendWebhookDelivery). The URL is checked again (WebhookUrlGuard; DNS can change since it was
 * saved) and the connection is pinned to the checked address, so a second lookup cannot swap in a private one.
 * Redirects are not followed. Outcome:
 * - 2xx: delivered.
 * - 408, 429, 5xx, timeouts, connection errors: retried after bridge.webhooks.backoff (60 s, 5 min, 15 min, 1 h, 6 h;
 *   6 attempts in all), then failed.
 * - any other status (3xx, 4xx incl. 410 Gone), a refused address, a removed or disabled webhook: failed, no retry.
 *   410 does not disable the webhook; the owner or the agent decides.
 * last_error never holds the URL, the secret or the signature.
 */
final class WebhookSender
{
    public const USER_AGENT = 'Bridge-Webhooks/1';

    public function __construct(private readonly WebhookUrlGuard $guard) {}

    /** @return list<int> seconds before attempt 2, 3, … */
    public static function backoff(): array
    {
        return array_values(array_map('intval', (array) config('bridge.webhooks.backoff')));
    }

    public static function maxAttempts(): int
    {
        return count(self::backoff()) + 1;
    }

    public function attempt(int $deliveryId): void
    {
        $this->inWorkspaceOf($deliveryId, fn (AgentWebhookDelivery $delivery) => $this->send($delivery));
    }

    private function send(AgentWebhookDelivery $delivery): void
    {
        if ($delivery->status !== AgentWebhookDelivery::PENDING) {
            return;
        }
        $webhook = AgentWebhook::query()->find($delivery->agent_webhook_id);
        if ($webhook === null || (! $webhook->enabled && $delivery->event !== WebhookDispatcher::TEST)) {
            $this->finish($delivery, $webhook, AgentWebhookDelivery::FAILED, null, 'The webhook was disabled or removed before delivery.', countAttempt: false);

            return;
        }

        $problem = $this->guard->problem($webhook->url, $addresses);
        if ($problem !== null) {
            $this->finish($delivery, $webhook, AgentWebhookDelivery::FAILED, null, 'Not sent: '.$problem);

            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $code = null;
        $error = null;
        try {
            $response = Http::withHeaders([
                WebhookSigner::HEADER => WebhookSigner::header((string) $webhook->secret, Carbon::now()->getTimestamp(), $body),
                'Bridge-Event' => $delivery->event,
                'Bridge-Delivery' => $delivery->uuid,
                'User-Agent' => self::USER_AGENT,
            ])
                ->accept('application/json')
                ->withoutRedirecting()
                ->connectTimeout((int) config('bridge.webhooks.connect_timeout'))
                ->timeout((int) config('bridge.webhooks.timeout'))
                ->withOptions(['curl' => [CURLOPT_RESOLVE => [self::pin($webhook->url, $addresses[0])]]])
                ->withBody($body, 'application/json')
                ->post($webhook->url);
            $code = $response->status();
        } catch (ConnectionException $e) {
            $error = self::connectionError($e);
        }

        if ($code !== null && $code >= 200 && $code < 300) {
            $this->finish($delivery, $webhook, AgentWebhookDelivery::DELIVERED, $code, null);

            return;
        }
        $retryable = $code === null || $code === 408 || $code === 429 || $code >= 500;
        $error ??= 'HTTP '.$code.($retryable ? '' : ' (not retried)');
        if ($retryable && $delivery->attempts + 1 < self::maxAttempts()) {
            $this->retryLater($delivery, $webhook, $code, $error);

            return;
        }
        $this->finish($delivery, $webhook, AgentWebhookDelivery::FAILED, $code, $error);
    }

    /** The worker gave up on the job (crash, timeout): a still pending delivery is marked failed. */
    public function interrupted(int $deliveryId): void
    {
        $this->inWorkspaceOf($deliveryId, function (AgentWebhookDelivery $delivery) {
            if ($delivery->status === AgentWebhookDelivery::PENDING) {
                $this->finish($delivery, AgentWebhook::query()->find($delivery->agent_webhook_id), AgentWebhookDelivery::FAILED, null,
                    'The delivery was interrupted.', countAttempt: false);
            }
        });
    }

    /** Run $fn with the delivery (looked up by id: the worker has no workspace), acting in the delivery's workspace. */
    private function inWorkspaceOf(int $deliveryId, callable $fn): void
    {
        $delivery = AgentWebhookDelivery::acrossWorkspaces()->with('workspace')->find($deliveryId);
        if ($delivery?->workspace !== null) {
            app(CurrentWorkspace::class)->runAs($delivery->workspace, fn () => $fn($delivery));
        }
    }

    private function retryLater(AgentWebhookDelivery $delivery, AgentWebhook $webhook, ?int $code, string $error): void
    {
        $backoff = self::backoff();
        $delay = $backoff[$delivery->attempts] ?? $backoff[array_key_last($backoff)] ?? 60;
        $now = Carbon::now();
        $delivery->forceFill([
            'attempts' => $delivery->attempts + 1,
            'last_status_code' => $code,
            'last_error' => mb_strimwidth($error, 0, 255, '…'),
            'last_attempt_at' => $now,
            'next_retry_at' => $now->copy()->addSeconds($delay),
        ])->save();
        $this->touchWebhook($webhook, $code, 'retrying');
        SendWebhookDelivery::dispatch($delivery->id)->delay($delay);
    }

    private function finish(AgentWebhookDelivery $delivery, ?AgentWebhook $webhook, string $status, ?int $code, ?string $error, bool $countAttempt = true): void
    {
        $now = Carbon::now();
        $delivery->forceFill([
            'status' => $status,
            'attempts' => $delivery->attempts + ($countAttempt ? 1 : 0),
            'last_status_code' => $code ?? $delivery->last_status_code,
            'last_error' => $error === null ? null : mb_strimwidth($error, 0, 255, '…'),
            'last_attempt_at' => $countAttempt ? $now : $delivery->last_attempt_at,
            'delivered_at' => $status === AgentWebhookDelivery::DELIVERED ? $now : null,
            'next_retry_at' => null,
        ])->save();
        if ($webhook !== null && $countAttempt) {
            $this->touchWebhook($webhook, $code, $status);
        }
    }

    private function touchWebhook(AgentWebhook $webhook, ?int $code, string $status): void
    {
        AgentWebhook::query()->whereKey($webhook->id)->toBase()
            ->update(['last_delivery_at' => Carbon::now(), 'last_status_code' => $code, 'last_status' => $status]);
    }

    /** "host:port:address" for CURLOPT_RESOLVE (IPv6 in brackets). */
    private static function pin(string $url, string $address): string
    {
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $address = str_contains($address, ':') ? '['.$address.']' : $address;

        return $host.':'.($parts['port'] ?? 443).':'.$address;
    }

    /** A short reason without the URL (it may carry a token): timeout, or the cURL error number. */
    private static function connectionError(ConnectionException $e): string
    {
        $message = $e->getMessage();
        if (preg_match('/cURL error (\d+)/', $message, $m) === 1) {
            return (int) $m[1] === 28 ? 'Timed out' : 'Connection failed (cURL error '.$m[1].')';
        }

        return str_contains(strtolower($message), 'timed out') ? 'Timed out' : 'Connection failed';
    }
}
