<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Machine-readable failure reason (see InboundEmailErrorCode); set by
        // the consuming app, cleared by InboundEmail::reprocess().
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->string('error_code')->nullable()->index()->after('error');
        });

        Schema::table('inbound_email_attachments', function (Blueprint $table) {
            $table->string('error_code')->nullable()->index()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->dropIndex(['error_code']);
            $table->dropColumn('error_code');
        });

        Schema::table('inbound_email_attachments', function (Blueprint $table) {
            $table->dropIndex(['error_code']);
            $table->dropColumn('error_code');
        });
    }
};
