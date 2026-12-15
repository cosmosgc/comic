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
            $table->bigInteger('bounty_point_adjustment')->default(0);
        });
        Schema::create('translation_bounties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('source', 20);
            $table->text('source_url');
            $table->string('source_language', 40);
            $table->string('target_language', 40);
            $table->text('scope');
            $table->text('tags')->nullable();
            $table->string('thumbnail')->nullable();
            $table->timestamp('deadline');
            $table->string('status', 20)->default('open');
            $table->string('reward_status', 20)->default('reserved');
            $table->unsignedBigInteger('reward_points')->default(0);
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('comic_id')->nullable()->constrained()->nullOnDelete();
            $table->text('closing_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'deadline']);
        });
        Schema::create('bounty_contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_bounty_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('attempt')->unique();
            $table->unsignedInteger('points');
            $table->string('status', 20)->default('reserved');
            $table->timestamps();
        });
        Schema::create('bounty_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_bounty_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('author')->nullable();
            $table->text('description')->nullable();
            $table->text('tags')->nullable();
            $table->json('pages');
            $table->unsignedInteger('expected_pages');
            $table->string('status', 20)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['translation_bounty_id', 'status']);
        });
        Schema::create('bounty_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_bounty_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bounty_submission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 24);
            $table->text('reason');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bounty_decisions');
        Schema::dropIfExists('bounty_submissions');
        Schema::dropIfExists('bounty_contributions');
        Schema::dropIfExists('translation_bounties');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('bounty_point_adjustment');
        });
    }
};
