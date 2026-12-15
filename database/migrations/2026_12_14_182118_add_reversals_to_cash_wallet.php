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
        Schema::table('cash_wallets', function (Blueprint $table) {
            $table->unsignedBigInteger('reversal_debt')->default(0);
        });
        Schema::table('cash_operations', function (Blueprint $table) {
            $table->unsignedInteger('reversed_cents')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_operations', function (Blueprint $table) {
            $table->dropColumn('reversed_cents');
        });
        Schema::table('cash_wallets', function (Blueprint $table) {
            $table->dropColumn('reversal_debt');
        });
    }
};
