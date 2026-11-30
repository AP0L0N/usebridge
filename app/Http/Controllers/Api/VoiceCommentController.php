<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ServesVoiceAudio;
use App\Http\Controllers\Controller;
use App\Models\TicketCommentAudio;
use App\Services\Tickets\TicketView;
use App\Services\Tickets\VoiceComments;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Voice comment recordings over the API (token's workspace only; posting one is POST /api/tickets/{key}/comments). */
class VoiceCommentController extends Controller
{
    use ServesVoiceAudio;

    /** GET /api/voice-comments/{id}/audio: the recording (audio_url in comment payloads), byte ranges supported. */
    public function audio(string $id): BinaryFileResponse
    {
        return $this->audioResponse($this->recording($id));
    }

    /** POST /api/voice-comments/{id}/retry: queue a failed transcription again. */
    public function retry(VoiceComments $voice, string $id): JsonResponse
    {
        $audio = $voice->retry($this->recording($id));

        return response()->json(['data' => (new TicketView)->voiceComment($audio)]);
    }

    private function recording(string $id): TicketCommentAudio
    {
        $audio = ctype_digit($id) ? TicketCommentAudio::query()->find((int) $id) : null;
        abort_if($audio === null || $audio->ticket === null, 404, "Unknown voice comment '$id'.");

        return $audio;
    }
}
