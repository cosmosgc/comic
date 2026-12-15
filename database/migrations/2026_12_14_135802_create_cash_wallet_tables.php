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
        Schema::create('cash_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway', 100);
            $table->unsignedBigInteger('purchased')->default(0);
            $table->unsignedBigInteger('reserved')->default(0);
            $table->unsignedBigInteger('earned')->default(0);
            $table->unsignedBigInteger('withdrawing')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'gateway']);
        });
        Schema::create('cash_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('cash_wallet_id')->constrained()->restrictOnDelete();
            $table->foreignId('translation_bounty_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('gateway', 100);
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->unsignedBigInteger('units');
            $table->json('quote')->nullable();
            $table->string('provider_reference', 140)->nullable();
            $table->string('recipient')->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'kind', 'provider_reference']);
            $table->index(['translation_bounty_id', 'status']);
        });
        Schema::create('cash_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_wallet_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('cash_operation_id')->constrained()->restrictOnDelete();
            $table->string('event', 20);
            $table->json('changes');
            $table->timestamp('created_at');
            $table->unique(['cash_wallet_id', 'cash_operation_id', 'event'], 'cash_entries_once');
        });
        Schema::table('translation_bounties', function (Blueprint $table) {
            $table->unsignedBigInteger('reward_cash_units')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('translation_bounties', function (Blueprint $table) {
            $table->dropColumn('reward_cash_units');
        });
        Schema::dropIfExists('cash_entries');
        Schema::dropIfExists('cash_operations');
        Schema::dropIfExists('cash_wallets');
    }
};
