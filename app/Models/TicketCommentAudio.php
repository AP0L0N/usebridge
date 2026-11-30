<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A voice comment's recording (App\Services\Tickets\VoiceComments): the audio on the private disk and its
 * transcription state. The ticket comment (ticket_comment_id) is written when the transcript is done; until then the
 * row stands in for it (TicketView::pendingVoice).
 */
class TicketCommentAudio extends Model
{
    use BelongsToWorkspace;

    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Private disk the recordings live on (never 'public'). */
    public const DISK = 'local';

    protected $table = 'ticket_comment_audio';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_input' => 'boolean',
            'size_bytes' => 'integer',
            'duration_seconds' => 'float',
            'transcribed_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(TicketComment::class, 'ticket_comment_id');
    }

    /** Still waiting for its transcript (queued or running). */
    public function isTranscribing(): bool
    {
        return in_array($this->transcription_status, [self::PENDING, self::PROCESSING], true);
    }

    public function hasFailed(): bool
    {
        return $this->transcription_status === self::FAILED;
    }
}
