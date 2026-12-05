<?php

namespace App\Enums;

/**
 * A third-party meeting notetaker that pushes finished meetings to Project Console by webhook. Each
 * case has one adapter (see TranscriptWebhookAdapterResolver); the backing value is the
 * `{source}` segment of the ingest URL and is stored on TranscriptConnection.
 */
enum TranscriptSource: string
{
    case Fathom = 'fathom';

    case Granola = 'granola';

    case Fireflies = 'fireflies';

    public function label(): string
    {
        return match ($this) {
            self::Fathom => 'Fathom',
            self::Granola => 'Granola',
            self::Fireflies => 'Fireflies',
        };
    }

    /**
     * Where in the vendor's own app to get the API key, shown under the key field.
     */
    public function apiKeyHelp(): string
    {
        return match ($this) {
            self::Fathom => 'In Fathom, go to Settings → API Access and generate a key. Project Console registers the webhook for you.',
            self::Granola => 'In Granola, go to Settings → Connectors → API keys and create a personal key with access to personal notes (Business or Enterprise plan). Project Console registers the webhook for you.',
            self::Fireflies => 'In Fireflies, go to Integrations → Fireflies API and copy your key. After you connect, Project Console shows you what to paste into Fireflies.',
        };
    }

    /**
     * Whether Project Console registers the webhook itself. When it can't, the user copies the ingest
     * URL and signing secret into the vendor's dashboard (see setupSteps()).
     */
    public function registersWebhook(): bool
    {
        return $this !== self::Fireflies;
    }

    /**
     * Where the user enters the webhook when Project Console can't register it.
     */
    public function setupUrl(): ?string
    {
        return $this === self::Fireflies ? 'https://app.fireflies.ai/integrations/api/webhook' : null;
    }

    /**
     * What to do there, given the URL and secret shown alongside.
     *
     * @return list<string>
     */
    public function setupSteps(): array
    {
        return match ($this) {
            self::Fireflies => [
                'Paste the webhook URL and signing secret below into Fireflies.',
                'Under Event Subscriptions, select meeting.transcribed and meeting.summarized.',
                'Save. Fireflies sends only the meetings you organize.',
            ],
            default => [],
        };
    }
}
