<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widget_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->char('token_hash', 64)->unique();
            $table->string('origin', 255);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->foreign(['organization_id', 'chatbot_id'], 'widget_bot_fk')->references(['organization_id', 'id'])->on('chatbots')->restrictOnDelete();
            $table->unique(['organization_id', 'chatbot_id', 'id'], 'widget_scope_id');
            $table->index('expires_at');
        });
        Schema::table('chat_completions', function (Blueprint $table): void {
            $table->ulid('widget_session_id')->nullable();
            $table->foreign(['organization_id', 'chatbot_id', 'widget_session_id'], 'cc_widget_fk')
                ->references(['organization_id', 'chatbot_id', 'id'])->on('widget_sessions')->restrictOnDelete();
        });
        Schema::table('chatbots', function (Blueprint $table): void {
            $table->string('support_url', 255)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Widget and completion history is retained; use a reviewed forward migration.');
    }
};
