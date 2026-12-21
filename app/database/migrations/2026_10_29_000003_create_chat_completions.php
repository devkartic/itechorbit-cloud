<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_reservations', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id'], 'ur_tenant_id');
        });
        Schema::create('chat_completions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->ulid('reservation_id');
            $table->string('status', 16)->default('pending');
            $table->text('question');
            $table->longText('response')->nullable();
            $table->json('evidence')->nullable();
            $table->boolean('history_enabled')->default(false);
            $table->timestamps();
            $table->foreign(['organization_id', 'chatbot_id'], 'cc_bot_fk')->references(['organization_id', 'id'])->on('chatbots')->restrictOnDelete();
            $table->foreign(['organization_id', 'reservation_id'], 'cc_reservation_fk')->references(['organization_id', 'id'])->on('usage_reservations')->restrictOnDelete();
            $table->unique('reservation_id');
            $table->index(['organization_id', 'chatbot_id', 'created_at'], 'cc_history');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Completion and usage history require a reviewed forward migration.');
    }
};
