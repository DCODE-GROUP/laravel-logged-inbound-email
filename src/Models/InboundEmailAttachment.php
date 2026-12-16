<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailAttachmentStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Dcodegroup\LaravelLoggedInboundEmail\Observers\InboundEmailAttachmentObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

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
 * @property Carbon|null $deleted_at
 */
#[ObservedBy(InboundEmailAttachmentObserver::class)]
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
     * Every record link where this is the source.
     *
     * @return MorphMany<InboundEmailRecord, $this>
     */
    public function recordLinks(): MorphMany
    {
        return $this->morphMany(InboundEmailRecord::class, 'source');
    }

    /**
     * @return MorphMany<InboundEmailRecord, $this>
     */
    public function createdRecordLinks(): MorphMany
    {
        return $this->recordLinks()->where('relationship', InboundEmailRecordRelationship::Created->value);
    }

    /**
     * @return MorphMany<InboundEmailRecord, $this>
     */
    public function referencedRecordLinks(): MorphMany
    {
        return $this->recordLinks()->where('relationship', InboundEmailRecordRelationship::Referenced->value);
    }

    /**
     * Link a record this was used to create. Idempotent.
     */
    public function linkCreated(Model $record): InboundEmailRecord
    {
        return $this->linkRecord($record, InboundEmailRecordRelationship::Created);
    }

    /**
     * Link a record this references. Idempotent.
     */
    public function linkReferenced(Model $record): InboundEmailRecord
    {
        return $this->linkRecord($record, InboundEmailRecordRelationship::Referenced);
    }

    /**
     * Remove links to a record, optionally only for one relationship.
     * Returns the number of links removed.
     */
    public function unlinkRecord(Model $record, ?InboundEmailRecordRelationship $relationship = null): int
    {
        $links = $this->recordLinks()
            ->where('record_type', $record->getMorphClass())
            ->where('record_id', $record->getKey());

        if ($relationship !== null) {
            $links->where('relationship', $relationship->value);
        }

        return $links->delete();
    }

    /**
     * Records of the given class created from this.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return Builder<TModel>
     */
    public function createdRecords(string $class): Builder
    {
        return $this->linkedRecords($class, InboundEmailRecordRelationship::Created);
    }

    /**
     * Records of the given class this references.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return Builder<TModel>
     */
    public function referencedRecords(string $class): Builder
    {
        return $this->linkedRecords($class, InboundEmailRecordRelationship::Referenced);
    }

    /**
     * When multi-tenancy is on, a record that carries a tenant_id must belong
     * to the same tenant as this source.
     */
    protected function assertSameTenant(Model $record): void
    {
        if (! (bool) config('inbound-email.multi_tenant_enabled')) {
            return;
        }

        $attributes = $record->getAttributes();

        if (! array_key_exists('tenant_id', $attributes)) {
            // Not loaded: read it, unless the record has no tenant column at all.
            if (! $record->exists || ! Schema::connection($record->getConnectionName())->hasColumn($record->getTable(), 'tenant_id')) {
                return;
            }

            $attributes['tenant_id'] = $record->newQuery()->whereKey($record->getKey())->value('tenant_id');
        }

        $recordTenantId = $attributes['tenant_id'];
        $sourceTenantId = $this->sourceTenantId();

        if ($recordTenantId === null && $sourceTenantId === null) {
            return;
        }

        if ($sourceTenantId === null || $recordTenantId === null || (string) $recordTenantId !== (string) $sourceTenantId) {
            throw new InvalidArgumentException('Cannot link a record from a different tenant.');
        }
    }

    /**
     * Tenant of the parent email, including a soft-deleted parent.
     */
    protected function sourceTenantId(): mixed
    {
        if ($this->relationLoaded('inboundEmail')) {
            return $this->inboundEmail?->getAttribute('tenant_id');
        }

        return InboundEmail::withTrashed()->whereKey($this->inbound_email_id)->value('tenant_id');
    }

    /**
     * @param  class-string  $class
     */
    protected function assertModelClass(string $class): void
    {
        if (! is_subclass_of($class, Model::class)) {
            throw new InvalidArgumentException(sprintf('[%s] is not an Eloquent model class.', $class));
        }
    }

    protected function linkRecord(Model $record, InboundEmailRecordRelationship $relationship): InboundEmailRecord
    {
        $this->assertSameTenant($record);

        /** @var InboundEmailRecord */
        return $this->recordLinks()->firstOrCreate([
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'relationship' => $relationship->value,
        ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return Builder<TModel>
     */
    protected function linkedRecords(string $class, InboundEmailRecordRelationship $relationship): Builder
    {
        $this->assertModelClass($class);

        $instance = new $class;

        return $instance->newQuery()->whereIn(
            $instance->getQualifiedKeyName(),
            $this->recordLinks()
                ->where('record_type', $instance->getMorphClass())
                ->where('relationship', $relationship->value)
                ->select('record_id')
        );
    }
}
