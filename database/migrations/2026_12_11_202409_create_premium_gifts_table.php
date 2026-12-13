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
        Schema::create('premium_gifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('months');
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('stripe_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->string('code_hash', 64)->nullable()->unique();
            $table->text('code_secret')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('benefit_until')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('premium_gifts');
    }
};
