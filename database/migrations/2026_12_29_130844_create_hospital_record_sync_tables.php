<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('hospital_sync_outbox', function (Blueprint $table): void {
            $table->bigIncrements('queue_order');
            $table->uuid('id')->unique();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->string('record_type', 80);
            $table->uuid('record_id');
            $table->string('operation', 20);
            $table->json('payload')->nullable();
            $table->json('base_payload')->nullable();
            $table->json('files')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->index(['hospital_id', 'status', 'next_attempt_at']);
            $table->index(['hospital_id', 'record_type', 'record_id', 'created_at']);
        });

        Schema::create('hospital_sync_states', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->string('record_type', 80);
            $table->uuid('record_id');
            $table->json('payload');
            $table->timestamps();
            $table->unique(['hospital_id', 'record_type', 'record_id']);
        });

        Schema::create('hospital_sync_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->string('record_type', 80);
            $table->uuid('record_id');
            $table->timestamps();
        });

        Schema::create('hospital_sync_conflicts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('change_id');
            $table->uuid('event_id')->unique();
            $table->string('record_type', 80);
            $table->uuid('record_id');
            $table->string('operation', 20);
            $table->json('payload')->nullable();
            $table->text('message');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['hospital_id', 'change_id']);
            $table->index(['hospital_id', 'resolved_at', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hospital_sync_conflicts');
        Schema::dropIfExists('hospital_sync_receipts');
        Schema::dropIfExists('hospital_sync_states');
        Schema::dropIfExists('hospital_sync_outbox');
    }
};
