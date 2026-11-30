<?php

namespace App\Enums;

enum TranscriptDeliveryStatus: string
{
    /**
     * Verified and queued; IngestWebhookTranscript hasn't finished with it yet.
     */
    case Received = 'received';

    case Imported = 'imported';

    case Failed = 'failed';
}
