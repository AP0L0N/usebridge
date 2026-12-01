<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outgoing agent webhooks (App\Services\Webhooks, docs/API-WEBHOOKS.md). Additive: two new tables, no existing table or
 * row is touched.
 * - agent_webhooks: at most one per agent (agents.id, the id tickets, PMs and API tokens use). secret is encrypted at
 *   rest (Laravel `encrypted` cast, APP_KEY); events null = every event. last_* mirror the latest delivery attempt.
 * - agent_webhook_deliveries: one row per (event, recipient), the delivery log and the retry state. uuid is the
 *   Bridge-Delivery header (same on every retry). payload is the exact JSON body before signing; last_error is short
 *   and never holds the secret or the signature. Pruned after bridge.webhooks.retention_days (bridge:webhooks-prune).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_webhooks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('agent_id')->unique();
            $table->string('url', 2048);
            $table->text('secret');
            $table->string('secret_hint', 8);
            $table->boolean('enabled')->default(true);
            $table->json('events')->nullable();
            $table->timestamp('last_delivery_at')->nullable();
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_status', 16)->nullable();
            $table->timestamps();

            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->foreign('agent_id')->references('id')->on('agents')->cascadeOnDelete();
            $table->index(['workspace_id', 'enabled']);
        });

        Schema::create('agent_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('agent_webhook_id');
            $table->string('agent_id');
            $table->string('event', 64);
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamps();

            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->foreign('agent_webhook_id')->references('id')->on('agent_webhooks')->cascadeOnDelete();
            $table->index(['agent_webhook_id', 'id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_webhook_deliveries');
        Schema::dropIfExists('agent_webhooks');
    }
};
