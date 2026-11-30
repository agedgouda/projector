<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('transcript_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('transcript_connection_id')->constrained()->cascadeOnDelete();
            // The vendor's own meeting/recording id — unique per connection so a resent webhook
            // never imports the same meeting twice.
            $table->string('external_id');
            $table->string('title')->nullable();
            $table->string('status');
            $table->string('content_kind')->nullable();
            $table->text('error')->nullable();
            $table->foreignUuid('document_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['transcript_connection_id', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transcript_deliveries');
    }
};
