<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsTickets;
use App\Http\Controllers\Concerns\ServesVoiceAudio;
use App\Models\Ticket;
use App\Models\TicketCommentAudio;
use App\Services\Tickets\TicketView;
use App\Services\Tickets\VoiceComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Voice comment recordings in the Bridge UI (posting one goes through TicketController::comment). Same access as
 * viewing the ticket: signed in, the ticket in the user's workspace and project (else 404).
 */
class VoiceCommentController extends Controller
{
    use FindsTickets, ServesVoiceAudio;

    /** The recording for the thread's <audio> player; byte ranges (206) for Safari. */
    public function audio(string $slug, string $key, string $id): BinaryFileResponse
    {
        return $this->audioResponse($this->recording($this->ticket($key, $this->projectBySlug($slug)), $id));
    }

    /** "Retry transcription" on a failed voice comment: anyone who may comment on the ticket. */
    public function retry(Request $request, VoiceComments $voice, string $slug, string $key, string $id): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        $audio = $voice->retry($this->recording($ticket, $id));
        if (! $request->expectsJson()) {
            return back(303);
        }

        return response()->json(['data' => (new TicketView)->voiceComment($audio, $ticket->fresh())]);
    }

    private function recording(Ticket $ticket, string $id): TicketCommentAudio
    {
        return TicketCommentAudio::query()->where('ticket_id', $ticket->id)->findOrFail((int) $id);
    }
}
