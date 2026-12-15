<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailAttachmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A single attachment extracted from an inbound email, with its content
 * written to a configurable filesystem disk (see `inbound-email.attachments.disk`).
 * The attachment's bytes live only on disk; this row just remembers where.
 *
 * @property int $id
 * @property int $inbound_email_id
 * @property string $filename
 * @property string $disk
 * @property string $path
 * @property string|null $content_type
 * @property int|null $size
 * @property InboundEmailAttachmentStatus|null $status
 * @property string|null $review_reason
 * @property string|null $error
 * @property string|null $processable_type
 * @property int|string|null $processable_id
 * @property string|null $referencable_type
 * @property int|string|null $referencable_id
 * @property Carbon|null $deleted_at
 */
class InboundEmailAttachment extends Model
{
    use SoftDeletes;

    protected $table = 'inbound_email_attachments';

    protected $guarded = [];

    /**
     * Declared as a property: Laravel 10 does not read a `casts()` method.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => InboundEmailAttachmentStatus::class,
    ];

    /**
     * @return BelongsTo<InboundEmail, $this>
     */
    public function inboundEmail(): BelongsTo
    {
        return $this->belongsTo(InboundEmail::class);
    }

    /**
     * Whatever business record this attachment produced. Never populated by
     * the package itself.
     *
     * @return MorphTo<Model, $this>
     */
    public function processable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The record this attachment relates to.
     *
     * @return MorphTo<Model, $this>
     */
    public function referencable(): MorphTo
    {
        return $this->morphTo();
    }
}
