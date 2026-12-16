<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_email_records', function (Blueprint $table) {
            $table->id();

            // The source: an InboundEmail or an InboundEmailAttachment.
            $table->morphs('source');

            // The consuming app's own record it is linked to.
            $table->morphs('record');

            // See InboundEmailRecordRelationship: created, referenced, contact.
            $table->string('relationship');

            $table->timestamps();

            // One link per source, record and relationship. Explicit name:
            // the default exceeds MySQL's 64-char identifier limit.
            $table->unique(
                ['source_type', 'source_id', 'record_type', 'record_id', 'relationship'],
                'inbound_email_records_unique_link'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_email_records');
    }
};
