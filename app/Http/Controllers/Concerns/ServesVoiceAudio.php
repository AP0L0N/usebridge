<?php

namespace App\Http\Controllers\Concerns;

use App\Models\TicketCommentAudio;
use App\Services\Tickets\VoiceComments;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait ServesVoiceAudio
{
    /** The stored recording as a file response (Range / 206 handled by BinaryFileResponse), private cache only. */
    protected function audioResponse(TicketCommentAudio $audio): BinaryFileResponse
    {
        $disk = Storage::disk(TicketCommentAudio::DISK);
        abort_unless($disk->exists($audio->path), 404, 'The recording is no longer available.');
        $extension = strtolower(pathinfo($audio->path, PATHINFO_EXTENSION));

        return response()->file($disk->path($audio->path), [
            'Content-Type' => VoiceComments::CONTENT_TYPES[$extension] ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
