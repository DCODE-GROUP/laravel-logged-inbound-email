<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Concerns;

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Opt-in trait for models in the consuming app that inbound emails and
 * attachments can be linked to. Reads the links made through the `link*`
 * methods on InboundEmail and InboundEmailAttachment.
 *
 * @mixin Model
 */
trait HasInboundEmailRecords
{
    /**
     * Remove this record's links when it is deleted for good, so a reused id
     * cannot inherit them (soft deletes keep the links), or when its tenant changes.
     */
    public static function bootHasInboundEmailRecords(): void
    {
        // A real tenant change (not the first assignment) invalidates links made under the old tenant.
        static::updating(function (Model $record): void {
            if (
                (bool) config('inbound-email.multi_tenant_enabled')
                && $record->isDirty('tenant_id')
                && $record->getOriginal('tenant_id') !== null
            ) {
                InboundEmailRecord::query()
                    ->where('record_type', $record->getMorphClass())
                    ->where('record_id', $record->getKey())
                    ->delete();
            }
        });

        static::deleted(function (Model $record): void {
            if (method_exists($record, 'isForceDeleting') && ! $record->isForceDeleting()) {
                return;
            }

            InboundEmailRecord::query()
                ->where('record_type', $record->getMorphClass())
                ->where('record_id', $record->getKey())
                ->delete();
        });
    }

    /**
     * Inbound emails linked to this record, optionally for one relationship.
     *
     * @return MorphToMany<InboundEmail, $this>
     */
    public function inboundEmails(?InboundEmailRecordRelationship $relationship = null): MorphToMany
    {
        return $this->inboundEmailSources(InboundEmail::class, $relationship);
    }

    /**
     * Inbound email attachments linked to this record, optionally for one relationship.
     *
     * @return MorphToMany<InboundEmailAttachment, $this>
     */
    public function inboundEmailAttachments(?InboundEmailRecordRelationship $relationship = null): MorphToMany
    {
        return $this->inboundEmailSources(InboundEmailAttachment::class, $relationship);
    }

    /**
     * @template TSource of Model
     *
     * @param  class-string<TSource>  $class
     * @return MorphToMany<TSource, $this>
     */
    private function inboundEmailSources(string $class, ?InboundEmailRecordRelationship $relationship): MorphToMany
    {
        $relation = $this->morphToMany($class, 'record', (new InboundEmailRecord)->getTable(), 'record_id', 'source_id')
            ->using(InboundEmailRecord::class)
            ->withPivot('relationship')
            ->withTimestamps()
            ->wherePivot('source_type', (new $class)->getMorphClass());

        if ($relationship !== null) {
            $relation->wherePivot('relationship', $relationship->value);
        }

        return $relation;
    }
}
