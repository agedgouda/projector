<?php

namespace App\Services\TranscriptWebhooks;

use RuntimeException;

/**
 * Thrown by an adapter's resolve() when the vendor can't hand over the meeting right now but may
 * shortly (not readable yet, rate limited, briefly down). IngestWebhookTranscript tries again
 * later; the message is what the delivery shows if it never succeeds.
 */
class MeetingNotReadyException extends RuntimeException {}
