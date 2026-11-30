<?php

namespace App\Models;

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptDeliveryStatus;
use Database\Factories\TranscriptDeliveryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One meeting a TranscriptConnection's vendor delivered. Unique per (connection, external_id),
 * which is what makes a resent webhook a no-op instead of a second import.
 *
 * @property string $id
 * @property string $transcript_connection_id
 * @property string $external_id
 * @property string|null $title
 * @property TranscriptDeliveryStatus $status
 * @property MeetingContentKind|null $content_kind
 * @property string|null $error
 * @property string|null $document_id
 * @property TranscriptConnection $connection
 * @property Document|null $document
 */
class TranscriptDelivery extends Model
{
    /** @use HasFactory<TranscriptDeliveryFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'transcript_connection_id',
        'external_id',
        'title',
        'status',
        'content_kind',
        'error',
        'document_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TranscriptDeliveryStatus::class,
            'content_kind' => MeetingContentKind::class,
        ];
    }

    /**
     * @return BelongsTo<TranscriptConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(TranscriptConnection::class, 'transcript_connection_id');
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
