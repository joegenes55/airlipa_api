<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('date_of_birth')->nullable()->after('phone');
            $table->string('locale', 5)->default('en')->after('date_of_birth');
            $table->json('notification_preferences')->nullable()->after('locale');
            $table->string('pin_hash')->nullable()->after('password');
            $table->boolean('biometrics_enabled')->default(false)->after('pin_hash');
            $table->boolean('is_operations')->default(false)->after('biometrics_enabled');
            $table->timestamp('last_active_at')->nullable()->after('is_operations');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'date_of_birth',
                'locale',
                'notification_preferences',
                'pin_hash',
                'biometrics_enabled',
                'is_operations',
                'last_active_at',
            ]);
        });
    }
};
