<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('premium_pix_expires_at')->nullable();
        });

        Schema::create('premium_pix_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('livemode');
            $table->unsignedInteger('amount_cents');
            $table->string('status', 16);
            $table->text('qr_code')->nullable();
            $table->mediumText('qr_image')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'livemode', 'status', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('premium_pix_payments');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('premium_pix_expires_at');
        });
    }
};
