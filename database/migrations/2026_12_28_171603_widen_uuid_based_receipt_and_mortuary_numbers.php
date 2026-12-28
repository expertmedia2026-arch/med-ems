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
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('receipt_number', 60)->nullable()->change();
        });

        Schema::table('mortuary_cases', function (Blueprint $table): void {
            $table->string('case_number', 60)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('receipt_number', 30)->nullable()->change();
        });

        Schema::table('mortuary_cases', function (Blueprint $table): void {
            $table->string('case_number', 32)->nullable()->change();
        });
    }
};
