<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Database\Factories\InboundEmailFactory;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Observers\InboundEmailObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Durable record of a received inbound email: both the raw webhook receipt
 * (`payload`) and its parsed, normalized fields, tracked through a status
 * lifecycle (see InboundEmailStatus).
 *
 * @property int $id
 * @property string $payload
 * @property string $provider
 * @property array<int, array{email: string, name: ?string}>|null $from
 * @property array<int, array{email: string, name: ?string}> $to
 * @property array<int, array{email: string, name: ?string}> $cc
 * @property array<int, array{email: string, name: ?string}> $bcc
 * @property array{email: string, name: ?string}|null $reply_to
 * @property array{string, mixed}|null $metadata
 * @property string|null $subject
 * @property string|null $text_content
 * @property string|null $html_content
 * @property string|null $message_id
 * @property Carbon|null $received_at
 * @property InboundEmailStatus $status
 * @property string|null $error
 * @property string|null $organization_alias
 * @property int|null $tenant_id Only present when multi_tenant_enabled is true.
 * @property Carbon|null $deleted_at
 */
#[ObservedBy(InboundEmailObserver::class)]
class InboundEmail extends Model
{
    /** @use HasFactory<InboundEmailFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'inbound_emails';

    protected $guarded = [];

    protected static function newFactory(): InboundEmailFactory
    {
        return InboundEmailFactory::new();
    }

    /**
     * Declared as a property: Laravel 10 does not read a `casts()` method.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'from' => 'array',
        'to' => 'array',
        'cc' => 'array',
        'bcc' => 'array',
        'reply_to' => 'array',
        'metadata' => 'array',
        'received_at' => 'datetime',
        'status' => InboundEmailStatus::class,
    ];

    /**
     * @return HasMany<InboundEmailAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(InboundEmailAttachment::class);
    }

    /**
     * The consuming app's tenant record, per config('inbound-email.tenant_model').
     * Returns null when config('inbound-email.multi_tenant_enabled') is false —
     * the tenant_id column itself is opt-in at migration time, so there is no
     * relation to build. Never populated by the package itself.
     *
     * @return BelongsTo<Model, $this>|null
     */
    public function tenant(): ?BelongsTo
    {
        if (! (bool) config('inbound-email.multi_tenant_enabled')) {
            return null;
        }

        $tenantModel = config('inbound-email.tenant_model');

        if (! is_string($tenantModel)) {
            throw new RuntimeException(
                'Config inbound-email.tenant_model must be a model class-string (FQCN). Set INBOUND_EMAIL_TENANT_MODEL or config inbound-email.tenant_model.'
            );
        }

        if (! class_exists($tenantModel)) {
            throw new RuntimeException(sprintf('Tenant model class [%s] does not exist.', $tenantModel));
        }

        return $this->belongsTo($tenantModel);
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
     * @return MorphMany<InboundEmailRecord, $this>
     */
    public function contactRecordLinks(): MorphMany
    {
        return $this->recordLinks()->where('relationship', InboundEmailRecordRelationship::Contact->value);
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
     * Link the record this email came from (the sender). Idempotent.
     *
     * The sender address is unverified and spoofable: do not use this link
     * alone for authorization decisions.
     */
    public function linkContact(Model $record): InboundEmailRecord
    {
        return $this->linkRecord($record, InboundEmailRecordRelationship::Contact);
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
     * Records of the given class that represent who this email came from.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return Builder<TModel>
     */
    public function contactRecords(string $class): Builder
    {
        return $this->linkedRecords($class, InboundEmailRecordRelationship::Contact);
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
        $sourceTenantId = $this->getAttribute('tenant_id');

        if ($recordTenantId === null && $sourceTenantId === null) {
            return;
        }

        if ($sourceTenantId === null || $recordTenantId === null || (string) $recordTenantId !== (string) $sourceTenantId) {
            throw new InvalidArgumentException('Cannot link a record from a different tenant.');
        }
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
