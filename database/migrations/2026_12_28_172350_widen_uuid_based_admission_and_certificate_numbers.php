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
        Schema::table('admissions', function (Blueprint $table): void {
            $table->string('admission_number', 60)->nullable()->change();
        });

        Schema::table('mortuary_cases', function (Blueprint $table): void {
            $table->string('death_certificate_number', 60)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('admissions', function (Blueprint $table): void {
            $table->string('admission_number', 32)->nullable()->change();
        });

        Schema::table('mortuary_cases', function (Blueprint $table): void {
            $table->string('death_certificate_number', 40)->nullable()->change();
        });
    }
};
