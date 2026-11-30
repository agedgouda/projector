<?php

namespace App\Enums;

/**
 * A third-party meeting notetaker that pushes finished meetings to Projector by webhook. Each
 * case has one adapter (see TranscriptWebhookAdapterResolver); the backing value is the
 * `{source}` segment of the ingest URL and is stored on TranscriptConnection.
 */
enum TranscriptSource: string
{
    case Fathom = 'fathom';

    public function label(): string
    {
        return match ($this) {
            self::Fathom => 'Fathom',
        };
    }
}
