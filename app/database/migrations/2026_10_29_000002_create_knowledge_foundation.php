<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_sources', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->string('title', 120);
            $table->string('kind', 16);
            $table->text('body');
            $table->char('content_hash', 64);
            $table->boolean('enabled')->default(true);
            $table->ulid('active_revision_id')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'chatbot_id'])->references(['organization_id', 'id'])->on('chatbots')->restrictOnDelete();
            $table->unique(['organization_id', 'chatbot_id', 'id'], 'ks_tenant_bot_id');
            $table->index(['organization_id', 'chatbot_id', 'enabled'], 'ks_enabled');
        });
        Schema::create('knowledge_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->ulid('source_id');
            $table->string('title', 120);
            $table->char('content_hash', 64);
            $table->char('fingerprint', 64);
            $table->string('embedding_model', 128);
            $table->unsignedSmallInteger('dimensions');
            $table->string('collection', 64);
            $table->string('status', 16)->default('pending');
            $table->string('failure_code', 32)->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'chatbot_id', 'source_id'], 'kr_source_fk')->references(['organization_id', 'chatbot_id', 'id'])->on('knowledge_sources')->restrictOnDelete();
            $table->unique(['source_id', 'fingerprint'], 'kr_fingerprint');
            $table->unique(['organization_id', 'chatbot_id', 'source_id', 'id'], 'kr_source_id');
            $table->unique(['organization_id', 'chatbot_id', 'id'], 'kr_tenant_bot_id');
            $table->index(['status', 'lease_expires_at']);
        });
        Schema::table('knowledge_sources', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'chatbot_id', 'id', 'active_revision_id'], 'ks_active_revision_fk')
                ->references(['organization_id', 'chatbot_id', 'source_id', 'id'])->on('knowledge_revisions')->restrictOnDelete();
        });
        Schema::create('knowledge_chunks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('chatbot_id');
            $table->ulid('revision_id');
            $table->unsignedSmallInteger('position');
            $table->text('text');
            $table->char('content_hash', 64);
            $table->foreign(['organization_id', 'chatbot_id', 'revision_id'], 'kc_revision_fk')
                ->references(['organization_id', 'chatbot_id', 'id'])->on('knowledge_revisions')->restrictOnDelete();
            $table->unique(['revision_id', 'position']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Knowledge history requires a reviewed forward migration; automated data deletion is disabled.');
    }
};
