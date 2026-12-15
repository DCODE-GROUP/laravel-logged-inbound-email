<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_email_attachments', function (Blueprint $table) {
            // Processing lifecycle (see InboundEmailAttachmentStatus).
            $table->string('status')->nullable()->default(null)->index()->after('size');

            // Why a human should look at this attachment; set by the
            // consuming app. Non-null means "needs review".
            $table->text('review_reason')->nullable()->after('status');
            $table->text('error')->nullable()->after('review_reason');

            // Whatever business record this attachment produced. The package
            // never populates this; only the consuming app does.
            $table->nullableMorphs('processable');

            // Record the attachment relates to (e.g. the model it belongs to).
            // Explicit index name: the default (65 chars) exceeds MySQL's
            // 64-char identifier limit.
            $table->nullableMorphs('referencable', 'inbound_email_attachments_referencable_index');
        });
    }

    public function down(): void
    {
        Schema::table('inbound_email_attachments', function (Blueprint $table) {
            $table->dropMorphs('referencable', 'inbound_email_attachments_referencable_index');
            $table->dropMorphs('processable');
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'review_reason', 'error']);
        });
    }
};
