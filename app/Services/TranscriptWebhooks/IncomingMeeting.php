<?php

namespace App\Services\TranscriptWebhooks;

use App\Enums\MeetingContentKind;

/**
 * The importable content of one delivered meeting. $content is plain `Speaker: text` lines for
 * a Transcript, and Markdown for Notes.
 */
final readonly class IncomingMeeting
{
    public function __construct(
        public MeetingContentKind $kind,
        public string $title,
        public string $content,
        public ?string $startedAt = null,
    ) {}
}
