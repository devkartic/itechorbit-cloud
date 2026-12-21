<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table): void {
            $table->char('verification_token', 64)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
        });
        Schema::table('knowledge_sources', function (Blueprint $table): void {
            $table->string('canonical_url', 2048)->nullable();
            $table->char('url_hash', 64)->nullable();
            $table->unique(['organization_id', 'chatbot_id', 'url_hash'], 'ks_url_hash');
        });
        Schema::create('website_syncs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->string('status', 16)->default('queued');
            $table->string('failure_code', 32)->nullable();
            $table->unsignedSmallInteger('pages')->default(0);
            $table->json('frontier')->nullable();
            $table->json('visited')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'chatbot_id'], 'ws_bot_fk')->references(['organization_id', 'id'])->on('chatbots')->restrictOnDelete();
            $table->index(['organization_id', 'chatbot_id', 'created_at'], 'ws_recent');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Website ingestion history is retained; use a reviewed forward migration.');
    }
};
