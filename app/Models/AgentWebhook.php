<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An agent's outgoing webhook (App\Services\Webhooks\AgentWebhooks, docs/API-WEBHOOKS.md): at most one per agent
 * (agents.id). The secret is encrypted at rest and never leaves Bridge after the response that created it: views get
 * secret_set + secret_hint (its last 4 characters) only. events null = every event.
 */
class AgentWebhook extends Model
{
    use BelongsToWorkspace;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'enabled' => 'boolean',
            'events' => 'array',
            'last_delivery_at' => 'datetime',
            'last_status_code' => 'integer',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(AgentWebhookDelivery::class);
    }

    /** Enabled and subscribed to $event (no filter = every event). */
    public function wants(string $event): bool
    {
        return $this->enabled && ($this->events === null || in_array($event, $this->events, true));
    }
}
