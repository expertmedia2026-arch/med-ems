<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_sync_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->uuid('patient_id')->index();
            $table->json('payload');
            $table->json('base_payload')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->index(['hospital_id', 'status', 'next_attempt_at']);
            $table->index(['hospital_id', 'patient_id', 'status', 'created_at']);
        });

        Schema::create('patient_sync_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->uuid('patient_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_sync_receipts');
        Schema::dropIfExists('patient_sync_outbox');
    }
};
