<?php

namespace App\Services\Transcription;

use RuntimeException;

/** A transcription step failed. The message is short and safe to store and show (never a key or a response body). */
class TranscriptionFailed extends RuntimeException
{
    public const MAX_LENGTH = 250;

    public static function because(string $reason): self
    {
        return new self(mb_strimwidth($reason, 0, self::MAX_LENGTH, '…'));
    }
}
