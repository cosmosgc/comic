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
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('premium_gift_expires_at')->nullable();
            $table->string('profile_frame', 20)->default('none');
            $table->string('profile_accent', 20)->default('default');
            $table->boolean('show_premium_badge')->default(true);
            $table->boolean('premium_marketing_emails')->default(false);
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->foreignId('premium_cover_comic_id')->nullable()->constrained('comics')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('premium_cover_comic_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['premium_gift_expires_at', 'profile_frame', 'profile_accent', 'show_premium_badge', 'premium_marketing_emails']);
        });
    }
};
