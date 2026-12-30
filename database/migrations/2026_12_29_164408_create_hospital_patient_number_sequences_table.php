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
        Schema::create('hospital_patient_number_sequences', function (Blueprint $table): void {
            $table->foreignUuid('hospital_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_number');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hospital_patient_number_sequences');
    }
};
