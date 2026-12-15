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
        Schema::table('premium_pix_payments', function (Blueprint $table): void {
            $table->string('offer', 24)->default('premium:monthly');
            $table->timestamp('provider_checked_at')->nullable();
        });
        foreach (['support_payments', 'premium_gifts'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->uuid('pushinpay_payment_id')->nullable()->unique();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['support_payments', 'premium_gifts'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropUnique(['pushinpay_payment_id']);
                $table->dropColumn('pushinpay_payment_id');
            });
        }
        Schema::table('premium_pix_payments', function (Blueprint $table): void {
            $table->dropColumn(['offer', 'provider_checked_at']);
        });
    }
};
