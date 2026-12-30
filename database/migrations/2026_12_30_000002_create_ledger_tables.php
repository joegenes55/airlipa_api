<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('protected_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 32);
            $table->string('currency', 3)->default('TZS');
            $table->string('memo', 240)->nullable();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->index(['kind', 'posted_at']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->string('account_code', 40);
            $table->string('side', 6);
            $table->bigInteger('amount');
            $table->timestamps();

            $table->index(['account_code', 'side']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
    }
};
