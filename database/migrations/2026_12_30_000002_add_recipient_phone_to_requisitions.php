<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            // Phone number the money must be sent to (transport requests).
            // HR uses this number when remitting the approved amount.
            $table->string('recipient_phone', 30)->nullable()->after('transport_note');
        });
    }

    public function down(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            $table->dropColumn('recipient_phone');
        });
    }
};
