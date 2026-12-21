<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pro_ac_visitor_chat_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->ulid('chatbot_id');
            $table->ulid('widget_session_id')->index();
            $table->string('request_key', 128);
            $table->text('question');
            $table->unsignedInteger('generation_attempt')->default(0);
            $table->string('status', 16)->default('queued')->index();
            $table->longText('result')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['widget_session_id', 'request_key'], 'visitor_request_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pro_ac_visitor_chat_requests');
    }
};
