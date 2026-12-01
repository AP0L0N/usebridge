<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event for one recipient agent (App\Jobs\SendWebhookDelivery): the delivery log row and its retry state. uuid is
 * the Bridge-Delivery header, the same on every attempt. payload is the JSON body (signed afresh on each attempt).
 * Lifecycle: pending -> delivered | failed. last_error is short and never holds a secret or a signature.
 */
class AgentWebhookDelivery extends Model
{
    use BelongsToWorkspace;

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'last_status_code' => 'integer',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
            'next_retry_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(AgentWebhook::class, 'agent_webhook_id');
    }

    /** @return array<string, mixed> the delivery log entry (UI and API): no payload body, no secret */
    public function toView(): array
    {
        return [
            'id' => $this->uuid,
            'event' => $this->event,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'last_status_code' => $this->last_status_code,
            'last_error' => $this->last_error,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_attempt_at' => $this->last_attempt_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'next_retry_at' => $this->next_retry_at?->toIso8601String(),
        ];
    }
}
