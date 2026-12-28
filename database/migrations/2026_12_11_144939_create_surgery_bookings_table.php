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
        Schema::create('surgery_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hospital_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('surgeon_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('booked_by')->constrained('users')->restrictOnDelete();
            $table->string('procedure_name');
            $table->string('eye', 20)->nullable();
            $table->dateTime('scheduled_at');
            $table->string('status')->default('booked');
            $table->text('cancellation_reason')->nullable();
            $table->text('preoperative_assessment')->nullable();
            $table->foreignId('preoperative_completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('preoperative_completed_at')->nullable();
            $table->foreignId('surgery_started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('surgery_started_at')->nullable();
            $table->text('operation_notes')->nullable();
            $table->text('postoperative_notes')->nullable();
            $table->foreignId('postoperative_completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('postoperative_completed_at')->nullable();
            $table->date('follow_up_date')->nullable();
            $table->timestamps();
            $table->index(['hospital_id', 'status', 'scheduled_at']);
            $table->index(['visit_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('surgery_bookings');
    }
};
