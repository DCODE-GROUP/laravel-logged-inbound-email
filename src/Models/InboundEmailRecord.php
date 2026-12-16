<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A record link: ties a source (an InboundEmail or InboundEmailAttachment) to
 * a record in the consuming app, with a relationship type.
 *
 * Both ends are morphs, so there are no foreign keys; the package removes a
 * source's links when the source is force-deleted. The package itself never
 * creates links: only the consuming app does, through the `link*` methods on
 * the source models. This model does not validate which source may take which
 * relationship; the per-model API does.
 *
 * @property int $id
 * @property string $source_type
 * @property int|string $source_id
 * @property string $record_type
 * @property int|string $record_id
 * @property InboundEmailRecordRelationship $relationship
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class InboundEmailRecord extends MorphPivot
{
    protected $table = 'inbound_email_records';

    public $incrementing = true;

    public $timestamps = true;

    protected $guarded = [];

    /**
     * Declared as a property: Laravel 10 does not read a `casts()` method.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'relationship' => InboundEmailRecordRelationship::class,
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function record(): MorphTo
    {
        return $this->morphTo();
    }
}
