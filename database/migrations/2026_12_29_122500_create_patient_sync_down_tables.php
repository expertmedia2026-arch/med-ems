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
        Schema::create('sync_change_log', function (Blueprint $table): void {
            $table->bigIncrements('change_id');
            $table->uuid('event_id')->unique();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->string('record_type', 80);
            $table->uuid('record_id');
            $table->string('operation', 20);
            $table->json('payload')->nullable();
            $table->timestamp('created_at');
            $table->index(['hospital_id', 'change_id']);
            $table->index(['hospital_id', 'record_type', 'record_id', 'change_id']);
        });

        Schema::create('patient_sync_pull_cursors', function (Blueprint $table): void {
            $table->foreignUuid('hospital_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_change_id')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('patient_sync_conflicts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('hospital_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('change_id');
            $table->uuid('event_id')->unique();
            $table->uuid('patient_id');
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
        Schema::dropIfExists('patient_sync_conflicts');
        Schema::dropIfExists('patient_sync_pull_cursors');
        Schema::dropIfExists('sync_change_log');
    }
};
