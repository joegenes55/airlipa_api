<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('protected_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('protected_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role', 24);
            $table->string('action', 40);
            $table->string('from_state', 32);
            $table->string('to_state', 32);
            $table->string('message', 240)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['protected_payment_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protected_payment_events');
    }
};
