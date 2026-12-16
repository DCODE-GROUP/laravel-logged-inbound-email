<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * A record link: ties a source (an InboundEmail or InboundEmailAttachment) to
 * a record in the consuming app, with a relationship type.
 *
 * Both ends are morphs, so there are no foreign keys; the package removes a
 * source's links when the source is force-deleted. The package itself never
 * creates links: only the consuming app does, through the `link*` methods on
 * the source models. Creating a link here validates it, whichever way it is
 * created: only an InboundEmail may take the Contact relationship, and when
 * `multi_tenant_enabled` is on the record's tenant must match the source's.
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

    protected static function booted(): void
    {
        static::creating(function (self $link): void {
            $link->assertValid();
        });
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    protected function assertValid(): void
    {
        $source = $this->morphIsResolvable($this->source_type) ? $this->source : null;

        if (! $source instanceof Model) {
            throw new InvalidArgumentException('Link source does not exist.');
        }

        if ($this->relationship === InboundEmailRecordRelationship::Contact && ! $source instanceof InboundEmail) {
            throw new InvalidArgumentException('Only an inbound email can take a contact link.');
        }

        if ((bool) config('inbound-email.multi_tenant_enabled')) {
            $this->assertSameTenant($source);
        }
    }

    /**
     * A record that carries a tenant_id must belong to the same tenant as the source.
     */
    protected function assertSameTenant(Model $source): void
    {
        $record = $this->morphIsResolvable($this->record_type) ? $this->record : null;

        if (! $record instanceof Model) {
            throw new InvalidArgumentException('Link record does not exist.');
        }

        $attributes = $record->getOriginal(); // last persisted values, not unsaved changes

        if (! array_key_exists('tenant_id', $attributes)) {
            // Not loaded: read it. A record with no tenant column cannot be tenant-checked.
            if (! $record->exists || ! Schema::connection($record->getConnectionName())->hasColumn($record->getTable(), 'tenant_id')) {
                throw new InvalidArgumentException('Cannot link a record without a tenant_id when multi-tenancy is enabled.');
            }

            $attributes['tenant_id'] = $record->newQuery()->whereKey($record->getKey())->value('tenant_id');
        }

        $recordTenantId = $attributes['tenant_id'];
        $sourceTenantId = $this->sourceTenantId($source);

        if ($recordTenantId === null && $sourceTenantId === null) {
            return;
        }

        if ($sourceTenantId === null || $recordTenantId === null || (string) $recordTenantId !== (string) $sourceTenantId) {
            throw new InvalidArgumentException('Cannot link a record from a different tenant.');
        }
    }

    /**
     * An attachment takes its tenant from its parent email, trashed or not.
     */
    private function morphIsResolvable(mixed $type): bool
    {
        return is_string($type) && class_exists(Relation::getMorphedModel($type) ?? $type);
    }

    protected function sourceTenantId(Model $source): mixed
    {
        if (! $source instanceof InboundEmailAttachment) {
            return $source->getOriginal('tenant_id');
        }

        if ($source->relationLoaded('inboundEmail')) {
            return $source->inboundEmail?->getOriginal('tenant_id');
        }

        return InboundEmail::withTrashed()->whereKey($source->inbound_email_id)->value('tenant_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function record(): MorphTo
    {
        return $this->morphTo();
    }
}
