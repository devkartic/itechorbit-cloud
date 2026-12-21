<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_revisions', fn (Blueprint $t) => $t->unique(['organization_id', 'id'], 'revision_org_identity'));
        Schema::table('ai_inference_runs', function (Blueprint $t): void {
            $t->ulid('chat_completion_id')->nullable()->change();
            $t->ulid('knowledge_revision_id')->nullable();
            $t->foreign(['organization_id', 'knowledge_revision_id'], 'inference_revision_tenant')->references(['organization_id', 'id'])->on('knowledge_revisions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Inference history retained; use forward recovery.');
    }
};
