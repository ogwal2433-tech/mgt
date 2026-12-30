<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            // Who the requester chose to submit this requisition to, and who
            // currently holds it (changes on every forward). Tracked for all
            // requisitions; required by validation for transport requests.
            $table->foreignId('submitted_to_user_id')
                ->nullable()
                ->after('requester_user_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('current_recipient_user_id')
                ->nullable()
                ->after('submitted_to_user_id')
                ->constrained('users')
                ->nullOnDelete();
            // Optional free-text note on a transport request (destination and
            // travel date live in destination / trip_start from migration 210).
            $table->string('transport_note', 2000)->nullable()->after('transport_mode');
        });

        // Append-only chain of custody: every forward of a requisition from
        // one person to another is recorded here and shown on the record.
        Schema::create('requisition_forwards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requisition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('note', 2000)->nullable();
            $table->timestamps();
        });

        // Make sure the transport category exists even on databases seeded
        // before it was added, so staff always see the transport form.
        if (Schema::hasTable('requisition_categories')
            && ! DB::table('requisition_categories')->where('code', 'TRANSPORT')->exists()) {
            DB::table('requisition_categories')->insert([
                'code' => 'TRANSPORT',
                'name' => 'Transport and fieldwork expenses',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requisition_forwards');

        Schema::table('requisitions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_to_user_id');
            $table->dropConstrainedForeignId('current_recipient_user_id');
            $table->dropColumn('transport_note');
        });
    }
};
