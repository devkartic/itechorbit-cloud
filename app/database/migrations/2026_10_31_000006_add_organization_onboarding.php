<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('onboarding_status', 16)->default('ready');
            $table->foreignId('onboarding_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['onboarding_user_id', 'onboarding_status']);
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropForeign(['onboarding_user_id']);
            $table->dropIndex(['onboarding_user_id', 'onboarding_status']);
            $table->dropColumn(['onboarding_user_id', 'onboarding_status']);
        });
    }
};
