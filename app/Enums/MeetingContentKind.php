<?php

namespace App\Enums;

/**
 * What a webhook delivery actually carried, as decided by its adapter.
 */
enum MeetingContentKind: string
{
    case Transcript = 'transcript';

    case Notes = 'notes';
}
