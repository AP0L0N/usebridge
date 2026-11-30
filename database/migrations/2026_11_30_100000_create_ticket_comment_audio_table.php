<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voice comments (App\Services\Tickets\VoiceComments). Additive: one new table, no existing table or row is touched.
 * One row per uploaded recording; the ticket_comments row is only written once the transcript exists
 * (ticket_comment_id), so every comment side effect (event, owner input pickup, supersede, answers relay cursor) sees
 * the transcript, never an empty body.
 * - path: on the private 'local' disk (voice-comments/{ticket_id}/{uuid}.{ext}); served only through authorized routes.
 * - author_*: who recorded it and where (api|ui), replayed as the comment's actor; is_input: "to the PM" (owner input).
 * - transcription_status: pending|processing|done|failed; transcription_error: short, never a secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_comment_audio', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('ticket_id');
            $table->unsignedBigInteger('ticket_comment_id')->nullable()->unique();
            $table->string('author_type', 16);
            $table->string('author_id', 120);
            $table->string('author_source', 8);
            $table->boolean('is_input')->default(false);
            $table->string('path');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->decimal('duration_seconds', 8, 2)->nullable();
            $table->string('transcription_status', 16)->default('pending');
            $table->string('transcription_error', 255)->nullable();
            $table->string('transcript_model', 120)->nullable();
            $table->timestamp('transcribed_at')->nullable();
            $table->timestamps();

            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->foreign('ticket_id')->references('id')->on('tickets')->cascadeOnDelete();
            $table->foreign('ticket_comment_id')->references('id')->on('ticket_comments')->nullOnDelete();
            $table->index(['ticket_id', 'transcription_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_comment_audio');
    }
};
