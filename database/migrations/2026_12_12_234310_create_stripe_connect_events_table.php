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
        Schema::create('stripe_connect_events', function (Blueprint $table) {
            $table->string('event_id', 110)->primary();
            $table->string('type', 80);
            $table->string('account_id', 110)->nullable()->index();
            $table->string('object_id', 191)->index();
            $table->boolean('livemode');
            $table->unsignedBigInteger('event_created');
            $table->timestamp('received_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stripe_connect_events');
    }
};
