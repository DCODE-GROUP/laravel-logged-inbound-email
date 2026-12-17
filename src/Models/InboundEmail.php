<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Models;

use Dcodegroup\LaravelLoggedInboundEmail\Database\Factories\InboundEmailFactory;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailErrorCode;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Observers\InboundEmailObserver;
use Dcodegroup\LaravelLoggedInboundEmail\Support\InboundEmailJobDispatcher;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * @property InboundEmailErrorCode|null $error_code
 * @property Carbon|null $acknowledged_at
 * @property-read bool $needs_attention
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
        'error_code' => InboundEmailErrorCode::class,
        'acknowledged_at' => 'datetime',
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
     * Who acknowledged this email (any model), if anyone.
     *
     * @return MorphTo<Model, $this>
     */
    public function acknowledgedBy(): MorphTo
    {
        return $this->morphTo('acknowledged_by');
    }

    /**
     * Emails a human should look at: not a duplicate, not yet acknowledged,
     * and either failed, carrying an error code, or having an attachment with
     * an error code or a review reason.
     *
     * @param  Builder<InboundEmail>  $query
     * @return Builder<InboundEmail>
     */
    public function scopeNeedsAttention(Builder $query): Builder
    {
        return $query
            ->where('status', '!=', InboundEmailStatus::Duplicate->value)
            ->whereNull('acknowledged_at')
            ->where(function (Builder $query): void {
                $query->where('status', InboundEmailStatus::Failed->value)
                    ->orWhereNotNull('error_code')
                    ->orWhereHas('attachments', function (Builder $attachments): void {
                        $attachments->where(function (Builder $attachments): void {
                            $attachments->whereNotNull('error_code')->orWhereNotNull('review_reason');
                        });
                    });
            });
    }

    /**
     * @param  Builder<InboundEmail>  $query
     * @return Builder<InboundEmail>
     */
    public function scopeAcknowledged(Builder $query): Builder
    {
        return $query->whereNotNull('acknowledged_at');
    }

    /**
     * Whether this email needs a human; mirrors scopeNeedsAttention. Uses the
     * loaded attachments relation when present, otherwise queries.
     *
     * @return Attribute<bool, never>
     */
    protected function needsAttention(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->status === InboundEmailStatus::Duplicate || $this->acknowledged_at !== null) {
                return false;
            }

            if ($this->status === InboundEmailStatus::Failed || $this->error_code !== null) {
                return true;
            }

            if ($this->relationLoaded('attachments')) {
                return $this->attachments->contains(
                    fn (InboundEmailAttachment $attachment): bool => $attachment->error_code !== null
                        || $attachment->review_reason !== null
                );
            }

            return $this->attachments()
                ->where(function (Builder $attachments): void {
                    $attachments->whereNotNull('error_code')->orWhereNotNull('review_reason');
                })
                ->exists();
        });
    }

    /**
     * Mark this email as dealt with, optionally recording who did it (any
     * model). Does not change status or error_code. Already-acknowledged
     * emails are left untouched, preserving the original time and actor.
     */
    public function acknowledge(?Model $by = null): static
    {
        if ($this->acknowledged_at !== null) {
            return $this;
        }

        $this->acknowledged_at = now();

        // Associate or dissociate so a stale actor never survives a null $by.
        if ($by !== null) {
            $this->acknowledgedBy()->associate($by);
        } else {
            $this->acknowledgedBy()->dissociate();
        }

        $this->save();

        return $this;
    }

    /**
     * Retry processing: clear failure and acknowledgement state on the email
     * and its attachments, mark it Received again, and dispatch the configured
     * processing job as the webhook would.
     */
    public function reprocess(): static
    {
        DB::transaction(function (): void {
            $this->forceFill([
                'status' => InboundEmailStatus::Received,
                'error' => null,
                'error_code' => null,
                'acknowledged_at' => null,
                'acknowledged_by_type' => null,
                'acknowledged_by_id' => null,
            ])->save();

            $this->attachments()->withTrashed()->update([
                'status' => null,
                'review_reason' => null,
                'error' => null,
                'error_code' => null,
            ]);
        });

        $this->unsetRelation('attachments');
        $this->unsetRelation('acknowledgedBy');

        app(InboundEmailJobDispatcher::class)->dispatch($this, (string) $this->organization_alias);

        return $this;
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
        $attributes = [
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'relationship' => $relationship->value,
        ];

        $existing = $this->recordLinks()->where($attributes)->first();

        if ($existing !== null) {
            return $existing;
        }

        // Validated on create by InboundEmailRecord; hand it the models we hold.
        $link = $this->recordLinks()->make($attributes);
        $link->setRelation('source', $this);
        $link->setRelation('record', $record);
        $link->save();

        return $link;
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
