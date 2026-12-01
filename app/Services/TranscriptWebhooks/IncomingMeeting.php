<?php

namespace App\Services\TranscriptWebhooks;

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;

/**
 * The importable content of one delivered meeting. $content is plain `Speaker: text` lines for
 * a Transcript, and Markdown for Notes. $notes is set only on a Transcript whose connection wants
 * the vendor's notes imported with it.
 */
final readonly class IncomingMeeting
{
    public function __construct(
        public MeetingContentKind $kind,
        public string $title,
        public string $content,
        public ?string $startedAt = null,
        public ?string $notes = null,
    ) {}

    /**
     * Picks what to import from whatever the vendor provided, or null when it provided nothing.
     */
    public static function fromContent(TranscriptContentPreference $preference, string $title, ?string $transcript, ?string $notes, ?string $startedAt): ?self
    {
        if ($notes !== null && ($transcript === null || $preference === TranscriptContentPreference::Notes)) {
            return new self(MeetingContentKind::Notes, $title, $notes, $startedAt);
        }

        if ($transcript === null) {
            return null;
        }

        return new self(
            MeetingContentKind::Transcript,
            $title,
            $transcript,
            $startedAt,
            $preference === TranscriptContentPreference::Both ? $notes : null,
        );
    }
}
