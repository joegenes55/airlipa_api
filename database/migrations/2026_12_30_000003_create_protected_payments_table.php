<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('protected_payments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 16)->unique();
            $table->foreignId('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('seller_id')->constrained('users')->restrictOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->bigInteger('amount');
            $table->bigInteger('platform_fee')->default(0);
            $table->bigInteger('partner_fee')->default(0);
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('seller_amount')->default(0);
            $table->string('currency', 3)->default('TZS');
            $table->string('state', 32);
            $table->unsignedInteger('version')->default(1);
            $table->json('dimensions');
            $table->json('fee_policy');
            $table->string('courier_reference', 80)->nullable();
            $table->timestamp('buyer_accepted_at')->nullable();
            $table->timestamp('seller_accepted_at')->nullable();
            $table->timestamp('funded_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('funding_deadline')->nullable();
            $table->timestamp('acceptance_deadline')->nullable();
            $table->json('dispute')->nullable();
            $table->string('pre_dispute_state', 32)->nullable();
            $table->string('outcome_type', 32)->nullable();
            $table->string('last_action', 40)->nullable();
            $table->timestamps();

            $table->index(['buyer_id', 'state']);
            $table->index(['seller_id', 'state']);
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protected_payments');
    }
};
