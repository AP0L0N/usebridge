<?php

namespace App\Jobs;

use App\Services\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One attempt of one webhook delivery (WebhookSender::attempt). A retry is a new job queued with its delay (the
 * delivery row counts the attempts and holds next_retry_at), so it does not depend on the worker's --tries: production
 * runs `queue:work --stop-when-empty --tries=1` from the scheduler every minute, which picks a delayed job up on the
 * first run after it becomes due. $tries / backoff() only cover a crash inside handle(): the job runs again a little
 * later instead of the worker's --tries=1 failing it at once; failed() marks the delivery failed after that.
 */
class SendWebhookDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Connect 5 s + response 10 s, with room to spare. */
    public int $timeout = 30;

    public function __construct(public readonly int $deliveryId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(WebhookSender $sender): void
    {
        $sender->attempt($this->deliveryId);
    }

    public function failed(?Throwable $e): void
    {
        app(WebhookSender::class)->interrupted($this->deliveryId);
    }
}
