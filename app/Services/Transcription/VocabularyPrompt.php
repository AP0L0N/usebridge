<?php

namespace App\Services\Transcription;

use App\Models\Agent;
use App\Models\Ticket;
use App\Services\Tickets\HumanActors;

/**
 * The speech-to-text prompt: names and words the recording is likely to contain, so they come out spelled right.
 * A base list, the ticket's PM and assignee, the agents and people of the ticket's workspace, then BRIDGE_STT_KEYTERMS;
 * the whole prompt stays within MAX_CHARS. Build it while acting in the ticket's workspace (the queries are scoped).
 */
class VocabularyPrompt
{
    public const MAX_CHARS = 800;

    public const BASE_TERMS = ['Bridge', 'SI-PASS', 'Merkwell', 'Chipolo', 'Concierge', 'The Many', 'OpenRouter'];

    public function forTicket(Ticket $ticket): string
    {
        $names = [...HumanActors::names(), ...Agent::query()->orderBy('name')->pluck('name', 'id')->all()];
        $first = array_filter([$names[$ticket->project?->owner_agent_id] ?? null, $names[$ticket->assignee_id] ?? null]);
        $keyterms = array_map('trim', explode(',', (string) config('bridge.voice.keyterms')));

        return self::fromTerms([...self::BASE_TERMS, ...$first, ...array_values($names), ...$keyterms]);
    }

    /** "Glossary: A, B, C." with blanks and duplicates (any case) dropped; terms that would pass MAX_CHARS are left out. */
    public static function fromTerms(array $terms): string
    {
        $seen = [];
        $kept = [];
        $length = strlen('Glossary: .');
        foreach ($terms as $term) {
            $term = trim(preg_replace('/\s+/', ' ', (string) $term));
            $key = mb_strtolower($term);
            if ($term === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $add = mb_strlen($term) + ($kept === [] ? 0 : 2);
            if ($length + $add > self::MAX_CHARS) {
                continue;
            }
            $kept[] = $term;
            $length += $add;
        }

        return $kept === [] ? '' : 'Glossary: '.implode(', ', $kept).'.';
    }

    /** The vocabulary, then the end of the text so far (continuity across chunks); the context gives way to the cap. */
    public static function withContext(string $vocabulary, string $context): string
    {
        $context = trim($context);
        if ($context === '') {
            return mb_substr($vocabulary, 0, self::MAX_CHARS);
        }
        $room = self::MAX_CHARS - mb_strlen($vocabulary) - 1;
        if ($room <= 0) {
            return mb_substr($vocabulary, 0, self::MAX_CHARS);
        }

        return trim($vocabulary.' '.mb_substr($context, -$room));
    }
}
