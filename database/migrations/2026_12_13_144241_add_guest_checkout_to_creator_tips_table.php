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
        Schema::table('creator_tips', function (Blueprint $table) {
            $table->char('guest_checkout_hash', 64)->nullable();
            $table->string('guest_name', 80)->nullable();
            $table->index(['livemode', 'paid_at'], 'creator_tips_mode_paid_at_index');
            $table->index(['creator_id', 'livemode', 'paid_at'], 'creator_tips_creator_mode_paid_at_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('creator_tips', function (Blueprint $table) {
            $table->dropIndex('creator_tips_mode_paid_at_index');
            $table->dropIndex('creator_tips_creator_mode_paid_at_index');
            $table->dropColumn(['guest_checkout_hash', 'guest_name']);
        });
    }
};
