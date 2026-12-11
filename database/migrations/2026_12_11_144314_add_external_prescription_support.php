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
        Schema::table('hospital_settings', function (Blueprint $table) {
            $table->string('prescription_fulfillment_mode')->default('in_house')->after('name');
        });

        DB::table('hospital_settings')
            ->whereIn('hospital_id', DB::table('hospital_modules')->select('hospital_id')->where('module', 'pharmacy')->where('enabled', false))
            ->update(['prescription_fulfillment_mode' => 'external']);

        Schema::table('prescriptions', function (Blueprint $table) {
            $table->foreignId('drug_id')->nullable()->change();
            $table->string('medication_name')->nullable()->after('drug_id');
            $table->string('fulfillment_mode')->default('in_house')->after('medication_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropColumn(['medication_name', 'fulfillment_mode']);
            $table->foreignId('drug_id')->nullable(false)->change();
        });

        Schema::table('hospital_settings', function (Blueprint $table) {
            $table->dropColumn('prescription_fulfillment_mode');
        });
    }
};
