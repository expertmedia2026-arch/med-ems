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
        Schema::create('eye_clinic_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hospital_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visit_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('presenting_complaint')->nullable();
            $table->string('visual_acuity_right', 40)->nullable();
            $table->string('visual_acuity_left', 40)->nullable();
            $table->string('intraocular_pressure_right', 40)->nullable();
            $table->string('intraocular_pressure_left', 40)->nullable();
            $table->text('diagnosis')->nullable();
            $table->text('clinical_notes')->nullable();
            $table->boolean('glasses_prescribed')->default(false);
            $table->string('right_sphere', 20)->nullable();
            $table->string('right_cylinder', 20)->nullable();
            $table->string('right_axis', 20)->nullable();
            $table->string('left_sphere', 20)->nullable();
            $table->string('left_cylinder', 20)->nullable();
            $table->string('left_axis', 20)->nullable();
            $table->string('near_addition', 20)->nullable();
            $table->string('glasses_status')->default('not_required');
            $table->date('glasses_collected_at')->nullable();
            $table->text('glasses_notes')->nullable();
            $table->timestamps();
            $table->index(['hospital_id', 'glasses_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('eye_clinic_records');
    }
};
