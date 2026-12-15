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
        Schema::table('translation_bounties', function (Blueprint $table) {
            $table->string('reward_type', 10)->default('points');
            $table->string('payment_gateway', 100)->nullable();
            $table->unsignedBigInteger('reward_cents')->default(0);
            $table->string('payout_recipient')->nullable();
        });
        Schema::create('bounty_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('translation_bounty_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway', 100);
            $table->string('payment_id', 140)->nullable();
            $table->unsignedInteger('amount_cents');
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->unique(['gateway', 'payment_id']);
            $table->index(['translation_bounty_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bounty_payments');
        Schema::table('translation_bounties', function (Blueprint $table) {
            $table->dropColumn(['reward_type', 'payment_gateway', 'reward_cents', 'payout_recipient']);
        });
    }
};
