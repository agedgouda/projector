<?php

namespace App\Enums;

/**
 * Which content a TranscriptConnection imports when its vendor sends both a raw transcript and
 * its own meeting notes for the same meeting. Whatever is preferred but missing falls back to
 * what did arrive, so a delivery is never dropped just because it carried the "wrong" kind.
 */
enum TranscriptContentPreference: string
{
    /**
     * Import the transcript as an intake, so the project's own AI template writes the notes.
     */
    case Transcript = 'transcript';

    /**
     * Import the vendor's own notes as a finished Meeting Notes document, with no AI step.
     */
    case Notes = 'notes';

    /**
     * Keep the transcript and put the vendor's own notes under it as its Meeting Notes, with no
     * AI step.
     */
    case Both = 'both';
}
