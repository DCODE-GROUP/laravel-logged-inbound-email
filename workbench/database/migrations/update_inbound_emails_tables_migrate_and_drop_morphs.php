<?php

use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the per-model morph columns with rows in `inbound_email_records`.
 *
 * Every column is guarded with `Schema::hasColumn`, so this is safe whether
 * or not the (unreleased) attachment `processable`/`referencable` columns
 * were ever added. Existing values are copied into link rows *before* the
 * columns are dropped.
 */
return new class extends Migration
{
    private const REFERENCABLE_INDEX = 'inbound_email_attachments_referencable_index';

    /**
     * Legacy column => relationship, per source table.
     *
     * @return array<int, array{table: string, source: class-string, column: string, relationship: string}>
     */
    private function legacyColumns(): array
    {
        return [
            ['table' => 'inbound_emails', 'source' => InboundEmail::class, 'column' => 'processable', 'relationship' => 'created'],
            ['table' => 'inbound_emails', 'source' => InboundEmail::class, 'column' => 'contactable', 'relationship' => 'contact'],
            ['table' => 'inbound_email_attachments', 'source' => InboundEmailAttachment::class, 'column' => 'processable', 'relationship' => 'created'],
            ['table' => 'inbound_email_attachments', 'source' => InboundEmailAttachment::class, 'column' => 'referencable', 'relationship' => 'referenced'],
        ];
    }

    public function up(): void
    {
        // Copy first, only where both halves of the morph are set.
        foreach ($this->legacyColumns() as $legacy) {
            $type = $legacy['column'].'_type';
            $id = $legacy['column'].'_id';

            if (! Schema::hasColumn($legacy['table'], $type) || ! Schema::hasColumn($legacy['table'], $id)) {
                continue;
            }

            DB::table('inbound_email_records')->insertUsing(
                ['source_type', 'source_id', 'record_type', 'record_id', 'relationship', 'created_at', 'updated_at'],
                DB::table($legacy['table'])
                    ->selectRaw('? as source_type', [(new $legacy['source'])->getMorphClass()])
                    ->addSelect(['id', $type, $id])
                    ->selectRaw('? as relationship', [$legacy['relationship']])
                    ->selectRaw('CURRENT_TIMESTAMP as created_at')
                    ->selectRaw('CURRENT_TIMESTAMP as updated_at')
                    ->whereNotNull($type)
                    ->whereNotNull($id)
            );
        }

        // Then drop.
        foreach ($this->legacyColumns() as $legacy) {
            if (! Schema::hasColumn($legacy['table'], $legacy['column'].'_type')) {
                continue;
            }

            Schema::table($legacy['table'], function (Blueprint $table) use ($legacy) {
                $table->dropMorphs(
                    $legacy['column'],
                    $legacy['column'] === 'referencable' ? self::REFERENCABLE_INDEX : null
                );
            });
        }
    }

    /**
     * Re-adds the columns and copies links back. Lossy: a column holds one
     * record, so when a source has several records of one relationship only
     * the earliest link is restored.
     */
    public function down(): void
    {
        foreach ($this->legacyColumns() as $legacy) {
            $type = $legacy['column'].'_type';
            $id = $legacy['column'].'_id';

            if (Schema::hasColumn($legacy['table'], $type)) {
                continue;
            }

            Schema::table($legacy['table'], function (Blueprint $table) use ($legacy) {
                $legacy['column'] === 'referencable'
                    ? $table->nullableMorphs('referencable', self::REFERENCABLE_INDEX)
                    : $table->nullableMorphs($legacy['column']);
            });

            DB::table('inbound_email_records')
                ->where('source_type', (new $legacy['source'])->getMorphClass())
                ->where('relationship', $legacy['relationship'])
                ->orderBy('id')
                ->each(function (object $link) use ($legacy, $type, $id) {
                    DB::table($legacy['table'])
                        ->where('id', $link->source_id)
                        ->whereNull($type)
                        ->update([$type => $link->record_type, $id => $link->record_id]);
                });

            // The columns now hold the data; drop the links so a later up() cannot collide.
            DB::table('inbound_email_records')
                ->where('source_type', (new $legacy['source'])->getMorphClass())
                ->where('relationship', $legacy['relationship'])
                ->delete();
        }
    }
};
