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

    case Granola = 'granola';

    public function label(): string
    {
        return match ($this) {
            self::Fathom => 'Fathom',
            self::Granola => 'Granola',
        };
    }

    /**
     * Where in the vendor's own app to get the API key, shown under the key field.
     */
    public function apiKeyHelp(): string
    {
        return match ($this) {
            self::Fathom => 'In Fathom, go to Settings → API Access and generate a key. Projector registers the webhook for you.',
            self::Granola => 'In Granola, go to Settings → Connectors → API keys and create a personal key with access to personal notes (Business or Enterprise plan). Projector registers the webhook for you.',
        };
    }
}
