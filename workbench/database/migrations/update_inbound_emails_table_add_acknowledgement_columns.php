<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_emails', function (Blueprint $table) {
            // When a human dealt with this email, and who (any model).
            $table->timestamp('acknowledged_at')->nullable();
            $table->nullableMorphs('acknowledged_by');
        });
    }

    public function down(): void
    {
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->dropMorphs('acknowledged_by');
            $table->dropColumn('acknowledged_at');
        });
    }
};
