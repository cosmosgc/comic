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
        Schema::table('cash_operations', function (Blueprint $table): void {
            $table->boolean('is_manual')->default(false);
            $table->foreignId('manual_operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('manual_pix_reference', 32)->nullable()->unique();
            $table->index(['kind', 'is_manual', 'status', 'updated_at'], 'cash_payout_queue');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_operations', function (Blueprint $table): void {
            $table->dropIndex('cash_payout_queue');
            $table->dropUnique(['manual_pix_reference']);
            $table->dropConstrainedForeignId('manual_operator_id');
            $table->dropColumn(['is_manual', 'manual_pix_reference']);
        });
    }
};
