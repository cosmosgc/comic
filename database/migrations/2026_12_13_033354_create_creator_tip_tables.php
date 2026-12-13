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
        Schema::create('creator_tip_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('stripe_account_id')->nullable()->unique();
            $table->boolean('ready')->default(false);
            $table->boolean('enabled')->default(true);
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'livemode']);
        });

        Schema::create('creator_tips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('livemode');
            $table->string('stripe_account_id')->index();
            $table->string('stripe_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->string('stripe_charge_id')->nullable()->unique();
            $table->string('stripe_fee_id')->nullable()->unique();
            $table->unsignedInteger('amount_cents');
            $table->unsignedInteger('quoted_commission_cents');
            $table->unsignedInteger('commission_cents')->nullable();
            $table->unsignedInteger('commission_refunded_cents')->default(0);
            $table->unsignedInteger('stripe_fee_cents')->nullable();
            $table->integer('creator_net_cents')->nullable();
            $table->unsignedInteger('refunded_cents')->default(0);
            $table->unsignedInteger('disputed_cents')->default(0);
            $table->string('dispute_status', 24)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['creator_id', 'livemode', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_tips');
        Schema::dropIfExists('creator_tip_accounts');
    }
};
