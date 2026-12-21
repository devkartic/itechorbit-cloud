<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('workspace_menus')->insert(['key' => 'usage', 'label' => 'Usage & inference', 'position' => 44, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('chat_completions', function (Blueprint $t): void {
            $t->unique(['organization_id', 'id'], 'completion_tenant_identity');
        });
        Schema::create('ai_inference_runs', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('chat_completion_id');
            $t->string('provider', 30);
            $t->string('model', 128);
            $t->string('operation', 20);
            $t->unsignedBigInteger('input_tokens')->nullable();
            $t->unsignedBigInteger('output_tokens')->nullable();
            $t->unsignedBigInteger('duration_ns')->nullable();
            $t->unsignedBigInteger('cost_minor')->nullable();
            $t->char('currency', 3)->nullable();
            $t->timestamps();
            $t->foreign(['organization_id', 'chat_completion_id'], 'inference_completion_tenant')->references(['organization_id', 'id'])->on('chat_completions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Inference accounting history retained.');
    }
};
