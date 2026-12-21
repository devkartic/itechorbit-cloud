<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_completions', function (Blueprint $table): void {
            $table->json('diagnostics')->nullable();
        });
        Schema::table('ai_inference_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('load_duration_ns')->nullable();
            $table->unsignedBigInteger('prompt_duration_ns')->nullable();
            $table->unsignedBigInteger('generation_duration_ns')->nullable();
        });
        Schema::table('website_syncs', function (Blueprint $table): void {
            $table->unsignedInteger('skipped_pages')->default(0);
            $table->unsignedInteger('failed_pages')->default(0);
            $table->unsignedInteger('truncated_pages')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('website_syncs', fn (Blueprint $table) => $table->dropColumn(['skipped_pages', 'failed_pages', 'truncated_pages']));
        Schema::table('ai_inference_runs', fn (Blueprint $table) => $table->dropColumn(['load_duration_ns', 'prompt_duration_ns', 'generation_duration_ns']));
        Schema::table('chat_completions', fn (Blueprint $table) => $table->dropColumn('diagnostics'));
    }
};
