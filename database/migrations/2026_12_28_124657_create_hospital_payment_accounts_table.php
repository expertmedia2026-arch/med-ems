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
        Schema::create('hospital_payment_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hospital_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('settlement_bank_code', 32);
            $table->string('settlement_bank_name');
            $table->text('settlement_account_number');
            $table->string('settlement_account_name');
            $table->string('paystack_subaccount_code')->unique();
            $table->string('status', 20)->default('active');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hospital_payment_accounts');
    }
};
