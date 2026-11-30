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
        Schema::create('transcript_connections', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            // sha256 of the random token in the ingest URL — the raw token is never stored.
            $table->string('token_hash', 64)->unique();
            $table->text('signing_secret');
            $table->text('api_key')->nullable();
            // The vendor's own id for a webhook Projector registered on the user's behalf, so
            // disconnecting can unregister it again.
            $table->string('vendor_webhook_id')->nullable();
            $table->string('content_preference')->default('transcript');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transcript_connections');
    }
};
